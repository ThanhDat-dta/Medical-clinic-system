<?php
declare(strict_types=1);

namespace App\Error\Renderer;

use Cake\Error\Renderer\WebExceptionRenderer;
use Cake\Http\Exception\HttpException;
use Cake\Http\Response;
use Psr\Http\Message\ResponseInterface;
use JsonException;

class ApiExceptionRenderer extends WebExceptionRenderer
{
    /**
     * @throws JsonException
     */
    public function render(): ResponseInterface
    {
        $status = $this->getHttpCode($this->error);
        $message = $this->error instanceof HttpException
            ? $this->error->getMessage()
            : 'An internal server error occurred.';
        $body = [
            'error' => $message,
            'request_id' => $this->request?->getAttribute('request_id'),
        ];
        $response = $this->controller->getResponse()
            ->withStatus($status)
            ->withType('application/json');

        if ($this->error instanceof HttpException) {
            foreach ($this->error->getHeaders() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response->withStringBody(json_encode(
            $body,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ));
    }
}
