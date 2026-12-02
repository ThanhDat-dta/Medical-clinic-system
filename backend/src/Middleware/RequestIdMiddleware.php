<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class RequestIdMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestId = $request->getHeaderLine('X-Request-ID');
        if (!preg_match('/^[a-f0-9-]{16,64}$/iD', $requestId)) {
            $requestId = bin2hex(random_bytes(16));
        }

        return $handler
            ->handle($request->withAttribute('request_id', $requestId))
            ->withHeader('X-Request-ID', $requestId);
    }
}
