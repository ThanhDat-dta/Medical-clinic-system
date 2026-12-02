<?php
declare(strict_types=1);

$backendRoot = dirname(__DIR__, 2);
$repositoryRoot = dirname($backendRoot);
require_once __DIR__ . DIRECTORY_SEPARATOR . 'phase3-test-database.php';

function refuse(string $message, int $exitCode = 2): never
{
    fwrite(STDERR, "Phase 3 isolated test runner: {$message}\n");
    exit($exitCode);
}

function requiredEnvironmentValue(string $name): string
{
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        refuse("required environment variable {$name} is missing.");
    }

    return $value;
}

function manifestValue(array $manifest, string $section, string $key): string
{
    $value = $manifest[$section][$key] ?? null;
    if (!is_string($value) || trim($value) === '') {
        refuse("isolation manifest field {$section}.{$key} is missing.");
    }

    return $value;
}

function isIpAddress(string $address): bool
{
    return filter_var(trim($address, '[]'), FILTER_VALIDATE_IP) !== false;
}

function validateApprovedTimestamp(string $timestamp, string $field): int
{
    $parsed = strtotime($timestamp);
    if ($parsed === false) {
        refuse("isolation manifest {$field} must be a valid timestamp.");
    }

    return $parsed;
}

function validateConfiguration(string $repositoryRoot): array
{
    $manifestPath = requiredEnvironmentValue('PHASE3_TEST_ISOLATION_MANIFEST');
    $resolvedManifestPath = realpath($manifestPath);
    if ($resolvedManifestPath === false || !is_file($resolvedManifestPath)) {
        refuse('PHASE3_TEST_ISOLATION_MANIFEST must point to an existing manifest file.');
    }
    $repositoryPrefix = strtolower(rtrim($repositoryRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    if (str_starts_with(strtolower($resolvedManifestPath), $repositoryPrefix)) {
        refuse('the approval manifest must be stored outside the repository.');
    }

    $manifestJson = file_get_contents($resolvedManifestPath);
    if ($manifestJson === false) {
        refuse('the approval manifest could not be read.');
    }
    try {
        $manifest = json_decode($manifestJson, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        refuse('the approval manifest is not valid JSON.');
    }
    if (!is_array($manifest)) {
        refuse('the approval manifest must contain a JSON object.');
    }

    if (manifestValue($manifest, 'approval', 'status') !== 'APPROVED') {
        refuse('the isolation manifest is not explicitly approved by an operator.');
    }
    manifestValue($manifest, 'approval', 'approved_by');
    $environmentId = manifestValue($manifest, 'approval', 'environment_id');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,79}$/', $environmentId)) {
        refuse('the isolation manifest environment_id has an invalid format.');
    }
    $approvedAt = validateApprovedTimestamp(
        manifestValue($manifest, 'approval', 'approved_at'),
        'approval.approved_at'
    );
    $expiresAt = validateApprovedTimestamp(
        manifestValue($manifest, 'approval', 'expires_at'),
        'approval.expires_at'
    );
    if ($approvedAt > time() || $expiresAt <= time() || $expiresAt <= $approvedAt) {
        refuse('the isolation approval is not currently valid.');
    }

    $apiBaseUrl = rtrim(requiredEnvironmentValue('PHASE3_TEST_API_BASE_URL'), '/');
    $approvedApiBaseUrl = rtrim(manifestValue($manifest, 'api', 'base_url'), '/');
    $instanceId = manifestValue($manifest, 'api', 'instance_id');
    if ($apiBaseUrl !== $approvedApiBaseUrl) {
        refuse('PHASE3_TEST_API_BASE_URL does not exactly match the approved API target.');
    }
    $apiParts = parse_url($apiBaseUrl);
    if (!is_array($apiParts)
        || !in_array(strtolower((string)($apiParts['scheme'] ?? '')), ['http', 'https'], true)
        || !isset($apiParts['host'], $apiParts['port'])
        || !isIpAddress((string)$apiParts['host'])
        || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($apiParts)) !== []
        || in_array((int)$apiParts['port'], [5173, 8080], true)
    ) {
        refuse('the API target must use an explicitly approved IP and port, not the existing frontend/backend ports.');
    }

    $databaseHost = requiredEnvironmentValue('PHASE3_TEST_DB_HOST');
    $databasePort = requiredEnvironmentValue('PHASE3_TEST_DB_PORT');
    $databaseName = requiredEnvironmentValue('PHASE3_TEST_DB_DATABASE');
    $databaseUsername = requiredEnvironmentValue('PHASE3_TEST_DB_USERNAME');
    $databasePassword = requiredEnvironmentValue('PHASE3_TEST_DB_PASSWORD');
    $approvedDatabaseHost = manifestValue($manifest, 'database', 'host_ip');
    $approvedDatabasePort = manifestValue($manifest, 'database', 'port');
    $approvedDatabaseName = manifestValue($manifest, 'database', 'name');
    $systemIdentifier = manifestValue($manifest, 'database', 'system_identifier');
    $databaseOid = manifestValue($manifest, 'database', 'database_oid');

    if (!isIpAddress($databaseHost)
        || !sameIpAddress($databaseHost, $approvedDatabaseHost)
        || $databasePort !== $approvedDatabasePort
        || $databaseName !== $approvedDatabaseName
        || stripos($databaseName, 'clinic_booking') !== false
        || !preg_match(
            '/\A(?:mcs_phase3_test_[a-z0-9_]+|mcs_doctor_transfer_test_20261113|mcs_txn_test_v28_20261126)\z/i',
            $databaseName
        )
        || !ctype_digit($databasePort)
        || (int)$databasePort < 1
        || (int)$databasePort > 65535
        || !ctype_digit($systemIdentifier)
        || !ctype_digit($databaseOid)
        || (int)$databaseOid < 1
    ) {
        refuse('database target does not match the approved dedicated Phase 3 test database.');
    }

    return [
        'api_base_url' => $apiBaseUrl,
        'api_instance_id' => $instanceId,
        'environment_id' => $environmentId,
        'approval_manifest' => $manifest,
        'database_host' => trim($databaseHost, '[]'),
        'database_port' => $databasePort,
        'database_name' => $databaseName,
        'database_username' => $databaseUsername,
        'database_password' => $databasePassword,
        'database_system_identifier' => $systemIdentifier,
        'database_oid' => $databaseOid,
    ];
}

