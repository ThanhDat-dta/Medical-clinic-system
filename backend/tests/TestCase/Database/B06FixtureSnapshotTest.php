<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Test\Support\B06FixtureSnapshot;
use PHPUnit\Framework\TestCase;

final class B06FixtureSnapshotTest extends TestCase
{
    private const RUN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const TARGET = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const OTHER_HASH = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

    public function testSyntheticFixtureHasNoOfflineDiscrepanciesNotProofOfProvenance(): void
    {
        self::assertSame([], B06FixtureSnapshot::fixtureDiscrepancies($this->fixture(), self::RUN, self::TARGET));
    }

    public function testMissingProvenanceOrWrongDigestsAreRejected(): void
    {
        $fixture = $this->fixture();
        unset($fixture['provenance_reference']);
        $fixture['run_digest'] = self::TARGET;
        $fixture['target_digest'] = self::RUN;
        $errors = B06FixtureSnapshot::fixtureDiscrepancies($fixture, self::RUN, self::TARGET);
        self::assertContains('PROVENANCE_MISSING:provenance_reference', $errors);
        self::assertContains('SCOPE_MISMATCH:run_digest', $errors);
        self::assertContains('SCOPE_MISMATCH:target_digest', $errors);
    }

    public function testDuplicateAlternateIdsAndIncorrectRelationsAreRejected(): void
    {
        $fixture = $this->fixture();
        $fixture['other_patient']['id'] = $fixture['patient']['id'];
        $fixture['other_actor']['id'] = $fixture['actor']['id'];
        $fixture['other_schedule']['id'] = $fixture['schedule']['id'];
        $fixture['q1']['check_in_id'] = 999;
        $fixture['c1']['patient_id'] = 999;
        $fixture['q1_events'][] = $fixture['q1_events'][0];
        $errors = B06FixtureSnapshot::fixtureDiscrepancies($fixture, self::RUN, self::TARGET);
        foreach (['ALTERNATE_ID_INVALID:patient', 'ALTERNATE_ID_INVALID:actor', 'ALTERNATE_ID_INVALID:schedule',
            'Q1_RELATION_INVALID', 'C1_RELATION_INVALID', 'EVENT_RELATION_OR_ID_INVALID'] as $error) {
            self::assertContains($error, $errors);
        }
    }

    public function testWrongStateSuccessorConsumedOrMissingHistoryAreRejected(): void
    {
        $fixture = $this->fixture();
        $fixture['c1']['status'] = 'closed';
        $fixture['q1']['status'] = 'waiting';
        $fixture['successors'] = [['id' => 100]];
        $fixture['consumed'] = true;
        $fixture['q1_events'] = [];
        $fixture['schedule']['room'] = '';
        $fixture['replay']['conflict_hash'] = self::HASH;
        $errors = B06FixtureSnapshot::fixtureDiscrepancies($fixture, self::RUN, self::TARGET);
        foreach (['C1_NOT_ACTIVE', 'Q1_NOT_SKIPPED', 'SUCCESSOR_PRESENT_OR_UNKNOWN', 'CONSUMED_OR_UNKNOWN',
            'EVENT_HISTORY_MISSING', 'SCHEDULE_INVALID', 'REPLAY_CONTRACT_INVALID'] as $error) {
            self::assertContains($error, $errors);
        }
    }

    public function testChangedHistoryReplayRelationAndUnavailableKeyAreRejected(): void
    {
        $fixture = $this->fixture();
        $fixture['q1_events'][0]['id'] = 99;
        $fixture['replay']['queue_previous_check_in_id'] = 999;
        $fixture['new_key_available'] = false;
        $errors = B06FixtureSnapshot::fixtureDiscrepancies($fixture, self::RUN, self::TARGET);
        self::assertContains('EVENT_HISTORY_DIGEST_MISMATCH', $errors);
        self::assertContains('REPLAY_CONTRACT_INVALID', $errors);
        self::assertContains('NEW_KEY_INVALID', $errors);
    }

