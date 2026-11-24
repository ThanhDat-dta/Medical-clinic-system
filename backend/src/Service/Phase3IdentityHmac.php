<?php
declare(strict_types=1);

namespace App\Service;

use InvalidArgumentException;

final class Phase3IdentityHmac
{
    private const REQUEST_PREFIX = 'PHASE3-IDENTITY-REQUEST-V1';

    private const RESPONSE_PREFIX = 'PHASE3-IDENTITY-RESPONSE-V1';

    private const REQUEST_METHOD = 'POST';

    private const REQUEST_PATH = '/internal/phase3-identity';

    private const REQUEST_FIELDS = [
        'key_id',
        'timestamp',
        'environment_id',
        'instance_id',
        'challenge',
    ];

    private const RESPONSE_FIELDS = [
        'key_id',
        'timestamp',
        'environment_id',
        'instance_id',
        'challenge',
        'status',
        'database_name',
        'database_oid',
        'server_address',
        'server_port',
        'schema_name',
        'schema_oid',
        'schema_revision',
        'schema_manifest_sha256',
    ];

    public static function canonicalRequest(array $fields): string
    {
        $canonical = self::canonicalize(
            self::REQUEST_PREFIX,
            $fields,
            self::REQUEST_FIELDS,
            true
        );

        $parts = explode("\n", $canonical);

        return implode("\n", [
            self::REQUEST_PREFIX,
            self::REQUEST_METHOD,
            self::REQUEST_PATH,
            ...array_slice($parts, 1),
        ]);
    }

    public static function canonicalResponse(array $fields): string
    {
        $canonical = self::canonicalize(
            self::RESPONSE_PREFIX,
            $fields,
            self::RESPONSE_FIELDS,
            false
        );

        if (!in_array($fields['status'], ['READY', 'NOT_READY'], true)) {
            throw new InvalidArgumentException('INVALID_RESPONSE_STATUS');
        }

        return $canonical;
    }

    public static function signRequest(array $fields, string $secretHex): string
    {
        return self::sign(self::canonicalRequest($fields), $secretHex);
    }

    public static function verifyRequest(
        array $fields,
        string $signature,
        string $secretHex
    ): bool {
        return self::verify(
            self::canonicalRequest($fields),
            $signature,
            $secretHex
        );
    }

    public static function signResponse(array $fields, string $secretHex): string
    {
        return self::sign(self::canonicalResponse($fields), $secretHex);
    }

    public static function verifyResponse(
        array $fields,
        string $signature,
        string $secretHex
    ): bool {
        return self::verify(
            self::canonicalResponse($fields),
            $signature,
            $secretHex
        );
    }

    public static function isTimestampCurrent(
        string $timestamp,
        int $now,
        int $toleranceSeconds = 60
    ): bool {
        if (!preg_match('/\A[0-9]{1,12}\z/', $timestamp)
            || $toleranceSeconds < 0
        ) {
            return false;
        }

        $value = (int)$timestamp;

        return $value >= $now - $toleranceSeconds
            && $value <= $now + $toleranceSeconds;
    }

    private static function canonicalize(
        string $prefix,
        array $fields,
        array $requiredFields,
        bool $validateRequest
    ): string {
        $values = [];

        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $fields)) {
                throw new InvalidArgumentException('MISSING_FIELD_' . strtoupper($field));
            }

            $value = $fields[$field];

            if ($value === null && !$validateRequest) {
                $value = '';
            }

            if (!is_string($value) && !is_int($value)) {
                throw new InvalidArgumentException('INVALID_FIELD_' . strtoupper($field));
            }

            $value = (string)$value;

            if (str_contains($value, "\n") || str_contains($value, "\r")) {
                throw new InvalidArgumentException('INVALID_FIELD_' . strtoupper($field));
            }

            $values[] = $value;
        }

        if (!preg_match('/\A[0-9]{1,12}\z/', $values[1])) {
            throw new InvalidArgumentException('INVALID_TIMESTAMP');
        }

        if ($validateRequest || $prefix === self::RESPONSE_PREFIX) {
            if (!preg_match('/\A[a-f0-9]{64}\z/', $values[4])) {
                throw new InvalidArgumentException('INVALID_CHALLENGE');
            }
        }

        return implode("\n", [$prefix, ...$values]);
    }

    private static function sign(string $canonical, string $secretHex): string
    {
        $key = self::decodeSecret($secretHex);

        return hash_hmac('sha256', $canonical, $key);
    }

    private static function verify(
        string $canonical,
        string $signature,
        string $secretHex
    ): bool {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $signature)) {
            return false;
        }

        return hash_equals(self::sign($canonical, $secretHex), $signature);
    }

    private static function decodeSecret(string $secretHex): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $secretHex)) {
            throw new InvalidArgumentException('INVALID_HMAC_SECRET');
        }

        $secret = hex2bin($secretHex);

        if ($secret === false) {
            throw new InvalidArgumentException('INVALID_HMAC_SECRET');
        }

        return $secret;
    }
}
