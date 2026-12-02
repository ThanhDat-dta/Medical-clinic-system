<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Core\Configure;
use RuntimeException;

final class PatientIdentityReviewTokenService
{
    private const VERSION = 1;
    private const TTL_SECONDS = 600;
    private const MAX_TOKEN_LENGTH = 16384;
    private const MAX_CANDIDATES = 100;

    public function issue(
        int $actorId,
        string $criteriaHash,
        array $candidateIds,
        array $candidateFingerprints
    ): array {
        if (count($candidateIds) > self::MAX_CANDIDATES
            || count($candidateIds) !== count($candidateFingerprints)
        ) {
            throw new RuntimeException('REVIEW_CANDIDATE_SET_TOO_LARGE');
        }
        $issuedAt = time();
        $payload = [
            'v' => self::VERSION,
            'actor_id' => $actorId,
            'criteria_hash' => $criteriaHash,
            'candidate_ids' => array_values($candidateIds),
            'candidate_fingerprints' => (object)$candidateFingerprints,
            'issued_at' => $issuedAt,
            'expires_at' => $issuedAt + self::TTL_SECONDS,
        ];
        $encoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $encoded, $this->signingKey(), true));
        $token = $encoded . '.' . $signature;
        if (strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw new RuntimeException('REVIEW_CANDIDATE_SET_TOO_LARGE');
        }

        return [
            'review_token' => $token,
            'review_token_expires_at' => gmdate(DATE_ATOM, $payload['expires_at']),
        ];
    }

    public function verify(
        string $token,
        int $actorId,
        string $criteriaHash,
        array $reviewedCandidateIds
    ): array {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH || substr_count($token, '.') !== 1) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }

        [$encoded, $signature] = explode('.', $token, 2);
        $decodedSignature = $this->base64UrlDecode($signature);
        $expectedSignature = hash_hmac('sha256', $encoded, $this->signingKey(), true);
        if ($decodedSignature === null || !hash_equals($expectedSignature, $decodedSignature)) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }

        $payloadJson = $this->base64UrlDecode($encoded);
        if ($payloadJson === null) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }
        try {
            $payload = json_decode($payloadJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }

        if (!is_array($payload)
            || ($payload['v'] ?? null) !== self::VERSION
            || ($payload['actor_id'] ?? null) !== $actorId
            || !is_string($payload['criteria_hash'] ?? null)
            || !hash_equals($payload['criteria_hash'], $criteriaHash)
            || !is_int($payload['issued_at'] ?? null)
            || !is_int($payload['expires_at'] ?? null)
            || $payload['issued_at'] > time()
            || $payload['expires_at'] <= time()
            || $payload['expires_at'] - $payload['issued_at'] !== self::TTL_SECONDS
            || !is_array($payload['candidate_ids'] ?? null)
            || !is_array($payload['candidate_fingerprints'] ?? null)
            || count($payload['candidate_ids']) > self::MAX_CANDIDATES
        ) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }

        $candidateIds = $this->normalizeIds($payload['candidate_ids']);
        $reviewedIds = $this->normalizeIds($reviewedCandidateIds);
        if ($candidateIds !== $reviewedIds) {
            throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
        }

        $fingerprints = [];
        foreach ($payload['candidate_fingerprints'] as $candidateId => $fingerprint) {
            if (!ctype_digit((string)$candidateId) || !is_string($fingerprint)
                || !preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) {
                throw new RuntimeException('INVALID_REVIEW_TOKEN');
            }
            $fingerprints[(string)(int)$candidateId] = $fingerprint;
        }
        ksort($fingerprints, SORT_NUMERIC);
        if (array_keys($fingerprints) !== $candidateIds) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }

        return [
            'candidate_ids' => $candidateIds,
            'candidate_fingerprints' => $fingerprints,
        ];
    }

    private function normalizeIds(array $ids): array
    {
        if (!array_is_list($ids)) {
            throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
        }
        $normalized = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
            }
            $normalized[] = $id;
        }
        if (count($normalized) !== count(array_unique($normalized))) {
            throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function signingKey(): string
    {
        $secret = (string)Configure::read('Jwt.secret');
        if (strlen($secret) < 32) {
            throw new RuntimeException('REVIEW_TOKEN_CONFIGURATION_ERROR');
        }

        return hash_hmac('sha256', 'clinic-patient-identity-review-v1', $secret, true);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
