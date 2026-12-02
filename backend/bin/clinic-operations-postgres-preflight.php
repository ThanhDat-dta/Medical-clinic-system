<?php
declare(strict_types=1);

use App\Test\Support\ClinicOperationsDatabasePreflight;
use App\Test\Support\ClinicOperationsIntegrationTarget;
use App\Test\Support\PdoClinicOperationsPreflightConnection;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor'
    . DIRECTORY_SEPARATOR . 'autoload.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR
    . 'Support' . DIRECTORY_SEPARATOR . 'ClinicOperationsIntegrationTarget.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR
    . 'Support' . DIRECTORY_SEPARATOR . 'ClinicOperationsPreflightConnection.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR
    . 'Support' . DIRECTORY_SEPARATOR . 'PdoClinicOperationsPreflightConnection.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR
    . 'Support' . DIRECTORY_SEPARATOR . 'ClinicOperationsDatabasePreflight.php';

function readHiddenPassword(): string
{
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN)
        || !function_exists('exec')
    ) {
        throw new RuntimeException('Preflight password requires an interactive terminal.');
    }

    $output = [];
    $status = 1;
    exec('stty -echo 2>/dev/null', $output, $status);
    if ($status !== 0) {
        throw new RuntimeException('Could not disable terminal echo for password entry.');
    }

    $password = false;
    $restoreOutput = [];
    $restoreStatus = 1;

    try {
        fwrite(STDOUT, 'Password for migration_operator: ');
        fflush(STDOUT);
        $password = fgets(STDIN);
    } finally {
        exec('stty echo 2>/dev/null', $restoreOutput, $restoreStatus);
        fwrite(STDOUT, PHP_EOL);
    }

    if ($restoreStatus !== 0) {
        throw new RuntimeException('Terminal echo could not be restored; stop and inspect the terminal.');
    }
    if (!is_string($password)) {
        throw new RuntimeException('Preflight password input was not received.');
    }

    $password = rtrim($password, "\r\n");
    if ($password === '') {
        throw new RuntimeException('Preflight password cannot be empty.');
    }

    return $password;
}

try {
    $target = ClinicOperationsIntegrationTarget::fromEnvironment(
        dirname(__DIR__, 2),
        false
    );

    $password = readHiddenPassword();
    try {
        $results = ClinicOperationsDatabasePreflight::run(
            $target->targetIdentity(),
            static fn(): PdoClinicOperationsPreflightConnection =>
                new PdoClinicOperationsPreflightConnection(
                    $target->connectReadOnlyPreflight('migration_operator', $password)
                )
        );
    } finally {
        $password = '';
        unset($password);
    }

    fwrite(STDOUT, "DATABASE_PREFLIGHT_PASS\n");
    foreach ($results as $check => $status) {
        fwrite(STDOUT, $check . '=' . $status . "\n");
    }
} catch (\Throwable $failure) {
    fwrite(STDERR, 'DATABASE_PREFLIGHT_BLOCKED: ' . $failure->getMessage() . "\n");
    exit(1);
}
