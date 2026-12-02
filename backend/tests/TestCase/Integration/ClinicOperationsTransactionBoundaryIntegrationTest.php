<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use App\Service\ClinicTransactionOutcomeException;
use App\Test\Support\ClinicOperationsIntegrationTarget;
use Cake\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use PDO;
use PHPUnit\Framework\TestCase;
use PHPUnit\TextUI\Configuration\Registry;
use RuntimeException;
use Throwable;

final class ClinicOperationsTransactionBoundaryIntegrationTest extends TestCase
{
    private ClinicOperationsIntegrationTarget $target;
    private Connection $connection;
    private PDO $lease;
    private PDO $fixtures;
    private string $workerPath;
    /** @var array<string, true> */
    private array $fixtureSuffixes = [];
    private static bool $environmentContaminated = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertEnvironmentUsable();
        if (getenv('CLINIC_TXN_TEST_ENABLE') !== '1') {
            self::markTestSkipped('Integration execution requires explicit operator opt-in.');
        }
        throw new RuntimeException(
            'Transaction integration NOT READY: verified run-bound lease and persistent quarantine are required.'
        );
        $configuration = Registry::get();
        if (!$configuration->stopOnDefect()
            && (!$configuration->stopOnFailure() || !$configuration->stopOnError())
        ) {
            throw new RuntimeException('Integration execution requires PHPUnit to stop on failure and error.');
        }

