<?php

declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use App\Service\QueueService;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class QueueClaimPostgresIntegrationTest extends TestCase
{
    private $connection;

    protected function setUp(): void
    {
        parent::setUp();

        if (!defined('QUEUE_CLAIM_APPROVED_DATABASE')) {
            throw new RuntimeException('Pre-bootstrap database guard is missing.');
        }

        $this->connection = ConnectionManager::get('default');

        $database = $this->connection
            ->execute('SELECT current_database() AS database_name')
            ->fetch('assoc');

        if (
            !is_array($database)
            || ($database['database_name'] ?? null) !== QUEUE_CLAIM_APPROVED_DATABASE
        ) {
            throw new RuntimeException(
                'Connected PostgreSQL database does not match the approved synthetic database.'
            );
        }

        $tables = $this->connection->execute(
            "SELECT
                to_regclass('public.queued_jobs') IS NOT NULL AS jobs_exists,
                to_regclass('public.queued_job_attempts') IS NOT NULL AS attempts_exists"
        )->fetch('assoc');

        if (
            !is_array($tables)
            || !in_array($tables['jobs_exists'] ?? null, [true, 't', 1, '1'], true)
            || !in_array($tables['attempts_exists'] ?? null, [true, 't', 1, '1'], true)
        ) {
            throw new RuntimeException(
                'Required queue tables are missing from the synthetic database.'
            );
        }
    }

    public function testClaimCreatesRunningJobAndLinkedAttempt(): void
    {
        $suffix = bin2hex(random_bytes(12));
        $queue = 'queue_claim_' . $suffix;
        $dedupeKey = 'queue-claim-success-' . $suffix;
        $jobId = null;

        try {
            $jobId = $this->insertQueuedJob($queue, $dedupeKey);

            $claimed = $this->invokeClaimNext($queue);

            self::assertIsArray($claimed);
            self::assertSame($jobId, (int)$claimed['id']);
            self::assertSame('running', $claimed['status']);
            self::assertSame(1, (int)$claimed['attempts']);
            self::assertNotEmpty($claimed['locked_at']);
            self::assertNotEmpty($claimed['lease_until']);
            self::assertMatchesRegularExpression(
                '/\A[a-f0-9]{48}\z/',
                (string)$claimed['lock_token']
            );

            $attempts = $this->connection->execute(
                'SELECT id, job_id, attempt_number, record_type, outcome
                 FROM public.queued_job_attempts
                 WHERE job_id = :job_id',
                ['job_id' => $jobId]
            )->fetchAll('assoc');

            self::assertCount(1, $attempts);

            $attempt = $attempts[0];

            self::assertSame($jobId, (int)$attempt['job_id']);
            self::assertSame(1, (int)$attempt['attempt_number']);
            self::assertSame('delivery', $attempt['record_type']);
            self::assertSame('started', $attempt['outcome']);
            self::assertSame((int)$attempt['id'], (int)$claimed['active_attempt_id']);
            $persistedJob = $this->connection->execute(
                'SELECT active_attempt_id
                FROM public.queued_jobs
                WHERE id = :id',
                ['id' => $jobId]
            )->fetch('assoc');

            self::assertIsArray($persistedJob);
            self::assertSame(
                (int)$attempt['id'],
                (int)$persistedJob['active_attempt_id'],
                'The active attempt reference must be persisted in queued_jobs.'
            );
        } finally {
            if ($jobId !== null) {
                $this->deleteFixture($jobId);
            }
        }
    }

    public function testClaimRollsBackJobUpdateWhenAttemptInsertFails(): void
    {
        $suffix = bin2hex(random_bytes(12));
        $queue = 'queue_claim_' . $suffix;
        $dedupeKey = 'queue-claim-rollback-' . $suffix;
        $functionName = 'queue_claim_fail_' . $suffix;
        $triggerName = 'queue_claim_trigger_' . $suffix;
        $jobId = null;
        $triggerCreated = false;
        $functionCreated = false;
        $verifier = null;
        $primaryFailure = null;
        $cleanupFailures = [];

        try {
            $jobId = $this->insertQueuedJob($queue, $dedupeKey);

            $function = sprintf('public.%s', $functionName);
            $trigger = sprintf('public.%s', $triggerName);

            $this->connection->execute(
                "CREATE FUNCTION {$function}()
                RETURNS trigger
                LANGUAGE plpgsql
                AS \$body\$
                BEGIN
                    IF EXISTS (
                        SELECT 1
                        FROM public.queued_jobs AS job
                        WHERE job.id = NEW.job_id
                        AND job.dedupe_key = '{$dedupeKey}'
                    ) THEN
                        RAISE EXCEPTION 'QUEUE_CLAIM_ATTEMPT_INSERT_FORCED';
                    END IF;

                    RETURN NEW;
                END;
                \$body\$"
            );
            $functionCreated = true;

            $this->connection->execute(
                "CREATE TRIGGER {$trigger}
                BEFORE INSERT ON public.queued_job_attempts
                FOR EACH ROW
                EXECUTE FUNCTION {$function}()"
            );
            $triggerCreated = true;

            $failure = null;

            try {
                $this->invokeClaimNext($queue);
            } catch (Throwable $exception) {
                $failure = $exception;
            }

            self::assertNotNull(
                $failure,
                'Expected the attempt insert trigger to abort the claim transaction.'
            );

            $errorText = '';
            for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
                $errorText .= "\n" . $current->getMessage();
            }

            self::assertStringContainsString(
                'QUEUE_CLAIM_ATTEMPT_INSERT_FORCED',
                $errorText,
                'The claim failed for an unexpected reason.'
            );

            $verifier = new Connection($this->connection->config());

            $originalBackend = $this->connection
                ->execute('SELECT pg_backend_pid() AS backend_pid')
                ->fetch('assoc');

            $verifierBackend = $verifier
                ->execute('SELECT pg_backend_pid() AS backend_pid')
                ->fetch('assoc');

            self::assertIsArray($originalBackend);
            self::assertIsArray($verifierBackend);

            self::assertNotSame(
                (int)$originalBackend['backend_pid'],
                (int)$verifierBackend['backend_pid'],
                'Verifier must use an independent PostgreSQL backend connection.'
            );

            $verifierDatabase = $verifier
                ->execute('SELECT current_database() AS database_name')
                ->fetch('assoc');

            self::assertIsArray($verifierDatabase);
            self::assertSame(
                QUEUE_CLAIM_APPROVED_DATABASE,
                $verifierDatabase['database_name'] ?? null,
                'Verifier connection reached an unexpected database.'
            );

            $job = $verifier->execute(
                'SELECT status, attempts, locked_at, lease_until, lock_token, active_attempt_id
                FROM public.queued_jobs
                WHERE id = :id',
                ['id' => $jobId]
            )->fetch('assoc');

            self::assertIsArray($job);
            self::assertSame('queued', $job['status']);
            self::assertSame(0, (int)$job['attempts']);
            self::assertNull($job['locked_at']);
            self::assertNull($job['lease_until']);
            self::assertNull($job['lock_token']);
            self::assertNull($job['active_attempt_id']);

            $attemptCount = $verifier->execute(
                'SELECT COUNT(*) AS attempt_count
                FROM public.queued_job_attempts
                WHERE job_id = :id',
                ['id' => $jobId]
            )->fetch('assoc');

            self::assertIsArray($attemptCount);
            self::assertSame(0, (int)$attemptCount['attempt_count']);
        } catch (Throwable $exception) {
            $primaryFailure = $exception;
        }

        // Cleanup is best-effort: attempt every operation and retain every failure.
        if ($verifier !== null) {
            try {
                $verifier->getDriver()->disconnect();
            } catch (Throwable $exception) {
                $cleanupFailures[] = 'Verifier disconnect: ' . $exception->getMessage();
            }
        }

        if ($triggerCreated) {
            try {
                $this->connection->execute(
                    "DROP TRIGGER IF EXISTS {$triggerName}
                    ON public.queued_job_attempts"
                );
            } catch (Throwable $exception) {
                $cleanupFailures[] = 'Drop trigger: ' . $exception->getMessage();
            }
        }

        if ($functionCreated) {
            try {
                $this->connection->execute(
                    "DROP FUNCTION IF EXISTS public.{$functionName}()"
                );
            } catch (Throwable $exception) {
                $cleanupFailures[] = 'Drop function: ' . $exception->getMessage();
            }
        }

        if ($jobId !== null) {
            try {
                $this->deleteFixture($jobId);
            } catch (Throwable $exception) {
                $cleanupFailures[] = 'Delete fixture: ' . $exception->getMessage();
            }
        }

        if ($primaryFailure !== null && $cleanupFailures !== []) {
            throw new RuntimeException(
                "Test failure: {$primaryFailure->getMessage()}\nCleanup failures:\n"
                . implode("\n", $cleanupFailures),
                0,
                $primaryFailure
            );
        }

        if ($primaryFailure !== null) {
            throw $primaryFailure;
        }

        if ($cleanupFailures !== []) {
            throw new RuntimeException(
                "Test passed its assertions, but cleanup failed:\n"
                . implode("\n", $cleanupFailures)
            );
        }
    }

    private function insertQueuedJob(string $queue, string $dedupeKey): int
    {
        $row = $this->connection->execute(
            "INSERT INTO public.queued_jobs (
                queue,
                job_type,
                payload,
                status,
                attempts,
                max_attempts,
                priority,
                available_at,
                dedupe_key
            ) VALUES (
                :queue,
                'queue-claim-integration-test',
                CAST(:payload AS jsonb),
                'queued',
                0,
                3,
                100,
                NOW() - INTERVAL '1 minute',
                :dedupe_key
            )
            RETURNING id",
            [
                'queue' => $queue,
                'payload' => '{}',
                'dedupe_key' => $dedupeKey,
            ]
        )->fetch('assoc');

        if (!is_array($row) || !isset($row['id'])) {
            throw new RuntimeException('Could not create queue claim fixture.');
        }

        return (int)$row['id'];
    }

    private function invokeClaimNext(string $queue): ?array
    {
        $service = new QueueService($this->connection);

        $method = new ReflectionMethod(QueueService::class, 'claimNext');

        return $method->invoke($service, $queue);
    }

    private function deleteFixture(int $jobId): void
    {
        // Remove the active-attempt reference before deleting attempt rows.
        $this->connection->execute(
            'UPDATE public.queued_jobs
            SET active_attempt_id = NULL
            WHERE id = :id',
            ['id' => $jobId]
        );

        $this->connection->execute(
            'DELETE FROM public.queued_job_attempts WHERE job_id = :id',
            ['id' => $jobId]
        );

        $this->connection->execute(
            'DELETE FROM public.queued_jobs WHERE id = :id',
            ['id' => $jobId]
        );
    }
}