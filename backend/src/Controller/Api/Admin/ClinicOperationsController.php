<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\ClinicTransactionOutcomeException;
use App\Service\ClinicOperationsService;
use App\Service\ClinicOperationsGateway;
use Cake\Event\EventInterface;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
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
        $this->requireRole(['admin', 'receptionist']);
    }

    public function checkIn()
    {
        $appointmentId = filter_var($this->request->getData('appointment_id'), FILTER_VALIDATE_INT);
        if (!$appointmentId || $appointmentId < 1) {
            return $this->respondError('Mã lịch hẹn không hợp lệ.', 422);
        }
        $lateArrivalDisposition = $this->request->getData('late_arrival_disposition');
        $lateArrivalReason = $this->request->getData('late_arrival_reason');
        if (($lateArrivalDisposition !== null && !is_string($lateArrivalDisposition))
            || ($lateArrivalReason !== null && !is_string($lateArrivalReason))) {
            return $this->respondError('Thông tin xử lý đến muộn không hợp lệ.', 422);
        }

        try {
            $result = $this->operations->checkInAppointment(
                (int)$appointmentId,
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp(),
                $lateArrivalDisposition,
                $lateArrivalReason
            );
            if (($result['resource_type'] ?? null) === 'LateArrivalDisposition') {
                if (($result['status'] ?? null) === 'deferred_to_end_of_day') {
                    return $this->respond([
                        'appointment_id' => (int)$result['id'],
                        'disposition' => 'defer_to_end_of_day',
                        'status' => 'deferred_recorded',
                        'appointment_status_unchanged' => true,
                        'check_in_created' => false,
                        'queue_entry_created' => false,
                    ], 202);
                }

                return $this->respond([
                    'appointment_id' => (int)$result['id'],
                    'disposition' => 'reschedule',
                    'status' => 'recommendation_recorded',
                    'appointment_status_unchanged' => true,
                ], 202);
            }
            return $this->respond(['queue_entry' => $this->queueEntry((int)$result['id'])], $result['replayed'] ? 200 : 201);
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() === 'LATE_DECISION_REQUIRED') {
                return $this->respondError(
                    'Cần chọn phương án xử lý đến muộn và nhập lý do.',
                    409,
                    ['late_arrival_assessment' => $this->operations->lateArrivalAssessment((int)$appointmentId)]
                );
            }
            return $this->operationError($exception);
        }
    }

    public function lateArrival($id)
    {
        $appointmentId = filter_var($id, FILTER_VALIDATE_INT);
        if (!$appointmentId || $appointmentId < 1) {
            return $this->respondError('Mã lịch hẹn không hợp lệ.', 422);
        }
        try {
            return $this->respond([
                'late_arrival_assessment' => $this->operations->lateArrivalAssessment(
                    (int)$appointmentId,
                    $this->assessmentTime()
                ),
            ]);
        } catch (InvalidArgumentException) {
            return $this->respondError('Thời điểm đánh giá không hợp lệ.', 422);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    private function assessmentTime(): ?DateTimeImmutable
    {
        if (env('APP_ENV') !== 'test' || env('PHASE3_TEST_CLOCK_ENABLED') !== '1') {
            return null;
        }

        $value = trim($this->request->getHeaderLine('X-Clinic-Test-Now'));
        if ($value === '') {
            return null;
        }

        $dateTime = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($dateTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException('Invalid test clock value.');
        }

        return $dateTime;
    }

    public function walkIn()
    {
        try {
            $result = $this->operations->createWalkIn(
                $this->request->getData(),
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp()
            );
            $queueEntry = $this->queueEntry((int)$result['id']);
            if ($queueEntry === null) {
                throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
            }
            return $this->respond([
                'check_in' => [
                    'id' => (int)$queueEntry['check_in_id'],
                    'source' => (string)$queueEntry['source'],
                    'status' => (string)$queueEntry['check_in_status'],
                ],
                'queue_entry' => $queueEntry,
            ], $result['replayed'] ? 200 : 201);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function readmit($id)
    {
        $previousId = filter_var($id, FILTER_VALIDATE_INT);
        $doctorId = filter_var($this->request->getData('doctor_id'), FILTER_VALIDATE_INT);
        $scheduleId = $this->request->getData('doctor_schedule_id');
        $scheduleId = $scheduleId === null || $scheduleId === ''
            ? null
            : filter_var($scheduleId, FILTER_VALIDATE_INT);
        if (!$previousId || !$doctorId || ($scheduleId !== null && !$scheduleId)) {
            return $this->respondError('Thông tin tiếp nhận lại không hợp lệ.', 422);
        }
        try {
            $result = $this->operations->readmission(
                (int)$previousId,
                (string)$this->request->getData('reason', ''),
                (int)$doctorId,
                $scheduleId !== null ? (int)$scheduleId : null,
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp()
            );
            $queueEntry = $this->queueEntry((int)$result['id']);
            if ($queueEntry === null) {
                throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
            }
            return $this->respond([
                'check_in' => [
                    'id' => (int)$queueEntry['check_in_id'],
                    'source' => (string)$queueEntry['source'],
                    'status' => (string)$queueEntry['check_in_status'],
                ],
                'queue_entry' => $queueEntry,
            ], $result['replayed'] ? 200 : 201);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function queue()
    {
        $date = (string)$this->request->getQuery('date', (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d'));
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }
        $doctorId = $this->request->getQuery('doctor_id');
        if ($doctorId !== null && (!filter_var($doctorId, FILTER_VALIDATE_INT) || (int)$doctorId < 1)) {
            return $this->respondError('Bác sĩ không hợp lệ.', 422);
        }
        $status = $this->request->getQuery('status');
        if ($status !== null && !in_array($status, ['waiting', 'called', 'skipped', 'withdrawn', 'accepted', 'no_show'], true)) {
            return $this->respondError('Trạng thái hàng đợi không hợp lệ.', 422);
        }
        return $this->respond([
            'queue' => $this->operations->queue(
                $date,
                $doctorId !== null ? (int)$doctorId : null,
                $status !== null ? (string)$status : null
            ),
            'date' => $date,
        ]);
    }

    public function call($id)
    {
        try {
            $result = $this->operations->callQueueEntry(
                (int)$id,
                $this->currentUserId(),
                $this->request->clientIp()
            );
            return $this->respond(['queue_entry' => $this->queueEntry((int)$result['id'])]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function skip($id)
    {
        try {
            $result = $this->operations->skipQueueEntry(
                (int)$id,
                (string)$this->request->getData('reason', ''),
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp()
            );
            return $this->respond(['queue_entry' => $this->queueEntry((int)$result['id'])]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function requeue($id)
    {
        try {
            $result = $this->operations->requeue(
                (int)$id,
                (string)$this->request->getData('reason', ''),
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp()
            );
            return $this->respond(['queue_entry' => $this->queueEntry((int)$result['id'])]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function withdraw($id)
    {
        try {
            $result = $this->operations->withdraw(
                (int)$id,
                (string)$this->request->getData('reason', ''),
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp()
            );
            return $this->respond(['queue_entry' => $this->queueEntry((int)$result['id'])]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    public function confirmNoShow($id)
    {
        try {
            $result = $this->operations->confirmNoShow(
                (int)$id,
                (string)$this->request->getData('reason', ''),
                $this->currentUserId(),
                $this->idempotencyKey(),
                $this->request->clientIp()
            );
            return $this->respond(['queue_entry' => $this->queueEntry((int)$result['id'])]);
        } catch (RuntimeException $exception) {
            return $this->operationError($exception);
        }
    }

    private function queueEntry(int $entryId): ?array
    {
        return $this->operations->queueEntry($entryId);
    }

    private function idempotencyKey(): string
    {
        return trim($this->request->getHeaderLine('Idempotency-Key'));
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
            'INVALID_WALK_IN' => ['Thông tin tiếp nhận trực tiếp không hợp lệ.', 422],
            'INVALID_READMISSION' => ['Thông tin tiếp nhận lại không hợp lệ.', 422],
            'REASON_REQUIRED' => ['Cần nhập lý do hợp lệ (tối đa 500 ký tự).', 422],
            'PATIENT_OR_DOCTOR_NOT_FOUND' => ['Bệnh nhân hoặc bác sĩ không tồn tại/không hoạt động.', 404],
            'PATIENT_NOT_FOUND' => ['Không tìm thấy bệnh nhân.', 404],
            'APPOINTMENT_NOT_FOUND' => ['Không tìm thấy lịch hẹn.', 404],
            'APPOINTMENT_NOT_CHECKINABLE' => ['Lịch hẹn không ở trạng thái có thể check-in.', 409],
            'APPOINTMENT_NOT_TODAY' => ['Chỉ check-in lịch hẹn trong ngày khám theo giờ phòng khám.', 409],
            'LATE_DISPOSITION_NOT_APPLICABLE' => ['Lịch hẹn chưa đến giờ hoặc không cần quyết định xử lý đến muộn.', 422],
            'LATE_DISPOSITION_NOT_ALLOWED' => ['Phương án xử lý không phù hợp với khoảng thời gian đến muộn.', 422],
            'LATE_DECISION_REQUIRED' => ['Cần chọn phương án xử lý đến muộn và nhập lý do.', 409],
            'DOCTOR_CONFIRMATION_REQUIRED' => ['Cần bác sĩ phụ trách xác nhận trước khi tiếp nhận.', 409],
            'DOCTOR_INACTIVE' => ['Bác sĩ không còn quyền tiếp nhận lượt khám.', 403],
            'DOCTOR_CONFIRMATION_CONFLICT' => ['Bác sĩ xác nhận không khớp với bác sĩ phụ trách lịch hẹn.', 409],
            'CLINIC_SETTINGS_NOT_FOUND' => ['Chưa cấu hình chính sách phòng khám.', 500],
            'CANCELLATION_PENDING' => ['Lịch hẹn đang có yêu cầu hủy chờ xử lý.', 409],
            'NO_ACTIVE_SCHEDULE_OR_ROOM' => ['Không tìm thấy khung giờ và phòng khám đang hoạt động phù hợp.', 409],
            'SCHEDULE_BLOCKED' => ['Khung giờ bác sĩ đang bị khóa.', 409],
            'QUEUE_ENTRY_NOT_FOUND' => ['Không tìm thấy lượt hàng đợi.', 404],
            'QUEUE_TRANSITION_NOT_ALLOWED' => ['Không thể chuyển trạng thái hàng đợi theo quy trình.', 409],
            'CHECK_IN_NOT_FOUND' => ['Không tìm thấy thông tin check-in trước đó.', 404],
            'DOCTOR_NOT_ASSIGNED' => ['Lượt này không thuộc bác sĩ được chỉ định.', 403],
            'ENCOUNTER_IN_PROGRESS' => ['Bác sĩ đang có lượt khám chưa hoàn tất.', 409],
            'READMISSION_NOT_ALLOWED' => ['Lượt trước chưa ở trạng thái cho phép tiếp nhận lại.', 409],
            'READMISSION_REQUIRED' => ['Vui lòng tiếp nhận lại để cấp lượt mới thay vì sử dụng lại lượt cũ.', 409],
            'NO_SHOW_REQUIRES_APPOINTMENT' => ['Chỉ xác nhận no-show cho lịch hẹn đã check-in.', 409],
            'SHIFT_NOT_ENDED' => ['Chỉ được xác nhận no-show sau khi ca làm việc kết thúc.', 409],
            'SCHEDULE_NOT_FOUND' => ['Không tìm thấy lịch làm việc của lượt khám.', 409],
            'CHECK_IN_NOT_ACTIVE' => ['Check-in không còn hiệu lực.', 409],
            'PATIENT_HAS_ACTIVE_INTAKE' => ['Bệnh nhân đã có lượt tiếp nhận khác đang hoạt động.', 409],
            'PATIENT_HAS_ACTIVE_ENCOUNTER' => ['Bệnh nhân đang có lượt khám hoạt động.', 409],
            'QUEUE_ENTRY_NOT_CALLED' => ['Lượt hàng đợi cần được gọi trước khi bác sĩ tiếp nhận.', 409],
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