    public function testMissingVisibilityCorrelationOrSnapshotIsIndeterminate(): void
    {
        $snapshot = $this->snapshot();
        self::assertSame('INDETERMINATE', B06FixtureSnapshot::compareSnapshots($snapshot, $snapshot, false, true)['status']);
        self::assertSame('INDETERMINATE', B06FixtureSnapshot::compareSnapshots($snapshot, $snapshot, true, false)['status']);
        $other = $snapshot;
        unset($other['committed_queue_numbers']);
        self::assertSame('INDETERMINATE', B06FixtureSnapshot::compareSnapshots($snapshot, $other, true, true)['status']);
        $other = $snapshot;
        $other['scope_digest'] = self::OTHER_HASH;
        self::assertSame('INDETERMINATE', B06FixtureSnapshot::compareSnapshots($snapshot, $other, true, true)['status']);
    }

    public function testSnapshotComparisonDetectsChangesExtraAndMissingRows(): void
    {
        $before = $this->snapshot();
        self::assertSame('MATCH', B06FixtureSnapshot::compareSnapshots($before, $before, true, true)['status']);
        $after = $before;
        $after['c1']['status'] = 'closed';
        $after['q1_events'] = [];
        $after['audit'][] = ['id' => 10];
        $after['committed_queue_numbers'][] = 42;
        $result = B06FixtureSnapshot::compareSnapshots($before, $after, true, true);
        self::assertSame('FAIL', $result['status']);
        foreach (['CHANGED:c1', 'CHANGED:q1_events', 'CHANGED:audit', 'CHANGED:committed_queue_numbers'] as $issue) {
            self::assertContains($issue, $result['issues']);
        }
    }

    private function fixture(): array
    {
        return [
            'run_digest' => self::RUN, 'target_digest' => self::TARGET,
            'provenance_reference' => 'offline-example', 'manifest_digest' => self::HASH, 'consumed' => false,
            'patient' => ['id' => 1], 'other_patient' => ['id' => 2],
            'actor' => ['id' => 3], 'other_actor' => ['id' => 4],
            'doctor' => ['id' => 5], 'schedule' => ['id' => 6, 'doctor_id' => 5,
                'active' => true, 'status' => 'approved', 'room' => 'A'],
            'other_schedule' => ['id' => 7],
            'c1' => ['id' => 8, 'patient_id' => 1, 'doctor_id' => 5, 'status' => 'active'],
            'q1' => ['id' => 9, 'check_in_id' => 8, 'doctor_id' => 5, 'doctor_schedule_id' => 6, 'status' => 'skipped'],
            'successors' => [], 'q1_events' => [['id' => 10, 'queue_entry_id' => 9]],
            'q1_events_digest' => hash('sha256', json_encode([['id' => 10, 'queue_entry_id' => 9]], JSON_THROW_ON_ERROR)),
            'new_key' => 'new-example', 'new_key_available' => true,
            'replay' => ['key' => 'replay-example', 'actor_id' => 3,
                'operation' => 'readmission', 'request_hash' => self::HASH, 'conflict_hash' => self::OTHER_HASH,
                'resource_id' => 11, 'resource_type' => 'QueueEntry', 'previous_check_in_id' => 12,
                'queue_previous_check_in_id' => 12],
        ];
    }

    private function snapshot(): array
    {
        return [
            'run_digest' => self::RUN, 'target_digest' => self::TARGET, 'scope_digest' => self::HASH,
            'c1' => ['id' => 8, 'status' => 'active'], 'q1' => ['id' => 9, 'status' => 'skipped'],
            'q1_events' => [['id' => 10]], 'successors' => [], 'queues' => [], 'queue_events' => [],
            'audit' => [], 'ledger' => [], 'counter' => ['date' => 'synthetic', 'last_number' => 4],
            'committed_queue_numbers' => [1, 4],
        ];
    }
}
