<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use Cake\Http\Client;
use Cake\Log\Log;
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
            $responseBody = $response->getStringBody();
            Log::error(sprintf(
                'OpenAI request failed with HTTP %s: %s',
                $response->getStatusCode(),
                $responseBody
            ));
            if ($response->getStatusCode() === 429 && str_contains($responseBody, 'credits')) {
                throw new RuntimeException(
                    'Tài khoản OpenAI đã hết credits. Vui lòng nạp thêm credits trong phần Billing của OpenAI Platform.'
                );
            }
            throw new RuntimeException(
                'Dịch vụ AI đang tạm thời không khả dụng. Vui lòng thử lại sau.'
            );
        }

        $body = $response->getJson();
        $content = $body["choices"][0]["message"]["content"] ?? "";
        if (!is_string($content) || trim($content) === '') {
            Log::error('OpenAI response did not contain assistant content.');
            throw new RuntimeException('Dịch vụ AI trả về phản hồi không hợp lệ. Vui lòng thử lại sau.');
        }
        $tokensUsed = $body["usage"]["total_tokens"] ?? 0;

        return ["content" => $content, "tokensUsed" => (int)$tokensUsed];
    }
}
