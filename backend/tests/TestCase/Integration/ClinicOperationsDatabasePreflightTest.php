<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use App\Test\Support\ClinicOperationsDatabasePreflight;
use App\Test\Support\ClinicOperationsPreflightConnection;
use App\Test\Support\PdoClinicOperationsPreflightConnection;
use PHPUnit\Framework\TestCase;
use PDO;
use PDOStatement;
use RuntimeException;

final class ClinicOperationsDatabasePreflightTest extends TestCase
{
    public function testSyntheticTargetPassesUsingOnlySelectQueries(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $result = ClinicOperationsDatabasePreflight::verify($this->target(), $connection);

        self::assertSame([
            'database_identity' => 'PASS',
            'schema_stamp' => 'PASS',
            'audit_fault_trigger' => 'PASS',
            'exclusive_session_window' => 'PASS',
        ], $result);
        self::assertCount(4, $connection->queries);
        self::assertSame(0, $connection->mutationCalls);
        self::assertSame('begin-read-only', $connection->operations[0]);
        self::assertSame('rollback', $connection->operations[array_key_last($connection->operations)]);
        foreach ($connection->queries as $query) {
            self::assertMatchesRegularExpression('/^\s*SELECT\b/i', $query);
        }
    }

    public function testReadOnlyVerificationFailureRunsNoMetadataQueriesAndRollsBack(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->failReadOnlyVerification = true;

        $this->expectPreflightFailure($connection, 'read-only transaction');
        self::assertSame([], $connection->queries);
        self::assertSame(1, $connection->rollbackCalls);
    }

    public function testMetadataQueryFailureStillRollsBack(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->failOn = 'clinic_txn_test_schema_manifest';

        $this->expectPreflightFailure($connection, 'metadata is unavailable');
        self::assertSame(1, $connection->rollbackCalls);
    }

    public function testRollbackFailureIsReportedAsUnknownOutcome(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->failRollback = true;

        $this->expectPreflightFailure($connection, 'rollback failed; transaction outcome is unknown');
    }

    public function testWrongDatabaseIdentityIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->identity['database_name'] = 'mcs_txn_test_other';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('identity differs from operator approval');
        ClinicOperationsDatabasePreflight::verify($this->target(), $connection);
    }

    public function testWrongManifestDigestInSchemaStampIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->stamp[0]['manifest_sha256'] = str_repeat('b', 64);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('schema stamp differs');
        ClinicOperationsDatabasePreflight::verify($this->target(), $connection);
    }

    public function testMissingOrAmbiguousSchemaStampIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->stamp = [];

        try {
            ClinicOperationsDatabasePreflight::verify($this->target(), $connection);
            self::fail('A missing schema stamp must be rejected.');
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Synthetic database schema stamp differs from operator approval.',
                $failure->getMessage()
            );
        }

        $connection->stamp[] = $connection->stamp[0] ?? [
            'manifest_sha256' => str_repeat('a', 64),
            'schema_revision' => 'v28',
        ];
        $connection->stamp[] = $connection->stamp[0];
        $this->expectException(RuntimeException::class);
        ClinicOperationsDatabasePreflight::verify($this->target(), $connection);
    }

    public function testWrongSchemaRevisionIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->stamp[0]['schema_revision'] = 'v24';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('schema stamp differs');
        ClinicOperationsDatabasePreflight::verify($this->target(), $connection);
    }

    public function testPreviousRevisionIsRejectedEvenWhenTargetAndStampMatch(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->stamp[0]['schema_revision'] = 'v27';
        $target = $this->target();
        $target['schema_revision'] = 'v27';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('schema stamp differs');
        ClinicOperationsDatabasePreflight::verify($target, $connection);
    }

    public function testMissingDigestCannotMatchAnEmptyStamp(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->stamp[0]['manifest_sha256'] = '';
        $target = $this->target();
        $target['schema_manifest_sha256'] = '';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('schema stamp differs');
        ClinicOperationsDatabasePreflight::verify($target, $connection);
    }

    public function testMissingDisabledAndAmbiguousFaultTriggersAreRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger = [];
        $this->expectPreflightFailure($connection, 'does not match its approved contract');

        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger[0]['enabled_state'] = 'D';
        $this->expectPreflightFailure($connection, 'does not match its approved contract');

        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger[] = $connection->trigger[0];
        $this->expectPreflightFailure($connection, 'does not match its approved contract');
    }

    public function testFaultTriggerWithWrongRelationIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger[0]['relation_name'] = 'patients';

        $this->expectPreflightFailure($connection, 'does not match its approved contract');
    }

    public function testFaultTriggerWithWrongEventOrTimingIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger[0]['trigger_type'] = '9';

        $this->expectPreflightFailure($connection, 'does not match its approved contract');
    }

    public function testFaultTriggerWithWrongFunctionIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger[0]['function_name'] = 'different_function';

        $this->expectPreflightFailure($connection, 'does not match its approved contract');
    }

    public function testFaultTriggerWithWrongDefinitionOrBehaviorIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->trigger[0]['function_source'] .= "\n-- changed";

        $this->expectPreflightFailure($connection, 'does not match its approved contract');
    }

    public function testFaultTriggerMatchingApprovedContractIsAccepted(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();

        $result = ClinicOperationsDatabasePreflight::verify($this->target(), $connection);

        self::assertSame('PASS', $result['audit_fault_trigger']);
    }

    public function testFaultTriggerContractAcceptsWindowsLineEndings(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $functionSource = str_replace(
            ["\r\n", "\r"],
            "\n",
            $connection->trigger[0]['function_source']
        );
        $connection->trigger[0]['function_source'] = str_replace(
            "\n",
            "\r\n",
            $functionSource
        );

        $result = ClinicOperationsDatabasePreflight::verify($this->target(), $connection);

        self::assertSame('PASS', $result['audit_fault_trigger']);
    }

    public function testUnapprovedDatabaseSessionIsRejected(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->sessions[0]['other_session_count'] = '1';

        $this->expectPreflightFailure($connection, 'Other PostgreSQL sessions');
    }

    public function testInsufficientMetadataPrivilegesFailClosed(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->failOn = 'pg_stat_activity';

        $this->expectPreflightFailure($connection, 'metadata is unavailable');
    }

    public function testConnectionFailureOrTimeoutIsNotRetried(): void
    {
        $connectionAttempts = 0;
        try {
            ClinicOperationsDatabasePreflight::run($this->target(), static function () use (&$connectionAttempts) {
                $connectionAttempts++;
                throw new RuntimeException('synthetic timeout');
            });
            self::fail('A failed connection must block preflight.');
        } catch (RuntimeException $failure) {
            self::assertSame(
                'PostgreSQL read-only preflight connection failed or timed out.',
                $failure->getMessage()
            );
        }
        self::assertSame(1, $connectionAttempts);
    }

    public function testMetadataQueryFailureIsRedactedAndNoMutationIsAttempted(): void
    {
        $connection = new FakeClinicOperationsPreflightConnection();
        $connection->failOn = 'clinic_txn_test_schema_manifest';

        $this->expectPreflightFailure($connection, 'metadata is unavailable');
        self::assertSame(0, $connection->mutationCalls);
        foreach ($connection->queries as $query) {
            self::assertMatchesRegularExpression('/^\s*SELECT\b/i', $query);
        }
    }

    public function testPdoAdapterRejectsMutationBeforeCallingPdo(): void
    {
        $pdo = new FakeReadOnlyPreflightPdo('on');
        $connection = new PdoClinicOperationsPreflightConnection($pdo);
        $connection->beginReadOnlyTransaction();

        foreach ([
            'UPDATE patients SET full_name = :name',
            'SELECT 1; DELETE FROM patients',
        ] as $query) {
            try {
                $connection->fetchAll($query);
                self::fail('Mutating statements must be rejected before reaching PDO.');
            } catch (RuntimeException $failure) {
                self::assertSame(
                    'Read-only preflight accepts SELECT statements only.',
                    $failure->getMessage()
                );
            }
        }
        self::assertSame(0, $pdo->prepareCalls);
    }

    public function testPdoAdapterRejectsMetadataBeforeReadOnlyConfirmation(): void
    {
        $pdo = new FakeReadOnlyPreflightPdo('on');
        $connection = new PdoClinicOperationsPreflightConnection($pdo);

        try {
            $connection->fetchAll('SELECT 1');
            self::fail('Metadata queries require a confirmed read-only transaction.');
        } catch (RuntimeException $failure) {
            self::assertSame(
                'Read-only transaction must be confirmed before metadata queries.',
                $failure->getMessage()
            );
        }
        self::assertSame([], $pdo->operations);
    }

    public function testPdoAdapterBeginsReadOnlyAndConfirmsServerStateBeforeQueries(): void
    {
        $pdo = new FakeReadOnlyPreflightPdo('on');
        $connection = new PdoClinicOperationsPreflightConnection($pdo);

        $connection->beginReadOnlyTransaction();
        $connection->fetchAll('SELECT 1');
        $connection->rollbackReadOnlyTransaction();

        self::assertSame([
            'BEGIN TRANSACTION READ ONLY',
            'SHOW transaction_read_only',
            'SET LOCAL ROLE schema_owner',
            'SELECT 1',
            'ROLLBACK',
        ], $pdo->operations);
    }

    public function testPdoAdapterRejectsUnconfirmedReadOnlyState(): void
    {
        $pdo = new FakeReadOnlyPreflightPdo('off');
        $connection = new PdoClinicOperationsPreflightConnection($pdo);

        try {
            $connection->beginReadOnlyTransaction();
            self::fail('A non-read-only transaction must be rejected.');
        } catch (RuntimeException $failure) {
            self::assertSame(
                'PostgreSQL did not confirm a read-only transaction.',
                $failure->getMessage()
            );
        }
        self::assertSame(['BEGIN TRANSACTION READ ONLY', 'SHOW transaction_read_only'], $pdo->operations);
    }

    private function expectPreflightFailure(
        FakeClinicOperationsPreflightConnection $connection,
        string $message
    ): void {
        try {
            ClinicOperationsDatabasePreflight::verify($this->target(), $connection);
            self::fail('Preflight must fail closed.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString($message, $failure->getMessage());
        }
    }

    private function target(): array
    {
        return [
            'database_name' => 'mcs_txn_test_synthetic01',
            'database_oid' => '12345',
            'host_ip' => '127.0.0.1',
            'port' => '5432',
            'username' => 'clinic_txn_runtime',
            'schema_name' => 'public',
            'schema_oid' => '2200',
            'schema_revision' => 'v28',
            'schema_manifest_sha256' => str_repeat('a', 64),
            'application_name_prefix' => 'clinic_txn_it_synth:',
        ];
    }
}

