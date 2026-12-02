<?php
declare(strict_types=1);

namespace App\Service;

use App\Integration\Email\SmtpEmailProvider;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeInterface;
use RuntimeException;

class QueueService
{
    use LocatorAwareTrait;

    private const APPOINTMENT_EMAIL_TYPES = [
        'email_appointment_confirmation',
        'email_appointment_cancellation',
        'email_appointment_rescheduled',
        'email_appointment_reminder',
    ];

    public function enqueue(string $jobType, array $payload = [], array $options = []): array
    {

        $dedupeKey = $options['dedupe_key'] ?? null;
        if ($dedupeKey !== null && (!is_string($dedupeKey) || $dedupeKey === '')) {
            throw new RuntimeException('Dedupe key phải là chuỗi không rỗng hoặc null.');
        }

        $availableAt = $options['available_at'] ?? FrozenTime::now();
        if ($availableAt instanceof DateTimeInterface) {
            $availableAt = $availableAt->format('Y-m-d H:i:s.uP');
        }
        $connection = ConnectionManager::get('default');
        $row = $connection->execute(
            "INSERT INTO queued_jobs (
                queue, job_type, payload, status, attempts, max_attempts, priority,
                available_at, dedupe_key
            ) VALUES (
                :queue, :job_type, CAST(:payload AS JSONB), 'queued', 0, :max_attempts,
                :priority, :available_at, :dedupe_key
            )
            ON CONFLICT (dedupe_key) WHERE dedupe_key IS NOT NULL
            DO NOTHING
            RETURNING id",
            [
                'queue' => $options['queue'] ?? 'default',
                'job_type' => $jobType,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'max_attempts' => max(1, (int)($options['max_attempts'] ?? 3)),
                'priority' => (int)($options['priority'] ?? 100),
                'available_at' => $availableAt,
                'dedupe_key' => $dedupeKey,
            ]
        )->fetch('assoc');

        if (!$row && $dedupeKey !== null) {
            $row = $connection->execute(
                'SELECT id FROM queued_jobs WHERE dedupe_key = :dedupe_key',
                ['dedupe_key' => $dedupeKey]
            )->fetch('assoc');
        }
        if (!$row) {
            throw new RuntimeException('Không thể tạo hoặc tìm lại job trong queue.');
        }

        return ['id' => (int)$row['id'], 'dedupe_key' => $dedupeKey];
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

    public function enqueueAppointmentEmail(
        string $jobType,
        string $email,
        array $appointment,
        string $dedupeKey
    ): bool {
        $job = $this->enqueue($jobType, [
            'email' => $email,
            'appointment' => $appointment,
            'notification_version' => (int)$appointment['notification_version'],
        ], [
            'queue' => 'default',
            'priority' => 150,
            'max_attempts' => 3,
            'dedupe_key' => $dedupeKey,
        ]);

        return !empty($job['id']);
    }

    public function supersedePendingAppointmentEmails(int $appointmentId, int $currentVersion): void
    {
        ConnectionManager::get('default')->execute(
            "UPDATE queued_jobs
             SET status = 'superseded',
                 last_error = :reason,
                 updated_at = NOW()
             WHERE status IN ('queued', 'retry_wait')
               AND job_type IN (
                   'email_appointment_confirmation',
                   'email_appointment_rescheduled',
                   'email_appointment_reminder'
               )
               AND payload->'appointment'->>'id' = :appointment_id
               AND COALESCE(payload->>'notification_version', '-1') <> :current_version",
            [
                'reason' => sprintf('Superseded by appointment version %d before delivery.', $currentVersion),
                'appointment_id' => (string)$appointmentId,
                'current_version' => (string)$currentVersion,
            ]
        );
    }

    public function processNext(string $queue = 'default', int $limit = 10): int
    {
        $this->recoverExpiredJobs($queue);

        $processed = 0;
        $limit = max(1, $limit);
        while ($processed < $limit) {
            $job = $this->claimNext($queue);
            if ($job === null) {
                break;
            }

            $this->processClaimedJob($job);
            $processed++;
        }

        return $processed;
    }

