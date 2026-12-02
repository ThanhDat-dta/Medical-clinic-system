<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

use App\Controller\AppController;
use App\Service\ClinicOperationsService;
use App\Service\ClinicOperationsGateway;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Event\EventInterface;
use RuntimeException;

final class ClinicOperationsController extends AppController
{
    private ClinicOperationsGateway $operations;

    public function initialize(): void
    {
        parent::initialize();
        $this->operations = $this->createClinicOperationsService();
    }

    protected function createClinicOperationsService(): ClinicOperationsGateway
    {
        return new ClinicOperationsService();
    }

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['doctor']);
        $this->requireActiveDoctor();
    }

    public function queue()
    {
        $date = (string)$this->request->getQuery(
            'date',
            (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d')
        );
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }
        $doctor = $this->doctorIdentity();
        if ($doctor->employment_status !== 'active') {
            return $this->respondError('Bác sĩ không còn quyền truy cập hàng đợi.', 403);
        }
        return $this->respond([
            'date' => $date,
            'queue' => $this->operations->queue($date, (int)$doctor->id, null),
            'active_encounter' => $this->operations->activeEncounterSummary((int)$doctor->id),
        ]);
    }

    public function confirmLateArrival($id)
    {
        $appointmentId = filter_var($id, FILTER_VALIDATE_INT);
        $reason = $this->request->getData('reason');
        if (!$appointmentId || $appointmentId < 1 || !is_string($reason)) {
            return $this->respondError('Thông tin xác nhận đến muộn không hợp lệ.', 422);
        }
        try {
            $doctor = $this->currentDoctor();
            $result = $this->operations->confirmLateArrivalByDoctor(
                (int)$appointmentId,
                (int)$doctor->id,
                $this->currentUserId(),
                $reason,
                $this->request->clientIp()
            );
            return $this->respond([
                'confirmation_id' => (int)$result['id'],
                'replayed' => (bool)$result['replayed'],
            ], $result['replayed'] ? 200 : 201);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function accept($id)
    {
        $doctor = $this->doctorIdentity();
        try {
            $result = $this->operations->acceptQueueEntry(
                (int)$id,
                (int)$doctor->id,
                $this->currentUserId(),
                trim($this->request->getHeaderLine('Idempotency-Key')),
                $this->request->clientIp()
            );
            return $this->respond([
                'encounter' => $this->operations->encounter((int)$result['id'], (int)$doctor->id),
            ], $result['replayed'] ? 200 : 201);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function dispatchNext()
    {
        $doctor = $this->doctorIdentity();
        $date = (string)$this->request->getData(
            'date',
            (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d')
        );
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }
        $key = trim($this->request->getHeaderLine('Idempotency-Key'));
        if ($key === '') {
            return $this->respondError('Thiếu hoặc sai khóa Idempotency-Key.', 422);
        }
        try {
            $result = $this->operations->acceptNextQueueEntry(
                (int)$doctor->id,
                $date,
                $this->currentUserId(),
                $key,
                $this->request->clientIp()
            );
            return $this->respond([
                'encounter' => $this->operations->encounter((int)$result['id'], (int)$doctor->id),
                'queue' => $this->operations->queue($date, (int)$doctor->id, null),
            ]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function view($id)
    {
        $doctor = $this->doctorIdentity();
        if ($doctor->employment_status !== 'active') {
            return $this->respondError('Bác sĩ không còn quyền truy cập lượt khám.', 403);
        }
        $encounter = $this->operations->encounter((int)$id, (int)$doctor->id);
        $this->logSensitiveAccess('view_clinic_encounter', 'Encounter', (int)$id, $encounter !== null);
        if ($encounter === null) {
            return $this->respondError('Không tìm thấy lượt khám được phân công.', 404);
        }
        return $this->respond(['encounter' => $encounter]);
    }

    public function complete($id)
    {
        $doctor = $this->currentDoctor();
        try {
            return $this->respond([
                'encounter' => $this->operations->completeEncounter(
                    (int)$id,
                    (int)$doctor->id,
                    $this->currentUserId(),
                    $this->request->clientIp()
                ),
            ]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function abandon($id)
    {
        $doctor = $this->currentDoctor();
        try {
            return $this->respond([
                'encounter' => $this->operations->abandonEncounter(
                    (int)$id,
                    (int)$doctor->id,
                    $this->currentUserId(),
                    (string)$this->request->getData('reason', ''),
                    $this->request->clientIp()
                ),
            ]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    private function currentDoctor()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId(), 'employment_status' => 'active'])
            ->firstOrFail();
    }

    private function doctorIdentity()
    {
        return $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    private function operationError(RuntimeException $exception)
    {
        if ($exception instanceof ClinicTransactionOutcomeException
            && ($exception->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                || $exception->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
        ) {
            return $this->respondTransactionOutcome($exception);
        }

        $errors = [
            'IDEMPOTENCY_KEY_REQUIRED' => ['Thiếu hoặc sai khóa Idempotency-Key.', 422],
            'IDEMPOTENCY_KEY_REUSED' => ['Khóa Idempotency-Key đã được dùng cho yêu cầu khác.', 409],
            'LEGACY_IDEMPOTENCY_UNVERIFIABLE' => ['Không thể xác minh an toàn yêu cầu cũ.', 409],
            'OPERATION_CONFLICT' => ['Yêu cầu xung đột với một thao tác đang xử lý hoặc trạng thái đã tồn tại.', 409],
            'QUEUE_ENTRY_NOT_FOUND' => ['Không tìm thấy lượt hàng đợi.', 404],
            'DOCTOR_NOT_ASSIGNED' => ['Lượt hàng đợi không thuộc bác sĩ đang đăng nhập.', 403],
            'DOCTOR_INACTIVE' => ['Bác sĩ không còn quyền tiếp nhận lượt khám.', 403],
            'QUEUE_ENTRY_NOT_CALLED' => ['Lượt hàng đợi cần được gọi trước khi bác sĩ tiếp nhận.', 409],
            'ENCOUNTER_IN_PROGRESS' => ['Bác sĩ đang có lượt khám chưa hoàn tất.', 409],
            'CHECK_IN_NOT_FOUND' => ['Không tìm thấy thông tin check-in trước đó.', 404],
            'CHECK_IN_NOT_ACTIVE' => ['Check-in không còn hiệu lực.', 409],
            'PATIENT_NOT_FOUND' => ['Không tìm thấy bệnh nhân.', 404],
            'APPOINTMENT_NOT_CHECKINABLE' => ['Lịch hẹn không còn ở trạng thái đã check-in.', 409],
            'APPOINTMENT_NOT_COMPLETABLE' => ['Lịch hẹn không còn ở trạng thái có thể hoàn tất lượt khám.', 409],
            'APPOINTMENT_NOT_ABANDONABLE' => ['Lịch hẹn không còn ở trạng thái có thể hủy lượt khám.', 409],
            'NO_PATIENT_READY' => ['Không có bệnh nhân đang chờ được tiếp nhận.', 409],
            'ENCOUNTER_NOT_FOUND' => ['Không tìm thấy lượt khám được phân công.', 404],
            'APPOINTMENT_NOT_FOUND' => ['Không tìm thấy lịch hẹn.', 404],
            'APPOINTMENT_NOT_OWNED_OR_CONFIRMABLE' => ['Lịch hẹn không thuộc bác sĩ đang đăng nhập hoặc không ở trạng thái xác nhận được.', 404],
            'DOCTOR_CONFIRMATION_NOT_REQUIRED' => ['Chỉ xác nhận với lịch hẹn đến muộn trên ngưỡng thứ nhất và không quá ngưỡng thứ hai.', 409],
            'DOCTOR_CONFIRMATION_CONFLICT' => ['Lịch hẹn đã được xác nhận bởi một bác sĩ khác.', 409],
            'REASON_REQUIRED' => ['Cần nhập lý do hợp lệ (tối đa 500 ký tự).', 422],
            'ENCOUNTER_NOT_ACTIVE' => ['Lượt khám không ở trạng thái có thể kết thúc.', 409],
            'MEDICAL_RECORD_REQUIRED' => ['Cần lưu hồ sơ khám trước khi hoàn tất lượt khám.', 422],
            'MEDICAL_RECORD_AMBIGUOUS' => ['Có nhiều hồ sơ cũ cùng khớp lượt khám; cần rà soát dữ liệu trước khi hoàn tất.', 409],
            'REASON_REQUIRED' => ['Cần nhập lý do hợp lệ (tối đa 500 ký tự).', 422],
        ];
        if (!isset($errors[$exception->getMessage()])) {
            throw $exception;
        }
        [$message, $status] = $errors[$exception->getMessage()];
        return $this->respondError($message, $status);
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
