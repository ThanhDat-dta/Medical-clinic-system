<?php
declare(strict_types=1);

namespace App\Service;

use App\Integration\Email\SmtpEmailProvider;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\Log\Log;
use Cake\ORM\Locator\LocatorAwareTrait;
use DateTimeInterface;
use RuntimeException;

class QueueService
{
    use LocatorAwareTrait;

    private Connection $connection;

    public function __construct(?Connection $connection = null)
    {
        $this->connection = $connection
            ?? ConnectionManager::get('default');
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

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
        $connection = $this->connection;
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
        $this->connection->execute(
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
        $statement = $this->connection->execute(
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
                    AND attempt.job_id = updated.id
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
        $connection = $this->connection;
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
                if (!$attempt || !isset($attempt['id'])) {
                    throw new RuntimeException(sprintf(
                        'Could not create an attempt record for queue job %d.',
                        (int)$job['id']
                    ));
                }

                $job['active_attempt_id'] = (int)$attempt['id'];
                $linked = $connection->execute(
                    'UPDATE queued_jobs
                     SET active_attempt_id = :attempt_id
                     WHERE id = :job_id AND status = \'running\' AND lock_token = :lock_token',
                    [
                        'attempt_id' => (int)$attempt['id'],
                        'job_id' => (int)$job['id'],
                        'lock_token' => $token,
                    ]
                );

                if ($linked->rowCount() !== 1) {
                    throw new RuntimeException(sprintf(
                        'Could not link attempt to claimed queue job %d.',
                        (int)$job['id']
                    ));
                }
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

            // Xử lý riêng email xác thực để giữ đúng SMTP outcome.
            if ((string)$job['job_type'] === 'email_verification') {
                $payload = $this->decodePayload($job['payload'] ?? []);
                $email = trim((string)($payload['email'] ?? ''));
                $token = (string)($payload['token'] ?? '');

                if ($email === '' || $token === '') {
                    throw new RuntimeException(
                        'Invalid email verification payload.'
                    );
                }

                if (!$this->isCurrentVerificationToken($email, $token)) {
                    $this->markSuperseded(
                        $job,
                        'Verification token is expired, used, replaced, invalid, or account is already verified.'
                    );

                    return;
                }

                if (!$this->markAttemptSending($job)) {
                    return;
                }

                $delivery = $this->sendVerificationEmailDetailed($email, $token);

                $outcome = in_array(
                    $delivery['outcome'] ?? null,
                    ['accepted', 'rejected', 'unknown'],
                    true
                )
                    ? $delivery['outcome']
                    : 'unknown';

                $this->recordAttemptOutcome(
                    $job,
                    (int)$job['active_attempt_id'],
                    $outcome,
                    is_array($delivery['smtp_response'] ?? null)
                        ? $delivery['smtp_response']
                        : [],
                    is_string($delivery['provider_message_id'] ?? null)
                        ? $delivery['provider_message_id']
                        : null,
                    is_string($delivery['error'] ?? null)
                        ? $delivery['error']
                        : null,
                    is_string($delivery['message_id'] ?? null)
                        ? $delivery['message_id']
                        : null
                );

                if ($outcome !== 'accepted') {
                    throw new RuntimeException(
                        is_string($delivery['error'] ?? null)
                            && $delivery['error'] !== ''
                                ? $delivery['error']
                                : 'Email verification delivery was not accepted.'
                    );
                }

                $this->markCompleted($job);
                return;
            }

            // Giữ nguyên xử lý email tổng quát cho các job khác.
            if (str_starts_with((string)$job['job_type'], 'email_')) {
                if (!$this->markAttemptSending($job)) {
                    return;
                }
            }

            $handler = $this->resolveJobHandler((string)$job['job_type']);
            $handler($this->decodePayload($job['payload'] ?? []));

            if (str_starts_with((string)$job['job_type'], 'email_')) {
                $this->recordAttemptOutcome(
                    $job,
                    (int)$job['active_attempt_id'],
                    'accepted',
                    [],
                    null,
                    null
                );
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
        $connection = $this->connection;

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
            $job,
            (int)$deliveryContext['attempt_id'],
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

    private function isCurrentVerificationToken(
        string $email,
        string $token
    ): bool {
        $secret = Configure::read('Security.salt');

        if (
            $email === ''
            || $token === ''
            || !is_string($secret)
            || $secret === ''
        ) {
            return false;
        }

        $record = $this->connection->execute(
            "SELECT
                u.id,
                u.email_verified_at,
                t.id AS token_id,
                t.token_hash,
                t.attempts
            FROM users u
            JOIN LATERAL (
                SELECT id, token_hash, attempts, used_at, expires_at
                FROM email_verification_tokens
                WHERE user_id = u.id
                ORDER BY id DESC
                LIMIT 1
            ) t ON TRUE
            WHERE LOWER(u.email) = LOWER(:email)
                AND u.is_active = TRUE
                AND t.used_at IS NULL
                AND t.expires_at > NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh'
            LIMIT 1",
            ['email' => $email]
        )->fetch('assoc');

        if (!$record) {
            return false;
        }

        if (
            $record['email_verified_at'] !== null
            || (int)$record['attempts'] >= 5
            || !is_string($record['token_hash'])
        ) {
            return false;
        }

        $expectedHash = hash_hmac('sha256', $token, $secret);

        return hash_equals($record['token_hash'], $expectedHash);
    }

    private function markCompleted(array $job, ?string $attemptOutcome = null): void
    {
        $connection = $this->connection;
        $connection->transactional(function () use ($connection, $job, $attemptOutcome): void {
            $updated = $connection->execute(
                "UPDATE queued_jobs
                 SET status = 'completed',
                     payload = CASE
                        WHEN :redact_token = 1
                            AND job_type = 'email_verification'
                            AND jsonb_typeof(payload) = 'object'
                        THEN payload - 'token'
                        ELSE payload
                     END,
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
                    'redact_token' => (int)(
                        (string)$job['job_type'] === 'email_verification'
                    ),
                    'id' => (int)$job['id'],
                    'lock_token' => (string)$job['lock_token'],
                    'attempt_id' => (int)$job['active_attempt_id'],
                ]
            );
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException(sprintf('Lease for queue job %d was lost before completion.', (int)$job['id']));
            }

            if ($attemptOutcome !== null) {
                $attemptUpdated = $connection->execute(
                    "UPDATE queued_job_attempts
                     SET outcome = :outcome, response_at = NOW(), finished_at = NOW()
                     WHERE id = :id
                        AND job_id = :job_id
                        AND outcome IN ('started', 'sending')",
                    [
                        'outcome' => $attemptOutcome,
                        'id' => (int)$job['active_attempt_id'],
                        'job_id' => (int)$job['id'],
                    ]
                );

                if ($attemptUpdated->rowCount() !== 1) {
                    throw new RuntimeException(sprintf(
                        'Could not finalize attempt %d for queue job %d.',
                        (int)$job['active_attempt_id'],
                        (int)$job['id']
                    ));
                }
            }
        });
    }

    private function markSuperseded(array $job, string $reason): void
    {
        $connection = $this->connection;

        $connection->transactional(function () use ($connection, $job, $reason): void {
            $jobUpdated = $connection->execute(
                "UPDATE queued_jobs
                SET status = 'superseded',
                    payload = CASE
                        WHEN job_type = 'email_verification'
                            AND jsonb_typeof(payload) = 'object'
                        THEN payload - 'token'
                        ELSE payload
                    END,
                    last_error = :reason,
                    locked_at = NULL,
                    lease_until = NULL,
                    lock_token = NULL,
                    updated_at = NOW()
                WHERE id = :id
                AND status = 'running'
                AND lock_token = :lock_token
                AND active_attempt_id = :attempt_id
                AND lease_until > NOW()",
                [
                    'id' => (int)$job['id'],
                    'lock_token' => (string)$job['lock_token'],
                    'attempt_id' => (int)$job['active_attempt_id'],
                    'reason' => $reason,
                ]
            );

            if ($jobUpdated->rowCount() !== 1) {
                throw new RuntimeException(sprintf(
                    'Could not supersede queue job %d.',
                    (int)$job['id']
                ));
            }

            $attemptUpdated = $connection->execute(
                "UPDATE queued_job_attempts
                SET outcome = 'superseded', finished_at = NOW(), result_reason = :reason
                WHERE id = :id
                AND job_id = :job_id
                AND outcome IN ('started', 'sending')",
                [
                    'reason' => $reason,
                    'id' => (int)$job['active_attempt_id'],
                    'job_id' => (int)$job['id'],
                ]
            );

            if ($attemptUpdated->rowCount() !== 1) {
                throw new RuntimeException(sprintf(
                    'Could not supersede attempt %d for queue job %d.',
                    (int)$job['active_attempt_id'],
                    (int)$job['id']
                ));
            }
        });

        Log::info(sprintf('Queue job %d superseded: %s', (int)$job['id'], $reason));
    }

    private function recordFailure(array $job, \Throwable $exception): void
    {
        $connection = $this->connection;
        $jobType = (string)$job['job_type'];

        $isEmail = str_starts_with($jobType, 'email_');

        $errorCode = match ($jobType) {
            'email_verification' => 'EMAIL_VERIFICATION_DELIVERY_FAILED',
            'email_appointment_confirmation',
            'email_appointment_cancellation',
            'email_appointment_rescheduled',
            'email_appointment_reminder' => 'APPOINTMENT_EMAIL_DELIVERY_FAILED',
            default => $isEmail
                ? 'EMAIL_DELIVERY_FAILED'
                : 'QUEUE_JOB_FAILED',
        };

        $connection->transactional(function () use (
            $connection,
            $job,
            $errorCode,
            $isEmail
        ): void {
            $lockedJob = $connection->execute(
                "SELECT id
                 FROM queued_jobs
                 WHERE id = :id
                   AND status = 'running'
                   AND lock_token = :lock_token
                   AND lease_until > NOW()
                   AND active_attempt_id = :attempt_id
                 FOR UPDATE",
                [
                    'id' => (int)$job['id'],
                    'lock_token' => (string)$job['lock_token'],
                    'attempt_id' => (int)$job['active_attempt_id'],
                ]
            )->fetch('assoc');

            if (!$lockedJob) {
                throw new RuntimeException(sprintf(
                    'Cannot record failure for queue job %d: lease is no longer owned.',
                    (int)$job['id']
                ));
            }

            $attempt = $connection->execute(
                'SELECT outcome
                FROM queued_job_attempts
                WHERE id = :id
                AND job_id = :job_id
                FOR UPDATE',
                [
                    'id' => (int)$job['active_attempt_id'],
                    'job_id' => (int)$job['id'],
                ]
            )->fetch('assoc');

            if (!$attempt) {
                throw new RuntimeException(sprintf(
                    'Cannot record failure for queue job %d: attempt record is missing.',
                    (int)$job['id']
                ));
            }

            $outcome = (string)$attempt['outcome'];

            // A sending/accepted/unknown email outcome must never be rewritten
            // as rejected or failed: delivery may already have occurred.
            $uncertain = $isEmail
                && in_array($outcome, ['sending', 'accepted', 'unknown'], true);

            if (!$uncertain && in_array($outcome, ['started', 'sending'], true)) {
                $attemptUpdated = $connection->execute(
                    "UPDATE queued_job_attempts
                     SET outcome = :outcome,
                         smtp_response = CAST(:smtp_response AS JSONB),
                         provider_message_id = NULL,
                         message_id = NULL,
                         response_at = NOW(),
                         finished_at = NOW(),
                         result_reason = :result_reason
                     WHERE id = :id
                         AND job_id = :job_id
                         AND outcome IN ('started', 'sending')",
                    [
                        'outcome' => $isEmail ? 'rejected' : 'failed',
                        'smtp_response' => '{}',
                        'result_reason' => $errorCode,
                        'id' => (int)$job['active_attempt_id'],
                        'job_id' => (int)$job['id'],
                    ]
                );

                if ($attemptUpdated->rowCount() !== 1) {
                    throw new RuntimeException(sprintf(
                        'Could not record failed outcome for attempt %d.',
                        (int)$job['active_attempt_id']
                    ));
                }
            }

            $jobUpdated = $connection->execute(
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
                    'last_error' => $errorCode,
                ]
            );

            if ($jobUpdated->rowCount() !== 1) {
                throw new RuntimeException(sprintf(
                    'Could not persist failure state for queue job %d.',
                    (int)$job['id']
                ));
            }
        });

        Log::error(sprintf(
            'Queue job %d (%s) failed on attempt %d/%d; error_code=%s.',
            (int)$job['id'],
            $jobType,
            (int)$job['attempts'],
            (int)$job['max_attempts'],
            $errorCode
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

        $connection = $this->connection;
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

            $attempt = $this->connection->execute(
                'SELECT outcome FROM queued_job_attempts WHERE id = :id AND job_id = :job_id FOR UPDATE',
                ['id' => (int)$job['active_attempt_id'], 'job_id' => $jobId]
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
            $jobUpdated = $connection->execute(
                "UPDATE queued_jobs
                SET status = :status,
                    payload = CASE
                        WHEN :redact_token = 1
                            AND job_type = 'email_verification'
                            AND jsonb_typeof(payload) = 'object'
                        THEN payload - 'token'
                        ELSE payload
                    END,
                    available_at = :available_at,
                    failed_at = NULL,
                    completed_at = CASE WHEN :mark_sent = 1 THEN NOW() ELSE NULL END,
                    last_error = :reason,
                    active_attempt_id = CASE WHEN :mark_sent = 1 THEN active_attempt_id ELSE NULL END,
                    updated_at = NOW()
                WHERE id = :id
                    AND status = 'delivery_unknown'",
                [
                    'redact_token' => (int)(
                        $decision === 'sent'
                        && (string)$job['job_type'] === 'email_verification'
                    ),
                    'status' => $newStatus,
                    'available_at' => $availableAt,
                    'mark_sent' => (int)($decision === 'sent'),
                    'reason' => $reason,
                    'id' => $jobId,
                ]
            );

            if ($jobUpdated->rowCount() !== 1) {
                throw new RuntimeException(sprintf(
                    'Could not persist reconciliation decision for queue job %d.',
                    $jobId
                ));
            }
        });
    }

    public function getDeliveryHistory(int $jobId): array
    {
        return $this->connection->execute(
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
        $statement = $this->connection->execute(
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
        array $job,
        int $attemptId,
        string $outcome,
        array $smtpResponse,
        ?string $providerMessageId,
        ?string $error,
        ?string $messageId = null
    ): void {
        $jobId = (int)$job['id'];
        $lockToken = (string)$job['lock_token'];
        $activeAttemptId = (int)$job['active_attempt_id'];

        if ($attemptId !== $activeAttemptId) {
            throw new RuntimeException(
                sprintf('Attempt ownership mismatch for queue job %d.', $jobId)
            );
        }

        $this->connection->transactional(function () use (
            $jobId,
            $lockToken,
            $attemptId,
            $outcome,
            $smtpResponse,
            $providerMessageId,
            $error,
            $messageId
        ): void {
            $ownedJob = $this->connection->execute(
                "SELECT id
                FROM queued_jobs
                WHERE id = :job_id
                AND status = 'running'
                AND lock_token = :lock_token
                AND active_attempt_id = :attempt_id
                AND lease_until > NOW()
                FOR UPDATE",
                [
                    'job_id' => $jobId,
                    'lock_token' => $lockToken,
                    'attempt_id' => $attemptId,
                ]
            )->fetch('assoc');

            if (!$ownedJob) {
                throw new RuntimeException(
                    sprintf('Lease for queue job %d was lost before recording its outcome.', $jobId)
                );
            }

            $updated = $this->connection->execute(
                "UPDATE queued_job_attempts
                SET outcome = :outcome,
                    smtp_response = CAST(:smtp_response AS JSONB),
                    provider_message_id = :provider_message_id,
                    message_id = :message_id,
                    response_at = NOW(),
                    finished_at = CASE WHEN :finished THEN NOW() ELSE NULL END,
                    result_reason = :result_reason
                WHERE id = :attempt_id
                AND job_id = :job_id
                AND outcome = 'sending'",
                [
                    'outcome' => $outcome,
                    'smtp_response' => json_encode($smtpResponse, JSON_THROW_ON_ERROR),
                    'provider_message_id' => $providerMessageId,
                    'message_id' => $messageId,
                    'finished' => in_array(
                        $outcome,
                        ['accepted', 'rejected', 'unknown', 'failed'],
                        true
                    ),
                    'result_reason' => $error === null
                        ? null
                        : match ($outcome) {
                            'rejected' => 'EMAIL_DELIVERY_REJECTED',
                            'unknown' => 'EMAIL_DELIVERY_OUTCOME_UNKNOWN',
                            'accepted' => null,
                            default => 'EMAIL_DELIVERY_FAILED',
                        },
                    'attempt_id' => $attemptId,
                    'job_id' => $jobId,
                ]
            );

            if ($updated->rowCount() !== 1) {
                throw new RuntimeException(sprintf(
                    'Could not record outcome for queue attempt %d.',
                    $attemptId
                ));
            }
        });
    }

    private function markDeliveryUnknown(array $job, string $reason): void
    {
        $updated = $this->connection->execute(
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
                'reason' => 'EMAIL_DELIVERY_OUTCOME_UNKNOWN',
                'id' => (int)$job['id'],
                'lock_token' => (string)$job['lock_token'],
                'attempt_id' => (int)$job['active_attempt_id'],
            ]
        );

        if ($updated->rowCount() !== 1) {
            throw new RuntimeException(sprintf(
                'Could not mark queue job %d as delivery unknown.',
                (int)$job['id']
            ));
        }
    }
    private function workerId(): string
    {
        return sprintf('%s:%d', gethostname() ?: 'unknown-host', getmypid());
    }

    protected function sendVerificationEmailDetailed(
        string $email,
        string $token
    ): array {
        return (new SmtpEmailProvider())
            ->sendVerificationEmailDetailed($email, $token);
    }

    private function resolveJobHandler(string $jobType): callable
    {
        return match ($jobType) {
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