    public function recoverExpiredJobs(?string $queue = null): int
    {
        $whereQueue = $queue === null ? '' : 'AND queue = :queue';
        $params = $queue === null ? [] : ['queue' => $queue];
        $statement = ConnectionManager::get('default')->execute(
            "WITH expired AS (
                SELECT id, active_attempt_id, job_type, attempts, max_attempts
                FROM queued_jobs
                WHERE status = 'running'
                  AND lease_until IS NOT NULL
                  AND lease_until <= NOW()
                  {$whereQueue}
                FOR UPDATE SKIP LOCKED
            ),
            updated AS (
                UPDATE queued_jobs job
                SET status = CASE
                        WHEN left(expired.job_type, 6) = 'email_' THEN 'delivery_unknown'
                        WHEN expired.attempts >= expired.max_attempts THEN 'failed'
                        ELSE 'retry_wait'
                    END,
                    available_at = CASE
                        WHEN left(expired.job_type, 6) = 'email_'
                          OR expired.attempts >= expired.max_attempts THEN job.available_at
                        ELSE NOW() + make_interval(secs => LEAST(300, CAST(POWER(2, LEAST(expired.attempts, 8)) AS INTEGER)))
                    END,
                    failed_at = CASE
                        WHEN left(expired.job_type, 6) <> 'email_'
                         AND expired.attempts >= expired.max_attempts THEN NOW()
                        ELSE NULL
                    END,
                    last_error = CASE
                        WHEN left(expired.job_type, 6) = 'email_'
                            THEN 'Worker lease expired during external email delivery; outcome requires manual reconciliation.'
                        ELSE CONCAT_WS(E'\\n', NULLIF(job.last_error, ''), 'Worker lease expired; non-email job recovered.')
                    END,
                    locked_at = NULL,
                    lease_until = NULL,
                    lock_token = NULL,
                    updated_at = NOW()
                FROM expired
                WHERE job.id = expired.id
                RETURNING job.id, job.active_attempt_id, job.status
            ),
            history AS (
                UPDATE queued_job_attempts attempt
                SET outcome = CASE WHEN attempt.outcome = 'accepted' THEN 'accepted' ELSE 'unknown' END,
                    result_reason = CASE
                        WHEN attempt.outcome = 'accepted'
                            THEN 'Worker lease expired after SMTP acceptance was recorded; manual reconciliation is required.'
                        WHEN updated.status = 'delivery_unknown'
                            THEN 'Worker lease expired during external email delivery; acceptance may have occurred.'
                        ELSE 'Worker lease expired before job completion; side-effect outcome may be unknown.'
                    END,
                    finished_at = COALESCE(attempt.finished_at, NOW())
                FROM updated
                WHERE attempt.id = updated.active_attempt_id
                  AND attempt.outcome IN ('started', 'sending', 'accepted')
                RETURNING attempt.id
            )
            SELECT COUNT(*) AS recovered FROM updated",
            $params
        );

        $recovered = (int)$statement->fetch('assoc')['recovered'];
        if ($recovered > 0) {
            Log::warning(sprintf('Recovered %d expired queue job lease(s).', $recovered));
        }

