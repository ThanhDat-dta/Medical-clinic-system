<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Test\Support\B06IntegrationEvidence;
use PHPUnit\Framework\TestCase;

final class B06IntegrationEvidenceTest extends TestCase
{
    private const IDENTITY = [
        'database_name' => 'mcs_phase3_test_synthetic',
        'database_oid' => '100',
        'system_identifier' => '200',
        'server_address' => '192.0.2.1',
        'server_port' => '5432',
        'schema_name' => 'public',
        'schema_oid' => '101',
        'relation_oid' => '102',
        'role' => 'synthetic_runner',
        'server_version_num' => '160000',
    ];

    private const CHECKS = [
        'primary_verified' => true, 'server_identity_verified' => true, 'tls_peer_verified' => true,
        'schema_and_search_path_verified' => true, 'role_and_inheritance_verified' => true,
        'least_privilege_verified' => true, 'full_visibility_and_rls_verified' => true,
        'required_tables_verified' => true, 'composite_fk_verified' => true,
        'successor_unique_index_verified' => true, 'daily_queue_unique_index_verified' => true,
        'counter_baseline_verified' => true, 'fixture_and_baseline_verified' => true, 'isolation_verified' => true,
    ];

    public function testSyntheticInputComparisonIsNotAuthorization(): void
    {
        self::assertSame([], B06IntegrationEvidence::preflightDiscrepancies(self::IDENTITY, self::IDENTITY, self::CHECKS));
    }

    public function testMissingOrMismatchedEvidenceIsRejected(): void
    {
        foreach (self::IDENTITY as $key => $value) {
            $observed = self::IDENTITY;
            $observed[$key] = $value . '-different';
            self::assertContains(
                'IDENTITY_MISMATCH:' . $key,
                B06IntegrationEvidence::preflightDiscrepancies(self::IDENTITY, $observed, self::CHECKS)
            );
        }
        foreach (self::CHECKS as $key => $value) {
            $checks = self::CHECKS;
            unset($checks[$key]);
            self::assertContains(
                'UNVERIFIED:' . $key,
                B06IntegrationEvidence::preflightDiscrepancies(self::IDENTITY, self::IDENTITY, $checks)
            );
            $checks[$key] = 'true';
            self::assertContains(
                'UNVERIFIED:' . $key,
                B06IntegrationEvidence::preflightDiscrepancies(self::IDENTITY, self::IDENTITY, $checks)
            );
        }
    }

    public function testClinicBookingIsAlwaysRejectedEvenWhenIdentitiesMatch(): void
    {
        $identity = self::IDENTITY;
        $identity['database_name'] = 'mcs_phase3_test_clinic_booking';
        self::assertContains(
            'INVALID_SYNTHETIC_DATABASE_NAME',
            B06IntegrationEvidence::preflightDiscrepancies($identity, $identity, self::CHECKS)
        );
    }

    public function testRollbackSnapshotsMustBeCompleteAndUnchanged(): void
    {
        $before = array_fill_keys(
            ['c1', 'q1', 'q1_events', 'successors', 'queues', 'queue_events', 'audit', 'ledger', 'counter'],
            []
        );
        self::assertSame([], B06IntegrationEvidence::rollbackDiscrepancies($before, $before));
        $after = $before;
        $after['audit'] = [['id' => 1]];
        unset($after['counter']);
        self::assertSame(
            ['SNAPSHOT_CHANGED:audit', 'SNAPSHOT_MISSING:counter'],
            B06IntegrationEvidence::rollbackDiscrepancies($before, $after)
        );
    }

    public function testUnknownDoesNotBecomeSuccessOrRollbackFromRowsAlone(): void
    {
        foreach (['complete_matching_graph', 'no_graph', 'partial_graph', 'conflicting_graph'] as $assessment) {
            self::assertSame(
                'INDETERMINATE',
                B06IntegrationEvidence::reconcileUnknown(true, false, true, $assessment)
            );
        }
        self::assertSame('INDETERMINATE', B06IntegrationEvidence::reconcileUnknown(true, true, true, 'complete_matching_graph'));
        self::assertSame('INDETERMINATE', B06IntegrationEvidence::reconcileUnknown(true, true, true, 'no_graph'));
        self::assertSame('CONFLICT', B06IntegrationEvidence::reconcileUnknown(true, true, true, 'conflicting_graph'));
    }
}
