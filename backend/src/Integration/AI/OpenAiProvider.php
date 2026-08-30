<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use Cake\Http\Client;
use RuntimeException;

/**
 * OpenAiProvider - gọi OpenAI Chat Completions API.
 * API key và model KHÔNG hard-code, đọc từ Configure (nguồn: .env OPENAI_API_KEY /
 * OPENAI_MODEL). Nếu key rỗng, ném RuntimeException rõ ràng thay vì gọi API lỗi.
 */
class OpenAiProvider implements AiProviderInterface
{
    public function chat(array $messages): array
    {
        $apiKey = Configure::read("OpenAI.apiKey");
        if (empty($apiKey)) {
            throw new RuntimeException(
                "Chưa cấu hình OPENAI_API_KEY. Vui lòng thêm API key vào file .env (không commit lên GitHub)."
            );
        }

        $model = Configure::read("OpenAI.model", "gpt-4o-mini");
        $maxTokens = Configure::read("OpenAI.maxTokensPerMessage", 800);

        $http = new Client();
        $response = $http->post("https://api.openai.com/v1/chat/completions", json_encode([
            "model" => $model,
            "messages" => $messages,
            "max_tokens" => $maxTokens,
            "temperature" => 0.4,
        ]), [
            "type" => "json",
            "headers" => [
                "Authorization" => "Bearer {$apiKey}",
                "Content-Type" => "application/json",
            ],
        ]);

        if (!$response->isOk()) {
            throw new RuntimeException("Lỗi gọi OpenAI API: " . $response->getStringBody());
        }

        $body = $response->getJson();
        $content = $body["choices"][0]["message"]["content"] ?? "";
        $tokensUsed = $body["usage"]["total_tokens"] ?? 0;

        return ["content" => $content, "tokensUsed" => (int)$tokensUsed];
    }
}
