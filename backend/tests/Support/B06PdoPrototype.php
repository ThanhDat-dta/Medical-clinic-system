<?php
declare(strict_types=1);

namespace App\Test\Support;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Isolated test prototype only. Not wired to the application or authorized for deployment.
 */
final class B06PdoPrototype
{
    private bool $used = false;

    public function __construct(
        private readonly Closure $pdoFactory,
        private readonly ?B06FaultInjection $injection = null
    )
    {
    }

    /**
     * The factory must return a fresh, exclusively owned, non-persistent PDO.
     * No outcome reports a successful business result unless commit returns true.
     */
    public function readmit(
        int $previousId,
        int $doctorId,
        ?int $scheduleId,
        int $actorId,
        string $reason,
        string $key,
        ?string $ip,
        DateTimeImmutable $now
    ): array {
        if ($this->used) {
            throw new LogicException('Unit of work is single-use');
        }
        $this->used = true;
        $reason = trim($reason);
        if ($previousId < 1 || $doctorId < 1 || $actorId < 1 || ($scheduleId !== null && $scheduleId < 1)
            || $reason === '' || $key === '' || strlen($key) > 128) {
            throw new RuntimeException('INVALID_READMISSION');
        }
        $now = $now->setTimezone(new DateTimeZone('Asia/Ho_Chi_Minh'));
        $payload = [
            'doctor_id' => $doctorId,
            'doctor_schedule_id' => $scheduleId,
            'previous_check_in_id' => $previousId,
            'reason' => $reason,
        ];
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $this->injection?->start();
        $pdo = null;
        try {
            $pdo = ($this->pdoFactory)();
            if (!$pdo instanceof PDO) {
                throw new RuntimeException('PDO_REQUIRED');
            }
            if ($pdo->inTransaction()) {
                throw new RuntimeException('TRANSACTION_ALREADY_ACTIVE');
            }
            if (!$pdo->beginTransaction() || !$pdo->inTransaction()) {
                throw new RuntimeException('BEGIN_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            $pdo = null;
            $this->injection?->finish();

            return ['outcome' => 'BEGIN_FAILED', 'error' => $failure];
        }

        try {
            $ledger = new B06IdempotencyRepository($pdo);
            $checkIns = new B06CheckInRepository($pdo);
            $queue = new B06QueueRepository($pdo);
            $events = new B06QueueEventRepository($pdo);
            $audit = new B06AuditWriter($pdo);

            $entry = $ledger->lock($actorId, $key, $hash, function () use ($pdo): void {
                $this->checkpoint($pdo, B06Checkpoint::AFTER_LEDGER_INSERT);
            });
            if ($entry['resource_id'] !== null) {
                if ($this->injection !== null) {
                    throw new LogicException('INJECTION_REQUIRES_NEW_OPERATION');
                }
                $result = ['id' => (int)$entry['resource_id'], 'resource_type' => 'QueueEntry', 'replayed' => true];
            } else {
                $previous = $checkIns->lockPredecessor($previousId);
                $queue->requireSkipped($previousId);
                $checkIns->requireNoSuccessor($previousId);
                $schedule = $queue->resolveSchedule($doctorId, $scheduleId, $now);
                $checkIns->close($previousId, $actorId, $reason, $now);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_CLOSE_C1);
                $checkInId = $checkIns->create($previousId, (int)$previous['patient_id'], $doctorId, $actorId, $reason, $now);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_C2_INSERT);
                $number = $queue->allocate($now);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_COUNTER_UPDATE);
                $queueId = $queue->create($checkInId, $doctorId, $schedule, $number, $now);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_Q2_INSERT);
                $events->readmitted($queueId, $number, $actorId, $reason);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_EVENT_INSERT);
                $audit->readmitted($actorId, $checkInId, $previousId, $queueId, $ip);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_AUDIT_INSERT);
                $ledger->complete((int)$entry['id'], $queueId);
                $this->checkpoint($pdo, B06Checkpoint::AFTER_LEDGER_UPDATE);
                $result = [
                    'id' => $queueId, 'check_in_id' => $checkInId, 'patient_id' => (int)$previous['patient_id'],
                    'doctor_id' => $doctorId, 'doctor_schedule_id' => (int)$schedule['id'],
                    'appointment_id' => null, 'service_date' => $now->format('Y-m-d'),
                    'queue_number' => $number, 'room_snapshot' => trim((string)$schedule['room']),
                    'status' => 'waiting', 'version' => 1, 'resource_type' => 'QueueEntry', 'replayed' => false,
                ];
            }
            $this->checkpoint($pdo, B06Checkpoint::BEFORE_COMMIT);
        } catch (Throwable $error) {
            $this->injection?->finish();
            try {
                $rolledBack = $pdo->inTransaction() && $pdo->rollBack();
                $rollbackError = $rolledBack ? null : new RuntimeException('ROLLBACK_UNKNOWN');
            } catch (Throwable $rollbackError) {
                $rolledBack = false;
            }
            $pdo = null;

            return [
                'outcome' => $rolledBack ? 'ROLLED_BACK' : 'ROLLBACK_UNKNOWN',
                'error' => $error,
                'rollback_error' => $rollbackError,
            ];
        }

        $this->injection?->finish();
        try {
            $committed = $pdo->inTransaction() && $pdo->commit();
            $commitError = $committed ? null : new RuntimeException('COMMIT_UNKNOWN');
        } catch (Throwable $commitError) {
            $committed = false;
        }
        $pdo = null;

        return $committed
            ? ['outcome' => 'COMMITTED', 'result' => $result]
            : ['outcome' => 'COMMIT_UNKNOWN', 'error' => $commitError];
    }

    private function checkpoint(PDO $pdo, B06Checkpoint $checkpoint): void
    {
        if ($this->injection === null) {
            return;
        }
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('TRANSACTION_NOT_ACTIVE');
        }
        $this->injection->hit($checkpoint);
    }
}