        return $recovered;
    }

    private function claimNext(string $queue): ?array
    {
        $connection = ConnectionManager::get('default');
        return $connection->transactional(function () use ($connection, $queue): ?array {
            $row = $connection->execute(
                "SELECT id
                 FROM queued_jobs
                 WHERE queue = :queue
                   AND status IN ('queued', 'retry_wait')
                   AND available_at <= NOW()
                 ORDER BY priority DESC, created_at ASC
                 FOR UPDATE SKIP LOCKED
                 LIMIT 1",
                ['queue' => $queue]
            )->fetch('assoc');

            if (!$row) {
                return null;
            }

            $timeoutSeconds = max(1, (int)Configure::read('Queue.defaultTimeoutSeconds', 60));
            $leaseSeconds = max(
                $timeoutSeconds + 10,
                (int)Configure::read('Queue.defaultLeaseSeconds', 90)
            );
            $token = bin2hex(random_bytes(24));
            $job = $connection->execute(
                "UPDATE queued_jobs
                 SET status = 'running',
                     attempts = attempts + 1,
                     started_at = NOW(),
                     locked_at = NOW(),
                     lease_until = NOW() + make_interval(secs => :lease_seconds),
                     lock_token = :lock_token,
                     updated_at = NOW()
                 WHERE id = :id
                   AND status IN ('queued', 'retry_wait')
                 RETURNING *",
                [
                    'lease_seconds' => $leaseSeconds,
                    'lock_token' => $token,
                    'id' => (int)$row['id'],
                ]
            )->fetch('assoc');

            if ($job) {
                $eventId = (string)($job['dedupe_key'] ?? ('queued-job:' . $job['id']));
                $attempt = $connection->execute(
                    "INSERT INTO queued_job_attempts (
                        job_id, event_id, dedupe_key, attempt_number, record_type, outcome, worker_id
                    ) VALUES (
                        :job_id, :event_id, :dedupe_key, :attempt_number, 'delivery', 'started', :worker_id
                    ) RETURNING id",
                    [
                        'job_id' => (int)$job['id'],
                        'event_id' => $eventId,
                        'dedupe_key' => $job['dedupe_key'],
                        'attempt_number' => (int)$job['attempts'],
                        'worker_id' => $this->workerId(),
                    ]
                )->fetch('assoc');
                $job['active_attempt_id'] = (int)$attempt['id'];
                $connection->execute(
                    'UPDATE queued_jobs SET active_attempt_id = :attempt_id WHERE id = :job_id',
                    ['attempt_id' => (int)$attempt['id'], 'job_id' => (int)$job['id']]
                );
            }

            return $job ?: null;
        });
    }

    private function processClaimedJob(array $job): void
    {
        try {
            if (in_array((string)$job['job_type'], self::APPOINTMENT_EMAIL_TYPES, true)) {
                $this->deliverAppointmentEmail($job);
                return;
            }

            if (str_starts_with((string)$job['job_type'], 'email_')) {
                if (!$this->markAttemptSending($job)) {
                    return;
                }
            }
            $handler = $this->resolveJobHandler((string)$job['job_type']);
            $handler($this->decodePayload($job['payload'] ?? []));
            if (str_starts_with((string)$job['job_type'], 'email_')) {
                $this->recordAttemptOutcome((int)$job['active_attempt_id'], 'accepted', [], null, null);
                $this->markCompleted($job);
                return;
            }
            $this->markCompleted($job, 'completed');
        } catch (ClinicTransactionOutcomeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->recordFailure($job, $e);
        }
    }

    private function deliverAppointmentEmail(array $job): void
    {
        $connection = ConnectionManager::get('default');

        // Giai đoạn 1: Kiểm tra lịch hẹn và tạo snapshot trong transaction ngắn.
        $deliveryContext = $connection->transactional(function () use ($connection, $job): ?array {
            $payload = $this->decodePayload($job['payload'] ?? []);
            $appointmentData = is_array($payload['appointment'] ?? null)
                ? $payload['appointment']
                : [];

            $appointmentId = filter_var(
                $appointmentData['id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$appointmentId || $appointmentId < 1) {
                throw new RuntimeException('Payload email lịch hẹn không hợp lệ.');
            }

            $appointment = $connection->execute(
                'SELECT id, status, scheduled_at, notification_version
                FROM appointments
                WHERE id = :id
                FOR UPDATE',
                ['id' => $appointmentId]
            )->fetch('assoc');

            if (
                !$appointment ||
                !$this->isCurrentAppointmentEmail(
                    $job,
                    $appointment,
                    $payload,
                    $appointmentData
                )
            ) {
                $this->markSuperseded(
                    $job,
                    'Appointment state changed before email delivery.'
                );

                return null;
            }

            $email = trim((string)($payload['email'] ?? ''));

            if ($email === '') {
                throw new RuntimeException('Email thông báo lịch hẹn không hợp lệ.');
            }

            $appointmentData['status'] = (string)$appointment['status'];

            return [
                'email' => $email,
                'appointment_data' => $appointmentData,
                'event_id' => (string)($job['dedupe_key'] ?? ('queued-job:' . $job['id'])),
                'attempt_id' => (int)$job['active_attempt_id'],
                'job_type' => (string)$job['job_type'],
            ];
        });

        // Lịch hẹn đã thay đổi: không gửi email.
        if ($deliveryContext === null) {
            return;
        }

        // Giai đoạn 2: SMTP chạy ngoài transaction, không giữ khóa appointment.
        if (!$this->markAttemptSending($job)) {
            return;
        }

        $delivery = (new SmtpEmailProvider())->sendAppointmentEmailDetailed(
            $deliveryContext['job_type'],
            $deliveryContext['email'],
            $deliveryContext['appointment_data'],
            $deliveryContext['event_id']
        );

        // Giai đoạn 3: Ghi nhận kết quả SMTP.
        $this->recordAttemptOutcome(
            $deliveryContext['attempt_id'],
            (string)$delivery['outcome'],
            (array)$delivery['smtp_response'],
            $delivery['provider_message_id'],
            $delivery['error'],
            $delivery['message_id']
        );

        if ($delivery['outcome'] === 'rejected') {
            throw new RuntimeException(
                (string)($delivery['error'] ?? 'SMTP rejected the message before acceptance.')
            );
        }

        if ($delivery['outcome'] !== 'accepted') {
            $this->markDeliveryUnknown(
                $job,
                (string)($delivery['error'] ?? 'SMTP acceptance could not be established.')
            );

            return;
        }

        $this->markCompleted($job);
    }

    private function isCurrentAppointmentEmail(
        array $job,
        array $appointment,
        array $payload,
        array $snapshot
    ): bool {
        $expectedStatus = match ((string)$job['job_type']) {
            'email_appointment_cancellation' => 'cancelled',
            default => 'confirmed',
        };
        if ((string)$appointment['status'] !== $expectedStatus) {
            return false;
        }

        $expectedVersion = $payload['notification_version'] ?? $snapshot['notification_version'] ?? null;
        if ($expectedVersion !== null && (int)$appointment['notification_version'] !== (int)$expectedVersion) {
            return false;
        }

        if (!isset($snapshot['scheduled_at'])) {
            return false;
        }
        $timezone = new \DateTimeZone((string)Configure::read('App.defaultTimezone', 'Asia/Ho_Chi_Minh'));
        $databaseTime = new \DateTimeImmutable((string)$appointment['scheduled_at'], $timezone);
        $snapshotTime = new \DateTimeImmutable((string)$snapshot['scheduled_at']);

        return $databaseTime->format('Y-m-d H:i:s') === $snapshotTime
            ->setTimezone($timezone)
            ->format('Y-m-d H:i:s');
    }

    private function decodePayload(mixed $payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }
        if (!is_string($payload)) {
            throw new RuntimeException('Payload queue không hợp lệ.');
        }

        $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Payload queue phải là JSON object.');
        }

        return $decoded;
    }

    private function markCompleted(array $job, ?string $attemptOutcome = null): void
    {
        $connection = ConnectionManager::get('default');
        $connection->transactional(function () use ($connection, $job, $attemptOutcome): void {
            $updated = $connection->execute(
                "UPDATE queued_jobs
                 SET status = 'completed',
                     completed_at = NOW(),
                     failed_at = NULL,
                     last_error = NULL,
                     locked_at = NULL,
                     lease_until = NULL,
                     lock_token = NULL,
                     updated_at = NOW()
                 WHERE id = :id
                    AND status = 'running'
                    AND lock_token = :lock_token
                    AND lease_until > NOW()
                    AND active_attempt_id = :attempt_id",
                [
                    'id' => (int)$job['id'],
                    'lock_token' => (string)$job['lock_token'],
                    'attempt_id' => (int)$job['active_attempt_id'],
                ]
            );
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException(sprintf('Lease for queue job %d was lost before completion.', (int)$job['id']));
            }

            if ($attemptOutcome !== null) {
                $connection->execute(
                    "UPDATE queued_job_attempts
                     SET outcome = :outcome, response_at = NOW(), finished_at = NOW()
                     WHERE id = :id AND outcome IN ('started', 'sending')",
                    ['outcome' => $attemptOutcome, 'id' => (int)$job['active_attempt_id']]
                );
            }
        });
    }

    private function markSuperseded(array $job, string $reason): void
    {
        ConnectionManager::get('default')->execute(
            "UPDATE queued_jobs
             SET status = 'superseded',
                 last_error = :reason,
                 locked_at = NULL,
                 lease_until = NULL,
                 lock_token = NULL,
                 updated_at = NOW()
             WHERE id = :id
               AND status = 'running'
               AND lock_token = :lock_token",
            [
                'id' => (int)$job['id'],
                'lock_token' => (string)$job['lock_token'],
                'reason' => $reason,
            ]
        );
        $this->auditConnection()->execute(
            "UPDATE queued_job_attempts
             SET outcome = 'superseded', finished_at = NOW(), result_reason = :reason
             WHERE id = :id AND outcome IN ('started', 'sending')",
            ['reason' => $reason, 'id' => (int)$job['active_attempt_id']]
        );
        Log::info(sprintf('Queue job %d superseded: %s', (int)$job['id'], $reason));
    }

    private function recordFailure(array $job, \Throwable $exception): void
    {
        $connection = ConnectionManager::get('default');
        $attempt = $this->auditConnection()->execute(
            'SELECT outcome FROM queued_job_attempts WHERE id = :id',
            ['id' => (int)$job['active_attempt_id']]
        )->fetch('assoc');
        $uncertain = str_starts_with((string)$job['job_type'], 'email_')
            && in_array((string)($attempt['outcome'] ?? ''), ['sending', 'accepted', 'unknown'], true);
        if (!$uncertain && $attempt && in_array((string)$attempt['outcome'], ['started', 'sending'], true)) {
            $this->recordAttemptOutcome(
                (int)$job['active_attempt_id'],
                str_starts_with((string)$job['job_type'], 'email_') ? 'rejected' : 'failed',
                [],
                null,
                $exception->getMessage()
            );
        }
        $connection->execute(
            "UPDATE queued_jobs
             SET status = CASE
                    WHEN :uncertain = 1 THEN 'delivery_unknown'
                    WHEN attempts < max_attempts THEN 'retry_wait'
                    ELSE 'failed'
                 END,
                 available_at = CASE
                     WHEN :uncertain = 0 AND attempts < max_attempts
                         THEN NOW() + make_interval(secs => LEAST(300, CAST(POWER(2, LEAST(attempts, 8)) AS INTEGER)))
                     ELSE available_at
                 END,
                 failed_at = CASE WHEN :uncertain = 0 AND attempts >= max_attempts THEN NOW() ELSE NULL END,
                 last_error = :last_error,
                 locked_at = NULL,
                 lease_until = NULL,
                 lock_token = NULL,
                 updated_at = NOW()
                WHERE id = :id
                    AND status = 'running'
                    AND lock_token = :lock_token
                    AND lease_until > NOW()
                    AND active_attempt_id = :attempt_id",
            [
                'uncertain' => (int)$uncertain,
                'id' => (int)$job['id'],
                'lock_token' => (string)$job['lock_token'],
                'attempt_id' => (int)$job['active_attempt_id'],
                'last_error' => $exception->getMessage(),
            ]
        );

        Log::error(sprintf(
            'Queue job %d (%s) failed on attempt %d/%d: %s',
            (int)$job['id'],
            (string)$job['job_type'],
            (int)$job['attempts'],
            (int)$job['max_attempts'],
            $exception->getMessage()
        ));
    }

    public function reconcileDeliveryUnknown(
        int $jobId,
        string $decision,
        string $reason,
        string $reviewedBy,
        bool $authorizeDuplicateRisk = false
    ): void {
        if (!in_array($decision, ['sent', 'retry'], true)) {
            throw new RuntimeException('Reconciliation decision must be sent or retry.');
        }
        if (trim($reason) === '' || trim($reviewedBy) === '') {
            throw new RuntimeException('Reconciliation reason and reviewer are required.');
        }

        $connection = ConnectionManager::get('default');
        $connection->transactional(function () use (
            $connection,
            $jobId,
            $decision,
            $reason,
            $reviewedBy,
            $authorizeDuplicateRisk
        ): void {
            $job = $connection->execute(
                'SELECT * FROM queued_jobs WHERE id = :id FOR UPDATE',
                ['id' => $jobId]
            )->fetch('assoc');
            if (!$job || $job['status'] !== 'delivery_unknown') {
                throw new RuntimeException(sprintf('Queue job %d is not awaiting delivery reconciliation.', $jobId));
            }

            $attempt = $this->auditConnection()->execute(
                'SELECT outcome FROM queued_job_attempts WHERE id = :id FOR UPDATE',
                ['id' => (int)$job['active_attempt_id']]
            )->fetch('assoc');
            if (!$attempt) {
                throw new RuntimeException(sprintf('Queue job %d has no attempt history to reconcile.', $jobId));
            }

            if ($decision === 'retry') {
                if (!$authorizeDuplicateRisk) {
                    throw new RuntimeException('Retrying an unknown email requires explicit duplicate-risk authorization.');
                }
                if ($attempt['outcome'] === 'accepted') {
                    throw new RuntimeException('SMTP acceptance is recorded; this job cannot be retried automatically.');
                }
                if ((int)$job['attempts'] >= (int)$job['max_attempts']) {
                    throw new RuntimeException('The configured maximum attempts have been exhausted.');
                }
                $newStatus = 'retry_wait';
                $recordOutcome = 'retry_authorized';
                $availableAt = date(DATE_ATOM);
            } else {
                $newStatus = 'reconciled_sent';
                $recordOutcome = 'reconciled_sent';
                $availableAt = $job['available_at'];
            }

            $connection->execute(
                "INSERT INTO queued_job_attempts (
                    job_id, event_id, dedupe_key, attempt_number, record_type, outcome,
                    worker_id, review_reason, reviewed_by, started_at, response_at, finished_at
                ) VALUES (
                    :job_id, :event_id, :dedupe_key, :attempt_number, 'reconciliation',
                    :outcome, :worker_id, :review_reason, :reviewed_by, NOW(), NOW(), NOW()
                )",
                [
                    'job_id' => $jobId,
                    'event_id' => (string)($job['dedupe_key'] ?? ('queued-job:' . $jobId)),
                    'dedupe_key' => $job['dedupe_key'],
                    'attempt_number' => (int)$job['attempts'],
                    'outcome' => $recordOutcome,
                    'worker_id' => 'manual:' . $reviewedBy,
                    'review_reason' => $reason,
                    'reviewed_by' => $reviewedBy,
                ]
            );
            $connection->execute(
                "UPDATE queued_jobs
                 SET status = :status,
                     available_at = :available_at,
                     failed_at = NULL,
                     completed_at = CASE WHEN :mark_sent = 1 THEN NOW() ELSE NULL END,
                     last_error = :reason,
                     active_attempt_id = CASE WHEN :mark_sent = 1 THEN active_attempt_id ELSE NULL END,
                     updated_at = NOW()
                 WHERE id = :id",
                [
                    'status' => $newStatus,
                    'available_at' => $availableAt,
                    'mark_sent' => (int)($decision === 'sent'),
                    'reason' => $reason,
                    'id' => $jobId,
                ]
            );
        });
    }

    public function getDeliveryHistory(int $jobId): array
    {
        return $this->auditConnection()->execute(
            'SELECT id, job_id, event_id, dedupe_key, attempt_number, record_type, outcome,
                    worker_id, smtp_response, provider_message_id, message_id, started_at, response_at,
                    finished_at, result_reason, review_reason, reviewed_by, created_at
             FROM queued_job_attempts
             WHERE job_id = :job_id
             ORDER BY attempt_number, id',
            ['job_id' => $jobId]
        )->fetchAll('assoc');
    }

    private function markAttemptSending(array $job): bool
    {
        $statement = ConnectionManager::get('default')->execute(
            "UPDATE queued_job_attempts attempt
            SET outcome = 'sending'
            WHERE attempt.id = :attempt_id
            AND attempt.outcome = 'started'
            AND EXISTS (
                SELECT 1
                FROM queued_jobs job
                WHERE job.id = :job_id
                    AND job.status = 'running'
                    AND job.lock_token = :lock_token
                    AND job.active_attempt_id = attempt.id
                    AND job.lease_until > NOW()
            )",
            [
                'attempt_id' => (int)$job['active_attempt_id'],
                'job_id' => (int)$job['id'],
                'lock_token' => (string)$job['lock_token'],
            ]
        );

        return $statement->rowCount() === 1;
    }

    private function recordAttemptOutcome(
        int $attemptId,
        string $outcome,
        array $smtpResponse,
        ?string $providerMessageId,
        ?string $error,
        ?string $messageId = null
    ): void {
        $this->auditConnection()->execute(
            'UPDATE queued_job_attempts
             SET outcome = :outcome,
                 smtp_response = CAST(:smtp_response AS JSONB),
                 provider_message_id = :provider_message_id,
                 message_id = :message_id,
                 response_at = NOW(),
                 finished_at = CASE WHEN :finished THEN NOW() ELSE NULL END,
                 result_reason = :result_reason
             WHERE id = :id',
            [
                'outcome' => $outcome,
                'smtp_response' => json_encode($smtpResponse, JSON_THROW_ON_ERROR),
                'provider_message_id' => $providerMessageId,
                'message_id' => $messageId,
                'finished' => in_array($outcome, ['accepted', 'rejected', 'unknown', 'failed'], true),
                'result_reason' => $error,
                'id' => $attemptId,
            ]
        );
    }

    private function markDeliveryUnknown(array $job, string $reason): void
    {
        ConnectionManager::get('default')->execute(
            "UPDATE queued_jobs
             SET status = 'delivery_unknown',
                 last_error = :reason,
                 locked_at = NULL,
                 lease_until = NULL,
                 lock_token = NULL,
                 updated_at = NOW()
             WHERE id = :id
                AND status = 'running'
                AND lock_token = :lock_token
                AND lease_until > NOW()
                AND active_attempt_id = :attempt_id",
            [
                'reason' => $reason,
                'id' => (int)$job['id'],
                'lock_token' => (string)$job['lock_token'],
                'attempt_id' => (int)$job['active_attempt_id'],
            ]
        );
    }

    private function auditConnection()
    {
        if (!ConnectionManager::getConfig('notification_audit')) {
            ConnectionManager::setConfig('notification_audit', ConnectionManager::getConfig('default'));
        }

        return ConnectionManager::get('notification_audit');
    }

    private function workerId(): string
    {
        return sprintf('%s:%d', gethostname() ?: 'unknown-host', getmypid());
    }

    private function resolveJobHandler(string $jobType): callable
    {
        return match ($jobType) {
            'email_verification' => function (array $payload): void {
                $email = trim((string)($payload['email'] ?? ''));
                $token = (string)($payload['token'] ?? '');
                if ($email === '' || $token === '') {
                    throw new RuntimeException('Payload email_verification không hợp lệ.');
                }

                if (!(new SmtpEmailProvider())->sendVerificationEmail($email, $token)) {
                    throw new RuntimeException('Gửi email xác thực thất bại.');
                }
            },
            'email_result_ready' => function (array $payload): void {
                $email = trim((string)($payload['email'] ?? ''));
                $appointment = (array)($payload['appointment'] ?? []);
                if ($email === '') {
                    throw new RuntimeException('Payload email_result_ready không hợp lệ.');
                }

                if (!(new SmtpEmailProvider())->sendResultReadyNotice($email, $appointment)) {
                    throw new RuntimeException('Gửi email báo kết quả khám thất bại.');
                }
            },
            'appointment_booking_notifications' => function (array $payload): void {
                $appointmentId = filter_var($payload['appointment_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$appointmentId || $appointmentId < 1) {
                    throw new RuntimeException('Payload appointment_booking_notifications không hợp lệ.');
                }

                (new BookingNotificationService())->dispatch((int)$appointmentId);
            },
            default => throw new RuntimeException(sprintf('Job type không được hỗ trợ: %s', $jobType)),
        };
    }
}
