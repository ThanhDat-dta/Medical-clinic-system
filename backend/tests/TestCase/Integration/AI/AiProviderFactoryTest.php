<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\AI;

use App\Integration\AI\AiProviderException;
use App\Integration\AI\AiProviderFactory;
use App\Integration\AI\AiProviderInterface;
use App\Integration\AI\GeminiProvider;
use App\Integration\AI\OllamaProvider;
use App\Integration\AI\OpenAiProvider;
use Cake\Core\Configure;
use PHPUnit\Framework\TestCase;

final class AiProviderFactoryTest extends TestCase
{
    private bool $originalProviderExists = false;
    private mixed $originalProvider = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalProviderExists = Configure::check('AI.provider');
        $this->originalProvider = Configure::read('AI.provider');
    }

    protected function tearDown(): void
    {
        if ($this->originalProviderExists) {
            Configure::write('AI.provider', $this->originalProvider);
        } else {
            Configure::delete('AI.provider');
        }

        parent::tearDown();
    }

    public function testCreatesOpenAiProvider(): void
    {
        Configure::write('AI.provider', 'openai');

        $provider = AiProviderFactory::create();

        $this->assertInstanceOf(AiProviderInterface::class, $provider);
        $this->assertInstanceOf(OpenAiProvider::class, $provider);
    }

    public function testCreatesOllamaProvider(): void
    {
        Configure::write('AI.provider', 'ollama');

        $provider = AiProviderFactory::create();

        $this->assertInstanceOf(AiProviderInterface::class, $provider);
        $this->assertInstanceOf(OllamaProvider::class, $provider);
    }

    public function testCreatesGeminiProvider(): void
    {
        Configure::write('AI.provider', 'gemini');

        $provider = AiProviderFactory::create();

        $this->assertInstanceOf(AiProviderInterface::class, $provider);
        $this->assertInstanceOf(GeminiProvider::class, $provider);
    }

    public function testProviderSelectionIsCaseInsensitiveAndTrimmed(): void
    {
        Configure::write('AI.provider', ' Gemini ');

        $provider = AiProviderFactory::create();

        $this->assertInstanceOf(GeminiProvider::class, $provider);
    }

    public function testRejectsUnsupportedProvider(): void
    {
        Configure::write('AI.provider', 'unsupported');

        try {
            AiProviderFactory::create();
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(
                AiProviderException::NOT_STARTED,
                $exception->outcome
            );
            $this->assertSame(
                'AI_PROVIDER_INVALID',
                $exception->getMessage()
            );
        }
    }
}