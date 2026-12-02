<?php
declare(strict_types=1);

use App\Service\Phase3IdentityHmac;

final class Phase3IdentityHandshake
{
    private const EXPECTED_FIELDS = [
        'key_id', 'environment_id', 'instance_id', 'system_identifier',
        'database_name', 'database_oid', 'server_address', 'server_port',
        'schema_name', 'schema_oid', 'schema_revision', 'schema_manifest_sha256',
    ];

    /**
     * The transport receives request headers and body and returns HTTP status,
     * response signature and response body. It must not log request data.
     */
    public static function verify(
        array $expected,
        string $secret,
        callable $transport,
        callable $clock
    ): void {
        if (count($expected) !== count(self::EXPECTED_FIELDS)) {
            throw new RuntimeException('Approved API identity is incomplete.');
        }
        foreach (self::EXPECTED_FIELDS as $field) {
            if (!is_string($expected[$field] ?? null) || $expected[$field] === '') {
                throw new RuntimeException('Approved API identity is incomplete.');
            }
        }
        $request = [
            'key_id' => $expected['key_id'],
            'timestamp' => (string)$clock(),
            'environment_id' => $expected['environment_id'],
            'instance_id' => $expected['instance_id'],
            'challenge' => bin2hex(random_bytes(32)),
        ];
        try {
            $signature = Phase3IdentityHmac::signRequest($request, $secret);
            $response = $transport([
                'X-Phase3-Key-Id' => $request['key_id'],
                'X-Phase3-Timestamp' => $request['timestamp'],
                'X-Phase3-Signature' => $signature,
            ], [
                'protocol_version' => 1,
                'environment_id' => $request['environment_id'],
                'instance_id' => $request['instance_id'],
                'challenge' => $request['challenge'],
            ]);
        } catch (Throwable) {
            throw new RuntimeException('API identity request failed.');
        }

        if (!is_array($response)
            || ($response['status'] ?? null) !== 200
            || !is_string($response['signature'] ?? null)
            || !is_string($response['body'] ?? null)
            || strlen($response['body']) > 65536
        ) {
            throw new RuntimeException('API identity HTTP response is invalid.');
        }
        try {
            $decoded = json_decode(
                $response['body'],
                false,
                32,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException) {
            throw new RuntimeException('API identity response is malformed.');
        }

        if (!$decoded instanceof stdClass) {
            throw new RuntimeException('API identity response is malformed.');
        }

        $body = get_object_vars($decoded);
        try {
            $validSignature = Phase3IdentityHmac::verifyResponse(
                $body,
                $response['signature'],
                $secret
            );
        } catch (InvalidArgumentException) {
            throw new RuntimeException('API identity response is malformed.');
        }
        if (!$validSignature) {
            throw new RuntimeException('API identity signature is invalid.');
        }
        if (!is_string($body['timestamp'] ?? null)
            || !Phase3IdentityHmac::isTimestampCurrent($body['timestamp'], $clock())
            || ($body['challenge'] ?? null) !== $request['challenge']
            || ($body['status'] ?? null) !== 'READY'
        ) {
            throw new RuntimeException('API identity freshness or readiness check failed.');
        }
        foreach (self::EXPECTED_FIELDS as $field) {
            if (($body[$field] ?? null) !== $expected[$field]) {
                throw new RuntimeException('API identity does not match the approved target.');
            }
        }
    }
}
