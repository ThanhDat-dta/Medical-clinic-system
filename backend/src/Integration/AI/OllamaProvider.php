<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Log\Log;
use JsonException;
use App\Integration\AI\AiProviderException;
use Throwable;

class OllamaProvider implements AiProviderInterface
{

    public function validateConfiguration(): void
    {
        $baseUrl = rtrim(
            (string)Configure::read('AI.ollamaBaseUrl', 'http://ollama:11434'),
            '/'
        );

        $model = trim((string)Configure::read('AI.ollamaModel', 'qwen3:4b'));

        if (
            !filter_var($baseUrl, FILTER_VALIDATE_URL)
            || !in_array(
                strtolower((string)parse_url($baseUrl, PHP_URL_SCHEME)),
                ['http', 'https'],
                true
            )
            || $model === ''
        ) {
            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'OLLAMA_CONFIGURATION_INVALID'
            );
        }
        $this->getMaxTokens();
        $this->getRequestTimeout();
    }

    private function getMaxTokens(): int
    {
        $maxTokens = filter_var(
            Configure::read('AI.maxTokensPerMessage', 800),
            FILTER_VALIDATE_INT
        );

        if ($maxTokens === false || $maxTokens < 1 || $maxTokens > 2000) {
            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_OUTPUT_TOKEN_LIMIT_INVALID'
            );
        }

        return $maxTokens;
    }

    public function chat(array $messages): array
    {
        $this->validateConfiguration();

        $baseUrl = rtrim(
            (string)Configure::read('AI.ollamaBaseUrl', 'http://ollama:11434'),
            '/'
        );

        $model = trim((string)Configure::read('AI.ollamaModel', 'qwen3:4b'));

        try {
            $payload = json_encode([
                'model' => $model,
                'messages' => $messages,
                'stream' => false,
                'options' => [
                    'temperature' => 0.4,
                    'num_predict' => $this->getMaxTokens(),
                ],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            Log::error('Ollama request payload serialization failed.');

            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_REQUEST_PAYLOAD_INVALID',
                $exception
            );
        }

        try {
            $client = $this->createHttpClient();

            $response = $client->post(
                $baseUrl . '/api/chat',
                $payload,
                [
                    'type' => 'json',
                    'headers' => ['Content-Type' => 'application/json'],
                ]
            );
        } catch (Throwable $exception) {
            Log::error('Ollama request outcome is unknown: ' . $exception->getMessage());

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_REQUEST_OUTCOME_UNKNOWN',
                $exception
            );
        }

        if (!$response->isOk()) {
            $statusCode = $response->getStatusCode();

            Log::error(sprintf('Ollama returned HTTP %d.', $statusCode));

            if ($statusCode === 408) {
                throw new AiProviderException(
                    AiProviderException::UNKNOWN,
                    'AI_REQUEST_OUTCOME_UNKNOWN'
                );
            }

            if ($statusCode >= 400 && $statusCode < 500) {
                throw new AiProviderException(
                    AiProviderException::REJECTED,
                    'OLLAMA_REQUEST_REJECTED'
                );
            }

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_REQUEST_OUTCOME_UNKNOWN'
            );
        }

        $body = $response->getJson();
        if (!is_array($body)) {
            Log::error('Ollama returned a non-JSON response.');
            throw new AiProviderException(
    AiProviderException::UNKNOWN,
    'AI_RESPONSE_INVALID'
);
        }
        $content = $body['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            Log::error('Ollama response did not contain assistant content.');
            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID'
            );
        }

        $promptTokens = $body['prompt_eval_count'] ?? null;
        $completionTokens = $body['eval_count'] ?? null;

        if (
            !is_int($promptTokens)
            || $promptTokens < 0
            || !is_int($completionTokens)
            || $completionTokens < 0
        ) {
            Log::error('Ollama response did not contain valid token usage.');
            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_USAGE_UNKNOWN'
            );
        }

        if ($promptTokens > PHP_INT_MAX - $completionTokens) {
            Log::error('Ollama token usage exceeds the supported integer range.');

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_USAGE_UNKNOWN'
            );
        }

        return [
            'content' => trim($content),
            'tokensUsed' => $promptTokens + $completionTokens,
        ];
    }
    private function getRequestTimeout(): int
    {
        $timeout = filter_var(
            Configure::read('AI.requestTimeoutSeconds', 120),
            FILTER_VALIDATE_INT
        );

        if ($timeout === false) {
            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_REQUEST_TIMEOUT_INVALID'
            );
        }

        return max(10, $timeout);
    }
    protected function createHttpClient(): Client
    {
        return new Client([
            'timeout' => $this->getRequestTimeout(),
        ]);
    }
}