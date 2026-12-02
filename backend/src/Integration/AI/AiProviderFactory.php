<?php
declare(strict_types=1);

namespace App\Integration\AI;

use Cake\Core\Configure;

final class AiProviderFactory
{
    public static function create(): AiProviderInterface
    {
        return match (strtolower(trim((string)Configure::read('AI.provider', 'openai')))) {
            'openai' => new OpenAiProvider(),
            'ollama' => new OllamaProvider(),
            'gemini' => new GeminiProvider(),
            default => throw new AiProviderException(
                AiProviderException::NOT_STARTED,
                'AI_PROVIDER_INVALID'
            ),
        };
    }
}