final class FakeClinicOperationsPreflightConnection implements ClinicOperationsPreflightConnection
{
    public array $queries = [];
    public array $operations = [];
    public int $mutationCalls = 0;
    public int $rollbackCalls = 0;
    public ?string $failOn = null;
    public bool $failReadOnlyVerification = false;
    public bool $failRollback = false;
    public array $identity = [
        'database_name' => 'mcs_txn_test_synthetic01',
        'database_oid' => '12345',
        'server_address' => '127.0.0.1',
        'server_port' => '5432',
        'username' => 'clinic_txn_runtime',
        'login_role' => 'migration_operator',
        'effective_role' => 'schema_owner',
        'current_role' => 'schema_owner',
        'schema_name' => 'public',
        'schema_oid' => '2200',
    ];
    public array $stamp;
    public array $trigger;
    public array $sessions = [['other_session_count' => '0']];

    public function __construct()
    {
        $this->stamp = [[
            'manifest_sha256' => str_repeat('a', 64),
            'schema_revision' => 'v28',
        ]];
        $this->trigger = [[
            'trigger_name' => 'trg_clinic_txn_test_fail_audit',
            'trigger_schema' => 'public',
            'relation_name' => 'audit_logs',
            'relation_schema' => 'public',
            'trigger_type' => '7',
            'enabled_state' => 'O',
            'has_no_when_condition' => true,
            'argument_count' => '0',
            'argument_bytes' => '0',
            'update_columns' => '',
            'is_not_constraint' => true,
            'function_name' => 'clinic_txn_test_fail_audit_insert',
            'function_schema' => 'public',
            'function_language' => 'plpgsql',
            'security_definer' => false,
            'function_argument_count' => '0',
            'has_no_function_settings' => true,
            'function_return_type' => 'trigger',
            'function_source' => <<<'PLPGSQL'
BEGIN
    IF current_setting('clinic_txn_test.fail_audit', TRUE) = 'on'
       AND left(current_setting('application_name', TRUE), 14) = 'clinic_txn_it_' THEN
        RAISE EXCEPTION 'synthetic audit insert failure'
            USING ERRCODE = 'P0001';
    END IF;
    RETURN NEW;
END;
PLPGSQL,
        ]];
    }

