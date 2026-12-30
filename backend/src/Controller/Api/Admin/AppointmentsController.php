<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AppointmentService;
use App\Service\AuditLogger;
use App\Service\AppointmentNotificationService;
use App\Service\InAppNotificationService;
use App\Service\ClinicOperationsService;
use App\Service\ClinicOperationsGateway;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Connection;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use LogicException;
use RuntimeException;
use Throwable;

/** "Quản lý lịch hẹn" - admin xem/lọc/duyệt/hủy toàn bộ lịch khám trong hệ thống */
class AppointmentsController extends AppController
{
    protected function createClinicOperationsService(): ClinicOperationsGateway
    {
        return new ClinicOperationsService();
    }

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin', 'receptionist']);
    }

    public function index()
    {
        $query = $this->fetchTable('Appointments')->find()
            ->contain(['Patients', 'Doctors.DoctorProfiles', 'Doctors.Specialties', 'Specialties'])
            ->order(['scheduled_at' => 'DESC']);

        $status = $this->request->getQuery('status');
        if ($status) {
            $query->where(['status' => $status]);
        }

        $date = $this->request->getQuery('date');
        if ($date) {
            $query->where(['scheduled_at >=' => "{$date} 00:00:00", 'scheduled_at <=' => "{$date} 23:59:59"]);
        }

        $search = $this->request->getQuery('search');
        if ($search) {
            $query->matching('Patients', function ($q) use ($search) {
                return $q->where(['Patients.full_name LIKE' => "%{$search}%"]);
            });
        }

        $appointments = $query->all()->toArray();
        foreach ($appointments as $appointment) {
            $appointment->doctor_visit_note = null;
        }
        if ($this->currentUserRole() === 'receptionist') {
            foreach ($appointments as $appointment) {
                $appointment->patient_note = null;
                $appointment->admin_note = null;
                $appointment->cancel_reason = null;
            }
        }

        $counts = [
            'all' => $this->fetchTable('Appointments')->find()->count(),
            'pending' => $this->fetchTable('Appointments')->find()->where(['status' => 'pending'])->count(),
            'confirmed' => $this->fetchTable('Appointments')->find()->where(['status' => 'confirmed'])->count(),
            'completed' => $this->fetchTable('Appointments')->find()->where(['status' => 'completed'])->count(),
            'cancelled' => $this->fetchTable('Appointments')->find()->where(['status IN' => ['cancelled', 'no_show']])->count(),
        ];

        return $this->respond(['appointments' => $appointments, 'counts' => $counts]);
    }

    public function patients()
    {
        $search = trim((string)$this->request->getQuery('search', ''));

        if ($search === '') {
            return $this->respond(['patients' => []]);
        }

        if (mb_strlen($search) > 100) {
            return $this->respondError(
                'Từ khóa tìm kiếm không được vượt quá 100 ký tự.',
                422
            );
        }

        $conditions = [
            'Patients.full_name ILIKE' => '%' . $search . '%',
            'Users.phone ILIKE' => '%' . $search . '%',
        ];

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $search);
        if ($date && $date->format('Y-m-d') === $search) {
            $conditions['Patients.date_of_birth'] = $search;
        }

        $patients = $this->fetchTable('Patients')->find()
            ->select([
                'Patients.id',
                'Patients.user_id',
                'Patients.full_name',
                'Patients.date_of_birth',
                'Patients.gender',
            ])
            ->contain([
                'Users' => static function ($usersQuery) {
                    return $usersQuery->select(['Users.id', 'Users.phone']);
                },
            ])
            ->leftJoinWith('Users')
            ->where(['OR' => $conditions])
            ->distinct(['Patients.id'])
            ->order([
                'Patients.full_name' => 'ASC',
                'Patients.id' => 'ASC',
            ])
            ->limit(25)
            ->all()
            ->toArray();

        return $this->respond([
            'patients' => array_map(static fn($patient): array => [
                'id' => (int)$patient->id,
                'patient_code' => null,
                'full_name' => (string)$patient->full_name,
                'date_of_birth' => $patient->date_of_birth,
                'gender' => $patient->gender,
                'phone' => (string)($patient->user?->phone ?? ''),
            ], $patients),
        ]);
    }

    public function walkIn()
    {
        $key = trim($this->request->getHeaderLine('Idempotency-Key'));
        try {
            $operations = $this->createClinicOperationsService();
            $result = $operations->createWalkIn(
                $this->request->getData(),
                $this->currentUserId(),
                $key,
                $this->request->clientIp()
            );
            $queueEntry = $operations->queueEntry((int)$result['id']);
            if ($queueEntry === null) {
                throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
            }
        } catch (RuntimeException $exception) {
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
                'OPERATION_CONFLICT' => ['Bệnh nhân hoặc lịch hẹn đã được tiếp nhận trong một yêu cầu khác.', 409],
                'INVALID_WALK_IN' => ['Thông tin tiếp nhận trực tiếp không hợp lệ.', 422],
                'PATIENT_OR_DOCTOR_NOT_FOUND' => ['Bệnh nhân hoặc bác sĩ không tồn tại/không hoạt động.', 404],
                'NO_ACTIVE_SCHEDULE_OR_ROOM' => ['Không tìm thấy khung giờ và phòng khám đang hoạt động phù hợp.', 409],
                'SCHEDULE_BLOCKED' => ['Khung giờ bác sĩ đang bị khóa.', 409],
            ];
            if (!isset($errors[$exception->getMessage()])) {
                throw $exception;
            }
            [$message, $status] = $errors[$exception->getMessage()];
            return $this->respondError($message, $status);
        }

        return $this->respond([
            'check_in' => [
                'id' => (int)$queueEntry['check_in_id'],
                'source' => (string)$queueEntry['source'],
                'status' => (string)$queueEntry['check_in_status'],
            ],
            'queue_entry' => $queueEntry,
        ], $result['replayed'] ? 200 : 201);
    }

    public function queue()
    {
        $doctorId = (int)$this->request->getQuery('doctor_id', 0);
        $date = (string)$this->request->getQuery('date', date('Y-m-d'));
        if ($doctorId < 1 || !$this->fetchTable('Doctors')->exists(['id' => $doctorId])) {
            return $this->respondError('Vui lòng chọn bác sĩ hợp lệ.', 422);
        }
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }

        return $this->respond([
            'queue' => (new ClinicOperationsService())->queue($date, $doctorId, null),
            'date' => $date,
        ]);
    }

    /** Xác nhận lịch đang chờ hoặc duyệt yêu cầu hủy do bác sĩ gửi. */
    public function approve($id)
    {
        $table = $this->fetchTable('Appointments');
        $connection = $table->getConnection();
        $settings = $this->fetchTable('ClinicSettings')->find()->firstOrFail();
        $this->assertAppointmentTransactionAvailable($connection);
        $auditFailure = null;
        try {
            $action = $connection->transactional(function () use ($connection, $table, $id, $settings, &$auditFailure): string {
                $connection->execute('SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $id]);
                $appointment = $table->get($id);

                if ($appointment->cancellation_requested_at) {
                    if (!in_array($appointment->status, ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'], true)) {
                        throw new RuntimeException('Không thể duyệt yêu cầu hủy ở trạng thái lịch hiện tại.');
                    }
                    $appointment->status = 'cancelled';
                    $appointment->cancelled_at = FrozenTime::now();
                    $table->saveOrFail($appointment, ['atomic' => false]);
                    $notifications = new AppointmentNotificationService();
                    $version = $notifications->incrementNotificationVersion((int)$id);
                    $notifications->supersedePendingAppointmentEmails(
                        (int)$id,
                        $version
                    );
                    $notifications->queueCancellation((int)$id);
                    $this->writeAppointmentAudit($connection, $auditFailure, 'approve_doctor_cancellation', (int)$id);
                    return 'cancellation';
                }

                if ($appointment->status !== 'pending') {
                    throw new RuntimeException('Chỉ có thể xác nhận lịch đang chờ duyệt.');
                }

                $schedule = (new ClinicOperationsService())->scheduleForAppointment(
                    (int)$appointment->doctor_id,
                    $appointment->scheduled_at->format('Y-m-d H:i:s'),
                    $appointment->doctor_schedule_id !== null ? (int)$appointment->doctor_schedule_id : null
                );
                $appointment->status = 'confirmed';
                $appointment->doctor_schedule_id = $schedule['id'];
                $appointment->room_snapshot = $schedule['room'];
                $table->saveOrFail($appointment, ['atomic' => false]);
                $this->writeAppointmentAudit(
                    $connection,
                    $auditFailure,
                    'confirm_appointment',
                    (int)$id,
                    [
                        'status' => 'confirmed',
                        'doctor_schedule_id' => $schedule['id'],
                        'room_snapshot' => $schedule['room'],
                    ],
                    $this->request->clientIp()
                );
                $notifications = new AppointmentNotificationService();
                $version = $notifications->incrementNotificationVersion((int)$id);
                $notifications->supersedePendingAppointmentEmails((int)$id, $version);
                if ($settings->auto_email_confirmation) {
                    $notifications->queueConfirmation((int)$id);
                }
                return 'confirmation';
            });
        } catch (\Throwable $e) {
            if ($auditFailure !== null) {
                Log::error(sprintf(
                    'Appointment audit failure interrupted transaction: cause=%s',
                    $e::class
                ));

                throw $e;
            }

            if ($e instanceof RuntimeException) {
                return $this->respondError($e->getMessage(), 409);
            }

            throw $e;
        }

        $inAppNotifications = new InAppNotificationService();
        if ($action === 'cancellation') {
            $inAppNotifications->notifyAppointmentPatient(
                (int)$id,
                'appointment_cancelled',
                'Lịch hẹn đã được hủy',
                sprintf('Yêu cầu hủy lịch #%d đã được duyệt.', $id)
            );
            return $this->respond(['message' => 'Đã duyệt yêu cầu hủy lịch của bác sĩ.']);
        }

        $inAppNotifications->notifyAppointmentPatient(
            (int)$id,
            'appointment_confirmed',
            'Lịch hẹn đã được xác nhận',
            sprintf('Lịch hẹn #%d đã được phòng khám xác nhận.', $id),
            'appointment-booking:' . (int)$id . ':confirmed:patient'
        );
        $inAppNotifications->notifyAppointmentDoctor(
            (int)$id,
            'appointment_confirmed',
            'Lịch hẹn đã được xác nhận',
            sprintf('Lịch hẹn #%d đã được phòng khám xác nhận.', $id),
            'appointment-booking:' . (int)$id . ':confirmed:doctor'
        );
        return $this->respond(['message' => 'Đã xác nhận lịch hẹn.']);
    }

    public function rejectCancellation($id)
    {
        $table = $this->fetchTable('Appointments');
        $connection = $table->getConnection();
        $this->assertAppointmentTransactionAvailable($connection);
        $auditFailure = null;
        try {
            $connection->transactional(function () use ($connection, $table, $id, &$auditFailure): void {
                $connection->execute('SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $id]);
                $appointment = $table->get($id);
                if (!$appointment->cancellation_requested_at) {
                    throw new RuntimeException('Lịch hẹn không có yêu cầu hủy đang chờ xử lý.');
                }
                if (!in_array($appointment->status, ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'], true)) {
                    throw new RuntimeException('Không thể từ chối yêu cầu hủy ở trạng thái lịch hiện tại.');
                }

                $appointment->cancellation_requested_at = null;
                $appointment->cancel_reason = null;
                $appointment->cancelled_by = null;
                $appointment->cancelled_at = null;
                $appointment->admin_note = null;
                $table->saveOrFail($appointment, ['atomic' => false]);
                $this->writeAppointmentAudit($connection, $auditFailure, 'reject_doctor_cancellation', (int)$id);
            });
        } catch (\Throwable $e) {
            if ($auditFailure !== null) {
                Log::error(sprintf(
                    'Appointment audit failure interrupted transaction: cause=%s',
                    $e::class
                ));

                throw $e;
            }

            if ($e instanceof RuntimeException) {
                return $this->respondError($e->getMessage(), 409);
            }

            throw $e;
        }

        (new InAppNotificationService())->notifyAppointmentPatient(
            (int)$id,
            'appointment_cancellation_rejected',
            'Yêu cầu hủy lịch chưa được chấp nhận',
            sprintf('Phòng khám đã từ chối yêu cầu hủy lịch #%d.', $id)
        );
        (new InAppNotificationService())->notifyAppointmentDoctor(
            (int)$id,
            'appointment_cancellation_rejected',
            'Yêu cầu hủy lịch chưa được chấp nhận',
            sprintf('Phòng khám đã từ chối yêu cầu hủy lịch #%d.', $id)
        );
        return $this->respond(['message' => 'Đã từ chối yêu cầu hủy lịch của bác sĩ.']);
    }

    public function cancel($id)
    {
        $table = $this->fetchTable('Appointments');
        $connection = $table->getConnection();
        $this->assertAppointmentTransactionAvailable($connection);
        $auditFailure = null;
        try {
            $connection->transactional(function () use ($connection, $table, $id, &$auditFailure) {
                $connection->execute('SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $id]);
                $appointment = $table->get($id);
                if (!in_array($appointment->status, ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'], true)) {
                    throw new RuntimeException('Không thể hủy lịch ở trạng thái hiện tại.');
                }
                $appointment->status = 'cancelled';
                $appointment->cancelled_by = 'admin';
                $appointment->cancelled_at = FrozenTime::now();
                $appointment->cancellation_requested_at = null;
                $appointment->cancel_reason = $this->request->getData('reason') ?? 'Admin hủy lịch';
                $table->saveOrFail($appointment, ['atomic' => false]);
                $notifications = new AppointmentNotificationService();
                $version = $notifications->incrementNotificationVersion((int)$id);
                $notifications->supersedePendingAppointmentEmails(
                    (int)$id,
                    $version
                );
                $notifications->queueCancellation((int)$id);
                $this->writeAppointmentAudit(
                    $connection,
                    $auditFailure,
                    'cancel_appointment',
                    (int)$appointment->id,
                    ['reason' => $appointment->cancel_reason]
                );
                return $appointment;
            });
        } catch (\Throwable $e) {
            if ($auditFailure !== null) {
                Log::error(sprintf(
                    'Appointment audit failure interrupted transaction: cause=%s',
                    $e::class
                ));

                throw $e;
            }

            if ($e instanceof RuntimeException) {
                return $this->respondError($e->getMessage(), 409);
            }

            throw $e;
        }
        (new InAppNotificationService())->notifyAppointmentPatient(
            (int)$id,
            'appointment_cancelled',
            'Lịch hẹn đã bị hủy',
            sprintf('Lịch hẹn #%d đã được phòng khám hủy.', $id)
        );
        (new InAppNotificationService())->notifyAppointmentDoctor(
            (int)$id,
            'appointment_cancelled',
            'Lịch hẹn đã bị hủy',
            sprintf('Lịch hẹn #%d đã bị phòng khám hủy.', $id)
        );

        return $this->respond(['message' => 'Đã hủy lịch hẹn.']);
    }

    private function assertAppointmentTransactionAvailable(Connection $connection): void
    {
        if ($connection->inTransaction() || $connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('APPOINTMENT_TRANSACTION_ALREADY_ACTIVE');
        }
    }

    private function writeAppointmentAudit(
        Connection $connection,
        ?Throwable &$auditFailure,
        string $action,
        int $appointmentId,
        array $metadata = [],
        ?string $ipAddress = null
    ): void {
        try {
            $logger = new AuditLogger();
            $logger->setTableLocator($this->getTableLocator());
            $logger->forTransaction($connection)->log(
                $connection,
                $this->currentUserId(),
                $action,
                'Appointment',
                $appointmentId,
                $metadata,
                $ipAddress
            );
        } catch (Throwable $exception) {
            $auditFailure = $exception;
            throw new LogicException('APPOINTMENT_AUDIT_FAILED', 0, $exception);
        }
    }


    public function doctorTransferSlots($id)
    {
        $appointment = $this->fetchTable('Appointments')->get($id);
        $doctorId = (int)$this->request->getQuery('doctor_id');
        $date = (string)$this->request->getQuery(
            'date',
            FrozenTime::now()->format('Y-m-d')
        );

        if ($doctorId < 1 || !$this->isValidDate($date)) {
            return $this->respondError('Bác sĩ hoặc ngày khám không hợp lệ.', 422);
        }

        try {
            $slots = (new AppointmentService())->getDoctorTransferSlots(
                (int)$id,
                $doctorId,
                $date,
                $this->currentUserRole()
            );
            return $this->respond([
                'slots' => $slots,
                'date' => $date,
                'doctor_id' => $doctorId,
            ]);
        } catch (RuntimeException $exception) {
            return $this->respondDoctorTransferError($exception);
        }
    }

    public function transferDoctor($id)
    {
        $data = $this->request->getData();
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $scheduledAt = $data['scheduled_at'] ?? null;
        $date = $data['date'] ?? null;

        if ($doctorId < 1
            || ($scheduledAt !== null && !is_string($scheduledAt))
            || ($date !== null && !is_string($date))
        ) {
            return $this->respondError('Thông tin chuyển bác sĩ không hợp lệ.', 422);
        }
        if ($date !== null && trim($date) !== '' && !$this->isValidDate($date)) {
            return $this->respondError('Ngày khám không hợp lệ.', 422);
        }

        try {
            $updated = (new AppointmentService())->transferAppointmentDoctor(
                (int)$id,
                $doctorId,
                $scheduledAt,
                $date,
                $this->currentUserRole(),
                $this->currentUserId()
            );

            $notifications = new InAppNotificationService();
            $notifications->notifyAppointmentPatient(
                (int)$id,
                'appointment_doctor_transferred',
                'Lịch khám đã được chuyển bác sĩ',
                sprintf('Lịch hẹn #%d đã được chuyển sang bác sĩ mới.', $id)
            );
            $notifications->notifyAppointmentDoctor(
                (int)$id,
                'appointment_doctor_transferred',
                'Bạn được phân công lịch khám mới',
                sprintf('Lịch hẹn #%d đã được chuyển đến bạn.', $id)
            );

            $updated['doctor_visit_note'] = null;
            if ($this->currentUserRole() === 'receptionist') {
                $updated['patient_note'] = null;
                $updated['admin_note'] = null;
                $updated['cancel_reason'] = null;
            }
            return $this->respond([
                'message' => 'Đã chuyển bác sĩ và lịch khám thành công.',
                'appointment' => $updated,
            ]);
        } catch (RuntimeException $exception) {
            return $this->respondDoctorTransferError($exception);
        }
    }

    private function respondDoctorTransferError(RuntimeException $exception)
    {
        if ($exception instanceof ClinicTransactionOutcomeException
            && ($exception->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                || $exception->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
        ) {
            return $this->respondTransactionOutcome($exception);
        }

        $code = $exception->getMessage();
        $messages = [
            'INVALID_DOCTOR' => 'Bác sĩ được chọn không hợp lệ.',
            'INVALID_DATE' => 'Ngày khám không hợp lệ.',
            'INVALID_SCHEDULED_AT' => 'Thời gian khám không hợp lệ.',
            'DATE_TIME_MISMATCH' => 'Ngày và giờ khám không khớp.',
            'DATE_IN_PAST' => 'Không thể chuyển lịch vì ngày đã qua.',
            'SAME_DOCTOR' => 'Vui lòng chọn bác sĩ khác.',
            'DOCTOR_NOT_AVAILABLE' => 'Bác sĩ được chọn hiện không khả dụng.',
            'NO_SLOTS_TODAY' => 'Bác sĩ này đã kín lịch hôm nay. Lịch cũ vẫn được giữ nguyên.',
            'NO_SLOTS_ON_SELECTED_DATE' => 'Bác sĩ này không còn giờ trống trong ngày đã chọn.',
            'SLOT_TAKEN' => 'Khung giờ vừa được người khác đặt. Lịch cũ vẫn được giữ nguyên.',
            'PATIENT_SLOT_TAKEN' => 'Bệnh nhân đã có lịch khám trong thời gian này.',
            'DAILY_CAPACITY_REACHED' => 'Phòng khám đã đạt giới hạn số lượt khám trong ngày.',
            'CANCELLATION_REQUESTED' => 'Lịch hẹn đang có yêu cầu hủy. Không thể chuyển bác sĩ cho đến khi yêu cầu hủy được xử lý.',
            'APPOINTMENT_NOT_TRANSFERABLE' => 'Lịch hẹn đã bắt đầu quy trình khám hoặc không còn đủ điều kiện chuyển.',
            'ACTOR_REQUIRED' => 'Không xác định được người thực hiện thao tác.',
        ];

        $status = in_array($code, [
            'INVALID_DOCTOR',
            'INVALID_DATE',
            'INVALID_SCHEDULED_AT',
            'DATE_TIME_MISMATCH',
            'DATE_IN_PAST',
            'SAME_DOCTOR',
        ], true) ? 422 : 409;

        return $this->respondError(
            $messages[$code] ?? 'Không thể chuyển bác sĩ hoặc lịch khám. Lịch cũ vẫn được giữ nguyên.',
            $status,
            ['code' => $code]
        );
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}