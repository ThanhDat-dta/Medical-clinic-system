<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Phase3IdentityController;
use Cake\Core\Configure;
use Cake\Http\Exception\MethodNotAllowedException;
use Cake\Http\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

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
            'headers' => $headers,
            'post' => $body,
        ]);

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
        $_ENV['DB_DATABASE'] = 'mcs_phase3_test_controller';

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
