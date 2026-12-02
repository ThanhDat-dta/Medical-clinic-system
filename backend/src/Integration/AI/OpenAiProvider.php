<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Log\Log;
use JsonException;
use Throwable;
/**
 * OpenAiProvider - gọi OpenAI Chat Completions API.
 * API key và model KHÔNG hard-code, đọc từ Configure (nguồn: .env OPENAI_API_KEY /
 * OPENAI_MODEL). Nếu key rỗng, ném RuntimeException rõ ràng thay vì gọi API lỗi.
 */
class OpenAiProvider implements AiProviderInterface
{
    public function validateConfiguration(): void
    {
        $apiKey = Configure::read('OpenAI.apiKey');
        $model = trim((string)Configure::read('OpenAI.model', 'gpt-4o-mini'));

        if (!is_string($apiKey) || trim($apiKey) === '' || $model === '') {
            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'OPENAI_CONFIGURATION_INVALID'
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

    public function chat(array $messages): array
    {
        $this->validateConfiguration();

        $apiKey = Configure::read('OpenAI.apiKey');
        $model = Configure::read('OpenAI.model', 'gpt-4o-mini');
        $maxTokens = $this->getMaxTokens();

        try {
            $payload = json_encode([
                'model' => $model,
                'messages' => $messages,
                'max_tokens' => $maxTokens,
                'temperature' => 0.4,
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            Log::error('OpenAI request payload serialization failed.');

            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_REQUEST_PAYLOAD_INVALID',
                $exception
            );
        }

        $http = $this->createHttpClient();

        try {
            $response = $http->post(
                'https://api.openai.com/v1/chat/completions',
                $payload,
                [
                    'type' => 'json',
                    'headers' => [
                        'Authorization' => "Bearer {$apiKey}",
                        'Content-Type' => 'application/json',
                    ],
                ]
            );
        } catch (Throwable $exception) {
            Log::error('OpenAI request outcome is unknown: ' . $exception->getMessage());

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_REQUEST_OUTCOME_UNKNOWN',
                $exception
            );
        }

        if (!$response->isOk()) {
            $statusCode = $response->getStatusCode();
            $responseBody = $response->getStringBody();

            Log::error(sprintf(
                'OpenAI request failed with HTTP %s.',
                $statusCode
            ));

            if ($statusCode === 408) {
                throw new AiProviderException(
                    AiProviderException::UNKNOWN,
                    'AI_REQUEST_OUTCOME_UNKNOWN'
                );
            }

            if ($statusCode >= 400 && $statusCode < 500) {
                if ($statusCode === 429 && str_contains($responseBody, 'credits')) {
                    throw new AiProviderException(
                        AiProviderException::REJECTED,
                        'OPENAI_INSUFFICIENT_CREDITS'
                    );
                }

                throw new AiProviderException(
                    AiProviderException::REJECTED,
                    'OPENAI_REQUEST_REJECTED'
                );
            }

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_REQUEST_OUTCOME_UNKNOWN'
            );
        }

        $body = $response->getJson();

        if (!is_array($body)) {
            Log::error('OpenAI response was not a valid JSON object.');
            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID'
            );
        }

        $content = $body['choices'][0]['message']['content'] ?? '';
        if (!is_string($content) || trim($content) === '') {
            Log::error('OpenAI response did not contain assistant content.');
            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID'
            );
        }
        $tokensUsed = $body['usage']['total_tokens'] ?? null;

        if (!is_int($tokensUsed) || $tokensUsed < 0) {
            Log::error('OpenAI response did not contain valid token usage.');
            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_USAGE_UNKNOWN'
            );
        }

        return [
            'content' => $content,
            'tokensUsed' => $tokensUsed,
        ];
    }

    protected function createHttpClient(): Client
    {
        return new Client([
            'timeout' => $this->getRequestTimeout(),
        ]);
    }
}