    public function beginReadOnlyTransaction(): void
    {
        $this->operations[] = 'begin-read-only';
        if ($this->failReadOnlyVerification) {
            throw new RuntimeException('PostgreSQL did not confirm a read-only transaction.');
        }
    }

    public function fetchAll(string $query, array $parameters = []): array
    {
        $this->operations[] = 'metadata-select';
        $this->queries[] = $query;
        if (!preg_match('/^\s*SELECT\b[^;]*$/is', $query)) {
            $this->mutationCalls++;
            throw new RuntimeException('Non-SELECT query rejected.');
        }
        if ($this->failOn !== null && str_contains($query, $this->failOn)) {
            throw new RuntimeException('insufficient metadata privileges');
        }
        if (str_contains($query, 'clinic_txn_test_schema_manifest')) {
            return $this->stamp;
        }
        if (str_contains($query, 'pg_trigger')) {
            return $this->trigger;
        }
        if (str_contains($query, 'pg_stat_activity')) {
            return $this->sessions;
        }
        if (str_contains($query, 'current_database()')) {
            return [$this->identity];
        }

        throw new RuntimeException('Unexpected offline preflight query.');
    }

    public function rollbackReadOnlyTransaction(): void
    {
        $this->operations[] = 'rollback';
        $this->rollbackCalls++;
        if ($this->failRollback) {
            throw new RuntimeException('synthetic rollback failure');
        }
    }
}

final class FakeReadOnlyPreflightPdo extends PDO
{
    public array $operations = [];
    public int $prepareCalls = 0;

    public function __construct(private readonly string $transactionReadOnly)
    {
    }

    public function exec(string $statement): int|false
    {
        $this->operations[] = $statement;

        return 0;
    }

    public function query(
        string $query,
        ?int $fetchMode = null,
        mixed ...$fetchModeArgs
    ): PDOStatement|false {
        $this->operations[] = $query;
        if ($query !== 'SHOW transaction_read_only') {
            return false;
        }

        return new FakeReadOnlyPreflightPdoStatement($this->transactionReadOnly);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->operations[] = $query;
        $this->prepareCalls++;

        return new FakeReadOnlyPreflightPdoStatement('on');
    }
}

final class FakeReadOnlyPreflightPdoStatement extends PDOStatement
{
    public function __construct(private readonly string $value)
    {
    }

    public function execute(?array $params = null): bool
    {
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return [];
    }
}
