<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use LogicException;
use RuntimeException;

class DoctorScheduleExceptionService
{
    use LocatorAwareTrait;

    public function create(
        int $doctorId,
        string $startsAtValue,
        string $endsAtValue,
        string $exceptionType,
        string $reason,
        int $creatorId,
        bool $approved,
        ?callable $audit = null
    ): array {
        [$startsAt, $endsAt] = $this->parseRange($startsAtValue, $endsAtValue);
        $reason = trim($reason);
        if ($doctorId < 1 || $creatorId < 1 || !in_array($exceptionType, ['leave', 'blocked'], true)
            || $reason === '' || mb_strlen($reason) > 500) {
            throw new RuntimeException('INVALID_SCHEDULE_EXCEPTION');
        }
        if ($startsAt <= FrozenTime::now()) {
            throw new RuntimeException('SCHEDULE_EXCEPTION_IN_PAST');
        }

        $doctor = $this->getTableLocator()->get('Doctors')->find()
            ->where(['id' => $doctorId, 'employment_status' => 'active'])
            ->first();
        if (!$doctor) {
            throw new RuntimeException('INVALID_SCHEDULE_EXCEPTION');
        }

        $table = $this->getTableLocator()->get('DoctorScheduleExceptions');
        $connection = $table->getConnection();
        $this->assertTransactionAvailable($connection);
        return ScheduleTransaction::run($connection, function ($connection) use (
            $table,
            $doctorId,
            $startsAt,
            $endsAt,
            $exceptionType,
            $reason,
            $creatorId,
            $approved,
            $audit
        ): array {
            $this->assertTransactionActive($connection);
            $this->lockDoctor($connection, $doctorId);
            if ($approved) {
                $this->assertNoAppointmentConflict($doctorId, $startsAt, $endsAt);
            }

            $exception = $table->newEntity([
                'doctor_id' => $doctorId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'exception_type' => $exceptionType,
                'status' => $approved ? 'approved' : 'pending',
                'reason' => $reason,
                'created_by' => $creatorId,
                'reviewed_by' => $approved ? $creatorId : null,
                'reviewed_at' => $approved ? FrozenTime::now() : null,
            ]);
            $table->saveOrFail($exception, ['atomic' => false]);

            $result = $exception->toArray();
            if ($audit !== null) {
                $audit($connection, $result);
            }
            return $result;
        });
    }

    public function review(int $exceptionId, int $reviewerId, bool $approve, ?callable $audit = null): array
    {
        $table = $this->getTableLocator()->get('DoctorScheduleExceptions');
        $connection = $table->getConnection();
        $this->assertTransactionAvailable($connection);
        return ScheduleTransaction::run($connection, function ($connection) use (
            $table,
            $exceptionId,
            $reviewerId,
            $approve,
            $audit
        ): array {
            $this->assertTransactionActive($connection);
            $row = $connection->execute(
                'SELECT doctor_id FROM doctor_schedule_exceptions WHERE id = :id FOR UPDATE',
                ['id' => $exceptionId]
            )->fetch('assoc');
            if (!$row) {
                throw new RuntimeException('SCHEDULE_EXCEPTION_NOT_FOUND');
            }
            $doctorId = (int)$row['doctor_id'];
            $this->lockDoctor($connection, $doctorId);
            $exception = $table->get($exceptionId);
            if ($exception->status !== 'pending') {
                throw new RuntimeException('SCHEDULE_EXCEPTION_ALREADY_REVIEWED');
            }
            if ($approve) {
                $this->assertNoAppointmentConflict(
                    $doctorId,
                    new FrozenTime($exception->starts_at),
                    new FrozenTime($exception->ends_at)
                );
            }
            $exception->status = $approve ? 'approved' : 'rejected';
            $exception->reviewed_by = $reviewerId;
            $exception->reviewed_at = FrozenTime::now();
            $table->saveOrFail($exception, ['atomic' => false]);

            $result = $exception->toArray();
            if ($audit !== null) {
                $audit($connection, $result);
            }
            return $result;
        });
    }

