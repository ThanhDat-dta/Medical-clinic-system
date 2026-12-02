<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use App\Service\AppointmentNotificationService;
use App\Service\AppointmentService;
use App\Service\QueueService;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\FrozenTime;
use Cake\ORM\TableRegistry;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class QueueReliabilityIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('PHASE1_NOTIFICATION_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set PHASE1_NOTIFICATION_INTEGRATION=1 on the isolated notification test DB to run.');
        }

        require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
        TableRegistry::getTableLocator()->clear();
        Configure::write('Queue.defaultTimeoutSeconds', 3);
        Configure::write('Queue.defaultLeaseSeconds', 5);
    }

    public function testOutboxDedupeFreshnessLeaseRecoveryAndRetryAgainstMailpit(): void
    {
        $connection = ConnectionManager::get('default');
        $queue = new QueueService();
        $notifications = new AppointmentNotificationService();
        $appointments = new AppointmentService();

        $before = $this->mailpitCount();
        $bookingSlot = $this->findAvailableSlot($appointments);
        $booking = $appointments->bookAppointment([
            'patient_id' => 1,
            'doctor_id' => 1,
            'specialty_id' => 1,
            'appointment_type' => 'regular',
            'scheduled_at' => $bookingSlot['start'],
            'patient_note' => 'Synthetic notification integration booking.',
        ]);
        self::assertSame('confirmed', $booking['status'], 'Booking auto-confirms in the isolated fixture.');
        self::assertSame(2, $queue->processNext('default', 10), 'Booking outbox and confirmation are delivered.');
        self::assertSame($before + 1, $this->mailpitCount(), 'Mailpit receives one confirmation for a committed booking.');
        $bookingHistory = $queue->getDeliveryHistory($this->jobId(sprintf(
            'appointment-email:confirmation:%d:v0',
            (int)$booking['id']
        )));
        self::assertSame('accepted', $bookingHistory[0]['outcome']);
        self::assertNotEmpty($bookingHistory[0]['smtp_response']);
        self::assertNotEmpty($bookingHistory[0]['message_id']);
        self::assertNull($bookingHistory[0]['provider_message_id']);
        self::assertNotEmpty($bookingHistory[0]['worker_id']);
        $bookingNotificationId = $this->jobId(sprintf(
            'appointment-booking-notifications:%d',
            (int)$booking['id']
        ));
        self::assertSame(
            'completed',
            $queue->getDeliveryHistory($bookingNotificationId)[0]['outcome'],
            'Successful non-email jobs are also closed in the attempt history.'
        );

        $cancelSlot = $this->findAvailableSlot($appointments);
        $cancelAppointmentId = $this->createAppointment($cancelSlot);
        self::assertTrue($notifications->queueConfirmation($cancelAppointmentId));
        $confirmationKey = sprintf('appointment-email:confirmation:%d:v0', $cancelAppointmentId);
        $confirmationId = $this->jobId($confirmationKey);
        $appointments->cancelAppointment($cancelAppointmentId, 'patient', 'Synthetic cancellation before send.', 8);
        $confirmation = $this->job($confirmationId);
        self::assertSame('superseded', $confirmation['status'], 'Unsent confirmation is retained as superseded.');
        $beforeCancellationDelivery = $this->mailpitCount();
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame($beforeCancellationDelivery + 1, $this->mailpitCount(), 'Only the cancellation event reaches Mailpit.');
        self::assertSame('completed', $this->jobByKey(
            sprintf('appointment-email:cancellation:%d:v1', $cancelAppointmentId)
        )['status']);

        $rescheduleSlot = $this->findAvailableSlot($appointments);
        $rescheduleAppointmentId = $this->createAppointment($rescheduleSlot);
        self::assertTrue($notifications->queueConfirmation($rescheduleAppointmentId));
        $oldConfirmationId = $this->jobId(sprintf('appointment-email:confirmation:%d:v0', $rescheduleAppointmentId));
        $newSlot = $this->findAvailableSlot($appointments, $rescheduleAppointmentId, $rescheduleSlot['start']);
        $appointments->rescheduleAppointment(
            $rescheduleAppointmentId,
            $newSlot['start'],
            'patient',
            8
        );
        self::assertSame('superseded', $this->job($oldConfirmationId)['status']);
        $beforeRescheduleDelivery = $this->mailpitCount();
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame($beforeRescheduleDelivery + 1, $this->mailpitCount(), 'Mailpit receives the current reschedule event, not the old confirmation.');
        self::assertSame('completed', $this->jobByKey(
            sprintf('appointment-email:reschedule:%d:v1', $rescheduleAppointmentId)
        )['status']);

        $duplicateSlot = $this->findAvailableSlot($appointments);
        $duplicateAppointmentId = $this->createAppointment($duplicateSlot);
        self::assertTrue($notifications->queueConfirmation($duplicateAppointmentId));
        self::assertTrue($notifications->queueConfirmation($duplicateAppointmentId));
        $duplicateKey = sprintf('appointment-email:confirmation:%d:v0', $duplicateAppointmentId);
        self::assertSame(1, $this->jobCount($duplicateKey), 'Repeated confirmation event conflicts on the unique outbox key.');
        $beforeDuplicateDelivery = $this->mailpitCount();
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame(0, $queue->processNext('default', 10));
        self::assertSame($beforeDuplicateDelivery + 1, $this->mailpitCount(), 'Repeated enqueue produces one actual email.');

        $duplicateCancelSlot = $this->findAvailableSlot($appointments);
        $duplicateCancelId = $this->createAppointment($duplicateCancelSlot);
        $appointments->cancelAppointment($duplicateCancelId, 'patient', 'Synthetic duplicate cancellation.', 8);
        self::assertTrue($notifications->queueCancellation($duplicateCancelId));
        self::assertSame(1, $this->jobCount(
            sprintf('appointment-email:cancellation:%d:v1', $duplicateCancelId)
        ));
        $beforeDuplicateCancellation = $this->mailpitCount();
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame($beforeDuplicateCancellation + 1, $this->mailpitCount());

        $concurrentSlot = $this->findAvailableSlot($appointments);
        $concurrentAppointmentId = $this->createAppointment($concurrentSlot);
        self::assertTrue($notifications->queueConfirmation($concurrentAppointmentId));
        $beforeConcurrentDelivery = $this->mailpitCount();
        $workerResults = $this->runConcurrentWorkers();
        self::assertSame([0, 1], $workerResults, 'Exactly one concurrent worker claims the only available event.');
        self::assertSame($beforeConcurrentDelivery + 1, $this->mailpitCount(), 'Concurrent workers produce one Mailpit message.');

        $retrySlot = $this->findAvailableSlot($appointments);
        $retryAppointmentId = $this->createAppointment($retrySlot);
        self::assertTrue($notifications->queueConfirmation($retryAppointmentId));
        $retryKey = sprintf('appointment-email:confirmation:%d:v0', $retryAppointmentId);
        $retryJobId = $this->jobId($retryKey);
        $beforeFailedSmtp = $this->mailpitCount();
        self::assertSame(1, $this->runWorkerWithSmtpHost('127.0.0.1'));
        self::assertSame('retry_wait', $this->job($retryJobId)['status']);
        self::assertSame(1, (int)$this->job($retryJobId)['attempts']);
        self::assertSame($beforeFailedSmtp, $this->mailpitCount(), 'A refused SMTP connection creates no received email.');
        sleep(3);
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame($beforeFailedSmtp + 1, $this->mailpitCount(), 'The same outbox event is delivered after SMTP recovers.');
        self::assertSame(1, $this->jobCount($retryKey));

        $recoverySlot = $this->findAvailableSlot($appointments);
        $recoveryAppointmentId = $this->createAppointment($recoverySlot);
        self::assertTrue($notifications->queueConfirmation($recoveryAppointmentId));
        $recoveryKey = sprintf('appointment-email:confirmation:%d:v0', $recoveryAppointmentId);
        $recoveryJobId = $this->jobId($recoveryKey);
        $beforeRecoveryDelivery = $this->mailpitCount();
        $this->interruptWorkerDuringSmtpDelivery($recoveryJobId);
        self::assertSame(1, $queue->recoverExpiredJobs('default'), 'Expired lease is reclaimed without deleting job history.');
        self::assertSame('delivery_unknown', $this->job($recoveryJobId)['status']);
        $unknownHistory = $queue->getDeliveryHistory($recoveryJobId);
        self::assertSame('unknown', $unknownHistory[0]['outcome']);
        self::assertNotNull($unknownHistory[0]['finished_at']);
        self::assertNull($unknownHistory[0]['provider_message_id']);
        self::assertSame(1, $this->jobCount($recoveryKey));
        $queue->reconcileDeliveryUnknown(
            $recoveryJobId,
            'retry',
            'Synthetic SMTP server never acknowledged DATA; retry is explicitly authorized.',
            'phase1-test-operator',
            true
        );
        self::assertSame('retry_wait', $this->job($recoveryJobId)['status']);
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame('completed', $this->job($recoveryJobId)['status']);
        self::assertSame($beforeRecoveryDelivery + 1, $this->mailpitCount());
        self::assertSame(1, $this->jobCount($recoveryKey));

        $maxAttemptSlot = $this->findAvailableSlot($appointments);
        $maxAttemptAppointmentId = $this->createAppointment($maxAttemptSlot);
        $maxAttemptKey = sprintf('phase1-test:invalid-confirmation:%d', $maxAttemptAppointmentId);
        $maxAttemptJob = $queue->enqueue('email_appointment_confirmation', [
            'email' => '',
            'appointment' => [
                'id' => $maxAttemptAppointmentId,
                'scheduled_at' => $maxAttemptSlot['start'],
                'notification_version' => 0,
            ],
            'notification_version' => 0,
        ], ['dedupe_key' => $maxAttemptKey, 'max_attempts' => 2]);
        $maxAttemptJobId = (int)$maxAttemptJob['id'];
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame('retry_wait', $this->job($maxAttemptJobId)['status']);
        $connection->execute('UPDATE queued_jobs SET available_at = NOW() WHERE id = :id', ['id' => $maxAttemptJobId]);
        self::assertSame(1, $queue->processNext('default', 10));
        self::assertSame('failed', $this->job($maxAttemptJobId)['status']);
        self::assertSame(2, (int)$this->job($maxAttemptJobId)['attempts']);

        $unsupportedJobId = (int)$queue->enqueue(
            'phase1_test_unsupported',
            [],
            ['max_attempts' => 1]
        )['id'];
        self::assertSame(1, $queue->processNext('default', 1));
        self::assertSame('failed', $this->job($unsupportedJobId)['status']);
        self::assertSame('failed', $queue->getDeliveryHistory($unsupportedJobId)[0]['outcome']);
        $unfinishedAttempts = $connection->execute(
            "SELECT COUNT(*) AS count
             FROM queued_job_attempts
             WHERE outcome IN ('started', 'sending')"
        )->fetch('assoc');
        self::assertSame(0, (int)$unfinishedAttempts['count'], 'Every finished or recovered worker attempt has a terminal audit outcome.');

        self::assertSame(8, $this->mailpitCount() - $before, 'The scenario emits exactly eight synthetic emails.');
        self::assertSame(1, $this->jobCount($confirmationKey), 'Event history remains one row after processing.');
    }

    public function testSmtpAcceptanceBeforeDatabaseCommitRequiresManualReconciliation(): void
    {
        $connection = ConnectionManager::get('default');
        $queue = new QueueService();
        $slot = $this->findAvailableSlot(new AppointmentService());
        $appointmentId = $this->createAppointment($slot);
        $notifications = new AppointmentNotificationService();
        self::assertTrue($notifications->queueConfirmation($appointmentId));

        $dedupeKey = sprintf('appointment-email:confirmation:%d:v0', $appointmentId);
        $jobId = $this->jobId($dedupeKey);
        $markerPath = tempnam(sys_get_temp_dir(), 'phase1-smtp-acceptance-');
        if ($markerPath === false) {
            throw new RuntimeException('Could not create SMTP acceptance marker.');
        }
        file_put_contents($markerPath, '0');

        $advisoryKey = 184731;
        $triggerName = 'phase1_test_hold_completion_' . getmypid();
        $functionName = $triggerName . '_function';
        $smtpServer = null;
        $worker = null;
        $lockHeld = false;

        try {
            $connection->execute(sprintf(
                'CREATE FUNCTION %s() RETURNS trigger LANGUAGE plpgsql AS $$
                 BEGIN
                     IF NEW.status = \'completed\' THEN
                         PERFORM pg_advisory_lock(%d);
                         PERFORM pg_advisory_unlock(%d);
                     END IF;
                     RETURN NEW;
                 END;
                 $$',
                $functionName,
                $advisoryKey,
                $advisoryKey
            ));
            $connection->execute(sprintf(
                'CREATE TRIGGER %s BEFORE UPDATE OF status ON queued_jobs
                 FOR EACH ROW EXECUTE FUNCTION %s()',
                $triggerName,
                $functionName
            ));
            $connection->execute('SELECT pg_advisory_lock(:lock_key)', ['lock_key' => $advisoryKey]);
            $lockHeld = true;

            $smtpServer = $this->startAcceptingSmtpServer($markerPath);
            $this->waitForProcessReady($smtpServer);
            $worker = $this->startPhpProcess(
                "putenv('SMTP_HOST=127.0.0.1'); putenv('SMTP_PORT=1026'); "
                . "putenv('SMTP_TIMEOUT_SECONDS=120'); putenv('QUEUE_DEFAULT_TIMEOUT_SECONDS=120'); "
                . "putenv('QUEUE_DEFAULT_LEASE_SECONDS=130'); require 'config/bootstrap.php'; "
                . "echo (new App\\Service\\QueueService())->processNext('default', 1);"
            );

            $accepted = false;
            $completionBlocked = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                if ((int)file_get_contents($markerPath) >= 1) {
                    $accepted = true;
                }
                $blocked = $connection->execute(
                    "SELECT COUNT(*) AS count
                     FROM pg_stat_activity
                     WHERE datname = current_database()
                       AND wait_event_type = 'Lock'
                       AND wait_event = 'advisory'
                       AND query LIKE 'UPDATE queued_jobs%'"
                )->fetch('assoc');
                if ((int)$blocked['count'] > 0) {
                    $completionBlocked = true;
                    break;
                }
                usleep(100_000);
            }

            self::assertTrue($accepted, 'The SMTP server must acknowledge the message before worker termination.');
            self::assertTrue($completionBlocked, 'The worker must be blocked before the completed state can commit.');
            self::assertSame('running', $this->job($jobId)['status']);
            self::assertNull($this->job($jobId)['completed_at']);

            [$workerProcess, $workerPipes] = $worker;
            proc_terminate($workerProcess, 15);
            fclose($workerPipes[1]);
            fclose($workerPipes[2]);
            proc_close($workerProcess);
            $worker = null;

            $this->releaseAdvisoryLock($connection, $advisoryKey);
            $lockHeld = false;
            $connection->execute(sprintf('DROP TRIGGER %s ON queued_jobs', $triggerName));
            $connection->execute(sprintf('DROP FUNCTION %s()', $functionName));

            $afterCrash = $this->job($jobId);
            self::assertSame('running', $afterCrash['status'], 'The lease remains running until recovery.');
            self::assertNull($afterCrash['completed_at']);
            self::assertNull($afterCrash['last_error']);
            self::assertSame(1, (int)file_get_contents($markerPath), 'SMTP accepted the first delivery.');
            $attemptHistory = $queue->getDeliveryHistory($jobId);
            self::assertSame('accepted', $attemptHistory[0]['outcome']);
            self::assertNotEmpty($attemptHistory[0]['smtp_response']);
            self::assertNotEmpty($attemptHistory[0]['message_id']);
            self::assertNull($attemptHistory[0]['provider_message_id']);
            self::assertNotEmpty($attemptHistory[0]['worker_id']);

            $connection->execute(
                "UPDATE queued_jobs SET lease_until = NOW() - INTERVAL '1 second' WHERE id = :id",
                ['id' => $jobId]
            );
            self::assertSame(1, $queue->recoverExpiredJobs('default'));
            self::assertSame('delivery_unknown', $this->job($jobId)['status']);
            self::assertSame('accepted', $queue->getDeliveryHistory($jobId)[0]['outcome']);
            self::assertStringContainsString(
                'SMTP acceptance was recorded',
                $queue->getDeliveryHistory($jobId)[0]['result_reason']
            );
            self::assertSame(0, $queue->processNext('default', 1), 'Unknown delivery is not automatically retried.');
            self::assertSame(1, (int)file_get_contents($markerPath), 'Recovery did not send the accepted event a second time.');
            self::assertSame(1, (int)$this->job($jobId)['attempts']);

            try {
                $queue->reconcileDeliveryUnknown(
                    $jobId,
                    'retry',
                    'An accepted SMTP response is already recorded.',
                    'phase1-test-operator',
                    true
                );
                self::fail('A recorded SMTP acceptance must not be eligible for retry.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('acceptance is recorded', $exception->getMessage());
            }

            $queue->reconcileDeliveryUnknown(
                $jobId,
                'sent',
                'Confirmed accepted by the synthetic SMTP server.',
                'phase1-test-operator'
            );
            self::assertSame('reconciled_sent', $this->job($jobId)['status']);
            self::assertNotNull($this->job($jobId)['completed_at']);
            self::assertSame(1, (int)file_get_contents($markerPath));
            self::assertSame('reconciled_sent', $this->job($jobId)['status']);
            self::assertSame(1, $this->jobCount($dedupeKey), 'Reconciliation retains the original event and dedupe key.');
            self::assertTrue($notifications->queueConfirmation($appointmentId));
            self::assertSame($jobId, $this->jobId($dedupeKey), 'Repeated enqueue resolves to the same event.');

            $finalHistory = $queue->getDeliveryHistory($jobId);
            self::assertCount(2, $finalHistory, 'Delivery evidence and manual reconciliation are both retained.');
            self::assertSame('accepted', $finalHistory[0]['outcome']);
            self::assertSame('reconciled_sent', $finalHistory[1]['outcome']);
            self::assertSame('phase1-test-operator', $finalHistory[1]['reviewed_by']);
        } finally {
            if ($worker !== null) {
                [$workerProcess, $workerPipes] = $worker;
                proc_terminate($workerProcess, 15);
                fclose($workerPipes[1]);
                fclose($workerPipes[2]);
                proc_close($workerProcess);
            }
            if ($lockHeld) {
                $this->releaseAdvisoryLock($connection, $advisoryKey);
            }
            if ($smtpServer !== null) {
                [$smtpProcess, $smtpPipes] = $smtpServer;
                proc_terminate($smtpProcess, 15);
                fclose($smtpPipes[1]);
                fclose($smtpPipes[2]);
                proc_close($smtpProcess);
            }
            $connection->execute(sprintf('DROP TRIGGER IF EXISTS %s ON queued_jobs', $triggerName));
            $connection->execute(sprintf('DROP FUNCTION IF EXISTS %s()', $functionName));
            @unlink($markerPath);
        }
    }

    public function testExplicitSmtpRejectionIsRetriedWithoutCreatingANewEvent(): void
    {
        $queue = new QueueService();
        $appointments = new AppointmentService();
        $slot = $this->findAvailableSlot($appointments);
        $appointmentId = $this->createAppointment($slot);
        self::assertTrue((new AppointmentNotificationService())->queueConfirmation($appointmentId));
        $dedupeKey = sprintf('appointment-email:confirmation:%d:v0', $appointmentId);
        $jobId = $this->jobId($dedupeKey);
        $mailpitBefore = $this->mailpitCount();

        $smtpServer = $this->startRejectingSmtpServer();
        $this->waitForProcessReady($smtpServer);
        try {
            self::assertSame(1, $this->runWorkerWithSmtpEndpoint('127.0.0.1', 1026));
        } finally {
            [$smtpProcess, $smtpPipes] = $smtpServer;
            proc_terminate($smtpProcess, 15);
            fclose($smtpPipes[1]);
            fclose($smtpPipes[2]);
            proc_close($smtpProcess);
        }

        self::assertSame('retry_wait', $this->job($jobId)['status']);
        self::assertSame(1, (int)$this->job($jobId)['attempts']);
        self::assertSame($mailpitBefore, $this->mailpitCount(), 'SMTP refusal before DATA acceptance sends no message to Mailpit.');
        $history = $queue->getDeliveryHistory($jobId);
        self::assertSame('rejected', $history[0]['outcome']);
        self::assertStringContainsString('550', json_encode($history[0]['smtp_response'], JSON_THROW_ON_ERROR));

        ConnectionManager::get('default')->execute(
            'UPDATE queued_jobs SET available_at = NOW() WHERE id = :id',
            ['id' => $jobId]
        );
        self::assertSame(1, $queue->processNext('default', 1));
        self::assertSame('completed', $this->job($jobId)['status']);
        self::assertSame($mailpitBefore + 1, $this->mailpitCount(), 'Retry sends once after SMTP recovers.');
        self::assertSame(1, $this->jobCount($dedupeKey), 'Retry reuses the original dedupe event.');
        self::assertSame(2, (int)$this->job($jobId)['attempts']);
        self::assertSame('accepted', $queue->getDeliveryHistory($jobId)[1]['outcome']);
    }

    private function findAvailableSlot(AppointmentService $service, ?int $ignoreAppointmentId = null, ?string $excludeStart = null): array
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        for ($offset = 1; $offset <= 28; $offset++) {
            $date = (new DateTimeImmutable('today', $timezone))->modify('+' . $offset . ' days');
            $slots = $service->findAvailableSlots(1, new FrozenTime($date->format('Y-m-d') . ' 00:00:00'), 'regular', $ignoreAppointmentId);
            foreach ($slots as $slot) {
                if ($excludeStart === null || $slot['start'] !== $excludeStart) {
                    return $slot;
                }
            }
        }

        throw new RuntimeException('No synthetic doctor availability was found in the next 28 days.');
    }

    private function createAppointment(array $slot): int
    {
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $scheduledAt = (new DateTimeImmutable($slot['start']))->setTimezone($timezone)->format('Y-m-d H:i:s');
        $row = ConnectionManager::get('default')->execute(
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, appointment_type, booking_source,
                scheduled_at, duration_minutes, status, notification_version
             ) VALUES (1, 1, 1, 'regular', 'online', :scheduled_at, 20, 'confirmed', 0)
             RETURNING id",
            ['scheduled_at' => $scheduledAt]
        )->fetch('assoc');

        return (int)$row['id'];
    }

    private function jobId(string $dedupeKey): int
    {
        return (int)$this->jobByKey($dedupeKey)['id'];
    }

    private function jobByKey(string $dedupeKey): array
    {
        $row = ConnectionManager::get('default')->execute(
            'SELECT * FROM queued_jobs WHERE dedupe_key = :dedupe_key',
            ['dedupe_key' => $dedupeKey]
        )->fetch('assoc');
        self::assertNotFalse($row, 'Expected outbox event was not persisted.');

        return $row;
    }

    private function job(int $id): array
    {
        $row = ConnectionManager::get('default')->execute(
            'SELECT * FROM queued_jobs WHERE id = :id',
            ['id' => $id]
        )->fetch('assoc');
        self::assertNotFalse($row, 'Expected queue job history row was not retained.');

        return $row;
    }

    private function jobCount(string $dedupeKey): int
    {
        $row = ConnectionManager::get('default')->execute(
            'SELECT COUNT(*) AS count FROM queued_jobs WHERE dedupe_key = :dedupe_key',
            ['dedupe_key' => $dedupeKey]
        )->fetch('assoc');

        return (int)$row['count'];
    }

    private function mailpitCount(): int
    {
        $response = @file_get_contents('http://mcs-phase1-notification-mailpit:8025/api/v1/messages');
        if ($response === false) {
            throw new RuntimeException('Cannot read Mailpit API from isolated integration test runner.');
        }
        $data = json_decode($response, true, flags: JSON_THROW_ON_ERROR);

        return (int)$data['total'];
    }

    private function runConcurrentWorkers(): array
    {
        $script = "require 'config/bootstrap.php'; echo (new App\\Service\\QueueService())->processNext('default', 1);";
        $first = $this->startPhpProcess($script);
        $second = $this->startPhpProcess($script);
        $results = [
            (int)$this->finishPhpProcess($first),
            (int)$this->finishPhpProcess($second),
        ];
        sort($results);

        return $results;
    }

    private function runWorkerWithSmtpHost(string $host): int
    {
        $script = sprintf(
            "putenv('SMTP_HOST=%s'); require 'config/bootstrap.php'; echo (new App\\Service\\QueueService())->processNext('default', 1);",
            addslashes($host)
        );

        return (int)$this->finishPhpProcess($this->startPhpProcess($script));
    }

    private function runWorkerWithSmtpEndpoint(string $host, int $port): int
    {
        $script = sprintf(
            "putenv('SMTP_HOST=%s'); putenv('SMTP_PORT=%d'); require 'config/bootstrap.php'; "
            . "echo (new App\\Service\\QueueService())->processNext('default', 1);",
            addslashes($host),
            $port
        );

        return (int)$this->finishPhpProcess($this->startPhpProcess($script));
    }

    private function startRejectingSmtpServer(): array
    {
        $script = <<<'PHP'
$server = stream_socket_server('tcp://0.0.0.0:1026', $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error);
    exit(1);
}
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
$client = stream_socket_accept($server, 30);
if ($client === false) {
    exit(0);
}
fwrite($client, "220 synthetic smtp\r\n");
while (($line = fgets($client)) !== false) {
    $command = trim($line);
    if (str_starts_with($command, 'EHLO') || str_starts_with($command, 'HELO')) {
        fwrite($client, "250 synthetic smtp\r\n");
    } elseif (str_starts_with($command, 'RCPT TO')) {
        fwrite($client, "550 5.1.1 synthetic rejection before DATA\r\n");
    } elseif (str_starts_with($command, 'QUIT')) {
        fwrite($client, "221 bye\r\n");
        break;
    } else {
        fwrite($client, "250 ok\r\n");
    }
}
fclose($client);
PHP;

        return $this->startPhpProcess($script);
    }

    private function startAcceptingSmtpServer(string $markerPath): array
    {
        $marker = var_export($markerPath, true);
        $script = <<<PHP
\$server = stream_socket_server('tcp://0.0.0.0:1026', \$errno, \$error);
if (\$server === false) {
    fwrite(STDERR, \$error);
    exit(1);
}
fwrite(STDOUT, "ready\\n");
fflush(STDOUT);
while (true) {
    \$client = stream_socket_accept(\$server, 60);
    if (\$client === false) {
        continue;
    }
    fwrite(\$client, "220 synthetic smtp\\r\\n");
    \$inData = false;
    while ((\$line = fgets(\$client)) !== false) {
        \$command = rtrim(\$line, "\\r\\n");
        if (\$inData) {
            if (\$command === '.') {
                fwrite(\$client, "250 2.0.0 accepted\\r\\n");
                \$count = (int)@file_get_contents({$marker});
                file_put_contents({$marker}, (string)(\$count + 1), LOCK_EX);
                \$inData = false;
            }
            continue;
        }
        if (str_starts_with(\$command, 'EHLO') || str_starts_with(\$command, 'HELO')) {
            fwrite(\$client, "250 synthetic smtp\\r\\n");
        } elseif (str_starts_with(\$command, 'DATA')) {
            fwrite(\$client, "354 send message\\r\\n");
            \$inData = true;
        } elseif (str_starts_with(\$command, 'QUIT')) {
            fwrite(\$client, "221 bye\\r\\n");
            break;
        } else {
            fwrite(\$client, "250 ok\\r\\n");
        }
    }
    fclose(\$client);
}
PHP;

        return $this->startPhpProcess($script);
    }

    private function releaseAdvisoryLock($connection, int $advisoryKey): void
    {
        $connection->execute('SELECT pg_advisory_unlock(:lock_key)', ['lock_key' => $advisoryKey]);
    }

    private function interruptWorkerDuringSmtpDelivery(int $jobId): void
    {
        $smtpScript = <<<'PHP'
$server = stream_socket_server('tcp://0.0.0.0:1026', $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error);
    exit(1);
}
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
$client = stream_socket_accept($server, 30);
if ($client === false) {
    exit(0);
}
fwrite($client, "220 synthetic smtp\r\n");
$inData = false;
while (($line = fgets($client)) !== false) {
    $command = trim($line);
    if ($inData) {
        if ($command === '.') {
            sleep(600);
        }
        continue;
    }
    if (str_starts_with($command, 'EHLO') || str_starts_with($command, 'HELO')) {
        fwrite($client, "250 synthetic smtp\r\n");
    } elseif (str_starts_with($command, 'DATA')) {
        fwrite($client, "354 send message\r\n");
        $inData = true;
    } elseif (str_starts_with($command, 'QUIT')) {
        fwrite($client, "221 bye\r\n");
        break;
    } else {
        fwrite($client, "250 ok\r\n");
    }
}
PHP;
        $smtpServer = $this->startPhpProcess($smtpScript);
        $this->waitForProcessReady($smtpServer);
        $workerScript = "putenv('SMTP_HOST=127.0.0.1'); putenv('SMTP_PORT=1026'); "
            . "putenv('SMTP_TIMEOUT_SECONDS=120'); putenv('QUEUE_DEFAULT_TIMEOUT_SECONDS=120'); "
            . "putenv('QUEUE_DEFAULT_LEASE_SECONDS=130'); require 'config/bootstrap.php'; "
            . "echo (new App\\Service\\QueueService())->processNext('default', 1);";
        $worker = $this->startPhpProcess($workerScript);

        try {
            $running = false;
            for ($attempt = 0; $attempt < 50; $attempt++) {
                if ($this->job($jobId)['status'] === 'running') {
                    $running = true;
                    break;
                }
                usleep(100_000);
            }
            self::assertTrue($running, 'Worker must claim the event before it is interrupted.');

            [$workerProcess, $workerPipes] = $worker;
            proc_terminate($workerProcess, 15);
            fclose($workerPipes[1]);
            fclose($workerPipes[2]);
            proc_close($workerProcess);
            $worker = null;
        } finally {
            if ($worker !== null) {
                [$workerProcess, $workerPipes] = $worker;
                proc_terminate($workerProcess, 15);
                fclose($workerPipes[1]);
                fclose($workerPipes[2]);
                proc_close($workerProcess);
            }
            [$smtpProcess, $smtpPipes] = $smtpServer;
            proc_terminate($smtpProcess, 15);
            fclose($smtpPipes[1]);
            fclose($smtpPipes[2]);
            proc_close($smtpProcess);
        }

        ConnectionManager::get('default')->execute(
            "UPDATE queued_jobs SET lease_until = NOW() - INTERVAL '1 second' WHERE id = :id",
            ['id' => $jobId]
        );
    }

    private function waitForProcessReady(array $runningProcess): void
    {
        [, $pipes] = $runningProcess;
        $read = [$pipes[1]];
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, 5) !== 1 || trim((string)fgets($pipes[1])) !== 'ready') {
            throw new RuntimeException('Synthetic SMTP hold server did not start.');
        }
    }

    private function startPhpProcess(string $script): array
    {
        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3)
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start isolated worker subprocess.');
        }
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    private function finishPhpProcess(array $runningProcess): string
    {
        [$process, $pipes] = $runningProcess;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException(sprintf(
                'Worker subprocess failed with exit code %d: %s',
                $exitCode,
                trim((string)$stderr)
            ));
        }

        return trim((string)$stdout);
    }
}
