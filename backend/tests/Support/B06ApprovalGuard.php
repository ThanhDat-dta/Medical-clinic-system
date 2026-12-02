<?php
declare(strict_types=1);

namespace App\Test\Support;

use RuntimeException;

/**
 * Offline primitives only: a valid signature does not by itself authorize a run.
 */
final class B06ApprovalGuard
{
    public static function requireValidSignature(string $payload, string $signature, string $publicKey): void
    {
        if (!extension_loaded('sodium')
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($payload) === 0 || strlen($payload) > 16384
            || !sodium_crypto_sign_verify_detached($signature, $payload, $publicKey)) {
            throw new RuntimeException('APPROVAL_SIGNATURE_INVALID');
        }
    }

    /**
     * Compare already-decoded claims. No signature, authority or replay verification occurs here.
     *
     * @return list<string>
     */
    public static function claimDiscrepancies(array $claims, array $expectedScope, int $now): array
    {
        $errors = [];
        $scopeFields = ['database', 'schema', 'suite', 'write_scope', 'failure_injection_scope'];
        foreach ($scopeFields as $field) {
            if (!isset($claims[$field], $expectedScope[$field])
                || !is_string($claims[$field]) || trim($claims[$field]) === ''
                || !is_string($expectedScope[$field]) || $claims[$field] !== $expectedScope[$field]) {
                $errors[] = 'SCOPE_MISMATCH:' . $field;
            }
        }
        if (!isset($claims['database']) || !is_string($claims['database'])
            || stripos($claims['database'], 'clinic_booking') !== false
            || preg_match('/\Amcs_phase3_test_[a-z0-9_]+\z/i', $claims['database']) !== 1) {
            $errors[] = 'INVALID_DATABASE_SCOPE';
        }
        foreach (['issuer', 'approval_id', 'run_id', 'target_identity_digest'] as $field) {
            if (!isset($claims[$field]) || !is_string($claims[$field]) || trim($claims[$field]) === '') {
                $errors[] = 'CLAIM_MISSING:' . $field;
            }
        }
        if (!isset($claims['issued_at'], $claims['expires_at'])
            || !is_int($claims['issued_at']) || !is_int($claims['expires_at'])
            || $claims['issued_at'] > $now || $claims['expires_at'] <= $now
            || $claims['expires_at'] <= $claims['issued_at']
            || $claims['expires_at'] - $claims['issued_at'] > 1800) {
            $errors[] = 'APPROVAL_TIME_INVALID';
        }

        return $errors;
    }
}
