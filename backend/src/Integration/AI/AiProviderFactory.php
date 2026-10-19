<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;
use RuntimeException;

final class AiProviderFactory
{
    public static function create(): AiProviderInterface
    {
        return match (strtolower((string)Configure::read('AI.provider', 'openai'))) {
            'openai' => new OpenAiProvider(),
            'ollama' => new OllamaProvider(),
            default => throw new RuntimeException(
                'AI_PROVIDER không hợp lệ. Giá trị được hỗ trợ: openai hoặc ollama.'
            ),
        };
    }
}
