<?php
declare(strict_types=1);

namespace App\Test\Support;

use InvalidArgumentException;

/**
 * Offline evidence comparison only. Inputs are not authenticated or queried here.
 */
final class B06IntegrationEvidence
{
    private const IDENTITY_FIELDS = [
        'database_name', 'database_oid', 'system_identifier', 'server_address',
        'server_port', 'schema_name', 'schema_oid', 'relation_oid', 'role',
        'server_version_num',
    ];

    private const PREFLIGHT_CHECKS = [
        'primary_verified', 'server_identity_verified', 'tls_peer_verified',
        'schema_and_search_path_verified', 'role_and_inheritance_verified', 'least_privilege_verified',
        'full_visibility_and_rls_verified', 'required_tables_verified', 'composite_fk_verified',
        'successor_unique_index_verified', 'daily_queue_unique_index_verified',
        'counter_baseline_verified', 'fixture_and_baseline_verified', 'isolation_verified',
    ];

    /**
     * Comparisons do not authorize a connection or establish the truth of supplied evidence.
     *
     * @return list<string>
     */
    public static function preflightDiscrepancies(array $expected, array $observed, array $checks): array
    {
        $errors = [];
        foreach (self::IDENTITY_FIELDS as $field) {
            if (!isset($expected[$field], $observed[$field])
                || !is_string($expected[$field]) || trim($expected[$field]) === ''
                || !is_string($observed[$field]) || $expected[$field] !== $observed[$field]) {
                $errors[] = 'IDENTITY_MISMATCH:' . $field;
            }
        }
        $database = $expected['database_name'] ?? null;
        if (!is_string($database)
            || stripos($database, 'clinic_booking') !== false
            || preg_match('/\Amcs_phase3_test_[a-z0-9_]+\z/i', $database) !== 1) {
            $errors[] = 'INVALID_SYNTHETIC_DATABASE_NAME';
        }
        foreach (['database_oid', 'system_identifier', 'server_port', 'schema_oid', 'relation_oid', 'server_version_num'] as $field) {
            $value = $expected[$field] ?? null;
            if (!is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
                $errors[] = 'INVALID_IDENTITY:' . $field;
            }
        }
        foreach (self::PREFLIGHT_CHECKS as $field) {
            if (($checks[$field] ?? null) !== true) {
                $errors[] = 'UNVERIFIED:' . $field;
            }
        }

        return $errors;
    }

    /**
     * Requires already-normalized, complete snapshots, not partial row samples.
     */
    public static function rollbackDiscrepancies(array $before, array $after): array
    {
        $errors = [];
        foreach (['c1', 'q1', 'q1_events', 'successors', 'queues', 'queue_events', 'audit', 'ledger', 'counter'] as $key) {
            if (!array_key_exists($key, $before) || !array_key_exists($key, $after)) {
                $errors[] = 'SNAPSHOT_MISSING:' . $key;
            } elseif ($before[$key] !== $after[$key]) {
                $errors[] = 'SNAPSHOT_CHANGED:' . $key;
            }
        }

        return $errors;
    }

    /**
     * A successful commit cannot be inferred merely from rows or a missing ledger.
     */
    public static function reconcileUnknown(
        bool $primaryVerified,
        bool $sessionEndedVerified,
        bool $visibilityVerified,
        string $assessment
    ): string {
        if (!in_array($assessment, ['complete_matching_graph', 'no_graph', 'conflicting_graph', 'partial_graph'], true)) {
            throw new InvalidArgumentException('Unsupported reconciliation assessment');
        }
        if (!$primaryVerified || !$sessionEndedVerified || !$visibilityVerified) {
            return 'INDETERMINATE';
        }
        if ($assessment === 'conflicting_graph') {
            return 'CONFLICT';
        }

        return 'INDETERMINATE';
    }
}
