<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\AI;

use App\Integration\AI\AiProviderException;
use App\Integration\AI\OpenAiProvider;
use Cake\Core\Configure;
use Cake\Http\TestSuite\HttpClientTrait;
use PHPUnit\Framework\TestCase;
use Cake\Http\Client;

final class OpenAiProviderTest extends TestCase
{
    use HttpClientTrait;

    private array $originalConfig = [];

    private const URL = 'https://api.openai.com/v1/chat/completions';

    protected function setUp(): void
    {
        parent::setUp();

        $keys = [
            'OpenAI.apiKey',
            'OpenAI.model',
            'AI.maxTokensPerMessage',
            'AI.requestTimeoutSeconds',
        ];

        foreach ($keys as $key) {
            $this->originalConfig[$key] = [
                'exists' => Configure::check($key),
                'value' => Configure::read($key),
            ];
        }

        Configure::write('OpenAI.apiKey', 'test-api-key');
        Configure::write('OpenAI.model', 'gpt-4o-mini');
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

    public function testReturnsContentAndTokenUsageForSuccessfulResponse(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                json_encode([
                    'choices' => [
                        ['message' => ['content' => 'Test response']],
                    ],
                    'usage' => ['total_tokens' => 25],
                ], JSON_THROW_ON_ERROR)
            )
        );

        $result = (new OpenAiProvider())->chat($this->messages());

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
                '{"choices":[],"usage":{"total_tokens":0}}'
            )
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    private function assertProviderOutcome(string $expectedOutcome): void
    {
        try {
            (new OpenAiProvider())->chat($this->messages());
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

    public function testReturnsNotStartedWhenApiKeyIsMissing(): void
    {
        Configure::delete('OpenAI.apiKey');

        $this->assertProviderOutcome(AiProviderException::NOT_STARTED);
    }

    public function testClassifiesHttp429WithCreditsErrorAsRejected(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                429,
                ['Content-Type: application/json'],
                '{"error":{"message":"Insufficient credits"}}'
            )
        );

        try {
            (new OpenAiProvider())->chat($this->messages());
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiProviderException::REJECTED, $exception->outcome);
            $this->assertSame(
                'OPENAI_INSUFFICIENT_CREDITS',
                $exception->getMessage()
            );
        }
    }

    public function testClassifiesHttp429WithoutCreditsErrorAsRejected(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                429,
                ['Content-Type: application/json'],
                '{"error":{"message":"Rate limit exceeded"}}'
            )
        );

        $this->assertProviderOutcome(AiProviderException::REJECTED);
    }

    public function testClassifiesMissingTokenUsageAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                '{"choices":[{"message":{"content":"Test response"}}]}'
            )
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }
    
    public function testClassifiesHttpTransportExceptionAsUnknown(): void
    {
        // Register a mock for a deliberately different URL.
        // This activates CakePHP's MockAdapter.
        // The provider request cannot match it, so MockAdapter throws
        // MissingResponseException without using the network adapter.
        $this->mockClientPost(
            'https://mock.invalid/unmatched',
            $this->newClientResponse(200, [], '{}')
        );

        try {
            (new OpenAiProvider())->chat($this->messages());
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

        $provider = new TestableOpenAiProvider();

        $client = $provider->exposedCreateHttpClient();

        $this->assertSame(45, $client->getConfig('timeout'));
    }

    public function testReturnsNotStartedWhenRequestTimeoutIsInvalid(): void
    {
        Configure::write('AI.requestTimeoutSeconds', 'invalid');

        try {
            (new OpenAiProvider())->chat($this->messages());

            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(
                AiProviderException::NOT_STARTED,
                $exception->outcome
            );
            $this->assertSame(
                'AI_REQUEST_TIMEOUT_INVALID',
                $exception->getMessage()
            );
        }
    }
}

final class TestableOpenAiProvider extends OpenAiProvider
{
    public function exposedCreateHttpClient(): Client
    {
        return $this->createHttpClient();
    }
}