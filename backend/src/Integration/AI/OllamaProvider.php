<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Log\Log;
use RuntimeException;
use Throwable;

final class OllamaProvider implements AiProviderInterface
{
    public function chat(array $messages): array
    {
        $baseUrl = rtrim((string)Configure::read('AI.ollamaBaseUrl', 'http://ollama:11434'), '/');
        $model = trim((string)Configure::read('AI.ollamaModel', 'qwen3:4b'));
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string)parse_url($baseUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
            || $model === '') {
            throw new RuntimeException('Cấu hình Ollama không hợp lệ. Kiểm tra OLLAMA_BASE_URL và OLLAMA_MODEL.');
        }

        $client = new Client([
            'timeout' => max(10, (int)Configure::read('AI.requestTimeoutSeconds', 120)),
        ]);

        try {
            $response = $client->post($baseUrl . '/api/chat', json_encode([
                'model' => $model,
                'messages' => $messages,
                'stream' => false,
                'options' => [
                    'temperature' => 0.4,
                    'num_predict' => max(1, (int)Configure::read('OpenAI.maxTokensPerMessage', 800)),
                ],
            ], JSON_THROW_ON_ERROR), [
                'type' => 'json',
                'headers' => ['Content-Type' => 'application/json'],
            ]);
        } catch (Throwable $exception) {
            Log::error('Ollama request failed: ' . $exception->getMessage());
            throw new RuntimeException(
                'Không thể kết nối Ollama. Kiểm tra Ollama đang chạy, model đã được tải và OLLAMA_BASE_URL đúng.',
                0,
                $exception
            );
        }

        if (!$response->isOk()) {
            Log::error(sprintf('Ollama returned HTTP %d.', $response->getStatusCode()));
            throw new RuntimeException(
                'Ollama không thể tạo câu trả lời. Kiểm tra tên model và log dịch vụ Ollama.'
            );
        }

        $body = $response->getJson();
        if (!is_array($body)) {
            Log::error('Ollama returned a non-JSON response.');
            throw new RuntimeException('Ollama trả về phản hồi không hợp lệ. Vui lòng thử lại.');
        }
        $content = $body['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            Log::error('Ollama response did not contain assistant content.');
            throw new RuntimeException('Ollama trả về phản hồi không hợp lệ. Vui lòng thử lại.');
        }

        return [
            'content' => trim($content),
            'tokensUsed' => (int)($body['prompt_eval_count'] ?? 0) + (int)($body['eval_count'] ?? 0),
        ];
    }
}
