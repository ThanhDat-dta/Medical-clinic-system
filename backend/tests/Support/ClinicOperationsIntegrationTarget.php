<?php
declare(strict_types=1);

namespace App\Test\Support;

use PDO;
use RuntimeException;
use Throwable;
use Cake\Database\Connection;
use Cake\ORM\Locator\TableLocator;
use App\Service\ClinicOperationsService;

final class ClinicOperationsIntegrationTarget
{
    public const SCHEMA_REVISION = 'v28';
    private const REVISION_MIGRATION = 'database/migrations/schema_v28_chat_ai_idempotency_reservations.sql';

    private function __construct(
        private readonly array $approval,
        private readonly array $target,
        private readonly ?string $username,
        private readonly ?string $password,
        private readonly string $applicationNamePrefix
    ) {
    }

    public static function fromEnvironment(
        string $repositoryRoot,
        bool $requireRuntimeCredentials = true
    ): self
    {
        $configPath = self::requiredEnvironmentValue('CLINIC_TXN_TEST_TARGET_FILE');
        $resolvedPath = self::assertExternalConfigurationPath($configPath, $repositoryRoot);

        $contents = file_get_contents($resolvedPath);
        if ($contents === false) {
            throw new RuntimeException('Approved integration target could not be read.');
        }
        try {
            $configuration = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Approved integration target is not valid JSON.');
        }
        if (!is_array($configuration)) {
            throw new RuntimeException('Approved integration target must be a JSON object.');
        }

        $manifest = self::verifySourceManifest($repositoryRoot);
        self::assertManifestApproved($manifest, $configuration);
        $approval = $configuration['approval'] ?? null;
        $target = $configuration['target'] ?? null;
        if (!is_array($approval) || !is_array($target)) {
            throw new RuntimeException('Approved integration target is incomplete.');
        }
        self::assertApproval($approval);
        self::assertTarget($target);
        if (!hash_equals(
            strtolower($manifest['digest']),
            strtolower((string)$target['schema_manifest_sha256'])
        )) {
            throw new RuntimeException('Target schema manifest does not match the reviewed source manifest.');
        }

        $username = null;
        $password = null;
        if ($requireRuntimeCredentials) {
            $username = self::requiredEnvironmentValue('CLINIC_TXN_TEST_DB_USERNAME');
            $password = self::requiredEnvironmentValue('CLINIC_TXN_TEST_DB_PASSWORD');
            if (!hash_equals((string)$target['username'], $username)) {
                throw new RuntimeException('Runtime database user does not match the approved target.');
            }
        }

        return new self(
            $approval,
            $target,
            $username,
            $password,
            (string)$target['application_name_prefix']
        );
    }

    public static function verifySourceManifest(string $repositoryRoot): array
    {
        $manifestPath = $repositoryRoot . DIRECTORY_SEPARATOR . 'database'
            . DIRECTORY_SEPARATOR . 'schema-manifest.json';
        $contents = file_get_contents($manifestPath);
        if ($contents === false) {
            throw new RuntimeException('Schema manifest is missing.');
        }
        try {
            $manifest = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Schema manifest is not valid JSON.');
        }
        if (!is_array($manifest)
            || !is_array($manifest['files'] ?? null)
            || !is_array($manifest['execution_order'] ?? null)
            || !is_array($manifest['setup_scripts'] ?? null)
            || !is_array($manifest['blockers'] ?? null)
            || !is_array($manifest['operator_baseline_decision'] ?? null)
        ) {
            throw new RuntimeException('Schema manifest is incomplete.');
        }
        $baselineDecision = $manifest['operator_baseline_decision'];
        if (($baselineDecision['status'] ?? null) !== 'CONFIRMED'
            || ($baselineDecision['selected_path'] ?? null)
                !== 'database/migrations/production_setup.sql'
            || ($baselineDecision['seed_policy'] ?? null)
                !== 'Do not run database/seeds/seed.sql for the Phase 3 synthetic baseline.'
        ) {
            throw new RuntimeException('Operator-selected synthetic schema baseline is missing or unsupported.');
        }

        $filesByPath = [];
        foreach ($manifest['files'] as $file) {
            if (!is_array($file)
                || !is_string($file['path'] ?? null)
                || !preg_match('/^[A-F0-9]{64}$/', (string)($file['sha256'] ?? ''))
            ) {
                throw new RuntimeException('Schema manifest contains an invalid file entry.');
            }
            $path = $repositoryRoot . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $file['path']);
            $actualHash = is_file($path) ? hash_file('sha256', $path) : false;
            if (!is_string($actualHash) || !hash_equals($file['sha256'], strtoupper($actualHash))) {
                throw new RuntimeException('Schema source does not match its approved manifest hash.');
            }
            $filesByPath[$file['path']] = $file;
        }

