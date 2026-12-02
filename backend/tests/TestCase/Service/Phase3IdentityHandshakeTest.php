<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\Phase3IdentityHmac;
use Phase3IdentityHandshake;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Support'
    . DIRECTORY_SEPARATOR . 'Phase3IdentityHandshake.php';

final class Phase3IdentityHandshakeTest extends TestCase
{
    private const NOW = 1700000000;
    private const SECRET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function expected(): array
    {
        return [
            'key_id' => 'key-1',
            'environment_id' => 'synthetic-1',
            'instance_id' => 'instance-1',
            'system_identifier' => '7654321098765432100',
            'database_name' => 'mcs_phase3_test_synthetic01',
            'database_oid' => '12345',
            'server_address' => '127.0.0.1',
            'server_port' => '5432',
            'schema_name' => 'public',
            'schema_oid' => '2200',
            'schema_revision' => 'v28',
            'schema_manifest_sha256' => str_repeat('b', 64),
        ];
    }

    private static function transport(array $changes = []): callable
    {
        return static function (array $headers, array $request) use ($changes): array {
            self::assertSame(1, $request['protocol_version']);
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $request['challenge']);
            self::assertTrue(Phase3IdentityHmac::verifyRequest([
                'key_id' => $headers['X-Phase3-Key-Id'],
                'timestamp' => $headers['X-Phase3-Timestamp'],
                'environment_id' => $request['environment_id'],
                'instance_id' => $request['instance_id'],
                'challenge' => $request['challenge'],
            ], $headers['X-Phase3-Signature'], self::SECRET));

            $body = array_replace(self::expected(), [
                'timestamp' => (string)self::NOW,
                'challenge' => $request['challenge'],
                'status' => 'READY',
            ], $changes);

            return [
                'status' => 200,
                'signature' => Phase3IdentityHmac::signResponse($body, self::SECRET),
                'body' => json_encode($body, JSON_THROW_ON_ERROR),
            ];
        };
    }

    private static function verify(callable $transport, ?array $expected = null): void
    {
        Phase3IdentityHandshake::verify(
            $expected ?? self::expected(),
            self::SECRET,
            $transport,
            static fn(): int => self::NOW
        );
    }

    public function testValidResponseAndFreshChallenges(): void
    {
        $challenges = [];
        $transport = static function (array $headers, array $body) use (&$challenges): array {
            $challenges[] = $body['challenge'];

            return (self::transport())($headers, $body);
        };
        self::verify($transport);
        self::verify($transport);
        self::assertNotSame($challenges[0], $challenges[1]);
    }

    public static function mismatches(): array
    {
        return [
            'key' => ['key_id', 'key-2'],
            'environment' => ['environment_id', 'synthetic-2'],
            'instance' => ['instance_id', 'instance-2'],
            'system identifier' => ['system_identifier', '7654321098765432101'],
            'database name' => ['database_name', 'mcs_phase3_test_other01'],
            'database oid' => ['database_oid', '12346'],
            'server address' => ['server_address', '127.0.0.2'],
            'server port' => ['server_port', '5433'],
            'schema oid' => ['schema_oid', '2201'],
            'schema revision' => ['schema_revision', 'v29'],
            'schema digest' => ['schema_manifest_sha256', str_repeat('c', 64)],
            'challenge' => ['challenge', str_repeat('d', 64)],
            'stale timestamp' => ['timestamp', (string)(self::NOW - 61)],
            'not ready' => ['status', 'NOT_READY'],
        ];
    }

    #[DataProvider('mismatches')]
    public function testSignedMismatchFailsClosed(string $field, string $value): void
    {
        $this->expectException(RuntimeException::class);
        self::verify(self::transport([$field => $value]));
    }

    public function testSchemaNameMismatchFailsClosed(): void
    {
        $expected = self::expected();
        $expected['schema_name'] = 'other';
        $this->expectException(RuntimeException::class);
        self::verify(self::transport(), $expected);
    }

    public static function invalidResponses(): array
    {
        return [
            'wrong signature' => ['signature', str_repeat('0', 64)],
            'http error' => ['status', 503],
            'malformed json' => ['body', '{'],
            'non-object body' => ['body', 'null'],
            'missing field' => ['body', '{}'],
            'oversized body' => ['body', str_repeat('x', 65537)],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testInvalidHttpResponseFailsClosed(string $field, mixed $value): void
    {
        $transport = static function (array $headers, array $body) use ($field, $value): array {
            $response = (self::transport())($headers, $body);
            $response[$field] = $value;

            return $response;
        };
        $this->expectException(RuntimeException::class);
        self::verify($transport);
    }

    public function testTimeoutFailsClosedWithoutExposingTransportError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('API identity request failed.');
        self::verify(static function (): never {
            throw new RuntimeException('transport details');
        });
    }

    public function testIncompleteExpectedIdentityFailsClosedBeforeTransport(): void
    {
        $expected = self::expected();
        unset($expected['schema_oid']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Approved API identity is incomplete.');
        self::verify(static function (): never {
            self::fail('Transport must not be invoked.');
        }, $expected);
    }

    public function testRunnerKeepsHardGateAndHandshakeBeforePhpunit(): void
    {
        $runner = file_get_contents(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Support'
                . DIRECTORY_SEPARATOR . 'run-phase3-isolated.php'
        );
        self::assertIsString($runner);

        $validateOnly = strpos($runner, "if (in_array('--validate-only', \$argv, true))");
        $notReady = strpos($runner, 'API-DB binding is NOT READY');
        $database = strpos($runner, 'verifyDatabaseIdentity($configuration)');
        $handshake = strpos($runner, 'Phase3IdentityHandshake::verify(');
        $phpunit = strpos($runner, '$process = proc_open(');

        foreach ([$validateOnly, $notReady, $database, $handshake, $phpunit] as $position) {
            self::assertIsInt($position);
        }

        self::assertLessThan($notReady, $validateOnly);
        self::assertLessThan($database, $notReady);
        self::assertLessThan($handshake, $database);
        self::assertLessThan($phpunit, $handshake);

        self::assertStringContainsString(
            'database identity was not checked; PHPUnit was not run.',
            $runner
        );
        self::assertStringContainsString(
            "refuse('read-only database identity verification failed; no tests were started.')",
            $runner
        );
        self::assertStringContainsString(
            "refuse('API identity handshake failed; no tests were started.')",
            $runner
        );
    }
}
