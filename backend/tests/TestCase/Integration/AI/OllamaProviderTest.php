<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\AI;

use App\Integration\AI\AiProviderException;
use App\Integration\AI\OllamaProvider;
use Cake\Core\Configure;
use Cake\Http\TestSuite\HttpClientTrait;
use PHPUnit\Framework\TestCase;
use Cake\Http\Client;

final class OllamaProviderTest extends TestCase
{
    use HttpClientTrait;

    private array $originalConfig = [];

    private const URL = 'http://ollama:11434/api/chat';

    protected function setUp(): void
    {
        parent::setUp();

        $keys = [
            'AI.ollamaBaseUrl',
            'AI.ollamaModel',
            'AI.maxTokensPerMessage',
            'AI.requestTimeoutSeconds',
        ];

        foreach ($keys as $key) {
            $this->originalConfig[$key] = [
                'exists' => Configure::check($key),
                'value' => Configure::read($key),
            ];
        }

        Configure::write('AI.ollamaBaseUrl', 'http://ollama:11434');
        Configure::write('AI.ollamaModel', 'qwen3:4b');
        Configure::write('AI.maxTokensPerMessage', 800);
        Configure::write('AI.requestTimeoutSeconds', 120);
    }

    protected function tearDown(): void
    {
        foreach ($this->originalConfig as $key => $item) {
            if ($item['exists']) {
                Configure::write($key, $item['value']);
            } else {
                Configure::delete($key);
            }
        }

        parent::tearDown();
    }

    public function testReturnsContentAndCombinedTokenUsageForSuccessfulResponse(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                json_encode([
                    'message' => ['content' => 'Test response'],
                    'prompt_eval_count' => 10,
                    'eval_count' => 15,
                ], JSON_THROW_ON_ERROR)
            )
        );

        $result = (new OllamaProvider())->chat($this->messages());

        $this->assertSame('Test response', $result['content']);
        $this->assertSame(25, $result['tokensUsed']);
    }

    public function testClassifiesHttp400AsRejected(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(400, [], '{"error":"invalid request"}')
        );

        $this->assertProviderOutcome(AiProviderException::REJECTED);
    }

    public function testClassifiesHttp408AsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(408, [], '{"error":"timeout"}')
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesHttp500AsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(500, [], '{"error":"server error"}')
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesInvalidResponseAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                '{"message":{"content":""},"prompt_eval_count":0,"eval_count":0}'
            )
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    private function assertProviderOutcome(string $expectedOutcome): void
    {
        try {
            (new OllamaProvider())->chat($this->messages());
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame($expectedOutcome, $exception->outcome);
        }
    }

    private function messages(): array
    {
        return [
            ['role' => 'user', 'content' => 'Hello'],
        ];
    }

    public function testReturnsNotStartedWhenModelIsMissing(): void
    {
        Configure::write('AI.ollamaModel', '');

        $this->assertProviderOutcome(AiProviderException::NOT_STARTED);
    }

    public function testReturnsNotStartedWhenBaseUrlIsInvalid(): void
    {
        Configure::write('AI.ollamaBaseUrl', 'not-a-valid-url');

        $this->assertProviderOutcome(AiProviderException::NOT_STARTED);
    }

    public function testClassifiesMissingPromptTokenCountAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                '{"message":{"content":"Test response"},"eval_count":15}'
            )
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesMissingEvaluationTokenCountAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                '{"message":{"content":"Test response"},"prompt_eval_count":10}'
            )
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesHttpTransportExceptionAsUnknown(): void
    {
        // Activate MockAdapter with a deliberately unmatched URL.
        // No real network request should be made.
        $this->mockClientPost(
            'http://mock.invalid/unmatched',
            $this->newClientResponse(200, [], '{}')
        );

        try {
            (new OllamaProvider())->chat($this->messages());
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiProviderException::UNKNOWN, $exception->outcome);
            $this->assertSame('AI_REQUEST_OUTCOME_UNKNOWN', $exception->getMessage());
            $this->assertInstanceOf(
                \Cake\Http\Client\Exception\MissingResponseException::class,
                $exception->getPrevious()
            );
        }
    }
    public function testPassesConfiguredTimeoutToHttpClient(): void
    {
        Configure::write('AI.requestTimeoutSeconds', 45);

        $provider = new TestableOllamaProvider();

        $client = $provider->exposedCreateHttpClient();

        $this->assertSame(45, $client->getConfig('timeout'));
    }

    public function testReturnsNotStartedWhenRequestTimeoutIsInvalid(): void
    {
        Configure::write('AI.requestTimeoutSeconds', 'invalid');

        try {
            (new OllamaProvider())->chat($this->messages());

            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiProviderException::NOT_STARTED, $exception->outcome);
            $this->assertSame('AI_REQUEST_TIMEOUT_INVALID', $exception->getMessage());
        }
    }
}

final class TestableOllamaProvider extends OllamaProvider
{
    public function exposedCreateHttpClient(): Client
    {
        return $this->createHttpClient();
    }
}