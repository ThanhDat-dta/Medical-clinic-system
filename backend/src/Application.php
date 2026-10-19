<?php
declare(strict_types=1);

namespace App;

use Cake\Core\Configure;
use Cake\Core\ContainerInterface;
use Cake\Error\Middleware\ErrorHandlerMiddleware;
use Cake\Http\BaseApplication;
use Cake\Http\MiddlewareQueue;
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
            $configuredOrigin = Configure::read('App.frontendUrl', 'http://localhost:5173');
            $requestOrigin = $request->getHeaderLine('Origin');
            $allowedOrigins = array_filter(array_unique([
                $configuredOrigin,
                'http://localhost:5173',
                'http://127.0.0.1:5173',
            ]));
            $origin = in_array($requestOrigin, $allowedOrigins, true) ? $requestOrigin : $configuredOrigin;

            if (strtoupper($request->getMethod()) === 'OPTIONS') {
                return (new \Cake\Http\Response())
                    ->withStatus(204)
                    ->withHeader('Access-Control-Allow-Origin', $origin)
                    ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                    ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization')
                    ->withHeader('Access-Control-Allow-Credentials', 'true');
            }

            $response = $handler->handle($request);

            return $response
                ->withHeader('Access-Control-Allow-Origin', $origin)
                ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization')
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
