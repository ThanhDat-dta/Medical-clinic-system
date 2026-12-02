<?php
declare(strict_types=1);

namespace App\Test\Support;

/**
 * Offline comparison only. An empty discrepancy list is not attestation or authorization.
 */
final class B06FixtureSnapshot
{
    private const COLLECTIONS = [
        'q1_events', 'successors', 'queues', 'queue_events', 'audit', 'ledger', 'committed_queue_numbers',
    ];

    public static function fixtureDiscrepancies(array $fixture, string $runDigest, string $targetDigest): array
    {
        $errors = [];
        foreach (['run_digest' => $runDigest, 'target_digest' => $targetDigest] as $field => $expected) {
            if (!self::digest($expected) || !isset($fixture[$field]) || $fixture[$field] !== $expected) {
                $errors[] = 'SCOPE_MISMATCH:' . $field;
            }
        }
        // These are references to evidence, never proof that it is authentic.
        foreach (['provenance_reference', 'manifest_digest'] as $field) {
            if (!isset($fixture[$field]) || !is_string($fixture[$field]) || trim($fixture[$field]) === '') {
                $errors[] = 'PROVENANCE_MISSING:' . $field;
            }
        }
        if (isset($fixture['manifest_digest']) && !self::digest($fixture['manifest_digest'])) {
            $errors[] = 'PROVENANCE_INVALID:manifest_digest';
        }
        if (($fixture['consumed'] ?? null) !== false) {
            $errors[] = 'CONSUMED_OR_UNKNOWN';
        }
        $ids = [];
        foreach (['patient', 'actor', 'doctor', 'schedule', 'c1', 'q1'] as $name) {
            $id = $fixture[$name]['id'] ?? null;
            if (!is_int($id) || $id < 1) {
                $errors[] = 'ID_INVALID:' . $name;
            } else {
                $ids[$name] = $id;
            }
        }
        // IDs from different database tables may legitimately have the same number.
        foreach (['patient', 'actor', 'schedule'] as $name) {
            $other = $fixture['other_' . $name]['id'] ?? null;
            if (!is_int($other) || $other < 1 || !isset($ids[$name]) || $other === $ids[$name]) {
                $errors[] = 'ALTERNATE_ID_INVALID:' . $name;
            }
        }
        $c1 = $fixture['c1'] ?? [];
        $q1 = $fixture['q1'] ?? [];
        $schedule = $fixture['schedule'] ?? [];
        if (!is_array($c1) || ($c1['patient_id'] ?? null) !== ($ids['patient'] ?? null)
            || ($c1['doctor_id'] ?? null) !== ($ids['doctor'] ?? null)) {
            $errors[] = 'C1_RELATION_INVALID';
        }
        if (!is_array($c1) || ($c1['status'] ?? null) !== 'active') {
            $errors[] = 'C1_NOT_ACTIVE';
        }
        if (!is_array($q1) || ($q1['check_in_id'] ?? null) !== ($ids['c1'] ?? null)
            || ($q1['doctor_id'] ?? null) !== ($ids['doctor'] ?? null)
            || ($q1['doctor_schedule_id'] ?? null) !== ($ids['schedule'] ?? null)) {
            $errors[] = 'Q1_RELATION_INVALID';
        }
        if (!is_array($q1) || ($q1['status'] ?? null) !== 'skipped') {
            $errors[] = 'Q1_NOT_SKIPPED';
        }
        if (!is_array($schedule) || ($schedule['doctor_id'] ?? null) !== ($ids['doctor'] ?? null)
            || ($schedule['active'] ?? null) !== true || ($schedule['status'] ?? null) !== 'approved'
            || !isset($schedule['room']) || !is_string($schedule['room']) || trim($schedule['room']) === '') {
            $errors[] = 'SCHEDULE_INVALID';
        }
        if (!isset($fixture['successors']) || $fixture['successors'] !== []) {
            $errors[] = 'SUCCESSOR_PRESENT_OR_UNKNOWN';
        }
        $events = $fixture['q1_events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || count($events) === 0) {
            $errors[] = 'EVENT_HISTORY_MISSING';
        } else {
            $eventIds = [];
            foreach ($events as $event) {
                $eventId = is_array($event) ? ($event['id'] ?? null) : null;
                if (!is_int($eventId) || $eventId < 1 || isset($eventIds[$eventId])
                    || ($event['queue_entry_id'] ?? null) !== ($ids['q1'] ?? null)) {
                    $errors[] = 'EVENT_RELATION_OR_ID_INVALID';
                } else {
                    $eventIds[$eventId] = true;
                }
            }
            $eventHash = hash('sha256', json_encode($events, JSON_THROW_ON_ERROR));
            if (($fixture['q1_events_digest'] ?? null) !== $eventHash) {
                $errors[] = 'EVENT_HISTORY_DIGEST_MISMATCH';
            }
        }
        $replay = $fixture['replay'] ?? null;
        if (!is_array($replay) || !isset($replay['key'], $replay['request_hash'], $replay['conflict_hash'])
            || !is_string($replay['key']) || $replay['key'] === '' || strlen($replay['key']) > 128
            || !self::digest($replay['request_hash']) || !self::digest($replay['conflict_hash'])
            || $replay['request_hash'] === $replay['conflict_hash']
            || ($replay['actor_id'] ?? null) !== ($ids['actor'] ?? null)
            || ($replay['operation'] ?? null) !== 'readmission'
            || ($replay['resource_type'] ?? null) !== 'QueueEntry'
            || !is_int($replay['resource_id'] ?? null) || $replay['resource_id'] < 1
            || $replay['resource_id'] === ($ids['q1'] ?? null)
            || !is_int($replay['previous_check_in_id'] ?? null) || $replay['previous_check_in_id'] < 1
            || $replay['previous_check_in_id'] === ($ids['c1'] ?? null)
            || ($replay['queue_previous_check_in_id'] ?? null) !== ($replay['previous_check_in_id'] ?? null)) {
            $errors[] = 'REPLAY_CONTRACT_INVALID';
        }
        $key = $fixture['new_key'] ?? null;
        if (!is_string($key) || $key === '' || strlen($key) > 128 || $key === ($replay['key'] ?? null)
            || ($fixture['new_key_available'] ?? null) !== true) {
            $errors[] = 'NEW_KEY_INVALID';
        }

        return array_values(array_unique($errors));
    }

