<?php
declare(strict_types=1);

namespace App\Service;

use InvalidArgumentException;

final class Phase3IdentityConfig
{
    private const DATABASE_PATTERN =
        '/\A(?:mcs_phase3_test_[a-z0-9_]{3,47}|mcs_txn_test_v28_20261126)\z/';

    /**
     * Validate explicit configuration without reading environment variables
     * or opening database connections.
     *
     * @throws InvalidArgumentException
     */
    public static function validate(array $config): array
    {
        $enabled = $config['enabled'] ?? false;

        if ($enabled !== true) {
            throw new InvalidArgumentException('PHASE3_IDENTITY_DISABLED');
        }

        $secret = $config['secret'] ?? null;

        if (
            !is_string($secret)
            || !preg_match('/\A[a-f0-9]{64}\z/', $secret)
        ) {
            throw new InvalidArgumentException('INVALID_HMAC_SECRET');
        }

        $keyId = self::requiredString($config, 'key_id');
        $environmentId = self::requiredString($config, 'environment_id');
        $instanceId = self::requiredString($config, 'instance_id');
        $databaseName = self::requiredString($config, 'database_name');

        if ($databaseName === 'clinic_booking') {
            throw new InvalidArgumentException('FORBIDDEN_DATABASE');
        }

        if (!preg_match(self::DATABASE_PATTERN, $databaseName)) {
            throw new InvalidArgumentException('INVALID_SYNTHETIC_DATABASE');
        }

        return [
            'enabled' => true,
            'secret' => $secret,
            'key_id' => $keyId,
            'environment_id' => $environmentId,
            'instance_id' => $instanceId,
            'database_name' => $databaseName,
        ];
    }

    private static function requiredString(
        array $config,
        string $field
    ): string {
        $value = $config[$field] ?? null;

        if (
            !is_string($value)
            || $value === ''
            || trim($value) !== $value
            || str_contains($value, "\n")
            || str_contains($value, "\r")
        ) {
            throw new InvalidArgumentException(
                'INVALID_CONFIG_' . strtoupper($field)
            );
        }

        return $value;
    }
}
