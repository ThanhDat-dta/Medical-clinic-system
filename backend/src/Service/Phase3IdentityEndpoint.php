<?php
declare(strict_types=1);

namespace App\Service;

use Throwable;

final class Phase3IdentityEndpoint
{
    /**
     * Pure protocol handler. The callback is the only database boundary.
     *
     * @return array{http_status:int, body:array, signature:?string}
     */
    public static function handle(
        array $configInput,
        array $headers,
        array $body,
        int $now,
        callable $fetchAll
    ): array {
        try {
            $config = Phase3IdentityConfig::validate($configInput);
        } catch (Throwable) {
            return self::failure(503, 'NOT_READY');
        }

        $keyId = $headers['key_id'] ?? null;
        $timestamp = $headers['timestamp'] ?? null;
        $signature = $headers['signature'] ?? null;

        if (
            !is_string($keyId)
            || !is_string($timestamp)
            || !is_string($signature)
            || $keyId !== $config['key_id']
            || !Phase3IdentityHmac::isTimestampCurrent($timestamp, $now, 60)
        ) {
            return self::failure(401, 'UNAUTHORIZED');
        }

        if (
            ($body['protocol_version'] ?? null) !== '1'
            && ($body['protocol_version'] ?? null) !== 1
        ) {
            return self::failure(400, 'INVALID_REQUEST');
        }

        $requestFields = [
            'key_id' => $keyId,
            'timestamp' => $timestamp,
            'environment_id' => $body['environment_id'] ?? null,
            'instance_id' => $body['instance_id'] ?? null,
            'challenge' => $body['challenge'] ?? null,
        ];

        if (
            $requestFields['environment_id'] !== $config['environment_id']
            || $requestFields['instance_id'] !== $config['instance_id']
        ) {
            return self::failure(401, 'UNAUTHORIZED');
        }

        try {
            if (!Phase3IdentityHmac::verifyRequest(
                $requestFields,
                $signature,
                $config['secret']
            )) {
                return self::failure(401, 'UNAUTHORIZED');
            }
        } catch (Throwable) {
            return self::failure(400, 'INVALID_REQUEST');
        }

        try {
            $readiness = Phase3IdentityReadiness::verify(
                $config,
                $fetchAll
            );
        } catch (Throwable) {
            $readiness = [
                'status' => 'NOT_READY',
                'identity' => [],
                'schema_revision' => null,
                'schema_manifest_sha256' => null,
            ];
        }

        $identity = is_array($readiness['identity'] ?? null)
            ? $readiness['identity']
            : [];

        $responseFields = [
            'key_id' => $config['key_id'],
            'timestamp' => (string)$now,
            'environment_id' => $config['environment_id'],
            'instance_id' => $config['instance_id'],
            'challenge' => (string)$requestFields['challenge'],
            'status' => ($readiness['status'] ?? null) === 'READY'
                ? 'READY'
                : 'NOT_READY',
            'system_identifier' => (string)(
                $identity['system_identifier'] ?? ''
            ),
            'database_name' => (string)($identity['database_name'] ?? ''),
            'database_oid' => (string)($identity['database_oid'] ?? ''),
            'server_address' => (string)($identity['server_address'] ?? ''),
            'server_port' => (string)($identity['server_port'] ?? ''),
            'schema_name' => (string)($identity['schema_name'] ?? ''),
            'schema_oid' => (string)($identity['schema_oid'] ?? ''),
            'schema_revision' => (string)($readiness['schema_revision'] ?? ''),
            'schema_manifest_sha256' => (string)(
                $readiness['schema_manifest_sha256'] ?? ''
            ),
        ];

        try {
            $responseSignature = Phase3IdentityHmac::signResponse(
                $responseFields,
                $config['secret']
            );
        } catch (Throwable) {
            return self::failure(503, 'NOT_READY');
        }

        return [
            'http_status' => $responseFields['status'] === 'READY' ? 200 : 503,
            'body' => $responseFields,
            'signature' => $responseSignature,
        ];
    }

    private static function failure(int $status, string $code): array
    {
        return [
            'http_status' => $status,
            'body' => ['error' => $code],
            'signature' => null,
        ];
    }
}
