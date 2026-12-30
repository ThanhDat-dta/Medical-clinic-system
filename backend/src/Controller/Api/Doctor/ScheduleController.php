<?php
declare(strict_types=1);

namespace App\Controller\Api\Doctor;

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

/** Bác sĩ xem/cấu hình lịch làm việc riêng của mình theo ca sáng/chiều/tối */
class ScheduleController extends AppController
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
        $this->requireRole(["doctor"]);
    }

    public function index()
    {
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $schedules = $this->fetchTable("DoctorSchedules")->find()
            ->where(["doctor_id" => $doctor->id])
            ->order(["day_of_week" => "ASC", "shift" => "ASC"])
            ->all()->toArray();

        return $this->respond(["schedules" => $schedules]);
    }

    /**
     * Thêm quy tắc ca làm việc định kỳ mới (có thể áp cho nhiều thứ cùng lúc).
     * QUAN TRỌNG: ca mới đăng ký ở trạng thái "pending" - chưa có hiệu lực
     * (không tính vào available-slots) cho tới khi admin duyệt ở mục
     * "Xác nhận ca làm việc".
     */
    public function add()
    {
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $data = $this->request->getData();
        $table = $this->fetchTable("DoctorSchedules");

        $days = array_values(array_unique(array_map('intval', (array)($data['days_of_week'] ?? []))));
        $shift = (string)($data['shift'] ?? '');
        $startTime = (string)($data['start_time'] ?? '');
        $endTime = (string)($data['end_time'] ?? '');
        $duration = (int)($data['slot_duration_minutes'] ?? 20);
        if (!$days || array_filter($days, static fn(int $day): bool => $day < 0 || $day > 6)) {
            return $this->respondError('Vui lòng chọn ít nhất 1 ngày trong tuần.', 422);
        }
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
            || $duration > 240) {
            return $this->respondError('Khung giờ hoặc thời lượng ca làm việc không hợp lệ.', 422);
        }

        $connection = $table->getConnection();
        $this->prepareTransaction($connection);
        try {
            $created = ScheduleTransaction::run($connection, function ($connection) use (
                $table,
                $doctor,
                $days,
                $shift,
                $startTime,
                $endTime,
                $duration,
                $data
            ): array {
                $this->assertTransactionActive($connection);
                $created = [];
                foreach ($days as $day) {
                    $connection->execute(
                        'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                        ['doctor_id' => (int)$doctor->id]
                    );
                    $connection->execute(
                        'SELECT pg_advisory_xact_lock(3, CAST(:lock_key AS INTEGER))',
                        ['lock_key' => (int)$doctor->id * 7 + $day]
                    );
                    $existingRules = $table->find()
                        ->where(['doctor_id' => $doctor->id, 'day_of_week' => $day])
                        ->all();
                    foreach ($existingRules as $existing) {
                        if ($existing->shift === $shift) {
                            throw new RuntimeException('SCHEDULE_ALREADY_EXISTS');
                        }
                        if ($startTime < (string)$existing->end_time && $endTime > (string)$existing->start_time) {
                            throw new RuntimeException('SCHEDULE_OVERLAP');
                        }
                    }
                    $entity = $table->newEntity([
                        'doctor_id' => $doctor->id,
                        'day_of_week' => $day,
                        'shift' => $shift,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'room' => $data['room'] ?? null,
                        'slot_duration_minutes' => $duration,
                        'is_active' => true,
                        'status' => 'pending',
                        'doctor_note' => $data['note'] ?? null,
                    ]);
                    $table->saveOrFail($entity, ['atomic' => false]);
                    $created[] = $entity;
                }

                foreach ($created as $schedule) {
                    $this->writeScheduleAudit(
                        $connection, 'request_doctor_schedule', 'DoctorSchedule', (int)$schedule->id
                    );
                }
                return $created;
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
                return $this->respondError('Bạn đã có quy tắc cho ca này trong ngày đã chọn.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_OVERLAP') {
                return $this->respondError('Ca làm việc trùng với một quy tắc hiện có hoặc yêu cầu đang chờ duyệt.', 409);
            }
            throw $exception;
        }

        return $this->respond([
            'schedules' => $created,
            'message' => 'Đã gửi yêu cầu đăng ký ca làm việc, đang chờ admin xác nhận.',
        ], 201);
    }

    public function delete($id)
    {
        $doctor = $this->fetchTable("Doctors")->find()->where(["user_id" => $this->currentUserId()])->firstOrFail();
        $table = $this->fetchTable("DoctorSchedules");
        $connection = $table->getConnection();
        $this->prepareTransaction($connection);
        try {
            ScheduleTransaction::run($connection, function ($connection) use ($table, $doctor, $id): void {
                $this->assertTransactionActive($connection);
                $row = $connection->execute(
                    'SELECT doctor_id, day_of_week FROM doctor_schedules WHERE id = :id',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$row || (int)$row['doctor_id'] !== (int)$doctor->id) {
                    throw new RuntimeException('SCHEDULE_NOT_OWNED');
                }
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
                    ['doctor_id' => (int)$row['doctor_id']]
                );
                $connection->execute(
                    'SELECT pg_advisory_xact_lock(3, CAST(:lock_key AS INTEGER))',
                    ['lock_key' => (int)$row['doctor_id'] * 7 + (int)$row['day_of_week']]
                );
                $locked = $connection->execute(
                    'SELECT id FROM doctor_schedules WHERE id = :id FOR UPDATE',
                    ['id' => $id]
                )->fetch('assoc');
                if (!$locked) {
                    throw new RuntimeException('SCHEDULE_NOT_OWNED');
                }
                $schedule = $table->get($id);
                if ((int)$schedule->doctor_id !== (int)$doctor->id
                    || (int)$schedule->doctor_id !== (int)$row['doctor_id']
                    || (int)$schedule->day_of_week !== (int)$row['day_of_week']) {
                    throw new RuntimeException('SCHEDULE_NOT_OWNED');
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
                    $shiftStart = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $schedule->start_time);
                    $shiftEnd = FrozenTime::parse($scheduledAt->format('Y-m-d') . ' ' . $schedule->end_time);
                    if ((int)$scheduledAt->format('w') === (int)$schedule->day_of_week
                        && $scheduledAt < $shiftEnd
                        && $appointmentEnd > $shiftStart) {
                        throw new RuntimeException('SCHEDULE_HAS_BOOKINGS');
                    }
                }
                $table->deleteOrFail($schedule, ['atomic' => false]);
                $this->writeScheduleAudit($connection, 'delete_doctor_schedule', 'DoctorSchedule', (int)$id);
            });
        } catch (\Throwable $exception) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Doctor schedule audit failure interrupted transaction: cause=%s',
                    $exception::class
                ));

                throw $exception;
            }

            if (!$exception instanceof RuntimeException) {
                throw $exception;
            }
            if ($exception->getMessage() === 'SCHEDULE_HAS_BOOKINGS') {
                return $this->respondError('Không thể xóa ca đang có lịch hẹn tương lai; hãy dời hoặc hủy các lịch trước.', 409);
            }
            if ($exception->getMessage() === 'SCHEDULE_NOT_OWNED') {
                return $this->respondError('Không tìm thấy ca làm việc của bạn.', 404);
            }
            throw $exception;
        }

        return $this->respond(['message' => 'Đã xóa quy tắc ca làm việc.']);
    }

    public function exceptions()
    {
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $exceptions = $this->fetchTable('DoctorScheduleExceptions')->find()
            ->where(['doctor_id' => $doctor->id])
            ->order(['starts_at' => 'ASC'])
            ->all()
            ->toArray();

        return $this->respond(['exceptions' => $exceptions]);
    }

    public function addException()
    {
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $data = $this->request->getData();
        $this->auditFailure = null;
        try {
            $exception = $this->scheduleExceptionService()->create(
                (int)$doctor->id,
                (string)($data['starts_at'] ?? ''),
                (string)($data['ends_at'] ?? ''),
                (string)($data['exception_type'] ?? ''),
                (string)($data['reason'] ?? ''),
                $this->currentUserId(),
                false,
                fn(Connection $connection, array $result) => $this->writeScheduleAudit(
                    $connection, 'request_doctor_schedule_exception', 'DoctorScheduleException', (int)$result['id']
                )
            );
        } catch (\Throwable $exceptionError) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Doctor schedule exception audit failure interrupted transaction: cause=%s',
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

    public function removeException($id)
    {
        $this->auditFailure = null;
        try {
            $this->scheduleExceptionService()->delete(
                (int)$id,
                $this->currentUserId(),
                true,
                fn(Connection $connection, array $result) => $this->writeScheduleAudit(
                    $connection, 'delete_doctor_schedule_exception_request', 'DoctorScheduleException', (int)$id
                )
            );
        } catch (\Throwable $exceptionError) {
            if ($this->auditFailure !== null) {
                Log::error(sprintf(
                    'Doctor schedule exception audit failure interrupted transaction: cause=%s',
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

        return $this->respond(['message' => 'Đã xóa yêu cầu ngoại lệ lịch.']);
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
        if ($exception->getMessage() === 'SCHEDULE_EXCEPTION_IN_PAST') {
            $this->respondError('Thời gian ngoại lệ phải bắt đầu trong tương lai.', 422);
        } elseif ($exception->getMessage() === 'SCHEDULE_EXCEPTION_NOT_FOUND') {
            $this->respondError('Không tìm thấy ngoại lệ lịch.', 404);
        } else {
            $this->respondError('Thông tin ngoại lệ lịch không hợp lệ.', 422);
        }
    }
}