abstract class B06PdoRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    protected function execute(string $sql, array $params = []): PDOStatement
    {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('TRANSACTION_NOT_ACTIVE');
        }
        $statement = $this->pdo->prepare($sql);
        if ($statement === false || !$statement->execute($params)) {
            throw new RuntimeException('PDO_STATEMENT_FAILED');
        }

        return $statement;
    }

    protected function row(PDOStatement $statement): array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('EXPECTED_ROW_MISSING');
        }

        return $row;
    }
}

final class B06IdempotencyRepository extends B06PdoRepository
{
    public function lock(int $actor, string $key, string $hash, Closure $afterInsert): array
    {
        $params = ['actor' => $actor, 'key' => $key, 'hash' => $hash];
        $insert = $this->execute(
            "INSERT INTO clinic_operation_idempotency (actor_user_id, operation, idempotency_key, request_hash)
             VALUES (:actor, 'readmission', :key, :hash)
             ON CONFLICT (actor_user_id, operation, idempotency_key) DO NOTHING",
            $params
        );
        if ($insert->rowCount() === 1) {
            $afterInsert();
        }
        $entry = $this->row($this->execute(
            "SELECT id, request_hash, resource_id, resource_type FROM clinic_operation_idempotency
             WHERE actor_user_id = :actor AND operation = 'readmission' AND idempotency_key = :key FOR UPDATE",
            ['actor' => $actor, 'key' => $key]
        ));
        if (!hash_equals((string)$entry['request_hash'], $hash)) {
            throw new RuntimeException('IDEMPOTENCY_KEY_REUSED');
        }
        if ($entry['resource_id'] !== null && $entry['resource_type'] !== 'QueueEntry') {
            throw new RuntimeException('IDEMPOTENCY_RESOURCE_MISMATCH');
        }
        if ($entry['resource_id'] === null && $insert->rowCount() !== 1) {
            throw new RuntimeException('IDEMPOTENCY_INCOMPLETE');
        }

        return $entry;
    }

    public function complete(int $id, int $resourceId): void
    {
        $updated = $this->execute(
            "UPDATE clinic_operation_idempotency SET resource_type = 'QueueEntry', resource_id = :resource
             WHERE id = :id AND resource_id IS NULL",
            ['resource' => $resourceId, 'id' => $id]
        );
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('IDEMPOTENCY_UPDATE_FAILED');
        }
    }
}

final class B06CheckInRepository extends B06PdoRepository
{
    public function lockPredecessor(int $id): array
    {
        $reference = $this->row($this->execute(
            'SELECT patient_id, appointment_id FROM check_ins WHERE id = :id', ['id' => $id]
        ));
        $this->row($this->execute('SELECT id FROM patients WHERE id = :id FOR UPDATE', ['id' => $reference['patient_id']]));
        if ($reference['appointment_id'] !== null) {
            $this->row($this->execute(
                'SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $reference['appointment_id']]
            ));
        }
        $previous = $this->row($this->execute('SELECT * FROM check_ins WHERE id = :id FOR UPDATE', ['id' => $id]));
        if ((int)$previous['patient_id'] !== (int)$reference['patient_id']
            || $previous['appointment_id'] !== $reference['appointment_id']
            || $previous['status'] !== 'active') {
            throw new RuntimeException('CHECK_IN_NOT_ACTIVE_OR_CHANGED');
        }

        return $previous;
    }

    public function requireNoSuccessor(int $id): void
    {
        if ($this->execute('SELECT id FROM check_ins WHERE previous_check_in_id = :id LIMIT 1', ['id' => $id])
            ->fetch(PDO::FETCH_ASSOC) !== false) {
            throw new RuntimeException('READMISSION_NOT_ALLOWED');
        }
    }