function verifyDatabaseIdentity(array $configuration): array
{
    if (!extension_loaded('pdo_pgsql')) {
        refuse('PHP pdo_pgsql is required for read-only database identity verification.');
    }

    try {
        $connection = connectVerifiedPhase3TestDatabase($configuration);
        $readiness = \App\Service\Phase3IdentityReadiness::verify(
            ['database_name' => $configuration['database_name']],
            static function (string $query, array $parameters) use ($connection): array {
                $statement = $connection->prepare($query);
                $statement->execute($parameters);

                return $statement->fetchAll(PDO::FETCH_ASSOC);
            }
        );
        $identity = $readiness['identity'];
        if ($readiness['status'] !== 'READY'
            || ($identity['system_identifier'] ?? null) !== $configuration['database_system_identifier']
            || ($identity['database_name'] ?? null) !== $configuration['database_name']
            || ($identity['database_oid'] ?? null) !== $configuration['database_oid']
            || !sameIpAddress((string)($identity['server_address'] ?? ''), $configuration['database_host'])
            || ($identity['server_port'] ?? null) !== $configuration['database_port']
            || ($identity['schema_name'] ?? null) !== 'public'
            || ($identity['schema_oid'] ?? null) !== $configuration['schema_oid']
            || $readiness['schema_revision'] !== $configuration['schema_revision']
            || $readiness['schema_manifest_sha256'] !== $configuration['schema_manifest_sha256']
        ) {
            throw new RuntimeException('Database schema identity mismatch.');
        }

        return $identity;
    } catch (Throwable) {
        refuse('read-only database identity verification failed; no tests were started.');
    }
}

$configuration = validateConfiguration($repositoryRoot);
if (in_array('--validate-only', $argv, true)) {
    fwrite(
        STDOUT,
        "Configuration matches the manifest. API-DB binding is NOT READY; database identity was not checked; PHPUnit was not run.\n"
    );
    exit(0);
}

$phpunitEntry = $backendRoot . DIRECTORY_SEPARATOR . 'vendor'
    . DIRECTORY_SEPARATOR . 'phpunit' . DIRECTORY_SEPARATOR . 'phpunit'
    . DIRECTORY_SEPARATOR . 'phpunit';
$phpunitConfiguration = $backendRoot . DIRECTORY_SEPARATOR . 'phpunit.phase3-isolated.xml';
if (!is_file($phpunitEntry) || !is_file($phpunitConfiguration)) {
    refuse('Composer dependencies or the isolated PHPUnit configuration are missing; no database was accessed.');
}

require $backendRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ClinicOperationsIntegrationTarget.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'Phase3IdentityHandshake.php';

