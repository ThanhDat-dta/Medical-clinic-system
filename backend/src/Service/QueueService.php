<?php
declare(strict_types=1);

namespace App\Service;

use App\Integration\Email\SmtpEmailProvider;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

class QueueService
{
    use LocatorAwareTrait;

    public function ensureSchema(): void
    {
        $connection = ConnectionManager::get('default');

        $connection->execute(
            "
            CREATE TABLE IF NOT EXISTS queued_jobs (
                id SERIAL PRIMARY KEY,
                queue VARCHAR(50) NOT NULL DEFAULT 'default',
                job_type VARCHAR(100) NOT NULL,
                payload JSONB NOT NULL DEFAULT '{}',
                status VARCHAR(20) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'completed', 'failed')),
                attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 3,
                priority INTEGER NOT NULL DEFAULT 100,
                available_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                started_at TIMESTAMPTZ NULL,
                completed_at TIMESTAMPTZ NULL,
                failed_at TIMESTAMPTZ NULL,
                last_error TEXT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );
            "
        );

        $connection->execute(
            "CREATE INDEX IF NOT EXISTS idx_queued_jobs_queue_status_available
             ON queued_jobs(queue, status, available_at);"
        );
        $connection->execute(
            "CREATE INDEX IF NOT EXISTS idx_queued_jobs_priority_created_at
             ON queued_jobs(priority DESC, created_at ASC);"
        );
    }

    public function enqueue(string $jobType, array $payload = [], array $options = []): array
    {
        $this->ensureSchema();

        $table = $this->getTableLocator()->get('QueuedJobs');
        $status = $table->newEntity([
            'queue' => $options['queue'] ?? 'default',
            'job_type' => $jobType,
            'payload' => $payload,
            'status' => 'queued',
            'attempts' => 0,
            'max_attempts' => (int)($options['max_attempts'] ?? 3),
            'priority' => (int)($options['priority'] ?? 100),
            'available_at' => $options['available_at'] ?? FrozenTime::now(),
        ]);

        if (!$table->save($status)) {
            throw new RuntimeException('Không thể tạo job trong queue.');
        }

        return $status->toArray();
    }

    public function enqueueVerificationEmail(string $email, string $token): bool
    {
        $job = $this->enqueue('email_verification', [
            'email' => $email,
            'token' => $token,
        ], [
            'queue' => 'default',
            'priority' => 200,
            'max_attempts' => 3,
        ]);

        return !empty($job['id']);
    }

    public function enqueueAppointmentEmail(string $jobType, string $email, array $appointment): bool
    {
        $job = $this->enqueue($jobType, [
            'email' => $email,
            'appointment' => $appointment,
        ], [
            'queue' => 'default',
            'priority' => 150,
            'max_attempts' => 3,
        ]);

        return !empty($job['id']);
    }

    public function processNext(string $queue = 'default', int $limit = 10): int
    {
        $this->ensureSchema();

        $table = $this->getTableLocator()->get('QueuedJobs');
        $connection = $table->getConnection();
        $claimedIds = $connection->transactional(function () use ($connection, $queue, $limit): array {
            $rows = $connection->execute(
                "UPDATE queued_jobs
                 SET status = 'running', started_at = NOW(), updated_at = NOW()
                 WHERE id IN (
                     SELECT id
                     FROM queued_jobs
                     WHERE queue = :queue
                       AND status = 'queued'
                       AND available_at <= NOW()
                     ORDER BY priority DESC, created_at ASC
                     FOR UPDATE SKIP LOCKED
                     LIMIT :job_limit
                 )
                 RETURNING id",
                ['queue' => $queue, 'job_limit' => max(1, $limit)]
            )->fetchAll('assoc');

            return array_map(static fn(array $row): int => (int)$row['id'], $rows);
        });

        $processed = 0;
        $firstFailure = null;
        foreach ($claimedIds as $jobId) {
            try {
                $this->processJob($table->get($jobId));
            } catch (\Throwable $e) {
                $firstFailure ??= $e;
            }
            $processed++;
        }

        if ($firstFailure) {
            throw $firstFailure;
        }

        return $processed;
    }

    private function processJob($job): void
    {
        $table = $this->getTableLocator()->get('QueuedJobs');

        try {
            $handler = $this->resolveJobHandler($job->job_type);
            $handler($job->payload ?? []);

            $table->patchEntity($job, [
                'status' => 'completed',
                'completed_at' => FrozenTime::now(),
                'last_error' => null,
                'updated_at' => FrozenTime::now(),
            ]);
            $table->saveOrFail($job);
        } catch (\Throwable $e) {
            $nextAttempts = (int)$job->attempts + 1;
            $shouldRetry = $nextAttempts < (int)$job->max_attempts;

            $table->patchEntity($job, [
                'attempts' => $nextAttempts,
                'status' => $shouldRetry ? 'queued' : 'failed',
                'available_at' => $shouldRetry ? FrozenTime::now()->addMinutes(min(5, 2 ** $nextAttempts)) : FrozenTime::now(),
                'failed_at' => $shouldRetry ? null : FrozenTime::now(),
                'last_error' => $e->getMessage(),
                'updated_at' => FrozenTime::now(),
            ]);
            $table->saveOrFail($job);

            throw $e;
        }
    }

    private function resolveJobHandler(string $jobType): callable
    {
        return match ($jobType) {
            'email_verification' => function (array $payload): void {
                $email = (string)($payload['email'] ?? '');
                $token = (string)($payload['token'] ?? '');

                if ($email === '' || $token === '') {
                    throw new RuntimeException('Payload email_verification không hợp lệ.');
                }

                $provider = new SmtpEmailProvider();
                $sent = $provider->sendVerificationEmail($email, $token);
                if (!$sent) {
                    throw new RuntimeException('Gửi email xác thực thất bại.');
                }
            },
            'email_appointment_confirmation' => function (array $payload): void {
                $email = (string)($payload['email'] ?? '');
                $appointment = (array)($payload['appointment'] ?? []);

                if ($email === '') {
                    throw new RuntimeException('Payload email_appointment_confirmation không hợp lệ.');
                }

                $provider = new SmtpEmailProvider();
                $sent = $provider->sendAppointmentConfirmation($email, $appointment);
                if (!$sent) {
                    throw new RuntimeException('Gửi email xác nhận lịch khám thất bại.');
                }
            },
            'email_appointment_reminder' => function (array $payload): void {
                $email = (string)($payload['email'] ?? '');
                $appointment = (array)($payload['appointment'] ?? []);

                if ($email === '') {
                    throw new RuntimeException('Payload email_appointment_reminder không hợp lệ.');
                }

                $provider = new SmtpEmailProvider();
                $sent = $provider->sendAppointmentReminder($email, $appointment);
                if (!$sent) {
                    throw new RuntimeException('Gửi email nhắc lịch khám thất bại.');
                }
            },
            'email_appointment_cancellation' => function (array $payload): void {
                $email = (string)($payload['email'] ?? '');
                $appointment = (array)($payload['appointment'] ?? []);

                if ($email === '') {
                    throw new RuntimeException('Payload email_appointment_cancellation không hợp lệ.');
                }

                $provider = new SmtpEmailProvider();
                if (!$provider->sendAppointmentCancellation($email, $appointment)) {
                    throw new RuntimeException('Gửi email hủy lịch khám thất bại.');
                }
            },
            'email_result_ready' => function (array $payload): void {
                $email = (string)($payload['email'] ?? '');
                $appointment = (array)($payload['appointment'] ?? []);

                if ($email === '') {
                    throw new RuntimeException('Payload email_result_ready không hợp lệ.');
                }

                $provider = new SmtpEmailProvider();
                if (!$provider->sendResultReadyNotice($email, $appointment)) {
                    throw new RuntimeException('Gửi email báo kết quả khám thất bại.');
                }
            },
            default => throw new RuntimeException(sprintf('Job type không được hỗ trợ: %s', $jobType)),
        };
    }
}
