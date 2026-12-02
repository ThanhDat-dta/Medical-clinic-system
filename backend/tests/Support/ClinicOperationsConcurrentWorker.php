<?php
declare(strict_types=1);

fwrite(STDERR, "Transaction worker NOT READY: verified run-bound lease and persistent quarantine are required.\n");
exit(2);

use App\Service\ClinicTransactionOutcomeException;
use App\Test\Support\ClinicOperationsIntegrationTarget;

require dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'vendor'
    . DIRECTORY_SEPARATOR . 'autoload.php';
require __DIR__ . DIRECTORY_SEPARATOR . 'ClinicOperationsIntegrationTarget.php';

function workerInteger(array $arguments, string $key): int
{
    $value = filter_var($arguments[$key] ?? null, FILTER_VALIDATE_INT);
    if ($value === false || $value < 1) {
        throw new RuntimeException('INVALID_WORKER_REQUEST');
    }

    return $value;
}

function workerString(array $arguments, string $key, int $maxLength = 128): string
{
    $value = $arguments[$key] ?? null;
    if (!is_string($value) || trim($value) === '' || strlen($value) > $maxLength) {
        throw new RuntimeException('INVALID_WORKER_REQUEST');
    }

    return $value;
}

function workerDomainCode(Throwable $failure): string
{
    $message = $failure->getMessage();
    $allowed = [
        'CHECK_IN_NOT_FOUND',
        'DOCTOR_NOT_ASSIGNED',
        'ENCOUNTER_IN_PROGRESS',
        'IDEMPOTENCY_KEY_REUSED',
        'INTEGRATION_NOT_ENABLED',
        'INVALID_READMISSION',
        'INVALID_WORKER_REQUEST',
        'NO_ACTIVE_SCHEDULE_OR_ROOM',
        'PATIENT_OR_DOCTOR_NOT_FOUND',
        'QUEUE_ENTRY_NOT_CALLED',
        'QUEUE_ENTRY_NOT_FOUND',
        'READMISSION_NOT_ALLOWED',
    ];

    return in_array($message, $allowed, true) ? $message : 'OPERATION_FAILED';
}

try {
    $line = fgets(STDIN);
    $request = is_string($line) ? json_decode($line, true, 16, JSON_THROW_ON_ERROR) : null;
    if (!is_array($request)
        || !is_string($request['action'] ?? null)
        || !is_array($request['arguments'] ?? null)
    ) {
        throw new RuntimeException('INVALID_WORKER_REQUEST');
    }
    if (getenv('CLINIC_TXN_TEST_ENABLE') !== '1') {
        throw new RuntimeException('INTEGRATION_NOT_ENABLED');
    }

    $repositoryRoot = dirname(__DIR__, 3);
    $target = ClinicOperationsIntegrationTarget::fromEnvironment($repositoryRoot);
    $workerName = 'worker-' . bin2hex(random_bytes(6));
    $pdo = $target->connect($workerName . '-v');
    $connection = $target->createCakeConnection($workerName . '-cake');
    $service = $target->createOperationsService($connection);

    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    stream_set_timeout(STDIN, 20);
    if (trim((string)fgets(STDIN)) !== 'GO') {
        throw new RuntimeException('WORKER_BARRIER_TIMEOUT');
    }

    $arguments = $request['arguments'];
    $result = match ($request['action']) {
        'create_walk_in' => $service->createWalkIn(
            [
                'patient_id' => workerInteger($arguments, 'patient_id'),
                'doctor_id' => workerInteger($arguments, 'doctor_id'),
                'doctor_schedule_id' => workerInteger($arguments, 'doctor_schedule_id'),
            ],
            workerInteger($arguments, 'actor_id'),
            workerString($arguments, 'key'),
            null
        ),
        'call_queue_entry' => $service->callQueueEntry(
            workerInteger($arguments, 'entry_id'),
            workerInteger($arguments, 'actor_id'),
            null
        ),
        'skip_queue_entry' => $service->skipQueueEntry(
            workerInteger($arguments, 'entry_id'),
            workerString($arguments, 'reason'),
            workerInteger($arguments, 'actor_id'),
            workerString($arguments, 'key'),
            null
        ),
        'readmission' => $service->readmission(
            workerInteger($arguments, 'previous_check_in_id'),
            workerString($arguments, 'reason'),
            workerInteger($arguments, 'doctor_id'),
            workerInteger($arguments, 'doctor_schedule_id'),
            workerInteger($arguments, 'actor_id'),
            workerString($arguments, 'key'),
            null
        ),
        'accept_encounter' => $service->acceptQueueEntry(
            workerInteger($arguments, 'entry_id'),
            workerInteger($arguments, 'doctor_id'),
            workerInteger($arguments, 'actor_id'),
            workerString($arguments, 'key'),
            null
        ),
        'complete_encounter' => $service->completeEncounter(
            workerInteger($arguments, 'encounter_id'),
            workerInteger($arguments, 'doctor_id'),
            workerInteger($arguments, 'actor_id'),
            null
        ),
        default => throw new RuntimeException('INVALID_WORKER_REQUEST'),
    };

    fwrite(STDOUT, json_encode([
        'status' => 'ok',
        'outcome' => ClinicTransactionOutcomeException::COMMITTED,
        'automatic_retry' => false,
        'result' => $result,
    ], JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
    unset($pdo);
    exit(0);
} catch (ClinicTransactionOutcomeException $failure) {
    fwrite(STDOUT, json_encode([
        'status' => 'error',
        'outcome' => $failure->outcome,
        'automatic_retry' => false,
        'error' => workerDomainCode($failure),
    ], JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
    exit(0);
} catch (Throwable $failure) {
    fwrite(STDOUT, json_encode([
        'status' => 'error',
        'outcome' => null,
        'automatic_retry' => false,
        'error' => workerDomainCode($failure),
    ], JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
    exit(1);
}