    public function delete(
        int $exceptionId,
        ?int $creatorId = null,
        bool $pendingOnly = false,
        ?callable $audit = null
    ): void
    {
        $table = $this->getTableLocator()->get('DoctorScheduleExceptions');
        $connection = $table->getConnection();
        $this->assertTransactionAvailable($connection);
        ScheduleTransaction::run($connection, function ($connection) use (
            $table,
            $exceptionId,
            $creatorId,
            $pendingOnly,
            $audit
        ): void {
            $this->assertTransactionActive($connection);
            $row = $connection->execute(
                'SELECT doctor_id FROM doctor_schedule_exceptions WHERE id = :id FOR UPDATE',
                ['id' => $exceptionId]
            )->fetch('assoc');
            if (!$row) {
                throw new RuntimeException('SCHEDULE_EXCEPTION_NOT_FOUND');
            }
            $this->lockDoctor($connection, (int)$row['doctor_id']);
            $exception = $table->get($exceptionId);
            if (($creatorId !== null && (int)$exception->created_by !== $creatorId)
                || ($pendingOnly && $exception->status !== 'pending')) {
                throw new RuntimeException('SCHEDULE_EXCEPTION_NOT_OWNED');
            }
            $table->deleteOrFail($exception, ['atomic' => false]);
            if ($audit !== null) {
                $audit($connection, $exception->toArray());
            }
        });
    }

    private function assertTransactionAvailable(Connection $connection): void
    {
        if ($connection->inTransaction() || $connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('SCHEDULE_TRANSACTION_ALREADY_ACTIVE');
        }
    }

    private function assertTransactionActive(Connection $connection): void
    {
        if (!$connection->inTransaction() || !$connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('SCHEDULE_TRANSACTION_NOT_ACTIVE');
        }
    }

    private function parseRange(string $startsAtValue, string $endsAtValue): array
    {
        foreach ([$startsAtValue, $endsAtValue] as $value) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?$/', trim($value))) {
                throw new RuntimeException('INVALID_SCHEDULE_EXCEPTION');
            }
        }
        try {
            $startsAt = FrozenTime::parse(str_replace('T', ' ', trim($startsAtValue)));
            $endsAt = FrozenTime::parse(str_replace('T', ' ', trim($endsAtValue)));
        } catch (\InvalidArgumentException $exception) {
            throw new RuntimeException('INVALID_SCHEDULE_EXCEPTION', 0, $exception);
        }
        if ($startsAt >= $endsAt) {
            throw new RuntimeException('INVALID_SCHEDULE_EXCEPTION');
        }

        return [$startsAt, $endsAt];
    }

    private function lockDoctor($connection, int $doctorId): void
    {
        $connection->execute(
            'SELECT pg_advisory_xact_lock(1, CAST(:doctor_id AS INTEGER))',
            ['doctor_id' => $doctorId]
        );
    }

    private function assertNoAppointmentConflict(int $doctorId, FrozenTime $startsAt, FrozenTime $endsAt): void
    {
        $connection = $this->getTableLocator()->get('Appointments')->getConnection();
        $conflict = $connection->execute(
            "SELECT id
             FROM appointments
             WHERE doctor_id = :doctor_id
               AND status NOT IN ('cancelled', 'no_show')
               AND scheduled_at < :ends_at
               AND scheduled_at + (duration_minutes * INTERVAL '1 minute') > :starts_at
             LIMIT 1",
            [
                'doctor_id' => $doctorId,
                'starts_at' => $startsAt->format('Y-m-d H:i:s.u'),
                'ends_at' => $endsAt->format('Y-m-d H:i:s.u'),
            ]
        )->fetch('assoc');
        if ($conflict) {
            throw new RuntimeException('SCHEDULE_EXCEPTION_HAS_BOOKINGS');
        }
    }
}
