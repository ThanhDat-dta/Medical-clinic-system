<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Log\Log;
use JsonException;
use Throwable;

class GeminiProvider implements AiProviderInterface
{
    private const API_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function validateConfiguration(): void
    {
        $apiKey = Configure::read('Gemini.apiKey');
        $model = trim((string)Configure::read('Gemini.model', ''));

        if (
            !is_string($apiKey)
            || trim($apiKey) === ''
            || $model === ''
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $model)
        ) {
            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'GEMINI_CONFIGURATION_INVALID'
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

    private function buildPayload(array $messages): array
    {
        $systemParts = [];
        $contents = [];

        foreach ($messages as $message) {
            if (
                !is_array($message)
                || !isset($message['role'], $message['content'])
                || !is_string($message['role'])
                || !is_string($message['content'])
                || trim($message['content']) === ''
            ) {
                throw new AiProviderException(
                    AiProviderException::NOT_STARTED,
                    'AI_REQUEST_PAYLOAD_INVALID'
                );
            }

            $role = $message['role'];
            $content = $message['content'];

            if ($role === 'system') {
                $systemParts[] = ['text' => $content];
                continue;
            }

            if (!in_array($role, ['user', 'assistant'], true)) {
                throw new AiProviderException(
                    AiProviderException::NOT_STARTED,
                    'AI_REQUEST_PAYLOAD_INVALID'
                );
            }

            $geminiRole = $role === 'assistant' ? 'model' : 'user';

            // Gộp các message liên tiếp cùng role để giữ cấu trúc hội thoại.
            $lastIndex = count($contents) - 1;

            if (
                $lastIndex >= 0
                && $contents[$lastIndex]['role'] === $geminiRole
            ) {
                $contents[$lastIndex]['parts'][0]['text'] .= "\n\n" . $content;
            } else {
                $contents[] = [
                    'role' => $geminiRole,
                    'parts' => [
                        ['text' => $content],
                    ],
                ];
            }
        }

        if (
            $contents === []
            || $contents[0]['role'] !== 'user'
        ) {
            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_REQUEST_PAYLOAD_INVALID'
            );
        }

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0.4,
                'maxOutputTokens' => $this->getMaxTokens(),
            ],
        ];

        if ($systemParts !== []) {
            $payload['systemInstruction'] = [
                'parts' => $systemParts,
            ];
        }

        return $payload;
    }

    public function chat(array $messages): array
    {
        $this->validateConfiguration();

        $apiKey = trim((string)Configure::read('Gemini.apiKey'));
        $model = trim((string)Configure::read('Gemini.model'));

        try {
            $payload = json_encode(
                $this->buildPayload($messages),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            );
        } catch (AiProviderException $exception) {
            throw $exception;
        } catch (JsonException $exception) {
            Log::error('Gemini request payload serialization failed.');

            throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_REQUEST_PAYLOAD_INVALID',
                $exception
            );
        }

        try {
            $client = $this->createHttpClient();

            $response = $client->post(
                self::API_BASE_URL . rawurlencode($model) . ':generateContent',
                $payload,
                [
                    'type' => 'json',
                    'headers' => [
                        'x-goog-api-key' => $apiKey,
                        'Content-Type' => 'application/json',
                    ],
                ]
            );
        } catch (Throwable $exception) {
            Log::error('Gemini request outcome is unknown.');

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_REQUEST_OUTCOME_UNKNOWN',
                $exception
            );
        }

        if (!$response->isOk()) {
            $statusCode = $response->getStatusCode();

            Log::error(sprintf(
                'Gemini request failed with HTTP %d.',
                $statusCode
            ));

            if ($statusCode === 408) {
                throw new AiProviderException(
                    AiProviderException::UNKNOWN,
                    'AI_REQUEST_OUTCOME_UNKNOWN'
                );
            }

            if ($statusCode === 429) {
                throw new AiProviderException(
                    AiProviderException::REJECTED,
                    'GEMINI_RATE_LIMIT_OR_QUOTA_EXCEEDED'
                );
            }

            if ($statusCode >= 400 && $statusCode < 500) {
                throw new AiProviderException(
                    AiProviderException::REJECTED,
                    'GEMINI_REQUEST_REJECTED'
                );
            }

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_REQUEST_OUTCOME_UNKNOWN'
            );
        }

        try {
            $body = json_decode(
                $response->getStringBody(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            Log::error('Gemini returned invalid JSON.');

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID',
                $exception
            );
        }

        if (!is_array($body)) {
            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID'
            );
        }

        $candidates = $body['candidates'] ?? [];
        $candidate = is_array($candidates) && isset($candidates[0]) && is_array($candidates[0])
            ? $candidates[0]
            : [];

        $promptFeedback = $body['promptFeedback'] ?? [];
        $blockReason = is_array($promptFeedback)
            ? ($promptFeedback['blockReason'] ?? null)
            : null;

        $finishReason = $candidate['finishReason'] ?? null;
        $contentData = $candidate['content'] ?? [];
        $parts = is_array($contentData)
            ? ($contentData['parts'] ?? null)
            : null;

        if (!is_array($parts)) {
            Log::error('Gemini response diagnostics: ' . json_encode([
                'reason' => 'candidate_parts_missing',
                'modelVersion' => $body['modelVersion'] ?? null,
                'candidateCount' => is_array($candidates) ? count($candidates) : 0,
                'promptBlockReason' => $blockReason,
                'finishReason' => $finishReason,
                'totalTokenCount' => $body['usageMetadata']['totalTokenCount'] ?? null,
                'promptTokenCount' => $body['usageMetadata']['promptTokenCount'] ?? null,
                'candidatesTokenCount' => $body['usageMetadata']['candidatesTokenCount'] ?? null,
                'thoughtsTokenCount' => $body['usageMetadata']['thoughtsTokenCount'] ?? null,
                'responseId' => $body['responseId'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID'
            );
        }

        $textParts = [];
        $partTypes = [];

        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }

            $partTypes[] = array_keys($part);

            if (isset($part['text']) && is_string($part['text'])) {
                $textParts[] = $part['text'];
            }
        }

        $content = trim(implode('', $textParts));

        if ($content === '') {
            Log::error('Gemini response diagnostics: ' . json_encode([
                'reason' => 'assistant_text_missing',
                'modelVersion' => $body['modelVersion'] ?? null,
                'candidateCount' => is_array($candidates) ? count($candidates) : 0,
                'promptBlockReason' => $blockReason,
                'finishReason' => $finishReason,
                'partsCount' => count($parts),
                'partTypes' => $partTypes,
                'totalTokenCount' => $body['usageMetadata']['totalTokenCount'] ?? null,
                'promptTokenCount' => $body['usageMetadata']['promptTokenCount'] ?? null,
                'candidatesTokenCount' => $body['usageMetadata']['candidatesTokenCount'] ?? null,
                'thoughtsTokenCount' => $body['usageMetadata']['thoughtsTokenCount'] ?? null,
                'responseId' => $body['responseId'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

            throw new AiProviderException(
                AiProviderException::UNKNOWN,
                'AI_RESPONSE_INVALID'
            );
        }

        $tokensUsed = $body['usageMetadata']['totalTokenCount'] ?? null;

        if (!is_int($tokensUsed) || $tokensUsed < 0) {
            Log::error('Gemini response did not contain valid token usage.');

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
}