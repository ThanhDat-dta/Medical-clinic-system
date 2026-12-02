<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\Phase3IdentityEndpoint;
use App\Service\Phase3IdentityHmac;
use App\Service\Phase3IdentityReadiness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Phase3IdentityEndpointTest extends TestCase
{
    private const NOW = 1795521600;

    private function config(): array
    {
        return [
            'enabled' => true,
            'secret' => str_repeat('a', 64),
            'key_id' => 'phase3-test-key-01',
            'environment_id' => 'phase3-synthetic',
            'instance_id' => 'api-instance-test-01',
            'database_name' => 'mcs_phase3_test_synthetic01',
        ];
    }

    private function identity(): array
    {
        return [
            'system_identifier' => '7654321098765432100',
            'database_name' => 'mcs_phase3_test_synthetic01',
            'database_oid' => '12345',
            'server_address' => '127.0.0.1',
            'server_port' => '5432',
            'schema_name' => 'public',
            'schema_oid' => '2200',
        ];
    }

    private function stamp(): array
    {
        return [
            'manifest_sha256' => Phase3IdentityReadiness::SCHEMA_MANIFEST_SHA256,
            'schema_revision' => 'v28',
        ];
    }

    private function signedRequest(
        array $config,
        array $overrides = []
    ): array {
        $fields = array_merge([
            'key_id' => $config['key_id'],
            'timestamp' => (string)self::NOW,
            'environment_id' => $config['environment_id'],
            'instance_id' => $config['instance_id'],
            'challenge' => str_repeat('c', 64),
        ], $overrides);

        return [
            'headers' => [
                'key_id' => $fields['key_id'],
                'timestamp' => $fields['timestamp'],
                'signature' => Phase3IdentityHmac::signRequest(
                    $fields,
                    $config['secret']
                ),
            ],
            'body' => [
                'protocol_version' => 1,
                'environment_id' => $fields['environment_id'],
                'instance_id' => $fields['instance_id'],
                'challenge' => $fields['challenge'],
            ],
        ];
    }

    private function readyFetcher(): callable
    {
        return function (string $query, array $parameters = []): array {
            if (str_contains($query, 'current_database()')) {
                return [$this->identity()];
            }

            if (str_contains($query, 'phase3_api_schema_manifest')) {
                return [$this->stamp()];
            }

            throw new RuntimeException('Unexpected query.');
        };
    }

    public function testValidRequestReturnsSignedReadyResponse(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config);

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            $this->readyFetcher()
        );

        self::assertSame(200, $result['http_status']);
        self::assertSame('READY', $result['body']['status']);
        self::assertSame(str_repeat('c', 64), $result['body']['challenge']);
        self::assertSame(
            '7654321098765432100',
            $result['body']['system_identifier']
        );

        self::assertSame([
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
        ], array_keys($result['body']));
        self::assertIsString($result['signature']);

        self::assertTrue(Phase3IdentityHmac::verifyResponse(
            $result['body'],
            $result['signature'],
            $config['secret']
        ));
    }

    public function testDisabledEndpointFailsClosedWithoutDatabaseAccess(): void
    {
        $config = $this->config();
        $config['enabled'] = false;
        $request = $this->signedRequest($config);
        $called = false;

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            static function () use (&$called): array {
                $called = true;
                return [];
            }
        );

        self::assertSame(503, $result['http_status']);
        self::assertSame('NOT_READY', $result['body']['error']);
        self::assertNull($result['signature']);
        self::assertFalse($called);
    }

    public function testInvalidSignatureIsRejectedBeforeDatabaseAccess(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config);
        $request['headers']['signature'] = str_repeat('0', 64);
        $called = false;

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            static function () use (&$called): array {
                $called = true;
                return [];
            }
        );

        self::assertSame(401, $result['http_status']);
        self::assertSame('UNAUTHORIZED', $result['body']['error']);
        self::assertFalse($called);
    }

    public function testStaleTimestampIsRejectedBeforeDatabaseAccess(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config, [
            'timestamp' => (string)(self::NOW - 61),
        ]);
        $called = false;

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            static function () use (&$called): array {
                $called = true;
                return [];
            }
        );

        self::assertSame(401, $result['http_status']);
        self::assertFalse($called);
    }

    public function testEnvironmentMismatchIsRejectedBeforeDatabaseAccess(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config, [
            'environment_id' => 'another-environment',
        ]);
        $called = false;

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            static function () use (&$called): array {
                $called = true;
                return [];
            }
        );

        self::assertSame(401, $result['http_status']);
        self::assertFalse($called);
    }

    public function testWrongProtocolVersionIsRejected(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config);
        $request['body']['protocol_version'] = 2;

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            $this->readyFetcher()
        );

        self::assertSame(400, $result['http_status']);
        self::assertSame('INVALID_REQUEST', $result['body']['error']);
    }

    public function testInvalidChallengeIsRejected(): void
    {
        $config = $this->config();

        $fields = [
            'key_id' => $config['key_id'],
            'timestamp' => (string)self::NOW,
            'environment_id' => $config['environment_id'],
            'instance_id' => $config['instance_id'],
            'challenge' => 'invalid',
        ];

        $request = [
            'headers' => [
                'key_id' => $fields['key_id'],
                'timestamp' => $fields['timestamp'],
                'signature' => str_repeat('a', 64),
            ],
            'body' => [
                'protocol_version' => 1,
                'environment_id' => $fields['environment_id'],
                'instance_id' => $fields['instance_id'],
                'challenge' => $fields['challenge'],
            ],
        ];

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            $this->readyFetcher()
        );

        self::assertSame(400, $result['http_status']);
        self::assertSame('INVALID_REQUEST', $result['body']['error']);
    }

    public function testDatabaseNotReadyReturnsSignedNotReadyResponse(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config);

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            static function (): array {
                throw new RuntimeException('database unavailable');
            }
        );

        self::assertSame(503, $result['http_status']);
        self::assertSame('NOT_READY', $result['body']['status']);
        self::assertSame('', $result['body']['database_name']);
        self::assertSame('', $result['body']['system_identifier']);
        self::assertIsString($result['signature']);

        self::assertTrue(Phase3IdentityHmac::verifyResponse(
            $result['body'],
            $result['signature'],
            $config['secret']
        ));
    }

    public function testWrongKeyIdIsRejectedBeforeDatabaseAccess(): void
    {
        $config = $this->config();
        $request = $this->signedRequest($config);
        $request['headers']['key_id'] = 'unknown-key';
        $called = false;

        $result = Phase3IdentityEndpoint::handle(
            $config,
            $request['headers'],
            $request['body'],
            self::NOW,
            static function () use (&$called): array {
                $called = true;
                return [];
            }
        );

        self::assertSame(401, $result['http_status']);
        self::assertFalse($called);
    }
}
