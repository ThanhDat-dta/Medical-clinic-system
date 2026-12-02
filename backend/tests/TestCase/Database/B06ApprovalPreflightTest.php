<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Test\Support\B06ApprovalGuard;
use App\Test\Support\B06PreflightAssessment;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class B06ApprovalPreflightTest extends TestCase
{
    private const SCOPE = [
        'database' => 'mcs_phase3_test_synthetic',
        'schema' => 'public',
        'suite' => 'b06-pdo',
        'write_scope' => 'synthetic-fixtures',
        'failure_injection_scope' => 'none',
    ];

    public function testFakeSignatureFailsBeforeAnyAuthorityOrWrite(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APPROVAL_SIGNATURE_INVALID');
        B06ApprovalGuard::requireValidSignature('invalid', str_repeat("\0", 64), str_repeat("\0", 32));
    }

    public function testExpiredAndWrongScopeClaimsAreRejectedWithoutGrantingApproval(): void
    {
        $claims = self::SCOPE + ['issuer' => 'synthetic', 'approval_id' => 'test',
            'run_id' => 'test', 'target_identity_digest' => 'test', 'issued_at' => 100, 'expires_at' => 200];
        self::assertContains('APPROVAL_TIME_INVALID', B06ApprovalGuard::claimDiscrepancies($claims, self::SCOPE, 200));
        foreach (array_keys(self::SCOPE) as $field) {
            $wrong = $claims;
            $wrong[$field] .= '-other';
            self::assertContains('SCOPE_MISMATCH:' . $field, B06ApprovalGuard::claimDiscrepancies($wrong, self::SCOPE, 150));
        }
        $claims['database'] = 'mcs_phase3_test_clinic_booking';
        self::assertContains('INVALID_DATABASE_SCOPE', B06ApprovalGuard::claimDiscrepancies($claims, $claims, 150));
    }

    public function testSessionChangesAndMissingSecurityChecksAreReported(): void
    {
        $expected = ['session_pid' => '10', 'session_start' => 'start-a', 'connection_nonce' => 'one'];
        $observed = ['session_pid' => '11', 'session_start' => 'start-b', 'connection_nonce' => 'two'];
        $errors = B06PreflightAssessment::discrepancies($expected, $observed, []);
        foreach (['session_pid', 'session_start', 'connection_nonce'] as $field) {
            self::assertContains('SESSION_MISMATCH:' . $field, $errors);
        }
        foreach (['no_excess_grants', 'rls_and_full_history_visible', 'all_successor_indexes_enumerated',
            'successor_index_definition_verified', 'successor_index_valid_ready_live',
            'duplicate_index_conflicts_absent', 'same_pdo_and_session_verified'] as $field) {
            self::assertContains('UNVERIFIED:' . $field, $errors);
        }
    }

    public function testPreflightCannotEnableWrite(): void
    {
        $writes = 0;
        try {
            B06PreflightAssessment::blockWrite();
            $writes++;
        } catch (RuntimeException $exception) {
            self::assertSame('LIVE_PREFLIGHT_NOT_IMPLEMENTED', $exception->getMessage());
        }
        self::assertSame(0, $writes);
    }
}
