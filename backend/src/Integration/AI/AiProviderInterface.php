<?php
declare(strict_types=1);

namespace App\Integration\AI;

/**
 * Interface generic cho AI provider. Hiện dùng OpenAI; nếu sau này đổi
 * sang provider khác chỉ cần implement lại interface này, không sửa
 * ChatService hay Controller.
 */
interface AiProviderInterface
{
    /**
     * @param array<int, array{role: string, content: string}> $messages Lịch sử hội thoại (bao gồm system prompt)
     * @return array{content: string, tokensUsed: int}
     */
    public function chat(array $messages): array;
}
