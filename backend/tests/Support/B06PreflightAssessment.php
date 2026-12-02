<?php
declare(strict_types=1);

namespace App\Test\Support;

/**
 * Offline diagnostics; no PDO access and no capability to authorize writes.
 */
final class B06PreflightAssessment
{
    /**
     * @return list<string>
     */
    public static function discrepancies(array $expected, array $observed, array $checks): array
    {
        $errors = B06IntegrationEvidence::preflightDiscrepancies($expected, $observed, $checks);
        foreach (['session_pid', 'session_start', 'connection_nonce'] as $field) {
            if (!isset($expected[$field], $observed[$field])
                || !is_string($expected[$field]) || trim($expected[$field]) === ''
                || !is_string($observed[$field]) || $expected[$field] !== $observed[$field]) {
                $errors[] = 'SESSION_MISMATCH:' . $field;
            }
        }
        foreach ([
            'no_excess_grants', 'rls_and_full_history_visible', 'expected_triggers_verified',
            'all_successor_indexes_enumerated', 'successor_index_definition_verified',
            'successor_index_valid_ready_live', 'duplicate_index_conflicts_absent',
            'same_pdo_and_session_verified',
        ] as $field) {
            if (($checks[$field] ?? null) !== true) {
                $errors[] = 'UNVERIFIED:' . $field;
            }
        }

        return $errors;
    }

    public static function blockWrite(): never
    {
        throw new \RuntimeException('LIVE_PREFLIGHT_NOT_IMPLEMENTED');
    }
}