$apiParts = parse_url($configuration['api_base_url']);
if (!is_array($apiParts) || !in_array($apiParts['path'] ?? '', ['', '/'], true)) {
    refuse('the approved API base URL must not contain a path.');
}
$configuration['schema_oid'] = manifestValue($configuration['approval_manifest'], 'database', 'schema_oid');
$keyId = manifestValue($configuration['approval_manifest'], 'api', 'key_id');
$secret = requiredEnvironmentValue('PHASE3_IDENTITY_HMAC_SECRET');
try {
    \App\Service\Phase3IdentityConfig::validate([
        'enabled' => true,
        'secret' => $secret,
        'key_id' => $keyId,
        'environment_id' => $configuration['environment_id'],
        'instance_id' => $configuration['api_instance_id'],
        'database_name' => $configuration['database_name'],
    ]);
    $sourceManifest = \App\Test\Support\ClinicOperationsIntegrationTarget::verifySourceManifest($repositoryRoot);
} catch (Throwable) {
    refuse('identity configuration or schema source manifest is invalid.');
}
$configuration['schema_revision'] = \App\Service\Phase3IdentityReadiness::SCHEMA_REVISION;
$configuration['schema_manifest_sha256'] = strtolower($sourceManifest['digest']);
if (!preg_match('/\A[1-9][0-9]*\z/', $configuration['schema_oid'])
    || $configuration['schema_manifest_sha256'] !== \App\Service\Phase3IdentityReadiness::SCHEMA_MANIFEST_SHA256
) {
    refuse('approved schema identity or endpoint schema digest is inconsistent.');
}

$identity = verifyDatabaseIdentity($configuration);
$expected = [
    'key_id' => $keyId,
    'environment_id' => $configuration['environment_id'],
    'instance_id' => $configuration['api_instance_id'],
    'system_identifier' => $configuration['database_system_identifier'],
    'database_name' => $configuration['database_name'],
    'database_oid' => $configuration['database_oid'],
    'server_address' => inet_ntop(inet_pton($configuration['database_host'])),
    'server_port' => $configuration['database_port'],
    'schema_name' => 'public',
    'schema_oid' => $configuration['schema_oid'],
    'schema_revision' => $configuration['schema_revision'],
    'schema_manifest_sha256' => $configuration['schema_manifest_sha256'],
];
$client = new \GuzzleHttp\Client();
try {
    Phase3IdentityHandshake::verify(
        $expected,
        $secret,
        static function (array $headers, array $body) use ($client, $configuration): array {
            $response = $client->request('POST', $configuration['api_base_url'] . '/internal/phase3-identity', [
                'headers' => $headers,
                'json' => $body,
                'allow_redirects' => false,
                'http_errors' => false,
                'timeout' => 5,
                'connect_timeout' => 3,
                'read_timeout' => 5,
                'proxy' => '',
                'stream' => true,
            ]);
            $stream = $response->getBody();
            $responseBody = '';
            while (!$stream->eof() && strlen($responseBody) <= 65536) {
                $chunk = $stream->read(65537 - strlen($responseBody));
                if ($chunk === '' && !$stream->eof()) {
                    throw new RuntimeException('API identity response could not be read.');
                }
                $responseBody .= $chunk;
            }

            return [
                'status' => $response->getStatusCode(),
                'signature' => $response->getHeaderLine('X-Phase3-Response-Signature'),
                'body' => $responseBody,
            ];
        },
        static fn(): int => time()
    );
} catch (Throwable) {
    refuse('API identity handshake failed; no tests were started.');
}
unset($secret, $identity);

$environment = getenv();
if (!is_array($environment)) {
    refuse('the process environment could not be read safely.');
}
$environment['DB_HOST'] = $configuration['database_host'];
$environment['DB_PORT'] = $configuration['database_port'];
$environment['DB_DATABASE'] = $configuration['database_name'];
$environment['DB_USERNAME'] = $configuration['database_username'];
$environment['DB_PASSWORD'] = $configuration['database_password'];
$environment['PHASE3_API_BASE_URL'] = $configuration['api_base_url'];
$environment['PHASE3_ISOLATED_RUNNER'] = '1';
$environment['PHASE3_EXPECTED_DB_SYSTEM_IDENTIFIER'] = $configuration['database_system_identifier'];
$environment['PHASE3_EXPECTED_DB_OID'] = $configuration['database_oid'];
unset($environment['PHASE3_IDENTITY_HMAC_SECRET']);

$process = proc_open(
    [
        PHP_BINARY,
        $phpunitEntry,
        '--configuration',
        $phpunitConfiguration,
    ],
    [
        0 => STDIN,
        1 => STDOUT,
        2 => STDERR,
    ],
    $pipes,
    $backendRoot,
    $environment
);
if (!is_resource($process)) {
    refuse('PHPUnit could not be started.');
}

exit(proc_close($process));
