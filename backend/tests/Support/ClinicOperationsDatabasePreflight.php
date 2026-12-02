<?php
declare(strict_types=1);

namespace App\Test\Support;

use RuntimeException;
use Throwable;

final class ClinicOperationsDatabasePreflight
{
    public static function run(array $target, callable $connect): array
    {
        try {
            $connection = $connect();
        } catch (Throwable) {
            throw new RuntimeException('PostgreSQL read-only preflight connection failed or timed out.');
        }
        if (!$connection instanceof ClinicOperationsPreflightConnection) {
            throw new RuntimeException('PostgreSQL read-only preflight connection is unavailable.');
        }

        return self::verify($target, $connection);
    }

    public static function verify(
        array $target,
        ClinicOperationsPreflightConnection $connection
    ): array {
        try {
            $connection->beginReadOnlyTransaction();

            return self::verifyMetadata($target, $connection);
        } finally {
            try {
                $connection->rollbackReadOnlyTransaction();
            } catch (Throwable) {
                throw new RuntimeException(
                    'PostgreSQL read-only preflight rollback failed; transaction outcome is unknown.'
                );
            }
        }
    }

    private static function verifyMetadata(
        array $target,
        ClinicOperationsPreflightConnection $connection
    ): array {
        $identity = self::fetchOne(
            $connection,
            "SELECT (SELECT system_identifier::text FROM pg_control_system()) AS system_identifier,
                    current_database() AS database_name,
                    (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
                    host(inet_server_addr()) AS server_address,
                    inet_server_port()::text AS server_port,
                    session_user AS login_role,
                    current_user AS effective_role,
                    current_role AS current_role,
                    current_schema() AS schema_name,
                    (SELECT oid::text FROM pg_namespace WHERE nspname = current_schema()) AS schema_oid"
        );
        if (($identity['database_name'] ?? null) !== ($target['database_name'] ?? null)
            || !is_string($target['system_identifier'] ?? null)
            || !ctype_digit($target['system_identifier'])
            || ($identity['system_identifier'] ?? null) !== $target['system_identifier']
            || ($identity['database_oid'] ?? null) !== ($target['database_oid'] ?? null)
            || !self::sameIpAddress(
                (string)($identity['server_address'] ?? ''),
                (string)($target['host_ip'] ?? '')
            )
            || (string)($identity['server_port'] ?? '') !== (string)($target['port'] ?? '')
            || ($identity['login_role'] ?? null) !== 'migration_operator'
            || ($identity['effective_role'] ?? null) !== 'schema_owner'
            || ($identity['current_role'] ?? null) !== 'schema_owner'
            || ($target['username'] ?? null) !== 'clinic_txn_runtime'
            || ($identity['schema_name'] ?? null) !== ($target['schema_name'] ?? null)
            || ($identity['schema_oid'] ?? null) !== ($target['schema_oid'] ?? null)
        ) {
            throw new RuntimeException('Connected PostgreSQL identity differs from operator approval.');
        }

        $stampRows = self::fetchRows(
            $connection,
            'SELECT manifest_sha256, schema_revision
             FROM clinic_txn_test_schema_manifest
             WHERE singleton IS TRUE'
        );
        if (count($stampRows) !== 1
            || !is_string($target['schema_manifest_sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/i', $target['schema_manifest_sha256'])
            || !hash_equals(
                strtolower((string)($target['schema_manifest_sha256'] ?? '')),
                strtolower(rtrim((string)($stampRows[0]['manifest_sha256'] ?? '')))
            )
            || ($stampRows[0]['schema_revision'] ?? null) !== ($target['schema_revision'] ?? null)
            || ($target['schema_revision'] ?? null) !== ClinicOperationsIntegrationTarget::SCHEMA_REVISION
        ) {
            throw new RuntimeException('Synthetic database schema stamp differs from operator approval.');
        }

        $triggerRows = self::fetchRows(
            $connection,
            "SELECT tg.tgname AS trigger_name,
                    relation_ns.nspname AS trigger_schema,
                    relation.relname AS relation_name,
                    relation_ns.nspname AS relation_schema,
                    tg.tgtype::text AS trigger_type,
                    tg.tgenabled AS enabled_state,
                    tg.tgqual IS NULL AS has_no_when_condition,
                    tg.tgnargs::text AS argument_count,
                    octet_length(tg.tgargs)::text AS argument_bytes,
                    tg.tgattr::text AS update_columns,
                    (tg.tgconstraint = 0) AS is_not_constraint,
                    p.proname AS function_name,
                    function_ns.nspname AS function_schema,
                    language.lanname AS function_language,
                    p.prosecdef AS security_definer,
                    p.pronargs::text AS function_argument_count,
                    (p.proconfig IS NULL) AS has_no_function_settings,
                    result_type.typname AS function_return_type,
                    p.prosrc AS function_source
             FROM pg_trigger tg
             JOIN pg_class relation ON relation.oid = tg.tgrelid
             JOIN pg_namespace relation_ns ON relation_ns.oid = relation.relnamespace
             JOIN pg_proc p ON p.oid = tg.tgfoid
             JOIN pg_namespace function_ns ON function_ns.oid = p.pronamespace
             JOIN pg_language language ON language.oid = p.prolang
             JOIN pg_type result_type ON result_type.oid = p.prorettype
             WHERE tg.tgname = 'trg_clinic_txn_test_fail_audit'
               AND NOT tg.tgisinternal
               AND relation_ns.nspname = :schema_name",
            ['schema_name' => $target['schema_name']]
        );
        if (count($triggerRows) !== 1
            || !self::matchesAuditFaultTriggerContract($triggerRows[0], $target['schema_name'])
        ) {
            throw new RuntimeException(
                'Synthetic audit fault-injection trigger is missing, disabled, ambiguous, or does not match its approved contract.'
            );
        }

        $unapprovedSessionRows = self::fetchRows(
            $connection,
            "SELECT COUNT(*)::text AS other_session_count
             FROM pg_stat_activity
             WHERE datname = current_database()
               AND pid <> pg_backend_pid()"
        );
        if (count($unapprovedSessionRows) !== 1
            || !isset($unapprovedSessionRows[0]['other_session_count'])
            || !ctype_digit((string)$unapprovedSessionRows[0]['other_session_count'])
            || (int)$unapprovedSessionRows[0]['other_session_count'] !== 0
        ) {
            throw new RuntimeException('Other PostgreSQL sessions exist or session metadata is unavailable.');
        }

        return [
            'database_identity' => 'PASS',
            'schema_stamp' => 'PASS',
            'audit_fault_trigger' => 'PASS',
            'exclusive_session_window' => 'PASS',
        ];
    }

    private static function matchesAuditFaultTriggerContract(array $trigger, string $schemaName): bool
    {
        return ($trigger['trigger_name'] ?? null) === 'trg_clinic_txn_test_fail_audit'
            && ($trigger['trigger_schema'] ?? null) === $schemaName
            && ($trigger['relation_name'] ?? null) === 'audit_logs'
            && ($trigger['relation_schema'] ?? null) === $schemaName
            && ($trigger['trigger_type'] ?? null) === '7'
            && ($trigger['enabled_state'] ?? null) === 'O'
            && in_array($trigger['has_no_when_condition'] ?? null, [true, 't'], true)
            && ($trigger['argument_count'] ?? null) === '0'
            && ($trigger['argument_bytes'] ?? null) === '0'
            && ($trigger['update_columns'] ?? null) === ''
            && in_array($trigger['is_not_constraint'] ?? null, [true, 't'], true)
            && ($trigger['function_name'] ?? null) === 'clinic_txn_test_fail_audit_insert'
            && ($trigger['function_schema'] ?? null) === $schemaName
            && ($trigger['function_language'] ?? null) === 'plpgsql'
            && in_array($trigger['security_definer'] ?? null, [false, 'f'], true)
            && ($trigger['function_argument_count'] ?? null) === '0'
            && in_array($trigger['has_no_function_settings'] ?? null, [true, 't'], true)
            && ($trigger['function_return_type'] ?? null) === 'trigger'
            && self::matchesApprovedAuditFaultFunctionSource(
                (string)($trigger['function_source'] ?? '')
            );
    }

    private static function matchesApprovedAuditFaultFunctionSource(string $source): bool
    {
        $normalizeLineEndings = static fn(string $value): string =>
            str_replace(["\r\n", "\r"], "\n", trim($value));

        return $normalizeLineEndings($source)
            === $normalizeLineEndings(self::approvedAuditFaultFunctionSource());
    }

    private static function approvedAuditFaultFunctionSource(): string
    {
        return <<<'PLPGSQL'
BEGIN
    IF current_setting('clinic_txn_test.fail_audit', TRUE) = 'on'
       AND left(current_setting('application_name', TRUE), 14) = 'clinic_txn_it_' THEN
        RAISE EXCEPTION 'synthetic audit insert failure'
            USING ERRCODE = 'P0001';
    END IF;
    RETURN NEW;
END;
PLPGSQL;
    }

    private static function fetchOne(
        ClinicOperationsPreflightConnection $connection,
        string $query
    ): array {
        $rows = self::fetchRows($connection, $query);
        if (count($rows) !== 1) {
            throw new RuntimeException('Required PostgreSQL identity metadata is unavailable.');
        }

        return $rows[0];
    }

    private static function fetchRows(
        ClinicOperationsPreflightConnection $connection,
        string $query,
        array $parameters = []
    ): array {
        try {
            return $connection->fetchAll($query, $parameters);
        } catch (Throwable) {
            throw new RuntimeException('Required PostgreSQL metadata is unavailable; preflight is blocked.');
        }
    }

    private static function sameIpAddress(string $first, string $second): bool
    {
        $firstPacked = @inet_pton(trim($first, '[]'));
        $secondPacked = @inet_pton(trim($second, '[]'));

        return $firstPacked !== false && $secondPacked !== false && $firstPacked === $secondPacked;
    }
}
