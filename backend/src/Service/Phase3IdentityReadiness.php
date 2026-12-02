<?php
declare(strict_types=1);

namespace App\Service;

use Throwable;

final class Phase3IdentityReadiness
{
    public const SCHEMA_REVISION = 'v28';

    public const SCHEMA_MANIFEST_SHA256 =
        '50e94409dbbac19d7475d6aa1697d8f9dd578bd36d4d835ebe10cfe471329539';

    private const DATABASE_PATTERN =
        '/\A(?:mcs_phase3_test_[a-z0-9_]{3,47}|mcs_txn_test_v28_20261126)\z/';

    private const IDENTITY_QUERY = <<<'SQL'
SELECT
    (
        SELECT system_identifier::text
        FROM pg_control_system()
    ) AS system_identifier,
    current_database() AS database_name,
    (
        SELECT oid::text
        FROM pg_database
        WHERE datname = current_database()
    ) AS database_oid,
    host(inet_server_addr()) AS server_address,
    inet_server_port()::text AS server_port,
    current_schema() AS schema_name,
    (
        SELECT oid::text
        FROM pg_namespace
        WHERE nspname = current_schema()
    ) AS schema_oid
SQL;

    private const STAMP_QUERY = <<<'SQL'
SELECT manifest_sha256, schema_revision
FROM public.phase3_api_schema_manifest
WHERE singleton IS TRUE
SQL;

    /**
     * The callback must execute the supplied SELECT and return associative rows.
     * This method never opens a connection or performs database writes.
     */
    public static function verify(
        array $config,
        callable $fetchAll
    ): array {
        $expectedDatabase = $config['database_name'] ?? null;

        if (
            !is_string($expectedDatabase)
            || !preg_match(self::DATABASE_PATTERN, $expectedDatabase)
        ) {
            return self::notReady('INVALID_EXPECTED_DATABASE');
        }

        try {
            $identityRows = $fetchAll(self::IDENTITY_QUERY, []);

            if (!is_array($identityRows) || count($identityRows) !== 1) {
                return self::notReady('DATABASE_IDENTITY_UNAVAILABLE');
            }

            $identity = self::normalizeIdentity($identityRows[0]);

            if (
                $identity === null
                || $identity['database_name'] !== $expectedDatabase
            ) {
                return self::notReady('DATABASE_IDENTITY_MISMATCH');
            }

            if ($identity['schema_name'] !== 'public') {
                return self::notReady('DATABASE_SCHEMA_MISMATCH', $identity);
            }

            $stampRows = $fetchAll(self::STAMP_QUERY, []);

            if (!is_array($stampRows) || count($stampRows) !== 1) {
                return self::notReady(
                    'API_SCHEMA_STAMP_MISSING_OR_AMBIGUOUS',
                    $identity
                );
            }

            $stamp = $stampRows[0];
            $digest = is_string($stamp['manifest_sha256'] ?? null)
                ? strtolower(trim($stamp['manifest_sha256']))
                : '';
            $revision = $stamp['schema_revision'] ?? null;

            if (
                !preg_match('/\A[a-f0-9]{64}\z/', $digest)
                || !hash_equals(self::SCHEMA_MANIFEST_SHA256, $digest)
                || $revision !== self::SCHEMA_REVISION
            ) {
                return self::notReady('API_SCHEMA_STAMP_MISMATCH', $identity);
            }

            return [
                'status' => 'READY',
                'reason' => null,
                'identity' => $identity,
                'schema_revision' => self::SCHEMA_REVISION,
                'schema_manifest_sha256' => self::SCHEMA_MANIFEST_SHA256,
            ];
        } catch (Throwable) {
            return self::notReady('DATABASE_METADATA_UNAVAILABLE');
        }
    }

    private static function normalizeIdentity(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }

        foreach ([
            'system_identifier',
            'database_name',
            'database_oid',
            'server_address',
            'server_port',
            'schema_name',
            'schema_oid',
        ] as $field) {
            if (!isset($row[$field]) || !is_scalar($row[$field])) {
                return null;
            }
        }

        $systemIdentifier = (string)$row['system_identifier'];
        $databaseName = (string)$row['database_name'];
        $databaseOid = (string)$row['database_oid'];
        $serverAddress = (string)$row['server_address'];
        $serverPort = (string)$row['server_port'];
        $schemaName = (string)$row['schema_name'];
        $schemaOid = (string)$row['schema_oid'];

        if (
            !preg_match('/\A[1-9][0-9]*\z/', $systemIdentifier)
            || strlen($systemIdentifier) > strlen('18446744073709551615')
            || (
                strlen($systemIdentifier) === strlen('18446744073709551615')
                && strcmp($systemIdentifier, '18446744073709551615') > 0
            )
            || $databaseName === ''
            || !ctype_digit($databaseOid)
            || (int)$databaseOid < 1
            || @inet_pton($serverAddress) === false
            || !ctype_digit($serverPort)
            || (int)$serverPort < 1
            || (int)$serverPort > 65535
            || $schemaName === ''
            || trim($schemaName) !== $schemaName
            || preg_match('/[\r\n\x00]/', $schemaName)
            || !ctype_digit($schemaOid)
            || (int)$schemaOid < 1
        ) {
            return null;
        }

        return [
            'system_identifier' => $systemIdentifier,
            'database_name' => $databaseName,
            'database_oid' => $databaseOid,
            'server_address' => $serverAddress,
            'server_port' => $serverPort,
            'schema_name' => $schemaName,
            'schema_oid' => $schemaOid,
        ];
    }

    private static function notReady(
        string $reason,
        array $identity = []
    ): array {
        return [
            'status' => 'NOT_READY',
            'reason' => $reason,
            'identity' => $identity,
            'schema_revision' => null,
            'schema_manifest_sha256' => null,
        ];
    }
}
