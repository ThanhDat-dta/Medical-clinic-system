<?php
declare(strict_types=1);

namespace App;

use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\Error\Middleware\ErrorHandlerMiddleware;
use Cake\Http\BaseApplication;
use Cake\Http\MiddlewareQueue;
use App\Middleware\RequestIdMiddleware;
use Cake\Routing\Middleware\AssetMiddleware;
use Cake\Routing\Middleware\RoutingMiddleware;
use Cake\Routing\RouteBuilder;
use Cake\Http\Middleware\BodyParserMiddleware;

class Application extends BaseApplication
{
    public function bootstrap(): void
    {
        parent::bootstrap();

        if (PHP_SAPI !== "cli") {
            \Cake\Cache\Cache::disable();
        }
    }

    public function middleware(MiddlewareQueue $middlewareQueue): MiddlewareQueue
    {
        $middlewareQueue
            ->add(new RequestIdMiddleware())
            ->add($this->corsMiddleware())
            ->add(new BodyParserMiddleware())
            ->add(new ErrorHandlerMiddleware(Configure::read("Error", [])))
            ->add(new AssetMiddleware())
            ->add(new RoutingMiddleware($this));

        return $middlewareQueue;
    }

    private function corsMiddleware(): \Closure
    {
        return function ($request, $handler) {
            $configuredOrigin = (string)Configure::read('App.frontendUrl', '');
            $requestOrigin = $request->getHeaderLine('Origin');
            $configuredOrigins = array_filter(array_map(
                'trim',
                explode(',', (string)Configure::read('App.corsAllowedOrigins', ''))
            ));
            $allowedOrigins = array_values(array_unique(array_filter([$configuredOrigin, ...$configuredOrigins])));
            if (Configure::read('debug')) {
                $allowedOrigins = array_values(array_unique([
                    ...$allowedOrigins,
                    'http://localhost:5173',
                    'http://127.0.0.1:5173',
                ]));
            }
            $originAllowed = $requestOrigin !== '' && in_array($requestOrigin, $allowedOrigins, true);

            if (strtoupper($request->getMethod()) === 'OPTIONS') {
                $response = (new \Cake\Http\Response())->withStatus($originAllowed ? 204 : 403);
                if (!$originAllowed) {
                    return $response;
                }

                return $response
                    ->withHeader('Access-Control-Allow-Origin', $requestOrigin)
                    ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                    ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, Idempotency-Key, X-Request-ID')
                    ->withHeader('Access-Control-Expose-Headers', 'X-Request-ID')
                    ->withHeader('Access-Control-Allow-Credentials', 'true');
            }

            $response = $handler->handle($request);
            if (!$originAllowed) {
                return $response;
            }

            return $response
                ->withHeader('Access-Control-Allow-Origin', $requestOrigin)
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization, Idempotency-Key, X-Request-ID')
                ->withHeader('Access-Control-Expose-Headers', 'X-Request-ID')
                ->withHeader('Access-Control-Allow-Credentials', 'true');
        };
    }

    public function services(ContainerInterface $container): void
    {
    }

    public function routes(RouteBuilder $routes): void
    {
        $routes->scope('/', function (RouteBuilder $builder): void {
            $loadRoutes = require CONFIG . 'routes.php';
            $loadRoutes($builder);
        });

        parent::routes($routes);
    }
}
