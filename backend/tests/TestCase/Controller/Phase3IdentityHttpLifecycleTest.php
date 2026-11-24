<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Application;
use Cake\Core\Configure;
use Cake\Http\Server;
use Cake\Http\ServerRequest;
use PHPUnit\Framework\TestCase;

final class Phase3IdentityHttpLifecycleTest extends TestCase
{
    private array $originalEnv = [];
    private array $originalServer = [];
    private string $configDir = '';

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

        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = $_ENV[$key] ?? null;
            $this->originalServer[$key] = $_SERVER[$key] ?? null;

            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }

        $_ENV['PHASE3_IDENTITY_ENABLED'] = 'false';
        $_SERVER['PHASE3_IDENTITY_ENABLED'] = 'false';
        putenv('PHASE3_IDENTITY_ENABLED=false');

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

    public function testDisabledIdentityEndpointThroughFullHttpLifecycle(): void
    {
        $request = new ServerRequest([
            'url' => '/internal/phase3-identity',
            'environment' => [
                'REQUEST_METHOD' => 'POST',
                'REQUEST_URI' => '/internal/phase3-identity',
                'SERVER_NAME' => 'localhost',
                'HTTP_HOST' => 'localhost',
            ],
            'input' => '{}',
        ]);

        $request = $request
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withHeader('X-Request-ID', str_repeat('a', 32));

        $server = new Server(new Application($this->configDir));
        $response = $server->run($request);

        self::assertSame(503, $response->getStatusCode());

        self::assertStringContainsString(
            'application/json',
            $response->getHeaderLine('Content-Type')
        );

        self::assertSame(
            str_repeat('a', 32),
            $response->getHeaderLine('X-Request-ID')
        );

        $payload = json_decode(
            (string)$response->getBody(),
            true
        );

        self::assertIsArray($payload);
        self::assertSame('NOT_READY', $payload['error'] ?? null);
    }
}