    public function close(int $id, int $actor, string $reason, DateTimeImmutable $now): void
    {
        $statement = $this->execute(
            "UPDATE check_ins SET status = 'closed', closed_at = :at, closed_by = :actor, close_reason = :reason
             WHERE id = :id AND status = 'active'",
            ['at' => $now->format('Y-m-d H:i:s'), 'actor' => $actor, 'reason' => $reason, 'id' => $id]
        );
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
        }
    }

    public function create(int $previous, int $patient, int $doctor, int $actor, string $reason, DateTimeImmutable $now): int
    {
        $row = $this->row($this->execute(
            "INSERT INTO check_ins (patient_id, doctor_id, appointment_id, source, status, arrived_at, recorded_by,
                 previous_check_in_id, reentry_reason)
             VALUES (:patient, :doctor, NULL, 'walk_in', 'active', :at, :actor, :previous, :reason) RETURNING id",
            ['patient' => $patient, 'doctor' => $doctor, 'at' => $now->format('Y-m-d H:i:s'),
             'actor' => $actor, 'previous' => $previous, 'reason' => $reason]
        ));

        return (int)$row['id'];
    }
}

final class B06QueueRepository extends B06PdoRepository
{
    public function requireSkipped(int $checkIn): void
    {
        $queue = $this->row($this->execute(
            'SELECT status FROM queue_entries WHERE check_in_id = :id FOR UPDATE', ['id' => $checkIn]
        ));
        if ($queue['status'] !== 'skipped') {
            throw new RuntimeException('B06_SKIPPED_REQUIRED');
        }
    }

    public function resolveSchedule(int $doctor, ?int $schedule, DateTimeImmutable $now): array
    {
        $sql = "SELECT id, room FROM doctor_schedules WHERE doctor_id = :doctor AND day_of_week = :day
                AND is_active = TRUE AND status = 'approved' AND start_time <= :start_time AND end_time > :end_time";
        $params = ['doctor' => $doctor, 'day' => (int)$now->format('w'),
            'start_time' => $now->format('H:i:s'), 'end_time' => $now->format('H:i:s')];
        if ($schedule !== null) {
            $sql .= ' AND id = :schedule';
            $params['schedule'] = $schedule;
        }
        $row = $this->row($this->execute($sql . ' ORDER BY id LIMIT 1', $params));
        if (trim((string)$row['room']) === '') {
            throw new RuntimeException('NO_ACTIVE_SCHEDULE_OR_ROOM');
        }
        $exception = $this->execute(
            "SELECT id FROM doctor_schedule_exceptions WHERE doctor_id = :doctor AND status = 'approved'
             AND starts_at <= :starts AND ends_at > :ends LIMIT 1",
            ['doctor' => $doctor, 'starts' => $now->format('Y-m-d H:i:s'), 'ends' => $now->format('Y-m-d H:i:s')]
        )->fetch(PDO::FETCH_ASSOC);
        if ($exception !== false) {
            throw new RuntimeException('SCHEDULE_BLOCKED');
        }

        return $row;
    }

    public function allocate(DateTimeImmutable $now): int
    {
        $row = $this->row($this->execute(
            'INSERT INTO queue_daily_sequences (service_date, last_number) VALUES (:date, 1)
             ON CONFLICT (service_date) DO UPDATE SET last_number = queue_daily_sequences.last_number + 1,
                 updated_at = NOW() RETURNING last_number',
            ['date' => $now->format('Y-m-d')]
        ));

        return (int)$row['last_number'];
    }

    public function create(int $checkIn, int $doctor, array $schedule, int $number, DateTimeImmutable $now): int
    {
        $row = $this->row($this->execute(
            "INSERT INTO queue_entries (check_in_id, doctor_id, doctor_schedule_id, service_date, queue_number,
                 room_snapshot, status) VALUES (:checkin, :doctor, :schedule, :date, :number, :room, 'waiting')
             RETURNING id",
            ['checkin' => $checkIn, 'doctor' => $doctor, 'schedule' => $schedule['id'], 'date' => $now->format('Y-m-d'),
             'number' => $number, 'room' => trim((string)$schedule['room'])]
        ));

        return (int)$row['id'];
    }
}

final class B06QueueEventRepository extends B06PdoRepository
{
    public function readmitted(int $queue, int $number, int $actor, string $reason): void
    {
        $this->execute(
            "INSERT INTO queue_entry_events (queue_entry_id, event_type, from_status, to_status, queue_number_before,
                 queue_number_after, actor_user_id, reason, event_key, details)
             VALUES (:queue, 'readmitted', NULL, 'waiting', NULL, :number, :actor, :reason, :event_key, CAST(:details AS JSONB))",
            ['queue' => $queue, 'number' => $number, 'actor' => $actor, 'reason' => $reason,
             'event_key' => sprintf('queue:%d:version:1:readmitted', $queue), 'details' => '[]']
        );
    }
}

final class B06AuditWriter extends B06PdoRepository
{
    public function readmitted(int $actor, int $checkIn, int $previous, int $queue, ?string $ip): void
    {
        $metadata = json_encode(['previous_check_in_id' => $previous, 'queue_entry_id' => $queue,
            'from_status' => 'skipped', 'to_status' => 'waiting'], JSON_THROW_ON_ERROR);
        $this->execute(
            "INSERT INTO audit_logs (user_id, action, entity_type, entity_id, metadata, ip_address)
             VALUES (:actor, 'readmit_patient', 'CheckIn', :checkin, CAST(:metadata AS JSONB), :ip)",
            ['actor' => $actor, 'checkin' => $checkIn, 'metadata' => $metadata, 'ip' => $ip]
        );
    }
}
