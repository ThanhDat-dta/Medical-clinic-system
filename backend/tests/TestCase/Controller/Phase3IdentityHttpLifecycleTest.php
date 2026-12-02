<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Application;
use App\Service\Phase3IdentityHmac;
use App\Service\Phase3IdentityReadiness;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Server;
use Cake\Http\ServerRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Phase3IdentityHttpLifecycleTest extends TestCase
{
    private const SECRET =
        '0123456789abcdef0123456789abcdef'
        . '0123456789abcdef0123456789abcdef';

    private array $originalEnv = [];
    private array $originalServer = [];
    private array $originalProcessEnv = [];
    private array $originalAliases = [];

    private string $configDir = '';
    private string $mockDatasource = '';
    private string $defaultTrapDatasource = '';

    private const ENV_KEYS = [
        'PHASE3_IDENTITY_ENABLED',
        'PHASE3_IDENTITY_HMAC_SECRET',
        'PHASE3_IDENTITY_KEY_ID',
        'PHASE3_IDENTITY_ENVIRONMENT_ID',
        'PHASE3_IDENTITY_INSTANCE_ID',
        'PHASE3_IDENTITY_DB_DATABASE',
        'DB_DATABASE',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = $_ENV[$key] ?? null;
            $this->originalServer[$key] = $_SERVER[$key] ?? null;

            $processValue = getenv($key);
            $this->originalProcessEnv[$key] =
                $processValue === false ? null : $processValue;

            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }

        $this->setEnvironment('PHASE3_IDENTITY_ENABLED', 'false');

        Configure::write('App.namespace', 'App');
        Configure::write('App.encoding', 'UTF-8');
        Configure::write('debug', false);
        Configure::write('Error', []);
        Configure::write('App.frontendUrl', '');
        Configure::write('App.corsAllowedOrigins', '');

        if (!defined('CONFIG')) {
            define(
                'CONFIG',
                dirname(__DIR__, 3) . DIRECTORY_SEPARATOR
                    . 'config' . DIRECTORY_SEPARATOR
            );
        }

        $this->configDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'phase3-http-'
            . bin2hex(random_bytes(8));

        if (!mkdir($this->configDir, 0700, true)) {
            self::fail('Cannot create isolated HTTP test config directory');
        }

        file_put_contents(
            $this->configDir . DIRECTORY_SEPARATOR . 'bootstrap.php',
            "<?php\ndeclare(strict_types=1);\n\\Cake\\Routing\\Router::reload();\n"
        );

        $this->originalAliases = ConnectionManager::aliases();
    }

    protected function tearDown(): void
    {
        foreach (['phase3_identity', 'default'] as $alias) {
            ConnectionManager::dropAlias($alias);

            if (isset($this->originalAliases[$alias])) {
                ConnectionManager::alias(
                    $this->originalAliases[$alias],
                    $alias
                );
            }
        }

        if ($this->mockDatasource !== '') {
            ConnectionManager::drop($this->mockDatasource);
        }

        if ($this->defaultTrapDatasource !== '') {
            ConnectionManager::drop($this->defaultTrapDatasource);
        }

        foreach (self::ENV_KEYS as $key) {
            if ($this->originalEnv[$key] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $this->originalEnv[$key];
            }

            if ($this->originalServer[$key] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $this->originalServer[$key];
            }

            $processValue = $this->originalProcessEnv[$key];

            if ($processValue === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $processValue);
            }
        }

        if ($this->configDir !== '') {
            $bootstrap = $this->configDir
                . DIRECTORY_SEPARATOR . 'bootstrap.php';

            if (is_file($bootstrap)) {
                unlink($bootstrap);
            }

            if (is_dir($this->configDir)) {
                rmdir($this->configDir);
            }
        }

        parent::tearDown();
    }

    private function setEnvironment(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function enableIdentity(): void
    {
        $this->setEnvironment('PHASE3_IDENTITY_ENABLED', 'true');
        $this->setEnvironment('PHASE3_IDENTITY_HMAC_SECRET', self::SECRET);
        $this->setEnvironment('PHASE3_IDENTITY_KEY_ID', 'phase3-test-key-01');
        $this->setEnvironment(
            'PHASE3_IDENTITY_ENVIRONMENT_ID',
            'phase3-synthetic'
        );
        $this->setEnvironment(
            'PHASE3_IDENTITY_INSTANCE_ID',
            'api-instance-test-01'
        );
        $this->setEnvironment(
            'PHASE3_IDENTITY_DB_DATABASE',
            'mcs_phase3_test_synthetic01'
        );
    }

    private function requestFields(): array
    {
        return [
            'key_id' => 'phase3-test-key-01',
            'timestamp' => (string)time(),
            'environment_id' => 'phase3-synthetic',
            'instance_id' => 'api-instance-test-01',
            'challenge' => str_repeat('c', 64),
        ];
    }

    private function signedHttpRequest(
        ?string $signatureOverride = null
    ): ServerRequest {
        $fields = $this->requestFields();

        $signature = $signatureOverride
            ?? Phase3IdentityHmac::signRequest($fields, self::SECRET);

        $request = new ServerRequest([
            'url' => '/internal/phase3-identity',
            'environment' => [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/internal/phase3-identity',
                'SERVER_NAME' => 'localhost',
                'HTTP_HOST' => 'localhost',
            ],
            'input' => json_encode([
                'protocol_version' => 1,
                'environment_id' => $fields['environment_id'],
                'instance_id' => $fields['instance_id'],
                'challenge' => $fields['challenge'],
            ], JSON_THROW_ON_ERROR),
        ]);

        return $request
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withHeader('X-Request-ID', str_repeat('a', 32))
            ->withHeader('X-Phase3-Key-Id', $fields['key_id'])
            ->withHeader('X-Phase3-Timestamp', $fields['timestamp'])
            ->withHeader('X-Phase3-Signature', $signature);
    }

    private function runHttp(?string $signatureOverride = null)
    {
        $request = $signatureOverride === null
            ? $this->signedHttpRequest()
            : $this->signedHttpRequest($signatureOverride);

        $server = new Server(new Application($this->configDir));

        return $server->run($request);
    }

    private function installDefaultTrap(): void
    {
        $this->defaultTrapDatasource =
            'phase3_default_trap_' . bin2hex(random_bytes(6));

        ConnectionManager::setConfig(
            $this->defaultTrapDatasource,
            static function () {
                throw new RuntimeException(
                    'FORBIDDEN_DEFAULT_DATASOURCE_ACCESS'
                );
            }
        );

        ConnectionManager::alias(
            $this->defaultTrapDatasource,
            'default'
        );
    }

    private function installIdentityConnection(
        array $identityRows,
        array $stampRows
    ): Connection {
        $this->mockDatasource =
            'phase3_http_mock_' . bin2hex(random_bytes(6));

        $identityStatement = $this->createMock(StatementInterface::class);
        $identityStatement
            ->method('fetchAll')
            ->with('assoc')
            ->willReturn($identityRows);

        $stampStatement = $this->createMock(StatementInterface::class);
        $stampStatement
            ->method('fetchAll')
            ->with('assoc')
            ->willReturn($stampRows);

        $connection = $this->createMock(Connection::class);

        $connection
            ->expects(self::exactly(2))
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                $identityStatement,
                $stampStatement
            );

        ConnectionManager::setConfig(
            $this->mockDatasource,
            static fn() => $connection
        );

        ConnectionManager::alias(
            $this->mockDatasource,
            'phase3_identity'
        );

        return $connection;
    }

    private function installFailingIdentityConnection(): Connection
    {
        $this->mockDatasource =
            'phase3_http_failure_' . bin2hex(random_bytes(6));

        $connection = $this->createMock(Connection::class);

        $connection
            ->expects(self::once())
            ->method('execute')
            ->willThrowException(
                new RuntimeException('SYNTHETIC_DATABASE_FAILURE')
            );

        ConnectionManager::setConfig(
            $this->mockDatasource,
            static fn() => $connection
        );

        ConnectionManager::alias(
            $this->mockDatasource,
            'phase3_identity'
        );

        return $connection;
    }

    private function identityRows(): array
    {
        return [[
            'system_identifier' => '7654321098765432100',
            'database_name' => 'mcs_phase3_test_synthetic01',
            'database_oid' => '12345',
            'server_address' => '127.0.0.1',
            'server_port' => '5432',
            'schema_name' => 'public',
            'schema_oid' => '2200',
        ]];
    }

    private function stampRows(): array
    {
        return [[
            'manifest_sha256' =>
                Phase3IdentityReadiness::SCHEMA_MANIFEST_SHA256,
            'schema_revision' => 'v28',
        ]];
    }

    public function testDisabledIdentityEndpointThroughFullHttpLifecycle(): void
    {
        $this->installDefaultTrap();

        $response = $this->runHttp();

        self::assertSame(503, $response->getStatusCode());

        self::assertStringContainsString(
            'application/json',
            $response->getHeaderLine('Content-Type')
        );

        self::assertSame(
            str_repeat('a', 32),
            $response->getHeaderLine('X-Request-ID')
        );

        $payload = json_decode((string)$response->getBody(), true);

        self::assertIsArray($payload);
        self::assertSame('NOT_READY', $payload['error'] ?? null);
    }

    public function testReadyIdentityEndpointThroughFullHttpLifecycle(): void
    {
        $this->enableIdentity();
        $this->installDefaultTrap();

        $this->installIdentityConnection(
            $this->identityRows(),
            $this->stampRows()
        );

        $response = $this->runHttp();

        self::assertSame(200, $response->getStatusCode());

        $payload = json_decode((string)$response->getBody(), true);

        self::assertIsArray($payload);
        self::assertSame('READY', $payload['status'] ?? null);
        self::assertSame(
            'mcs_phase3_test_synthetic01',
            $payload['database_name'] ?? null
        );
        self::assertSame('v28', $payload['schema_revision'] ?? null);

        $responseSignature =
            $response->getHeaderLine('X-Phase3-Response-Signature');

        self::assertMatchesRegularExpression(
            '/\A[a-f0-9]{64}\z/',
            $responseSignature
        );

        self::assertTrue(
            Phase3IdentityHmac::verifyResponse(
                $payload,
                $responseSignature,
                self::SECRET
            )
        );
    }

    public function testInvalidRequestSignatureIsRejectedBeforeDatasourceAccess(): void
    {
        $this->enableIdentity();
        $this->installDefaultTrap();

        $response = $this->runHttp(str_repeat('0', 64));

        self::assertSame(401, $response->getStatusCode());

        $payload = json_decode((string)$response->getBody(), true);

        self::assertIsArray($payload);
        self::assertSame('UNAUTHORIZED', $payload['error'] ?? null);
        self::assertSame(
            '',
            $response->getHeaderLine('X-Phase3-Response-Signature')
        );
    }

    public function testIdentityDatasourceFailureReturnsSignedNotReady(): void
    {
        $this->enableIdentity();
        $this->installDefaultTrap();
        $this->installFailingIdentityConnection();

        $response = $this->runHttp();

        self::assertSame(503, $response->getStatusCode());

        $payload = json_decode((string)$response->getBody(), true);

        self::assertIsArray($payload);
        self::assertSame('NOT_READY', $payload['status'] ?? null);
        self::assertSame('', $payload['database_name'] ?? null);
        self::assertSame('', $payload['system_identifier'] ?? null);

        $responseSignature =
            $response->getHeaderLine('X-Phase3-Response-Signature');

        self::assertMatchesRegularExpression(
            '/\A[a-f0-9]{64}\z/',
            $responseSignature
        );

        self::assertTrue(
            Phase3IdentityHmac::verifyResponse(
                $payload,
                $responseSignature,
                self::SECRET
            )
        );
    }
}
