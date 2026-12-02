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
        'system_identifier',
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

        self::validateResponseFields($fields);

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
        if (
            !preg_match('/\A[0-9]{1,12}\z/', $timestamp)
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

        if (count($fields) !== count($requiredFields)) {
            throw new InvalidArgumentException('UNEXPECTED_OR_MISSING_FIELDS');
        }

        foreach (array_keys($fields) as $field) {
            if (!is_string($field) || !in_array($field, $requiredFields, true)) {
                throw new InvalidArgumentException('UNEXPECTED_FIELD');
            }
        }

        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $fields)) {
                throw new InvalidArgumentException(
                    'MISSING_FIELD_' . strtoupper($field)
                );
            }

            $value = $fields[$field];

            if ($value === null) {
                throw new InvalidArgumentException(
                    'INVALID_FIELD_' . strtoupper($field)
                );
            }

            if (!is_string($value) && !is_int($value)) {
                throw new InvalidArgumentException(
                    'INVALID_FIELD_' . strtoupper($field)
                );
            }

            $value = (string)$value;

            if (
                str_contains($value, "\n")
                || str_contains($value, "\r")
                || str_contains($value, "\0")
            ) {
                throw new InvalidArgumentException(
                    'INVALID_FIELD_' . strtoupper($field)
                );
            }

            $values[] = $value;
        }

        if (!preg_match('/\A[0-9]{1,12}\z/', $values[1])) {
            throw new InvalidArgumentException('INVALID_TIMESTAMP');
        }

        if (
            $validateRequest
            || $prefix === self::RESPONSE_PREFIX
        ) {
            if (!preg_match('/\A[a-f0-9]{64}\z/', $values[4])) {
                throw new InvalidArgumentException('INVALID_CHALLENGE');
            }
        }

        return implode("\n", [$prefix, ...$values]);
    }

    private static function validateResponseFields(array $fields): void
    {
        $status = is_string($fields['status'])
            ? $fields['status']
            : '';

        if (!in_array($status, ['READY', 'NOT_READY'], true)) {
            throw new InvalidArgumentException('INVALID_RESPONSE_STATUS');
        }

        foreach (['key_id', 'environment_id', 'instance_id'] as $field) {
            $value = (string)$fields[$field];

            if (
                $value === ''
                || trim($value) !== $value
            ) {
                throw new InvalidArgumentException(
                    'INVALID_FIELD_' . strtoupper($field)
                );
            }
        }

        $rules = [
            'system_identifier' => static fn(string $v): bool =>
                self::isUnsignedDecimal($v, '18446744073709551615'),

            'database_name' => static fn(string $v): bool =>
                preg_match(
                    '/\A(?:mcs_phase3_test_[a-z0-9_]{3,47}|mcs_txn_test_v28_20261126)\z/',
                    $v
                ) === 1,

            'database_oid' => static fn(string $v): bool =>
                self::isUnsignedDecimal($v, '4294967295'),

            'server_address' => static fn(string $v): bool =>
                self::isCanonicalIpAddress($v),

            'server_port' => static fn(string $v): bool =>
                self::isUnsignedDecimal($v, '65535'),

            'schema_name' => static fn(string $v): bool =>
                $v === 'public',

            'schema_oid' => static fn(string $v): bool =>
                self::isUnsignedDecimal($v, '4294967295'),

            'schema_revision' => static fn(string $v): bool =>
                preg_match('/\Av[1-9][0-9]*\z/', $v) === 1,

            'schema_manifest_sha256' => static fn(string $v): bool =>
                preg_match('/\A[a-f0-9]{64}\z/', $v) === 1,
        ];

        foreach ($rules as $field => $validator) {
            $value = (string)$fields[$field];

            if ($value === '' && $status === 'NOT_READY') {
                continue;
            }

            if ($value === '' || !$validator($value)) {
                throw new InvalidArgumentException(
                    'INVALID_RESPONSE_FIELD_' . strtoupper($field)
                );
            }
        }
    }

    private static function isUnsignedDecimal(
        string $value,
        string $maximum
    ): bool {
        if (!preg_match('/\A[1-9][0-9]*\z/', $value)) {
            return false;
        }

        $normalized = $value;

        if (strlen($normalized) > strlen($maximum)) {
            return false;
        }

        if (
            strlen($normalized) === strlen($maximum)
            && strcmp($normalized, $maximum) > 0
        ) {
            return false;
        }

        return true;
    }

    private static function isCanonicalIpAddress(string $value): bool
    {
        $packed = @inet_pton($value);

        if ($packed === false) {
            return false;
        }

        return inet_ntop($packed) === $value;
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
