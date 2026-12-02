<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Phase3IdentityController;
use Cake\Core\Configure;
use Cake\Http\Exception\MethodNotAllowedException;
use Cake\Http\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use App\Service\Phase3IdentityHmac;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use RuntimeException;
use App\Service\Phase3IdentityConfig;
use App\Service\Phase3IdentityEndpoint;

final class Phase3IdentityControllerTest extends TestCase
{
    private array $originalEnv = [];
    private array $originalServer = [];

    private const ENV_KEYS = [
        'PHASE3_IDENTITY_ENABLED',
        'PHASE3_IDENTITY_HMAC_SECRET',
        'PHASE3_IDENTITY_KEY_ID',
        'PHASE3_IDENTITY_ENVIRONMENT_ID',
        'PHASE3_IDENTITY_INSTANCE_ID',
        'DB_DATABASE',
        'PHASE3_IDENTITY_DB_DATABASE',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Configure::write('App.encoding', 'UTF-8');

        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = $_ENV[$key] ?? null;
            $this->originalServer[$key] = $_SERVER[$key] ?? null;
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    protected function tearDown(): void
    {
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

            $value = $this->originalEnv[$key]
                ?? $this->originalServer[$key];

            if ($value === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }

        parent::tearDown();
    }

    private function validSignedRequest(): array
    {
        $secret = str_repeat('a', 64);
        $timestamp = (string)time();

        $_ENV['PHASE3_IDENTITY_ENABLED'] = 'true';
        $_ENV['PHASE3_IDENTITY_HMAC_SECRET'] = $secret;
        $_ENV['PHASE3_IDENTITY_KEY_ID'] = 'test-key';
        $_ENV['PHASE3_IDENTITY_ENVIRONMENT_ID'] = 'synthetic-test';
        $_ENV['PHASE3_IDENTITY_INSTANCE_ID'] = 'instance-test';
        $_ENV['PHASE3_IDENTITY_DB_DATABASE']
            = 'mcs_phase3_test_controller';

        $fields = [
            'key_id' => 'test-key',
            'timestamp' => $timestamp,
            'environment_id' => 'synthetic-test',
            'instance_id' => 'instance-test',
            'challenge' => str_repeat('b', 64),
        ];

        return [
            'headers' => [
                'X-Phase3-Key-Id' => 'test-key',
                'X-Phase3-Timestamp' => $timestamp,
                'X-Phase3-Signature' =>
                    Phase3IdentityHmac::signRequest($fields, $secret),
            ],
            'body' => [
                'protocol_version' => 1,
                'environment_id' => 'synthetic-test',
                'instance_id' => 'instance-test',
                'challenge' => str_repeat('b', 64),
            ],
        ];
    }

    public function testIdentityDatasourceFailureReturnsNotReadyWithoutDefaultFallback(): void
    {
        $_ENV['PHASE3_IDENTITY_DB_DATABASE'] =
            'mcs_phase3_test_controller';

        $request = $this->validSignedRequest();

        $config = Phase3IdentityConfig::validate([
            'enabled' => ($_ENV['PHASE3_IDENTITY_ENABLED'] ?? '') === 'true',
            'secret' => $_ENV['PHASE3_IDENTITY_HMAC_SECRET'] ?? '',
            'key_id' => $_ENV['PHASE3_IDENTITY_KEY_ID'] ?? '',
            'environment_id' => $_ENV['PHASE3_IDENTITY_ENVIRONMENT_ID'] ?? '',
            'instance_id' => $_ENV['PHASE3_IDENTITY_INSTANCE_ID'] ?? '',
            'database_name' => $_ENV['PHASE3_IDENTITY_DB_DATABASE'] ?? '',
        ]);

        self::assertSame(
            'mcs_phase3_test_controller',
            $config['database_name']
            ,
        );

        $fetchCalls = 0;

        $endpointResult = Phase3IdentityEndpoint::handle(
            $config,
            [
                'key_id' => $request['headers']['X-Phase3-Key-Id'],
                'timestamp' => $request['headers']['X-Phase3-Timestamp'],
                'signature' => $request['headers']['X-Phase3-Signature'],
            ],
            $request['body'],
            time(),
            static function (string $query, array $parameters = []) use (&$fetchCalls): array {
                $fetchCalls++;

                throw new RuntimeException('synthetic readiness failure');
            }
        );

        self::assertSame(503, $endpointResult['http_status']);
        self::assertSame(1, $fetchCalls);
        self::assertNotNull($endpointResult['signature']);

        $identityConnection = $this->createMock(Connection::class);

        $identityConnection
            ->expects(self::once())
            ->method('execute')
            ->with(
                self::stringContains('pg_control_system'),
                []
            )
            ->willThrowException(
                new RuntimeException('synthetic identity connection failure')
            );

        $identitySource = 'phase3_identity_controller_mock';
        $defaultTrap = 'phase3_identity_default_trap';

        $aliases = ConnectionManager::aliases();
        $previousIdentityAlias = $aliases['phase3_identity'] ?? null;
        $previousDefaultAlias = $aliases['default'] ?? null;

        $defaultLoads = 0;

        ConnectionManager::setConfig(
            $identitySource,
            $identityConnection
        );

        ConnectionManager::setConfig(
            $defaultTrap,
            static function () use (&$defaultLoads): never {
                $defaultLoads++;
                throw new RuntimeException(
                    'Default datasource must not be accessed'
                );
            }
        );

        ConnectionManager::dropAlias('phase3_identity');
        ConnectionManager::alias($identitySource, 'phase3_identity');

        self::assertSame(
            $identityConnection,
            ConnectionManager::get('phase3_identity'),
            'phase3_identity must resolve to the registered mock connection.'
        );

        ConnectionManager::dropAlias('default');
        ConnectionManager::alias($defaultTrap, 'default');

        try {

            self::assertSame('true', $_ENV['PHASE3_IDENTITY_ENABLED'] ?? null);
            self::assertSame(
                str_repeat('a', 64),
                $_ENV['PHASE3_IDENTITY_HMAC_SECRET'] ?? null
            );
            self::assertSame('test-key', $_ENV['PHASE3_IDENTITY_KEY_ID'] ?? null);
            self::assertSame(
                'synthetic-test',
                $_ENV['PHASE3_IDENTITY_ENVIRONMENT_ID'] ?? null
            );
            self::assertSame(
                'instance-test',
                $_ENV['PHASE3_IDENTITY_INSTANCE_ID'] ?? null
            );
            self::assertSame(
                'mcs_phase3_test_controller',
                $_ENV['PHASE3_IDENTITY_DB_DATABASE'] ?? null
            );

            $readEnvironmentValue = new ReflectionMethod(
                Phase3IdentityController::class,
                'environmentValue'
            );

            $controllerConfig = [
                'enabled' => $readEnvironmentValue->invoke(
                    null,
                    'PHASE3_IDENTITY_ENABLED'
                ) === 'true',
                'secret' => $readEnvironmentValue->invoke(
                    null,
                    'PHASE3_IDENTITY_HMAC_SECRET'
                ),
                'key_id' => $readEnvironmentValue->invoke(
                    null,
                    'PHASE3_IDENTITY_KEY_ID'
                ),
                'environment_id' => $readEnvironmentValue->invoke(
                    null,
                    'PHASE3_IDENTITY_ENVIRONMENT_ID'
                ),
                'instance_id' => $readEnvironmentValue->invoke(
                    null,
                    'PHASE3_IDENTITY_INSTANCE_ID'
                ),
                'database_name' => $readEnvironmentValue->invoke(
                    null,
                    'PHASE3_IDENTITY_DB_DATABASE'
                ),
            ];

            self::assertSame(
                $config,
                Phase3IdentityConfig::validate($controllerConfig),
                'Controller environment reader must produce the same validated config.'
            );

            $controller = $this->invokeController(
                'POST',
                $request['headers'],
                $request['body']
            );

            self::assertSame(
                503,
                $controller->getResponse()->getStatusCode()
            );

            $response = $controller->getResponse();

            $responseSignature = $response->getHeaderLine(
                'X-Phase3-Response-Signature'
            );

            $responseBody = (string)$response->getBody();

            self::assertNotSame(
                '',
                $responseSignature,
                'Response signature is missing.'
                . "\nHTTP status: " . $response->getStatusCode()
                . "\nResponse headers: " . var_export($response->getHeaders(), true)
                . "\nResponse body: " . $responseBody
            );

            self::assertSame(
                0,
                $defaultLoads,
                'Controller must never load the default datasource.'
            );
        } finally {
            ConnectionManager::dropAlias('phase3_identity');
            ConnectionManager::dropAlias('default');

            if ($previousIdentityAlias !== null) {
                ConnectionManager::alias(
                    $previousIdentityAlias,
                    'phase3_identity'
                );
            }

            if ($previousDefaultAlias !== null) {
                ConnectionManager::alias(
                    $previousDefaultAlias,
                    'default'
                );
            }

            ConnectionManager::drop($identitySource);
            ConnectionManager::drop($defaultTrap);
        }
    }

    public function testMissingDedicatedDatabaseDoesNotFallbackToDefaultDatabase(): void
    {
        $_ENV['DB_DATABASE'] = 'mcs_phase3_test_controller';

        $request = $this->validSignedRequest();

        // Override AFTER validSignedRequest(), which sets a valid test database.
        $_ENV['PHASE3_IDENTITY_DB_DATABASE'] = '';

        $identityConnection = $this->createMock(Connection::class);

        $identityConnection
            ->expects(self::never())
            ->method('execute');

        $identitySource = 'phase3_identity_missing_database_mock';

        $previousAlias =
            ConnectionManager::aliases()['phase3_identity'] ?? null;

        ConnectionManager::setConfig(
            $identitySource,
            $identityConnection
        );

        ConnectionManager::dropAlias('phase3_identity');
        ConnectionManager::alias($identitySource, 'phase3_identity');

        try {
            $controller = $this->invokeController(
                'POST',
                $request['headers'],
                $request['body']
            );

            self::assertSame(
                503,
                $controller->getResponse()->getStatusCode()
            );
        } finally {
            ConnectionManager::dropAlias('phase3_identity');

            if ($previousAlias !== null) {
                ConnectionManager::alias(
                    $previousAlias,
                    'phase3_identity'
                );
            }

            ConnectionManager::drop($identitySource);
        }
    }

    private function invokeController(
        string $method = 'POST',
        array $headers = [],
        array $body = []
    ): Phase3IdentityController {
        $request = new ServerRequest([
            'environment' => ['REQUEST_METHOD' => $method],
            'params' => [
                'controller' => 'Phase3Identity',
                'action' => 'index',
            ],
        ]);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $request = $request->withParsedBody($body);

        self::assertSame(
            $body,
            $request->getData(),
            'Test request body must be available through getData().'
        );

        foreach ($headers as $name => $value) {
            self::assertSame(
                $value,
                $request->getHeaderLine($name),
                'Request header was not preserved: ' . $name
            );
        }

        self::assertSame(
            $body,
            $request->getData(),
            'Test request body must be available through getData().'
        );

        $controller = new Phase3IdentityController($request);

        $action = (new ReflectionMethod(
            $controller,
            'index'
        ))->getClosure($controller);

        $controller->invokeAction($action, []);

        return $controller;
    }

    public function testDisabledEndpointReturnsJson503WithoutDatabaseAccess(): void
    {
        $_ENV['PHASE3_IDENTITY_ENABLED'] = 'false';

        $controller = $this->invokeController();

        self::assertSame(
            503,
            $controller->getResponse()->getStatusCode()
        );

        self::assertStringContainsString(
            'application/json',
            $controller->getResponse()->getHeaderLine('Content-Type')
        );

        $payload = json_decode(
            (string)$controller->getResponse()->getBody(),
            true
        );

        self::assertIsArray($payload);
    }

    public function testInvalidHmacReturns401WithoutDatabaseAccess(): void
    {
        $_ENV['PHASE3_IDENTITY_ENABLED'] = 'true';
        $_ENV['PHASE3_IDENTITY_HMAC_SECRET'] = str_repeat('a', 64);
        $_ENV['PHASE3_IDENTITY_KEY_ID'] = 'test-key';
        $_ENV['PHASE3_IDENTITY_ENVIRONMENT_ID'] = 'synthetic-test';
        $_ENV['PHASE3_IDENTITY_INSTANCE_ID'] = 'instance-test';
        $_ENV['PHASE3_IDENTITY_DB_DATABASE'] = 'mcs_phase3_test_controller';
        
        $controller = $this->invokeController(
            'POST',
            [
                'X-Phase3-Key-Id' => 'test-key',
                'X-Phase3-Timestamp' => (string)time(),
                'X-Phase3-Signature' => str_repeat('0', 64),
            ],
            [
                'protocol_version' => 1,
                'environment_id' => 'synthetic-test',
                'instance_id' => 'instance-test',
                'challenge' => str_repeat('b', 64),
            ]
        );

        self::assertSame(
            401,
            $controller->getResponse()->getStatusCode()
        );
    }

    public function testGetMethodIsRejected(): void
    {
        $_ENV['PHASE3_IDENTITY_ENABLED'] = 'false';

        $this->expectException(MethodNotAllowedException::class);

        $this->invokeController('GET');
    }
}
