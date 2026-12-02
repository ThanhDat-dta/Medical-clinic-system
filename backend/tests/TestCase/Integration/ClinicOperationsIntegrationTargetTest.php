<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use App\Test\Support\ClinicOperationsIntegrationTarget as Target;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClinicOperationsIntegrationTargetTest extends TestCase
{
    public function testSchemaManifestHashesAndObservedExecutionOrderAreValidOffline(): void
    {
        $repositoryRoot = dirname(__DIR__, 4);
        $manifest = Target::verifySourceManifest($repositoryRoot);

        self::assertCount(31, $manifest['files']);
        self::assertSame($manifest['execution_order'], array_column($manifest['files'], 'path'));
        self::assertSame('CONFIRMED', $manifest['status']);
        self::assertSame([], $manifest['blockers']);
        self::assertSame(
            'database/migrations/schema_v7_admin_portal_2.sql',
            $manifest['execution_order'][6]
        );
        self::assertSame(
            'database/migrations/schema_v7_default_doctor_schedules.sql',
            $manifest['execution_order'][7]
        );
        self::assertSame(
            'database/migrations/schema_v8_chat_knowledge.sql',
            $manifest['execution_order'][18]
        );
        self::assertSame(
            'database/migrations/schema_v17_appointment_idempotency_and_overlap.sql',
            $manifest['execution_order'][19]
        );
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $manifest['digest']);
        self::assertNotSame(
            hash_file('sha256', $repositoryRoot . '/database/schema-manifest.json'),
            $manifest['digest']
        );
    }

    public function testSourceRevisionMismatchIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Schema manifest does not match the required source revision.');
        Target::assertSourceRevision([
            'database/migrations/schema_v27_late_arrival_defer_idempotency.sql',
        ]);
    }

    public function testBlockedManifestCannotBeAuthorized(): void
    {
        $manifest = Target::verifySourceManifest(dirname(__DIR__, 4));
        $manifest['status'] = 'BLOCKED';
        $manifest['blockers'] = [
            ['code' => 'SYNTHETIC_TEST_BLOCKER'],
        ];
        $manifest['digest'] = Target::manifestDigest($manifest);

        $configuration = [
            'approval' => ['schema_manifest_sha256' => $manifest['digest']],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Schema manifest is not operator-confirmed.');
        Target::assertManifestApproved($manifest, $configuration);
    }

    public function testManifestDigestMustMatchOperatorApproval(): void
    {
        $manifest = [
            'status' => 'CONFIRMED',
            'blockers' => [],
            'digest' => str_repeat('a', 64),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Approved schema manifest identity does not match');
        Target::assertManifestApproved($manifest, [
            'approval' => ['schema_manifest_sha256' => str_repeat('b', 64)],
        ]);
    }

    public function testConfirmedManifestWithUnresolvedBlockersIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Schema manifest has unresolved operator blockers.');
        Target::assertManifestApproved([
            'status' => 'CONFIRMED',
            'blockers' => [['code' => 'BASELINE_SEED_DIVERGENCE']],
            'digest' => str_repeat('a', 64),
        ], [
            'approval' => ['schema_manifest_sha256' => str_repeat('a', 64)],
        ]);
    }

    public function testManifestDigestBindsOperatorSelectedBaseline(): void
    {
        $manifest = [
            'files' => [['path' => 'database/migrations/schema.sql', 'sha256' => str_repeat('A', 64)]],
            'execution_order' => ['database/migrations/schema.sql'],
            'setup_scripts' => [['path' => 'database/migrations/production_setup.sql', 'sha256' => str_repeat('B', 64)]],
            'status' => 'BLOCKED',
            'blockers' => [['code' => 'SYNTHETIC_TARGET_PROVISIONING_AND_APPROVAL']],
            'operator_baseline_decision' => [
                'status' => 'CONFIRMED',
                'selected_path' => 'database/migrations/production_setup.sql',
                'seed_policy' => 'Do not run database/seeds/seed.sql for the Phase 3 synthetic baseline.',
            ],
        ];
        $selectedDigest = Target::manifestDigest($manifest);
        $manifest['operator_baseline_decision']['selected_path'] = 'database/setup.sql';

        self::assertNotSame($selectedDigest, Target::manifestDigest($manifest));
    }

    public function testManifestDigestChangesWhenBlockerIsResolved(): void
    {
        $manifest = [
            'files' => [['path' => 'database/migrations/schema.sql', 'sha256' => str_repeat('A', 64)]],
            'execution_order' => ['database/migrations/schema.sql'],
            'setup_scripts' => [['path' => 'database/migrations/production_setup.sql', 'sha256' => str_repeat('B', 64)]],
            'status' => 'BLOCKED',
            'blockers' => [['code' => 'SYNTHETIC_TARGET_PROVISIONING_AND_APPROVAL']],
            'operator_baseline_decision' => [
                'status' => 'CONFIRMED',
                'selected_path' => 'database/migrations/production_setup.sql',
                'seed_policy' => 'Do not run database/seeds/seed.sql for the Phase 3 synthetic baseline.',
            ],
        ];
        $blockedDigest = Target::manifestDigest($manifest);

        $manifest['status'] = 'CONFIRMED';
        $confirmedWithBlockerDigest = Target::manifestDigest($manifest);
        self::assertNotSame($blockedDigest, $confirmedWithBlockerDigest);

        $manifest['blockers'] = [];
        self::assertNotSame($confirmedWithBlockerDigest, Target::manifestDigest($manifest));
    }

    public function testApprovalRequiresExplicitIsolationAndWriterExclusion(): void
    {
        $approval = [
            'status' => 'APPROVED',
            'approved_by' => 'operator',
            'environment_id' => 'synthetic-db-01',
            'approved_at' => gmdate(DATE_ATOM, time() - 60),
            'expires_at' => gmdate(DATE_ATOM, time() + 3600),
            'network_isolated' => true,
            'exclusive_writer_window' => false,
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('lacks current operator isolation approval');
        Target::assertApproval($approval);
    }

    public function testExpiredApprovalIsRejected(): void
    {
        $approval = [
            'status' => 'APPROVED',
            'approved_by' => 'operator',
            'environment_id' => 'synthetic-db-01',
            'approved_at' => gmdate(DATE_ATOM, time() - 3600),
            'expires_at' => gmdate(DATE_ATOM, time() - 60),
            'network_isolated' => true,
            'exclusive_writer_window' => true,
        ];

        $this->expectException(RuntimeException::class);
        Target::assertApproval($approval);
    }

    public function testProductionAndAmbiguousTargetsAreRejected(): void
    {
        $target = $this->validTarget();
        $target['database_name'] = 'clinic_booking';

        try {
            Target::assertTarget($target);
            self::fail('Production database name must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Integration target identity is outside the approved synthetic scope.',
                $exception->getMessage()
            );
        }

        $target = $this->validTarget();
        $target['host_ip'] = '198.51.100.10';
        $this->expectException(RuntimeException::class);
        Target::assertTarget($target);
    }

    public function testValidSyntheticTargetWithCurrentRevisionIsAccepted(): void
    {
        $target = $this->validTarget();
        Target::assertTarget($target);

        self::assertSame('v28', $target['schema_revision']);
    }

    public function testPreviousSchemaRevisionIsRejected(): void
    {
        $target = $this->validTarget();
        $target['schema_revision'] = 'v27';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Integration target identity is outside the approved synthetic scope.');
        Target::assertTarget($target);
    }

    public function testMissingOrUnsupportedTargetIdentityIsRejected(): void
    {
        $target = $this->validTarget();
        unset($target['database_oid']);
        try {
            Target::assertTarget($target);
            self::fail('A target without a database OID must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Integration target is missing required identity fields.',
                $exception->getMessage()
            );
        }

        $target = $this->validTarget();
        $target['schema_revision'] = 'v24';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Integration target identity is outside the approved synthetic scope.');
        Target::assertTarget($target);
    }

    public function testConfigurationFileInsideRepositoryIsRejected(): void
    {
        $repositoryRoot = dirname(__DIR__, 4);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the repository');
        Target::assertExternalConfigurationPath(
            $repositoryRoot . DIRECTORY_SEPARATOR . 'composer.json',
            $repositoryRoot
        );
    }

    private function validTarget(): array
    {
        return [
            'database_name' => 'mcs_txn_test_synthetic01',
            'database_oid' => '12345',
            'host_ip' => '127.0.0.1',
            'port' => '5432',
            'username' => 'clinic_txn_test',
            'schema_name' => 'public',
            'schema_oid' => '2200',
            'schema_revision' => 'v28',
            'schema_manifest_sha256' => str_repeat('a', 64),
            'application_name_prefix' => 'clinic_txn_it_synth:',
        ];
    }
}
