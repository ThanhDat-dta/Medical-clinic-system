<?php
declare(strict_types=1);

$backendRoot = dirname(__DIR__, 2);
require $backendRoot . DIRECTORY_SEPARATOR . 'vendor'
    . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'phase3-test-database.php';

if (getenv('PHASE3_ISOLATED_RUNNER') !== '1') {
    throw new RuntimeException('Phase 3 tests must be started by the isolated test runner.');
}

throw new RuntimeException(
    'API-DB binding is NOT READY; independent PostgreSQL system_identifier, database OID and v28 schema-stamp verification is required.'
);

$databaseName = getenv('DB_DATABASE');
if ($databaseName === false
    || stripos($databaseName, 'clinic_booking') !== false
    || !preg_match(
        '/^(?:mcs_phase3_test_[a-z0-9_]+|mcs_doctor_transfer_test_20261113|mcs_txn_test_v28_20261126)$/i',
        $databaseName
    )
) {
    throw new RuntimeException('Phase 3 tests require an explicitly named isolated test database.');
}

$requiredVariables = [
    'DB_HOST',
    'DB_PORT',
    'DB_USERNAME',
    'DB_PASSWORD',
    'PHASE3_EXPECTED_DB_SYSTEM_IDENTIFIER',
    'PHASE3_EXPECTED_DB_OID',
];
$databaseConfiguration = [];
foreach ($requiredVariables as $name) {
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        throw new RuntimeException(sprintf('%s is required for isolated Phase 3 tests.', $name));
    }
    $databaseConfiguration[$name] = $value;
}
$databaseConfiguration['DB_DATABASE'] = $databaseName;
if (!filter_var(trim($databaseConfiguration['DB_HOST'], '[]'), FILTER_VALIDATE_IP)
    || !ctype_digit($databaseConfiguration['DB_PORT'])
    || (int)$databaseConfiguration['DB_PORT'] < 1
    || (int)$databaseConfiguration['DB_PORT'] > 65535
) {
    throw new RuntimeException('Phase 3 DB host and port must be explicit IP/port values.');
}

$apiParts = parse_url((string)getenv('PHASE3_API_BASE_URL'));
if (!is_array($apiParts)
    || !in_array(strtolower((string)($apiParts['scheme'] ?? '')), ['http', 'https'], true)
    || !isset($apiParts['host'], $apiParts['port'])
    || !filter_var(trim((string)$apiParts['host'], '[]'), FILTER_VALIDATE_IP)
    || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($apiParts)) !== []
    || in_array((int)$apiParts['port'], [5173, 8080], true)
) {
    throw new RuntimeException('Phase 3 API target must be an explicit IP and port other than 5173/8080.');
}

try {
    $connection = connectVerifiedPhase3TestDatabase([
        'database_host' => $databaseConfiguration['DB_HOST'],
        'database_port' => $databaseConfiguration['DB_PORT'],
        'database_name' => $databaseConfiguration['DB_DATABASE'],
        'database_username' => $databaseConfiguration['DB_USERNAME'],
        'database_password' => $databaseConfiguration['DB_PASSWORD'],
        'database_system_identifier' => $databaseConfiguration['PHASE3_EXPECTED_DB_SYSTEM_IDENTIFIER'],
        'database_oid' => $databaseConfiguration['PHASE3_EXPECTED_DB_OID'],
    ]);
} catch (Throwable) {
    throw new RuntimeException('Phase 3 database identity verification failed; tests were not started.');
}

$GLOBALS['PHASE3_ISOLATED_TEST_DATABASE'] = $connection;