    /**
     * The booleans indicate evidence supplied for offline assessment, not verified evidence.
     * Complete rows must be captured in deterministic order by the future collector.
     */
    public static function compareSnapshots(array $before, array $after, bool $visibilityEvidence, bool $correlationEvidence): array
    {
        if (!$visibilityEvidence || !$correlationEvidence) {
            return ['status' => 'INDETERMINATE', 'issues' => ['VISIBILITY_OR_CORRELATION_MISSING']];
        }
        $missing = [];
        foreach (['run_digest', 'target_digest', 'scope_digest', 'c1', 'q1', 'counter', ...self::COLLECTIONS] as $key) {
            if (!array_key_exists($key, $before) || !array_key_exists($key, $after)) {
                $missing[] = 'MISSING:' . $key;
            }
        }
        if ($missing !== []) {
            return ['status' => 'INDETERMINATE', 'issues' => $missing];
        }
        foreach (['run_digest', 'target_digest', 'scope_digest'] as $key) {
            if (!self::digest($before[$key]) || !self::digest($after[$key]) || $before[$key] !== $after[$key]) {
                return ['status' => 'INDETERMINATE', 'issues' => ['CORRELATION_INVALID:' . $key]];
            }
        }
        foreach (['c1', 'q1', 'counter'] as $key) {
            if (!is_array($before[$key]) || $before[$key] === [] || !is_array($after[$key]) || $after[$key] === []) {
                return ['status' => 'INDETERMINATE', 'issues' => ['INCOMPLETE:' . $key]];
            }
        }
        foreach (self::COLLECTIONS as $key) {
            if (!is_array($before[$key]) || !array_is_list($before[$key])
                || !is_array($after[$key]) || !array_is_list($after[$key])) {
                return ['status' => 'INDETERMINATE', 'issues' => ['INCOMPLETE:' . $key]];
            }
        }
        $changes = [];
        foreach (['c1', 'q1', 'counter', ...self::COLLECTIONS] as $key) {
            if ($before[$key] !== $after[$key]) {
                $changes[] = 'CHANGED:' . $key;
            }
        }

        return $changes === []
            ? ['status' => 'MATCH', 'issues' => []]
            : ['status' => 'FAIL', 'issues' => $changes];
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