        $orderedPaths = $manifest['execution_order'];
        if (count($orderedPaths) !== count(array_unique($orderedPaths))
            || array_diff($orderedPaths, array_keys($filesByPath)) !== []
            || array_diff(array_keys($filesByPath), $orderedPaths) !== []
        ) {
            throw new RuntimeException('Schema manifest order does not cover each schema file exactly once.');
        }
        self::assertSourceRevision($orderedPaths);
        foreach ($manifest['setup_scripts'] as $script) {
            if (!is_array($script)
                || !is_string($script['path'] ?? null)
                || !preg_match('/^[A-F0-9]{64}$/', (string)($script['sha256'] ?? ''))
            ) {
                throw new RuntimeException('Schema manifest contains an invalid setup-script entry.');
            }
            $path = $repositoryRoot . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $script['path']);
            $actualHash = is_file($path) ? hash_file('sha256', $path) : false;
            if (!is_string($actualHash) || !hash_equals($script['sha256'], strtoupper($actualHash))) {
                throw new RuntimeException('Schema setup source does not match its manifest hash.');
            }
        }
        self::verifySetupOrdering($repositoryRoot, $manifest['execution_order']);

        $manifest['digest'] = self::manifestDigest($manifest);

        return $manifest;
    }

    public static function assertSourceRevision(array $orderedPaths): void
    {
        if (array_key_last($orderedPaths) === null
            || $orderedPaths[array_key_last($orderedPaths)] !== self::REVISION_MIGRATION
        ) {
            throw new RuntimeException('Schema manifest does not match the required source revision.');
        }
    }

    public static function manifestDigest(array $manifest): string
    {
        $filesByPath = [];
        foreach ($manifest['files'] as $file) {
            $filesByPath[$file['path']] = strtoupper($file['sha256']);
        }
        $parts = [];
        foreach ($manifest['execution_order'] as $path) {
            $parts[] = $path . '|' . ($filesByPath[$path] ?? '');
        }
        foreach ($manifest['setup_scripts'] as $script) {
            $parts[] = $script['path'] . '|' . strtoupper($script['sha256']);
        }
        $parts[] = 'manifest-status|' . ($manifest['status'] ?? '');
        $parts[] = 'manifest-blockers|' . json_encode($manifest['blockers'] ?? [], JSON_THROW_ON_ERROR);
        $baseline = $manifest['operator_baseline_decision'] ?? [];
        $parts[] = 'operator-baseline|' . json_encode([
            'status' => $baseline['status'] ?? null,
            'selected_path' => $baseline['selected_path'] ?? null,
            'seed_policy' => $baseline['seed_policy'] ?? null,
        ], JSON_THROW_ON_ERROR);

        return hash('sha256', implode("\n", $parts) . "\n");
    }

    public static function assertManifestApproved(array $manifest, array $configuration): void
    {
        if (($manifest['status'] ?? null) !== 'CONFIRMED') {
            throw new RuntimeException('Schema manifest is not operator-confirmed.');
        }
        if (($manifest['blockers'] ?? null) !== []) {
            throw new RuntimeException('Schema manifest has unresolved operator blockers.');
        }
        $expectedDigest = $configuration['approval']['schema_manifest_sha256'] ?? null;
        if (!is_string($expectedDigest)
            || !preg_match('/^[a-f0-9]{64}$/i', $expectedDigest)
            || !hash_equals($manifest['digest'], strtolower($expectedDigest))
        ) {
            throw new RuntimeException('Approved schema manifest identity does not match the source manifest.');
        }
    }

    public static function assertApproval(array $approval): void
    {
        if (($approval['status'] ?? null) !== 'APPROVED'
            || !is_string($approval['approved_by'] ?? null)
            || trim($approval['approved_by']) === ''
            || !is_string($approval['environment_id'] ?? null)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,79}$/', $approval['environment_id'])
            || !self::approvalIsCurrent($approval)
            || ($approval['network_isolated'] ?? false) !== true
            || ($approval['exclusive_writer_window'] ?? false) !== true
        ) {
            throw new RuntimeException('Integration target lacks current operator isolation approval.');
        }
    }

    public static function assertTarget(array $target): void
    {
        $requiredStrings = [
            'database_name',
            'database_oid',
            'system_identifier',
            'host_ip',
            'port',
            'username',
            'schema_name',
            'schema_oid',
            'schema_revision',
            'schema_manifest_sha256',
            'application_name_prefix',
        ];
        foreach ($requiredStrings as $key) {
            if (!is_string($target[$key] ?? null) || trim($target[$key]) === '') {
                throw new RuntimeException('Integration target is missing required identity fields.');
            }
        }
        if (!preg_match('/\Amcs_txn_test_v28_20261126\z/', $target['database_name'])
            || stripos($target['database_name'], 'clinic_booking') !== false
            || !ctype_digit($target['database_oid'])
            || !ctype_digit($target['system_identifier'])
            || !self::isPrivateOrLoopbackIp($target['host_ip'])
            || !preg_match('/^[0-9]{1,5}$/', $target['port'])
            || (int)$target['port'] < 1
            || (int)$target['port'] > 65535
            || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/i', $target['username'])
            || !preg_match('/^[a-z_][a-z0-9_]{0,62}$/i', $target['schema_name'])
            || !ctype_digit($target['schema_oid'])
            || $target['schema_revision'] !== self::SCHEMA_REVISION
            || !preg_match('/^[a-f0-9]{64}$/i', $target['schema_manifest_sha256'])
            || !preg_match('/^clinic_txn_it_[a-z0-9_]{2,12}:$/i', $target['application_name_prefix'])
        ) {
            throw new RuntimeException('Integration target identity is outside the approved synthetic scope.');
        }
    }

    public function connect(string $workerName = 'primary', bool $acquireSuiteLock = false): PDO
    {
        if ($this->username === null || $this->password === null) {
            throw new RuntimeException('Runtime database credentials are unavailable.');
        }
        if (!preg_match('/^[a-z0-9_-]{1,24}$/i', $workerName)) {
            throw new RuntimeException('Invalid integration worker name.');
        }
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('PDO PostgreSQL driver is unavailable.');
        }

        $applicationName = $this->applicationNamePrefix . $workerName;
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5;application_name=%s',
            $this->target['host_ip'],
            $this->target['port'],
            $this->target['database_name'],
            $applicationName
        );
        try {
            $pdo = new PDO($dsn, $this->username, $this->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
            ]);
            $this->verifyConnection($pdo, $applicationName);
            if ($acquireSuiteLock) {
                $this->acquireSuiteLock($pdo);
            }
        } catch (Throwable) {
            throw new RuntimeException('PostgreSQL integration target verification or connection failed.');
        }

        return $pdo;
    }

    public function connectReadOnlyPreflight(string $username, string $password): PDO
    {
        if ($username !== 'migration_operator' || $password === '') {
            throw new RuntimeException('Preflight requires the approved migration login.');
        }
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('PDO PostgreSQL driver is unavailable.');
        }

        $applicationName = $this->applicationNamePrefix . 'preflight';
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5;application_name=%s',
            $this->target['host_ip'],
            $this->target['port'],
            $this->target['database_name'],
            $applicationName
        );
        try {
            return new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
            ]);
        } catch (Throwable) {
            throw new RuntimeException('PostgreSQL read-only preflight connection failed or timed out.');
        }
    }

    public function runMandatoryDatabasePreflight(): void
    {
        $password = self::requiredEnvironmentValue('CLINIC_TXN_TEST_PREFLIGHT_PASSWORD');
        try {
            ClinicOperationsDatabasePreflight::run(
                $this->targetIdentity(),
                fn(): PdoClinicOperationsPreflightConnection => new PdoClinicOperationsPreflightConnection(
                    $this->connectReadOnlyPreflight('migration_operator', $password)
                )
            );
        } finally {
            $password = '';
            unset($password);
        }
    }

    public function verifyConnection(PDO $pdo, string $applicationName): void
    {
        $setName = $pdo->prepare('SELECT set_config(\'application_name\', :name, false)');
        $setName->execute(['name' => $applicationName]);
        $identity = $pdo->query(
            "SELECT (SELECT system_identifier::text FROM pg_control_system()) AS system_identifier,
                    current_database() AS database_name,
                    (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
                    host(inet_server_addr()) AS server_address,
                    inet_server_port()::text AS server_port,
                    current_user AS username,
                    current_schema() AS schema_name,
                    (SELECT oid::text FROM pg_namespace WHERE nspname = current_schema()) AS schema_oid"
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($identity)
            || $identity['system_identifier'] !== $this->target['system_identifier']
            || $identity['database_name'] !== $this->target['database_name']
            || $identity['database_oid'] !== $this->target['database_oid']
            || !self::sameIpAddress((string)$identity['server_address'], $this->target['host_ip'])
            || (string)$identity['server_port'] !== $this->target['port']
            || $identity['username'] !== $this->target['username']
            || $identity['schema_name'] !== $this->target['schema_name']
            || $identity['schema_oid'] !== $this->target['schema_oid']
        ) {
            throw new RuntimeException('Connected PostgreSQL identity differs from operator approval.');
        }
        $this->assertNoUnapprovedConnections($pdo);
    }

    public function expectedCakeConnectionConfig(string $workerName): array
    {
        if ($this->username === null || $this->password === null) {
            throw new RuntimeException('Runtime database credentials are unavailable.');
        }
        $applicationName = $this->applicationNamePrefix . $workerName;
        $quotedApplicationName = str_replace("'", "''", $applicationName);

        return [
            'driver' => \Cake\Database\Driver\Postgres::class,
            'host' => $this->target['host_ip'],
            'port' => (int)$this->target['port'],
            'username' => $this->username,
            'password' => $this->password,
            'database' => $this->target['database_name'],
            'schema' => $this->target['schema_name'],
            'encoding' => 'utf8',
            'cacheMetadata' => false,
            'flags' => [PDO::ATTR_PERSISTENT => false],
            'init' => ["SET application_name = '{$quotedApplicationName}'"],
        ];
    }

    public function createCakeConnection(string $workerName): Connection
    {
        $applicationName = $this->applicationName($workerName);
        $connection = new Connection($this->expectedCakeConnectionConfig($workerName));
        $connection->execute('SELECT 1');

        $this->verifyCakeConnection($connection, $applicationName);

        return $connection;
    }

    private function verifyCakeConnection(Connection $connection, string $applicationName): void
    {
        $connection->execute(
            "SELECT set_config('application_name', ?, false)",
            [$applicationName]
        );

        $identity = $connection->execute(
            "SELECT (SELECT system_identifier::text FROM pg_control_system()) AS system_identifier,
                    current_database() AS database_name,
                    (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
                    host(inet_server_addr()) AS server_address,
                    inet_server_port()::text AS server_port,
                    current_user AS username,
                    current_schema() AS schema_name,
                    (SELECT oid::text FROM pg_namespace WHERE nspname = current_schema()) AS schema_oid"
        )->fetch(PDO::FETCH_ASSOC);

        if (!is_array($identity)
            || $identity['system_identifier'] !== $this->target['system_identifier']
            || $identity['database_name'] !== $this->target['database_name']
            || $identity['database_oid'] !== $this->target['database_oid']
            || !self::sameIpAddress((string)$identity['server_address'], $this->target['host_ip'])
            || (string)$identity['server_port'] !== $this->target['port']
            || $identity['username'] !== $this->target['username']
            || $identity['schema_name'] !== $this->target['schema_name']
            || $identity['schema_oid'] !== $this->target['schema_oid']
        ) {
            throw new RuntimeException('Cake connection identity differs from operator approval.');
        }

        $this->assertNoUnapprovedCakeConnections($connection);
    }

    private function assertNoUnapprovedCakeConnections(Connection $connection): void
    {
        $statement = $connection->execute(
            "SELECT COUNT(*)
             FROM pg_stat_activity
             WHERE datname = current_database()
               AND pid <> pg_backend_pid()
               AND (
                    COALESCE(left(application_name, char_length(CAST(? AS text))), '') <> ?
                    OR substring(application_name FROM char_length(CAST(? AS text)) + 1)
                        !~ '^(suite-lock|suite-cake|suite-fixtures|verify-[a-z0-9-]{1,24}|worker-[a-f0-9]{12}-(v|cake))$'
               )",
            [
                $this->applicationNamePrefix,
                $this->applicationNamePrefix,
                $this->applicationNamePrefix,
            ]
        );

        if ((int)$statement->fetchColumn(0) !== 0) {
            throw new RuntimeException('Unapproved database sessions prevent exclusive integration testing.');
        }
    }
    public function createOperationsService(Connection $connection): ClinicOperationsService
    {
        $locator = new TableLocator();
        foreach ([
            'AuditLogs',
            'ClinicOperationIdempotency',
            'Appointments',
            'QueueEntries',
            'DoctorSchedules',
            'Encounters',
            'CheckIns',
            'Patients',
        ] as $alias) {
            $locator->setConfig($alias, ['connection' => $connection]);
        }
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);

        return $service;
    }

    public function applicationName(string $workerName): string
    {
        return $this->applicationNamePrefix . $workerName;
    }

    public function targetIdentity(): array
    {
        return $this->target;
    }

    private function assertNoUnapprovedConnections(PDO $pdo): void
    {
        $statement = $pdo->prepare(
            "SELECT COUNT(*)
             FROM pg_stat_activity
             WHERE datname = current_database()
               AND pid <> pg_backend_pid()
               AND (
                    COALESCE(left(application_name, char_length(CAST(? AS text))), '') <> ?
                    OR substring(application_name FROM char_length(CAST(? AS text)) + 1)
                        !~ '^(suite-lock|suite-cake|suite-fixtures|verify-[a-z0-9-]{1,24}|worker-[a-f0-9]{12}-(v|cake))$'
               )"
        );
        $statement->execute([
            $this->applicationNamePrefix,
            $this->applicationNamePrefix,
            $this->applicationNamePrefix,
        ]);
        if ((int)$statement->fetchColumn() !== 0) {
            throw new RuntimeException('Unapproved database sessions prevent exclusive integration testing.');
        }
    }

    private function acquireSuiteLock(PDO $pdo): void
    {
        $statement = $pdo->prepare(
            "SELECT pg_try_advisory_lock(hashtextextended(:lock_name, 0))"
        );
        $statement->execute([
            'lock_name' => 'clinic-operations-transaction-boundary:'
                . $this->target['database_oid'] . ':'
                . strtolower($this->target['schema_manifest_sha256']),
        ]);
        $acquired = $statement->fetchColumn();
        if ($acquired !== true && $acquired !== 't') {
            throw new RuntimeException('Another transaction-boundary integration suite holds the target lock.');
        }
    }

    private static function requiredEnvironmentValue(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException(sprintf('Required external setting %s is missing.', $name));
        }

        return $value;
    }

    private static function approvalIsCurrent(array $approval): bool
    {
        foreach (['approved_at', 'expires_at'] as $field) {
            if (!is_string($approval[$field] ?? null) || strtotime($approval[$field]) === false) {
                return false;
            }
        }
        $approvedAt = strtotime($approval['approved_at']);
        $expiresAt = strtotime($approval['expires_at']);

        return $approvedAt <= time() && $expiresAt > time() && $expiresAt > $approvedAt;
    }

    private static function isPrivateOrLoopbackIp(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            $first = ord($packed[0]);
            $second = ord($packed[1]);

            return $first === 10
                || ($first === 172 && $second >= 16 && $second <= 31)
                || ($first === 192 && $second === 168)
                || $first === 127;
        }
        $isLoopback = $packed === inet_pton('::1');
        $isUniqueLocal = (ord($packed[0]) & 0xFE) === 0xFC;

        return $isLoopback || $isUniqueLocal;
    }

    private static function sameIpAddress(string $first, string $second): bool
    {
        $firstPacked = @inet_pton(trim($first, '[]'));
        $secondPacked = @inet_pton(trim($second, '[]'));

        return $firstPacked !== false && $secondPacked !== false && $firstPacked === $secondPacked;
    }

    public static function assertExternalConfigurationPath(string $path, string $repositoryRoot): string
    {
        $resolvedPath = realpath($path);
        $repositoryPrefix = strtolower(rtrim(realpath($repositoryRoot) ?: $repositoryRoot, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR);
        if ($resolvedPath === false
            || !is_file($resolvedPath)
            || str_starts_with(strtolower($resolvedPath), $repositoryPrefix)
        ) {
            throw new RuntimeException('Approved integration target must be an existing file outside the repository.');
        }

        return $resolvedPath;
    }

    private static function verifySetupOrdering(string $repositoryRoot, array $executionOrder): void
    {
        $setup = self::readIncludeList($repositoryRoot . DIRECTORY_SEPARATOR . 'database'
            . DIRECTORY_SEPARATOR . 'setup.sql');
        $production = self::readIncludeList($repositoryRoot . DIRECTORY_SEPARATOR . 'database'
            . DIRECTORY_SEPARATOR . 'migrations' . DIRECTORY_SEPARATOR . 'production_setup.sql');
        $setupSchema = array_values(array_filter(
            array_map(
                static fn(string $path): string => str_starts_with($path, 'migrations/')
                    ? 'database/' . $path
                    : $path,
                $setup
            ),
            static fn(string $path): bool => str_starts_with($path, 'database/migrations/')
        ));
        $productionSchema = array_map(
            static fn(string $path): string => 'database/migrations/' . $path,
            $production
        );
        if ($setupSchema !== $executionOrder || $productionSchema !== $executionOrder) {
            throw new RuntimeException('Setup scripts no longer match the reviewed schema execution order.');
        }
    }

    private static function readIncludeList(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false
            || preg_match_all('/^\\\\ir\\s+([^\\r\\n]+)\\r?$/m', $contents, $matches) === false
        ) {
            throw new RuntimeException('Schema setup include list could not be verified.');
        }

        return array_map('trim', $matches[1]);
    }
}