        $repositoryRoot = dirname(__DIR__, 4);
        $this->target = ClinicOperationsIntegrationTarget::fromEnvironment($repositoryRoot);
        $this->target->runMandatoryDatabasePreflight();
        $this->lease = $this->target->connect('suite-lock', true);
        $this->connection = $this->target->createCakeConnection('suite-cake');
        $this->fixtures = $this->target->connect('suite-fixtures');
        $this->workerPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Support'
            . DIRECTORY_SEPARATOR . 'ClinicOperationsConcurrentWorker.php';
    }

    protected function tearDown(): void
    {
        $failures = [];
        $firstFailure = null;
        if (isset($this->fixtures) && !$this->status()->isSuccess()) {
            self::$environmentContaminated = true;
        }
        if (isset($this->connection)) {
            try {
                if ($this->connection->inTransaction() && !$this->connection->rollback(true)) {
                    throw new RuntimeException('Cake transaction rollback was not confirmed.');
                }
            } catch (Throwable $failure) {
                $firstFailure = $failure;
                $failures[] = 'Cake rollback: ' . $failure->getMessage();
            }
            try {
                $this->connection->getWriteDriver()->disconnect();
            } catch (Throwable $failure) {
                $firstFailure ??= $failure;
                $failures[] = 'Cake disconnect: ' . $failure->getMessage();
            }
            unset($this->connection);
        }
        foreach (['fixtures', 'lease'] as $property) {
            if (!isset($this->{$property})) {
                continue;
            }
            try {
                if ($this->{$property}->inTransaction() && !$this->{$property}->rollBack()) {
                    throw new RuntimeException('PDO transaction rollback was not confirmed.');
                }
            } catch (Throwable $failure) {
                $firstFailure ??= $failure;
                $failures[] = $property . ' rollback: ' . $failure->getMessage();
            } finally {
                unset($this->{$property});
            }
        }
        parent::tearDown();
        if ($failures !== []) {
            self::$environmentContaminated = true;
        }
        if (self::$environmentContaminated) {
            fwrite(
                STDERR,
                'Synthetic transaction environment contaminated; preserve fixture suffixes for operator reconciliation: '
                    . implode(', ', array_keys($this->fixtureSuffixes)) . PHP_EOL
            );
        }
        if ($failures !== []) {
            throw new RuntimeException('Integration cleanup failed: ' . implode('; ', $failures), 0, $firstFailure);
        }
    }

    public function testWalkInBusinessAndAuditCommitAreVisibleOnIndependentConnection(): void
    {
        $fixture = $this->createFixture();
        $key = $this->uniqueKey('walk-in-commit');
        $result = $this->target->createOperationsService($this->connection)->createWalkIn(
            $this->walkInPayload($fixture),
            $fixture['actor_id'],
            $key,
            null
        );
        $reader = $this->target->connect('verify-commit');

        self::assertSame('waiting', $result['status']);
        self::assertSame(
            1,
            $this->scalar($reader, 'SELECT COUNT(*) FROM check_ins WHERE id = :id', [
                'id' => $result['check_in_id'],
            ])
        );
        self::assertSame(
            1,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs
                 WHERE user_id = :actor AND action = 'create_walk_in_check_in'
                   AND entity_id = :check_in",
                ['actor' => $fixture['actor_id'], 'check_in' => $result['check_in_id']]
            )
        );
        self::assertSame(
            1,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM clinic_operation_idempotency
                 WHERE actor_user_id = :actor AND operation = 'create_walk_in'
                   AND idempotency_key = :key AND resource_id = :entry",
                ['actor' => $fixture['actor_id'], 'key' => $key, 'entry' => $result['id']]
            )
        );
    }

    public function testAppointmentCheckInAndAuditCommitAreVisibleOnIndependentConnection(): void
    {
        $fixture = $this->createFixture();
        $scheduledAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))
            ->modify('+2 minutes')
            ->format('Y-m-d H:i:s');
        $appointmentId = $this->insertId(
            $this->fixtures,
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, status, scheduled_at,
                doctor_schedule_id, room_snapshot
             ) VALUES (:patient, :doctor, :specialty, 'confirmed', :scheduled_at,
                :schedule, :room) RETURNING id",
            [
                'patient' => $fixture['patient_id'],
                'doctor' => $fixture['doctor_id'],
                'specialty' => $fixture['specialty_id'],
                'scheduled_at' => $scheduledAt,
                'schedule' => $fixture['schedule_id'],
                'room' => "S{$fixture['doctor_id']}",
            ]
        );
        $result = $this->target->createOperationsService($this->connection)->checkInAppointment(
            $appointmentId,
            $fixture['actor_id'],
            $this->uniqueKey('appointment-check-in'),
            null
        );

        $reader = $this->target->connect('verify-check-in');
        self::assertSame(
            'checked_in',
            $this->stringScalar($reader, 'SELECT status FROM appointments WHERE id = :id', [
                'id' => $appointmentId,
            ])
        );
        self::assertSame(
            1,
            $this->scalar($reader, 'SELECT COUNT(*) FROM queue_entries WHERE id = :id', [
                'id' => $result['id'],
            ])
        );
        self::assertSame(
            1,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs
                 WHERE user_id = :actor AND action = 'appointment_check_in' AND entity_id = :appointment",
                ['actor' => $fixture['actor_id'], 'appointment' => $appointmentId]
            )
        );
    }

    public function testAuditFailureRollsBackWalkInAndIdempotencyWrite(): void
    {
        $fixture = $this->createFixture();
        $key = $this->uniqueKey('audit-failure');
        try {
            $this->connection->execute("SELECT set_config('clinic_txn_test.fail_audit', 'on', false)");
            $this->target->createOperationsService($this->connection)->createWalkIn(
                $this->walkInPayload($fixture),
                $fixture['actor_id'],
                $key,
                null
            );
            self::fail('Synthetic audit failure must abort the business transaction.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(ClinicTransactionOutcomeException::ROLLED_BACK, $failure->outcome);
            self::assertStringContainsString('synthetic audit insert failure', $failure->getMessage());
        } finally {
            $this->resetAuditFailureFlag();
        }

        $reader = $this->target->connect('verify-audit-rollback');
        self::assertSame(
            0,
            $this->scalar($reader, 'SELECT COUNT(*) FROM check_ins WHERE patient_id = :patient', [
                'patient' => $fixture['patient_id'],
            ])
        );
        self::assertSame(
            0,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM clinic_operation_idempotency
                 WHERE actor_user_id = :actor AND operation = 'create_walk_in' AND idempotency_key = :key",
                ['actor' => $fixture['actor_id'], 'key' => $key]
            )
        );
        self::assertSame(
            0,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs WHERE user_id = :actor
                   AND action = 'create_walk_in_check_in'",
                ['actor' => $fixture['actor_id']]
            )
        );
    }

    public function testBusinessFailureRollsBackIdempotencyWithoutIndependentAudit(): void
    {
        $fixture = $this->createFixture();
        $key = $this->uniqueKey('business-failure');
        try {
            $this->target->createOperationsService($this->connection)->createWalkIn(
                [
                    'patient_id' => $fixture['patient_id'],
                    'doctor_id' => PHP_INT_MAX,
                    'doctor_schedule_id' => $fixture['schedule_id'],
                ],
                $fixture['actor_id'],
                $key,
                null
            );
            self::fail('The unavailable doctor must fail inside the transaction.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(ClinicTransactionOutcomeException::ROLLED_BACK, $failure->outcome);
            self::assertSame('PATIENT_OR_DOCTOR_NOT_FOUND', $failure->getMessage());
        }

        $reader = $this->target->connect('verify-business-rollback');
        self::assertSame(
            0,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM clinic_operation_idempotency
                 WHERE actor_user_id = :actor AND operation = 'create_walk_in' AND idempotency_key = :key",
                ['actor' => $fixture['actor_id'], 'key' => $key]
            )
        );
        self::assertSame(
            0,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs
                 WHERE user_id = :actor AND action = 'create_walk_in_check_in'",
                ['actor' => $fixture['actor_id']]
            )
        );
    }

    public function testConcurrentSameKeyAndPayloadCreatesOnlyOneWalkIn(): void
    {
        $fixture = $this->createFixture();
        $arguments = $this->walkInArguments($fixture, $this->uniqueKey('same-payload'));
        $results = $this->runConcurrently(
            ['action' => 'create_walk_in', 'arguments' => $arguments],
            ['action' => 'create_walk_in', 'arguments' => $arguments]
        );

        self::assertSame(['ok', 'ok'], $this->statuses($results));
        self::assertSame($results[0]['result']['id'], $results[1]['result']['id']);

        $reader = $this->target->connect('verify-concurrent-same');
        self::assertSame(
            1,
            $this->scalar($reader, 'SELECT COUNT(*) FROM check_ins WHERE patient_id = :patient', [
                'patient' => $fixture['patient_id'],
            ])
        );
        self::assertSame(
            1,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs WHERE user_id = :actor
                   AND action = 'create_walk_in_check_in'",
                ['actor' => $fixture['actor_id']]
            )
        );
    }

    public function testConcurrentSameKeyDifferentPayloadRejectsOneWithoutSecondMutation(): void
    {
        $fixture = $this->createFixture();
        $otherDoctor = $this->createDoctor();
        $key = $this->uniqueKey('different-payload');
        $first = $this->walkInArguments($fixture, $key);
        $second = $this->walkInArguments($fixture, $key);
        $second['doctor_id'] = $otherDoctor['doctor_id'];
        $second['doctor_schedule_id'] = $otherDoctor['schedule_id'];

        $results = $this->runConcurrently(
            ['action' => 'create_walk_in', 'arguments' => $first],
            ['action' => 'create_walk_in', 'arguments' => $second]
        );
        $statuses = $this->statuses($results);
        sort($statuses);
        self::assertSame(['error', 'ok'], $statuses);
        $error = $results[0]['status'] === 'error' ? $results[0] : $results[1];
        self::assertSame('IDEMPOTENCY_KEY_REUSED', $error['error']);
        self::assertFalse($error['automatic_retry']);

        $reader = $this->target->connect('verify-diff-payload');
        self::assertSame(
            1,
            $this->scalar($reader, 'SELECT COUNT(*) FROM check_ins WHERE patient_id = :patient', [
                'patient' => $fixture['patient_id'],
            ])
        );
        self::assertSame(
            1,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM clinic_operation_idempotency
                 WHERE actor_user_id = :actor AND operation = 'create_walk_in' AND idempotency_key = :key",
                ['actor' => $fixture['actor_id'], 'key' => $key]
            )
        );
    }

    public function testSkippedQueueReadmissionCreatesNewNumberAndReplaysIdempotently(): void
    {
        $fixture = $this->createFixture();
        $service = $this->target->createOperationsService($this->connection);
        $first = $service->createWalkIn(
            $this->walkInPayload($fixture),
            $fixture['actor_id'],
            $this->uniqueKey('readmission-origin'),
            null
        );
        $service->skipQueueEntry(
            $first['id'],
            'Patient was not present when called.',
            $fixture['actor_id'],
            $this->uniqueKey('skip'),
            null
        );
        $readmissionKey = $this->uniqueKey('readmission');
        $readmitted = $service->readmission(
            $first['check_in_id'],
            'Patient returned to reception.',
            $fixture['doctor_id'],
            $fixture['schedule_id'],
            $fixture['actor_id'],
            $readmissionKey,
            null
        );
        $replay = $service->readmission(
            $first['check_in_id'],
            'Patient returned to reception.',
            $fixture['doctor_id'],
            $fixture['schedule_id'],
            $fixture['actor_id'],
            $readmissionKey,
            null
        );

        self::assertNotSame($first['id'], $readmitted['id']);
        self::assertSame($readmitted['id'], $replay['id']);
        $reader = $this->target->connect('verify-readmission');
        self::assertSame(
            2,
            $this->scalar($reader, 'SELECT COUNT(*) FROM check_ins WHERE patient_id = :patient', [
                'patient' => $fixture['patient_id'],
            ])
        );
        self::assertSame(
            'skipped',
            $this->stringScalar(
                $reader,
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $first['id']]
            )
        );
        self::assertSame(
            'waiting',
            $this->stringScalar(
                $reader,
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $readmitted['id']]
            )
        );
        self::assertGreaterThan($first['queue_number'], $readmitted['queue_number']);
    }

    public function testEncounterLifecycleAndAuditPersistTogether(): void
    {
        $fixture = $this->createFixture();
        $service = $this->target->createOperationsService($this->connection);
        $scheduledAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))
            ->modify('+2 minutes')
            ->format('Y-m-d H:i:s');

        $appointmentId = $this->insertId(
            $this->fixtures,
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, status, scheduled_at,
                doctor_schedule_id, room_snapshot
            ) VALUES (:patient, :doctor, :specialty, 'confirmed', :scheduled_at,
                :schedule, :room) RETURNING id",
            [
                'patient' => $fixture['patient_id'],
                'doctor' => $fixture['doctor_id'],
                'specialty' => $fixture['specialty_id'],
                'scheduled_at' => $scheduledAt,
                'schedule' => $fixture['schedule_id'],
                'room' => "S{$fixture['doctor_id']}",
            ]
        );

        $checkIn = $service->checkInAppointment(
            $appointmentId,
            $fixture['actor_id'],
            $this->uniqueKey('encounter-check-in'),
            null
        );

        $service->callQueueEntry(
            $checkIn['id'],
            $fixture['actor_id'],
            null
        );

        $encounter = $service->acceptQueueEntry(
            $checkIn['id'],
            $fixture['doctor_id'],
            $fixture['actor_id'],
            $this->uniqueKey('accept-encounter'),
            null
        );
        $this->fixtures->prepare(
            'INSERT INTO medical_records (
                appointment_id, encounter_id, doctor_id, clinical_notes, diagnosis,
                treatment_plan, is_published, record_status, legacy_imported
             ) VALUES (:appointment_id, :encounter_id, :doctor_id, :notes, :diagnosis,
                :plan, FALSE, :record_status, FALSE)'
        )->execute([
            'appointment_id' => $appointmentId,
            'encounter_id' => $encounter['id'],
            'doctor_id' => $fixture['doctor_id'],
            'notes' => 'Synthetic integration note.',
            'diagnosis' => 'Synthetic diagnosis.',
            'plan' => 'Synthetic plan.',
            'record_status' => 'draft',
        ]);
        $completed = $service->completeEncounter(
            $encounter['id'],
            $fixture['doctor_id'],
            $fixture['actor_id'],
            null
        );

        self::assertSame('completed', $completed['status']);
        $reader = $this->target->connect('verify-encounter');
        self::assertSame(
            'completed',
            $this->stringScalar($reader, 'SELECT status FROM encounters WHERE id = :id', [
                'id' => $encounter['id'],
            ])
        );
        self::assertSame(
            'closed',
            $this->stringScalar(
                $reader,
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkIn['check_in_id']]
            )
        );

        self::assertSame(
            'completed',
            $this->stringScalar(
                $reader,
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );

        self::assertSame(
            'confirmed',
            $this->stringScalar(
                $reader,
                'SELECT record_status FROM medical_records WHERE encounter_id = :id',
                ['id' => $encounter['id']]
            )
        );
        self::assertSame(
            1,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs
                 WHERE user_id = :actor AND action = 'complete_encounter' AND entity_id = :encounter",
                ['actor' => $fixture['actor_id'], 'encounter' => $encounter['id']]
            )
        );
    }

    public function testCompleteEncounterAuditFailureRollsBackLifecycleChanges(): void
    {
        $fixture = $this->createFixture();
        $service = $this->target->createOperationsService($this->connection);

        $scheduledAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))
            ->modify('+2 minutes')
            ->format('Y-m-d H:i:s');

        $appointmentId = $this->insertId(
            $this->fixtures,
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, status, scheduled_at,
                doctor_schedule_id, room_snapshot
            ) VALUES (:patient, :doctor, :specialty, 'confirmed', :scheduled_at,
                :schedule, :room) RETURNING id",
            [
                'patient' => $fixture['patient_id'],
                'doctor' => $fixture['doctor_id'],
                'specialty' => $fixture['specialty_id'],
                'scheduled_at' => $scheduledAt,
                'schedule' => $fixture['schedule_id'],
                'room' => "S{$fixture['doctor_id']}",
            ]
        );

        $checkIn = $service->checkInAppointment(
            $appointmentId,
            $fixture['actor_id'],
            $this->uniqueKey('complete-rollback-check-in'),
            null
        );

        $service->callQueueEntry(
            $checkIn['id'],
            $fixture['actor_id'],
            null
        );

        $encounter = $service->acceptQueueEntry(
            $checkIn['id'],
            $fixture['doctor_id'],
            $fixture['actor_id'],
            $this->uniqueKey('complete-rollback-accept'),
            null
        );

        $this->fixtures->prepare(
            'INSERT INTO medical_records (
                appointment_id, encounter_id, doctor_id, clinical_notes, diagnosis,
                treatment_plan, is_published, record_status, legacy_imported
            ) VALUES (:appointment_id, :encounter_id, :doctor_id, :notes, :diagnosis,
                :plan, FALSE, :record_status, FALSE)'
        )->execute([
            'appointment_id' => $appointmentId,
            'encounter_id' => $encounter['id'],
            'doctor_id' => $fixture['doctor_id'],
            'notes' => 'Synthetic rollback note.',
            'diagnosis' => 'Synthetic rollback diagnosis.',
            'plan' => 'Synthetic rollback plan.',
            'record_status' => 'draft',
        ]);

        try {
            $this->connection->execute(
                "SELECT set_config('clinic_txn_test.fail_audit', 'on', false)"
            );
            $service->completeEncounter(
                $encounter['id'],
                $fixture['doctor_id'],
                $fixture['actor_id'],
                null
            );

            self::fail('Audit failure must roll back encounter completion.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLED_BACK,
                $failure->outcome
            );
            self::assertStringContainsString('synthetic audit insert failure', $failure->getMessage());
        } finally {
            $this->resetAuditFailureFlag();
        }

        $reader = $this->target->connect('verify-complete-rollback');

        self::assertSame(
            'in_progress',
            $this->stringScalar(
                $reader,
                'SELECT status FROM encounters WHERE id = :id',
                ['id' => $encounter['id']]
            )
        );

        self::assertSame(
            'active',
            $this->stringScalar(
                $reader,
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkIn['check_in_id']]
            )
        );

        self::assertSame(
            'in_progress',
            $this->stringScalar(
                $reader,
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );

        self::assertSame(
            'draft',
            $this->stringScalar(
                $reader,
                'SELECT record_status FROM medical_records WHERE encounter_id = :id',
                ['id' => $encounter['id']]
            )
        );
        self::assertSame(
            'accepted',
            $this->stringScalar($reader, 'SELECT status FROM queue_entries WHERE id = :id', [
                'id' => $checkIn['id'],
            ])
        );
        self::assertSame(
            0,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs
                 WHERE entity_type = 'Encounter' AND entity_id = :id AND action = 'complete_encounter'",
                ['id' => $encounter['id']]
            )
        );
    }

    public function testAbandonEncounterAuditFailureRollsBackLifecycleChanges(): void
    {
        $fixture = $this->createFixture();
        $service = $this->target->createOperationsService($this->connection);

        $scheduledAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))
            ->modify('+2 minutes')
            ->format('Y-m-d H:i:s');

        $appointmentId = $this->insertId(
            $this->fixtures,
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, status, scheduled_at,
                doctor_schedule_id, room_snapshot
            ) VALUES (:patient, :doctor, :specialty, 'confirmed', :scheduled_at,
                :schedule, :room) RETURNING id",
            [
                'patient' => $fixture['patient_id'],
                'doctor' => $fixture['doctor_id'],
                'specialty' => $fixture['specialty_id'],
                'scheduled_at' => $scheduledAt,
                'schedule' => $fixture['schedule_id'],
                'room' => "S{$fixture['doctor_id']}",
            ]
        );

        $checkIn = $service->checkInAppointment(
            $appointmentId,
            $fixture['actor_id'],
            $this->uniqueKey('abandon-rollback-check-in'),
            null
        );

        $service->callQueueEntry(
            $checkIn['id'],
            $fixture['actor_id'],
            null
        );

        $encounter = $service->acceptQueueEntry(
            $checkIn['id'],
            $fixture['doctor_id'],
            $fixture['actor_id'],
            $this->uniqueKey('abandon-rollback-accept'),
            null
        );

        try {
            $this->connection->execute(
                "SELECT set_config('clinic_txn_test.fail_audit', 'on', false)"
            );
            $service->abandonEncounter(
                $encounter['id'],
                $fixture['doctor_id'],
                $fixture['actor_id'],
                'Synthetic rollback test.',
                null
            );

            self::fail('Audit failure must roll back encounter abandonment.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLED_BACK,
                $failure->outcome
            );
            self::assertStringContainsString('synthetic audit insert failure', $failure->getMessage());
        } finally {
            $this->resetAuditFailureFlag();
        }

        $reader = $this->target->connect('verify-abandon-rollback');

        self::assertSame(
            'in_progress',
            $this->stringScalar(
                $reader,
                'SELECT status FROM encounters WHERE id = :id',
                ['id' => $encounter['id']]
            )
        );

        self::assertSame(
            'active',
            $this->stringScalar(
                $reader,
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkIn['check_in_id']]
            )
        );

        self::assertSame(
            'in_progress',
            $this->stringScalar(
                $reader,
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );
        self::assertSame(
            'accepted',
            $this->stringScalar($reader, 'SELECT status FROM queue_entries WHERE id = :id', [
                'id' => $checkIn['id'],
            ])
        );
        self::assertSame(
            0,
            $this->scalar(
                $reader,
                "SELECT COUNT(*) FROM audit_logs
                 WHERE entity_type = 'Encounter' AND entity_id = :id AND action = 'abandon_encounter'",
                ['id' => $encounter['id']]
            )
        );
    }

    
    public function testLostConnectionAtCommitRequiresOperatorReconciliation(): void
    {
        self::markTestSkipped(
            'A real commit-connection loss cannot be induced deterministically without an operator-approved network fault.'
        );
    }

    public function testLostConnectionAtRollbackRequiresOperatorReconciliation(): void
    {
        self::markTestSkipped(
            'A real rollback-connection loss cannot be induced deterministically without an operator-approved network fault.'
        );
    }

    private function resetAuditFailureFlag(): void
    {
        try {
            $this->connection->execute("SELECT set_config('clinic_txn_test.fail_audit', 'off', false)");
        } catch (Throwable $failure) {
            self::$environmentContaminated = true;
            throw new RuntimeException('Audit fault flag reset failed; synthetic environment is contaminated.', 0, $failure);
        }
    }

    private function createFixture(): array
    {
        $suffix = bin2hex(random_bytes(6));
        $this->fixtureSuffixes[$suffix] = true;
        $actorId = $this->insertId(
            $this->fixtures,
            "INSERT INTO users (email, password_hash, role)
             VALUES (:email, :password, 'admin') RETURNING id",
            ['email' => "txn-actor-{$suffix}@synthetic.invalid", 'password' => 'not-a-login-credential']
        );
        $patientId = $this->insertId(
            $this->fixtures,
            'INSERT INTO patients (user_id, full_name, gender, contact_email)
             VALUES (NULL, :name, :gender, :email) RETURNING id',
            [
                'name' => "Synthetic patient {$suffix}",
                'gender' => 'other',
                'email' => "txn-patient-{$suffix}@synthetic.invalid",
            ]
        );
        $doctor = $this->createDoctor($suffix);
        return [
            'actor_id' => $actorId,
            'patient_id' => $patientId,
            'doctor_id' => $doctor['doctor_id'],
            'specialty_id' => $doctor['specialty_id'],
            'schedule_id' => $doctor['schedule_id'],
        ];
    }

    private function createDoctor(?string $suffix = null): array
    {
        $suffix ??= bin2hex(random_bytes(6));
        $this->fixtureSuffixes[$suffix] = true;
        $userId = $this->insertId(
            $this->fixtures,
            "INSERT INTO users (email, password_hash, role)
             VALUES (:email, :password, 'doctor') RETURNING id",
            ['email' => "txn-doctor-{$suffix}@synthetic.invalid", 'password' => 'not-a-login-credential']
        );
        $specialtyId = $this->insertId(
            $this->fixtures,
            'INSERT INTO specialties (name, slug) VALUES (:name, :slug) RETURNING id',
            ['name' => "Synthetic specialty {$suffix}", 'slug' => "txn-{$suffix}"]
        );
        $doctorId = $this->insertId(
            $this->fixtures,
            "INSERT INTO doctors (user_id, primary_specialty_id, employment_status)
             VALUES (:user_id, :specialty_id, 'active') RETURNING id",
            ['user_id' => $userId, 'specialty_id' => $specialtyId]
        );
        $dayOfWeek = (int)(new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('w');
        $scheduleId = $this->insertId(
            $this->fixtures,
            "INSERT INTO doctor_schedules (
                doctor_id, day_of_week, shift, start_time, end_time, room, is_active, status
             ) VALUES (:doctor_id, :day, 'morning', '00:00:00', '23:59:59',
                :room, TRUE, 'approved') RETURNING id",
            ['doctor_id' => $doctorId, 'day' => $dayOfWeek, 'room' => "S{$doctorId}"]
        );

        return [
            'doctor_id' => $doctorId,
            'schedule_id' => $scheduleId,
            'specialty_id' => $specialtyId,
        ];
    }

    private function walkInPayload(array $fixture): array
    {
        return [
            'patient_id' => $fixture['patient_id'],
            'doctor_id' => $fixture['doctor_id'],
            'doctor_schedule_id' => $fixture['schedule_id'],
        ];
    }

    private function walkInArguments(array $fixture, string $key): array
    {
        return $this->walkInPayload($fixture) + [
            'actor_id' => $fixture['actor_id'],
            'key' => $key,
        ];
    }

    private function runConcurrently(array $first, array $second): array
    {
        $processes = [];
        $dispatched = false;
        $primaryFailure = null;
        $workerEnvironment = [];
        foreach ([
            'CLINIC_TXN_TEST_ENABLE',
            'CLINIC_TXN_TEST_TARGET_FILE',
            'CLINIC_TXN_TEST_DB_USERNAME',
            'CLINIC_TXN_TEST_DB_PASSWORD',
        ] as $name) {
            $value = getenv($name);
            if (!is_string($value) || $value === '') {
                throw new RuntimeException($name . ' is required for the integration worker.');
            }
            $workerEnvironment[$name] = $value;
        }
        $systemRoot = getenv('SystemRoot');
        if (is_string($systemRoot) && $systemRoot !== '') {
            $workerEnvironment['SystemRoot'] = $systemRoot;
        }
        try {
            foreach ([$first, $second] as $request) {
                $pipes = [];
                $process = proc_open(
                    [PHP_BINARY, $this->workerPath],
                    [
                        0 => ['pipe', 'r'],
                        1 => ['pipe', 'w'],
                        2 => ['pipe', 'w'],
                    ],
                    $pipes,
                    dirname(__DIR__, 3),
                    $workerEnvironment
                );
                if (!is_resource($process)) {
                    throw new RuntimeException('Could not start synthetic integration worker.');
                }
                $processes[] = ['process' => $process, 'pipes' => $pipes];
                foreach ([1, 2] as $pipeIndex) {
                    stream_set_blocking($pipes[$pipeIndex], true);
                    stream_set_timeout($pipes[$pipeIndex], 15);
                }
                $input = json_encode($request, JSON_THROW_ON_ERROR) . "\n";
                if (fwrite($pipes[0], $input) !== strlen($input) || !fflush($pipes[0])) {
                    throw new RuntimeException('Could not send the complete integration worker request.');
                }
            }

            foreach ($processes as $worker) {
                $ready = fgets($worker['pipes'][1]);
                $meta = stream_get_meta_data($worker['pipes'][1]);
                if ($ready !== "READY\n" || ($meta['timed_out'] ?? false)) {
                    throw new RuntimeException('Concurrent integration worker failed its startup barrier.');
                }
            }
            foreach ($processes as $worker) {
                $dispatched = true;
                if (fwrite($worker['pipes'][0], "GO\n") !== 3 || !fflush($worker['pipes'][0])) {
                    throw new RuntimeException('Concurrent worker dispatch outcome is unknown. Stop and reconcile the synthetic target.');
                }
                fclose($worker['pipes'][0]);
            }

            $results = [];
            foreach ($processes as $worker) {
                $line = fgets($worker['pipes'][1]);
                $meta = stream_get_meta_data($worker['pipes'][1]);
                if (!is_string($line) || ($meta['timed_out'] ?? false)) {
                    throw new RuntimeException(
                        'Concurrent worker result unavailable; transaction outcome is unknown. Stop and reconcile the synthetic target.'
                    );
                }
                try {
                    $result = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new RuntimeException(
                        'Concurrent worker result is unreadable; transaction outcome is unknown. Stop and reconcile the synthetic target.',
                        0,
                        $exception
                    );
                }
                if (!is_array($result) || !isset($result['status'])) {
                    throw new RuntimeException(
                        'Concurrent worker returned an invalid result; transaction outcome is unknown. Stop and reconcile the synthetic target.'
                    );
                }
                self::assertKnownWorkerOutcome($result);
                $results[] = $result;
            }

            return $results;
        } catch (Throwable $failure) {
            $primaryFailure = $failure;
            if ($dispatched) {
                self::$environmentContaminated = true;
            }
            throw $failure;
        } finally {
            $cleanupFailures = [];
            $firstCleanupFailure = null;
            foreach ($processes as $worker) {
                try {
                    $status = proc_get_status($worker['process']);
                    if ($status['running'] && !proc_terminate($worker['process'])) {
                        throw new RuntimeException('Could not terminate an integration worker.');
                    }
                } catch (Throwable $failure) {
                    $firstCleanupFailure ??= $failure;
                    $cleanupFailures[] = $failure->getMessage();
                }
                foreach ($worker['pipes'] as $pipe) {
                    try {
                        if (is_resource($pipe) && !fclose($pipe)) {
                            throw new RuntimeException('Could not close an integration worker pipe.');
                        }
                    } catch (Throwable $failure) {
                        $firstCleanupFailure ??= $failure;
                        $cleanupFailures[] = $failure->getMessage();
                    }
                }
                try {
                    proc_close($worker['process']);
                } catch (Throwable $failure) {
                    $firstCleanupFailure ??= $failure;
                    $cleanupFailures[] = $failure->getMessage();
                }
            }
            if ($cleanupFailures !== []) {
                self::$environmentContaminated = true;
                throw new RuntimeException(
                    'Integration worker cleanup failed; synthetic environment is contaminated: '
                        . implode('; ', $cleanupFailures),
                    0,
                    $primaryFailure ?? $firstCleanupFailure
                );
            }
        }
    }

    private static function assertEnvironmentUsable(): void
    {
        if (self::$environmentContaminated) {
            throw new RuntimeException('Synthetic transaction environment is contaminated; operator reconciliation is required.');
        }
    }

    private static function assertKnownWorkerOutcome(array $result): void
    {
        $knownOutcome = ($result['status'] === 'ok'
            && ($result['outcome'] ?? null) === ClinicTransactionOutcomeException::COMMITTED)
            || ($result['status'] === 'error'
                && in_array($result['outcome'] ?? null, [
                    ClinicTransactionOutcomeException::ROLLED_BACK,
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                ], true));
        if (!$knownOutcome) {
            throw new RuntimeException(
                'Concurrent worker transaction outcome is unknown. Stop and reconcile the synthetic target.'
            );
        }
    }

    private function statuses(array $results): array
    {
        $statuses = array_column($results, 'status');
        sort($statuses);

        return $statuses;
    }

    private function insertId(PDO $connection, string $sql, array $parameters): int
    {
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);
        $id = $statement->fetchColumn();
        if (!is_string($id) && !is_int($id)) {
            throw new RuntimeException('Synthetic fixture insert did not return an ID.');
        }

        return (int)$id;
    }

    private function scalar(PDO $connection, string $sql, array $parameters): int
    {
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);

        return (int)$statement->fetchColumn();
    }

    private function stringScalar(PDO $connection, string $sql, array $parameters): string
    {
        $statement = $connection->prepare($sql);
        $statement->execute($parameters);
        $result = $statement->fetchColumn();
        if (!is_string($result)) {
            throw new RuntimeException('Synthetic integration query returned no string value.');
        }

        return $result;
    }

    private function uniqueKey(string $prefix): string
    {
        return $prefix . '-' . bin2hex(random_bytes(10));
    }
}
