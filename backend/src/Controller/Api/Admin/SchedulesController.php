<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use App\Service\ScheduleTransaction;
use App\Service\DoctorScheduleExceptionService;
use Cake\Database\Connection;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use LogicException;
use RuntimeException;
use Throwable;

/** Admin/receptionist quản lý quy tắc ca làm việc định kỳ của bác sĩ. */
class SchedulesController extends AppController
{
    private ?Throwable $auditFailure = null;

    private const SHIFT_RANGES = [
        'morning' => ['07:00', '12:00'],
        'afternoon' => ['13:00', '17:30'],
        'evening' => ['18:00', '21:00'],
    ];

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin', 'receptionist']);
    }

    public function index()
    {
        $query = $this->fetchTable('DoctorSchedules')->find()
            ->contain(['Doctors.DoctorProfiles'])
            ->where(['DoctorSchedules.status' => 'approved', 'DoctorSchedules.is_active' => true])
            ->order([
                'DoctorSchedules.doctor_id' => 'ASC',
                'DoctorSchedules.day_of_week' => 'ASC',
                'DoctorSchedules.shift' => 'ASC',
            ]);

        $doctorId = $this->request->getQuery('doctor_id');
        if ($doctorId) {
            $query->where(['doctor_id' => (int)$doctorId]);
        }

        return $this->respond(['schedules' => $query->all()->toArray()]);
    }

    public function add()
    {
        $this->requireRole(['admin']);
        $data = $this->request->getData();
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $days = array_values(array_unique(array_map('intval', (array)($data['days_of_week'] ?? []))));
        $shift = (string)($data['shift'] ?? '');
        $startTime = (string)($data['start_time'] ?? '');
        $endTime = (string)($data['end_time'] ?? '');
        $duration = (int)($data['slot_duration_minutes'] ?? 20);
        $capacity = (int)($data['max_capacity_percent'] ?? 90);

        if (!$doctorId || !$this->fetchTable('Doctors')->find()->where([
            'id' => $doctorId,
            'employment_status' => 'active',
        ])->first()) {
            return $this->respondError('Bác sĩ không tồn tại hoặc đã ngừng hoạt động.', 422);
        }
        if (!$days || array_filter($days, static fn(int $day): bool => $day < 0 || $day > 6)) {
            return $this->respondError('Vui lòng chọn ngày làm việc hợp lệ.', 422);
        }
        if (!isset(self::SHIFT_RANGES[$shift])) {
            return $this->respondError('Ca làm việc không hợp lệ.', 422);
        }
        [$shiftStart, $shiftEnd] = self::SHIFT_RANGES[$shift];
        if (
            !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startTime) ||
            !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endTime) ||
            $startTime < $shiftStart ||
            $endTime > $shiftEnd ||
            $startTime >= $endTime
        ) {
            return $this->respondError('Giờ bắt đầu và kết thúc không hợp lệ.', 422);
        }
        if ($duration < 5 || $duration > 240 || $capacity < 1 || $capacity > 100) {
            return $this->respondError('Thời lượng hoặc công suất ca không hợp lệ.', 422);
        }

        $table = $this->fetchTable('DoctorSchedules');
        $connection = $table->getConnection();
        $this->prepareTransaction($connection);
        try {
            $created = ScheduleTransaction::run($connection, function ($connection) use (
                $table,
                $doctorId,
                $days,
                $shift,
                $startTime,
                $endTime,
                $duration,
                $capacity,
                $data
            ): array {
                $this->assertTransactionActive($connection);
                $saved = [];
                foreach ($days as $day) {
                    $connection->execute(
                        'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                        ['doctor_id' => $doctorId]
                    );
                    $connection->execute(
                        'SELECT pg_advisory_xact_lock(3, CAST(:lock_key AS INTEGER))',
                        ['lock_key' => $doctorId * 7 + $day]
                    );
                    $rules = $table->find()->where([
                        'doctor_id' => $doctorId,
                        'day_of_week' => $day,
                    ])->all();
                    foreach ($rules as $rule) {
                        if ($rule->shift === $shift) {
                            throw new RuntimeException('SCHEDULE_ALREADY_EXISTS');
                        }
                        if ($startTime < $rule->end_time && $endTime > $rule->start_time) {
                            throw new RuntimeException('SCHEDULE_OVERLAP');
                        }
                    }

                    $entity = $table->newEmptyEntity();
                    $table->patchEntity($entity, [
                        'doctor_id' => $doctorId,
                        'day_of_week' => $day,
                        'shift' => $shift,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'room' => $data['room'] ?? null,
                        'slot_duration_minutes' => $duration,
                        'max_capacity_percent' => $capacity,
                        'is_active' => true,
                    ]);
                    $table->saveOrFail($entity, ['atomic' => false]);
                    $saved[] = $entity;
                }

                foreach ($saved as $schedule) {
                    $this->writeScheduleAudit(
                        $connection,
                        'create_doctor_schedule',
                        'DoctorSchedule',
                        (int)$schedule->id,
                        ['doctor_id' => $doctorId, 'day_of_week' => (int)$schedule->day_of_week]
                    );
                }
                return $saved;
            });
        } catch (\Throwable $exception) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule audit failure interrupted transaction: cause=%s',
                    $exception::class
                ));

                throw $exception;
            }

            if (!$exception instanceof RuntimeException) {
                throw $exception;
            }
            if ($exception->getMessage() === 'SCHEDULE_ALREADY_EXISTS') {
                return $this->respondError('Bác sĩ đã có quy tắc cho ca này trong ngày đã chọn; hãy sửa ca hiện có.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_OVERLAP') {
                return $this->respondError('Khung giờ bị trùng với một ca làm việc khác hoặc yêu cầu đang chờ duyệt.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_HAS_BOOKINGS') {
                return $this->respondError('Không thể thu hẹp khung giờ vì đang có lịch hẹn tương lai trong khoảng này.', 409);
            }
            throw $exception;
        }

        return $this->respond(['schedules' => $created], 201);
    }

    public function edit($id)
    {
        $this->requireRole(['admin']);
        $table = $this->fetchTable('DoctorSchedules');
        $data = $this->request->getData();
        $shift = (string)($data['shift'] ?? '');
        $startTime = (string)($data['start_time'] ?? '');
        $endTime = (string)($data['end_time'] ?? '');
        $duration = (int)($data['slot_duration_minutes'] ?? 20);
        $capacity = (int)($data['max_capacity_percent'] ?? 90);

        if (!isset(self::SHIFT_RANGES[$shift])) {
            return $this->respondError('Ca làm việc không hợp lệ.', 422);
        }
        [$shiftStart, $shiftEnd] = self::SHIFT_RANGES[$shift];
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startTime)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endTime)
            || $startTime < $shiftStart
            || $endTime > $shiftEnd
            || $startTime >= $endTime
            || $duration < 5
            || $duration > 240
            || $capacity < 1
            || $capacity > 100) {
            return $this->respondError('Khung giờ, thời lượng hoặc công suất không hợp lệ.', 422);
        }

        $connection = $table->getConnection();
        $this->prepareTransaction($connection);
        try {
            $result = ScheduleTransaction::run($connection, function ($connection) use (
                $table,
                $id,
                $data,
                $shift,
                $startTime,
                $endTime,
                $duration,
                $capacity
            ): array {
                $this->assertTransactionActive($connection);
                $identity = $connection->execute(
                    'SELECT doctor_id, day_of_week FROM doctor_schedules WHERE id = :id',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$identity) {
                    throw new RuntimeException('SCHEDULE_NOT_FOUND');
                }
                $doctorId = (int)$identity['doctor_id'];
                $day = (int)$identity['day_of_week'];
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                    ['doctor_id' => $doctorId]
                );
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(3, CAST(:lock_key AS INTEGER))',
                    ['lock_key' => $doctorId * 7 + $day]
                );
                $locked = $connection->execute(
                    'SELECT id FROM doctor_schedules WHERE id = :id FOR UPDATE',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$locked) {
                    throw new RuntimeException('SCHEDULE_NOT_FOUND');
                }
                $schedule = $table->get($id);
                if ((int)$schedule->doctor_id !== $doctorId || (int)$schedule->day_of_week !== $day) {
                    throw new RuntimeException('SCHEDULE_IDENTITY_IMMUTABLE');
                }
                if ($schedule->status !== 'approved' || !$schedule->is_active) {
                    throw new RuntimeException('SCHEDULE_NOT_EDITABLE');
                }
                if ((isset($data['doctor_id']) && (int)$data['doctor_id'] !== $doctorId)
                    || (isset($data['days_of_week'])
                        && array_map('intval', (array)$data['days_of_week']) !== [$day])
                    || (isset($data['day_of_week']) && (int)$data['day_of_week'] !== $day)) {
                    throw new RuntimeException('SCHEDULE_IDENTITY_IMMUTABLE');
                }

                $before = [
                    'shift' => (string)$schedule->shift,
                    'start_time' => (string)$schedule->start_time,
                    'end_time' => (string)$schedule->end_time,
                    'slot_duration_minutes' => (int)$schedule->slot_duration_minutes,
                    'max_capacity_percent' => (int)$schedule->max_capacity_percent,
                    'room' => $schedule->room,
                ];

                $otherRules = $table->find()
                    ->where([
                        'doctor_id' => $doctorId,
                        'day_of_week' => $day,
                        'is_active' => true,
                        'id !=' => $schedule->id,
                    ])
                    ->all();
                foreach ($otherRules as $rule) {
                    if ($rule->shift === $shift) {
                        throw new RuntimeException('SCHEDULE_ALREADY_EXISTS');
                    }
                    if ($startTime < (string)$rule->end_time && $endTime > (string)$rule->start_time) {
                        throw new RuntimeException('SCHEDULE_OVERLAP');
                    }
                }

                $appointments = $this->fetchTable('Appointments')->find()
                    ->where([
                        'doctor_id' => $doctorId,
                        'scheduled_at >' => FrozenTime::now(),
                        'status NOT IN' => ['cancelled', 'no_show'],
                    ])
                    ->all();
                foreach ($appointments as $appointment) {
                    $scheduledAt = new FrozenTime($appointment->scheduled_at);
                    if ((int)$scheduledAt->format('w') !== $day) {
                        continue;
                    }
                    $appointmentEnd = $scheduledAt->addMinutes((int)$appointment->duration_minutes);
                    $oldStart = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $schedule->start_time);
                    $oldEnd = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $schedule->end_time);
                    $newStart = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $startTime);
                    $newEnd = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $endTime);
                    $wasCovered = $scheduledAt >= $oldStart && $appointmentEnd <= $oldEnd;
                    $willBeCovered = $scheduledAt >= $newStart && $appointmentEnd <= $newEnd;
                    if ($wasCovered && !$willBeCovered) {
                        throw new RuntimeException('SCHEDULE_HAS_BOOKINGS');
                    }
                }

                $schedule->shift = $shift;
                $schedule->start_time = $startTime;
                $schedule->end_time = $endTime;
                $schedule->slot_duration_minutes = $duration;
                $schedule->max_capacity_percent = $capacity;
                $schedule->room = isset($data['room']) ? trim((string)$data['room']) : null;
                $table->saveOrFail($schedule, ['atomic' => false]);

                $result = ['schedule' => $schedule->toArray(), 'before' => $before];
                $this->writeScheduleAudit(
                    $connection,
                    'update_doctor_schedule',
                    'DoctorSchedule',
                    (int)$id,
                    ['before' => $result['before'], 'after' => $result['schedule']]
                );
                return $result;
            });
        } catch (\Throwable $exception) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule audit failure interrupted transaction: cause=%s',
                    $exception::class
                ));

                throw $exception;
            }

            if (!$exception instanceof RuntimeException) {
                throw $exception;
            }
            if ($exception->getMessage() === 'SCHEDULE_ALREADY_EXISTS') {
                return $this->respondError('Bác sĩ đã có quy tắc cho ca này trong ngày đã chọn.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_OVERLAP') {
                return $this->respondError('Khung giờ bị trùng với một ca làm việc khác.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_HAS_BOOKINGS') {
                return $this->respondError('Không thể thay đổi giờ vì có lịch hẹn tương lai nằm ngoài khung mới.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_NOT_EDITABLE') {
                return $this->respondError('Chỉ có thể sửa ca làm việc đã được duyệt và đang hoạt động.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_NOT_FOUND') {
                return $this->respondError('Không tìm thấy ca làm việc.', 404);
            }
            if ($exception->getMessage() === 'SCHEDULE_IDENTITY_IMMUTABLE') {
                return $this->respondError('Không thể đổi bác sĩ hoặc ngày của ca hiện tại; hãy tạo ca mới.', 422);
            }
            throw $exception;
        }

        return $this->respond(['schedule' => $result['schedule']]);
    }

    public function delete($id)
    {
        $this->requireRole(['admin']);
        $table = $this->fetchTable('DoctorSchedules');
        $connection = $table->getConnection();
        $this->prepareTransaction($connection);
        try {
            ScheduleTransaction::run($connection, function ($connection) use ($table, $id): void {
                $this->assertTransactionActive($connection);
                $identity = $connection->execute(
                    'SELECT doctor_id, day_of_week FROM doctor_schedules WHERE id = :id',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$identity) {
                    throw new RuntimeException('SCHEDULE_NOT_FOUND');
                }
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                    ['doctor_id' => (int)$identity['doctor_id']]
                );
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(3, CAST(:lock_key AS INTEGER))',
                    ['lock_key' => (int)$identity['doctor_id'] * 7 + (int)$identity['day_of_week']]
                );
                $locked = $connection->execute(
                    'SELECT id FROM doctor_schedules WHERE id = :id FOR UPDATE',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$locked) {
                    throw new RuntimeException('SCHEDULE_NOT_FOUND');
                }
                $schedule = $table->get($id);
                if ((int)$schedule->doctor_id !== (int)$identity['doctor_id']
                    || (int)$schedule->day_of_week !== (int)$identity['day_of_week']) {
                    throw new RuntimeException('SCHEDULE_NOT_FOUND');
                }
                $futureAppointments = $this->fetchTable('Appointments')->find()
                    ->where([
                        'doctor_id' => $schedule->doctor_id,
                        'scheduled_at >' => FrozenTime::now(),
                        'status NOT IN' => ['cancelled', 'no_show'],
                    ])
                    ->all();
                foreach ($futureAppointments as $appointment) {
                    $scheduledAt = new FrozenTime($appointment->scheduled_at);
                    $appointmentEnd = $scheduledAt->addMinutes((int)$appointment->duration_minutes);
                    $scheduleStart = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $schedule->start_time);
                    $scheduleEnd = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $schedule->end_time);
                    if ((int)$scheduledAt->format('w') === (int)$schedule->day_of_week
                        && $scheduledAt < $scheduleEnd
                        && $appointmentEnd > $scheduleStart) {
                        throw new RuntimeException('SCHEDULE_HAS_BOOKINGS');
                    }
                }
                $table->deleteOrFail($schedule, ['atomic' => false]);
                $this->writeScheduleAudit($connection, 'delete_doctor_schedule', 'DoctorSchedule', (int)$id);
            });
        } catch (\Throwable $exception) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule audit failure interrupted transaction: cause=%s',
                    $exception::class
                ));

                throw $exception;
            }

            if (!$exception instanceof RuntimeException) {
                throw $exception;
            }
            if ($exception->getMessage() === 'SCHEDULE_NOT_FOUND') {
                return $this->respondError('Không tìm thấy ca làm việc.', 404);
            }
            if ($exception->getMessage() === 'SCHEDULE_HAS_BOOKINGS') {
                return $this->respondError('Không thể xóa ca đang có lịch hẹn tương lai; hãy dời hoặc hủy các lịch trước.', 409);
            }
            throw $exception;
        }

        return $this->respond(['message' => 'Đã xóa quy tắc ca làm việc.']);
    }

    public function exceptions()
    {
        $query = $this->fetchTable('DoctorScheduleExceptions')->find()
            ->contain(['Doctors.DoctorProfiles', 'Creators', 'Reviewers'])
            ->order(['DoctorScheduleExceptions.starts_at' => 'ASC']);
        $status = $this->request->getQuery('status');
        if (in_array($status, ['pending', 'approved', 'rejected'], true)) {
            $query->where(['DoctorScheduleExceptions.status' => $status]);
        }

        return $this->respond(['exceptions' => $query->all()->toArray()]);
    }

    public function addException()
    {
        $this->requireRole(['admin']);
        $data = $this->request->getData();
        $this->auditFailure = null;
        try {
            $exception = $this->scheduleExceptionService()->create(
                (int)($data['doctor_id'] ?? 0),
                (string)($data['starts_at'] ?? ''),
                (string)($data['ends_at'] ?? ''),
                (string)($data['exception_type'] ?? ''),
                (string)($data['reason'] ?? ''),
                $this->currentUserId(),
                true,
                fn(Connection $connection, array $result) => $this->writeScheduleAudit(
                    $connection,
                    'create_doctor_schedule_exception',
                    'DoctorScheduleException',
                    (int)$result['id'],
                    ['doctor_id' => (int)$result['doctor_id'], 'exception_type' => $result['exception_type']]
                )
            );
        } catch (\Throwable $exceptionError) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule exception audit failure interrupted transaction: cause=%s',
                    $exceptionError::class
                ));

                throw $exceptionError;
            }

            if (!$exceptionError instanceof RuntimeException) {
                throw $exceptionError;
            }

            $this->scheduleExceptionError($exceptionError);
            return;
        }

        return $this->respond(['exception' => $exception], 201);
    }

    public function approveException($id)
    {
        $this->requireRole(['admin']);
        $this->auditFailure = null;
        try {
            $exception = $this->scheduleExceptionService()->review(
                (int)$id,
                $this->currentUserId(),
                true,
                fn(Connection $connection, array $result) => $this->writeScheduleAudit(
                    $connection, 'approve_doctor_schedule_exception', 'DoctorScheduleException', (int)$id
                )
            );
        } catch (\Throwable $exceptionError) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule exception audit failure interrupted transaction: cause=%s',
                    $exceptionError::class
                ));

                throw $exceptionError;
            }

            if (!$exceptionError instanceof RuntimeException) {
                throw $exceptionError;
            }

            $this->scheduleExceptionError($exceptionError);
            return;
        }
        return $this->respond(['exception' => $exception]);
    }

    public function rejectException($id)
    {
        $this->requireRole(['admin']);
        $this->auditFailure = null;
        try {
            $exception = $this->scheduleExceptionService()->review(
                (int)$id,
                $this->currentUserId(),
                false,
                fn(Connection $connection, array $result) => $this->writeScheduleAudit(
                    $connection, 'reject_doctor_schedule_exception', 'DoctorScheduleException', (int)$id
                )
            );
        } catch (\Throwable $exceptionError) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule exception audit failure interrupted transaction: cause=%s',
                    $exceptionError::class
                ));

                throw $exceptionError;
            }

            if (!$exceptionError instanceof RuntimeException) {
                throw $exceptionError;
            }

            $this->scheduleExceptionError($exceptionError);
            return;
        }
        return $this->respond(['exception' => $exception]);
    }

    public function removeException($id)
    {
        $this->requireRole(['admin']);
        $this->auditFailure = null;
        try {
            $this->scheduleExceptionService()->delete(
                (int)$id,
                null,
                false,
                fn(Connection $connection, array $result) => $this->writeScheduleAudit(
                    $connection, 'delete_doctor_schedule_exception', 'DoctorScheduleException', (int)$id
                )
            );
        } catch (\Throwable $exceptionError) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Schedule exception audit failure interrupted transaction: cause=%s',
                    $exceptionError::class
                ));

                throw $exceptionError;
            }

            if (!$exceptionError instanceof RuntimeException) {
                throw $exceptionError;
            }

            $this->scheduleExceptionError($exceptionError);
            return;
        }
        return $this->respond(['message' => 'Đã xóa ngoại lệ lịch bác sĩ.']);
    }

    private function prepareTransaction(Connection $connection): void
    {
        $this->auditFailure = null;
        if ($connection->inTransaction() || $connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('SCHEDULE_TRANSACTION_ALREADY_ACTIVE');
        }
    }

    private function scheduleExceptionService(): DoctorScheduleExceptionService
    {
        $service = new DoctorScheduleExceptionService();
        $service->setTableLocator($this->getTableLocator());
        return $service;
    }

    private function assertTransactionActive(Connection $connection): void
    {
        if (!$connection->inTransaction() || !$connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('SCHEDULE_TRANSACTION_NOT_ACTIVE');
        }
    }

    private function writeScheduleAudit(
        Connection $connection,
        string $action,
        string $entityType,
        int $entityId,
        array $metadata = []
    ): void {
        try {
            $logger = new AuditLogger();
            $logger->setTableLocator($this->getTableLocator());
            $logger->forTransaction($connection)->log(
                $connection, $this->currentUserId(), $action, $entityType, $entityId, $metadata, null
            );
        } catch (Throwable $exception) {
            $this->auditFailure = $exception;
            throw new LogicException('SCHEDULE_AUDIT_FAILED', 0, $exception);
        }
    }

    private function scheduleExceptionError(RuntimeException $exception): void
    {
        if ($exception->getMessage() === 'SCHEDULE_EXCEPTION_HAS_BOOKINGS') {
            $this->respondError('Không thể áp dụng ngoại lệ vì đang có lịch hẹn trùng; hãy xử lý các lịch hẹn riêng trước.', 409);
        } elseif ($exception->getMessage() === 'SCHEDULE_EXCEPTION_IN_PAST') {
            $this->respondError('Thời gian ngoại lệ phải bắt đầu trong tương lai.', 422);
        } elseif ($exception->getMessage() === 'SCHEDULE_EXCEPTION_ALREADY_REVIEWED') {
            $this->respondError('Yêu cầu này đã được xử lý.', 409);
        } elseif ($exception->getMessage() === 'SCHEDULE_EXCEPTION_NOT_FOUND') {
            $this->respondError('Không tìm thấy ngoại lệ lịch.', 404);
        } else {
            $this->respondError('Thông tin ngoại lệ lịch không hợp lệ.', 422);
        }
    }
}
