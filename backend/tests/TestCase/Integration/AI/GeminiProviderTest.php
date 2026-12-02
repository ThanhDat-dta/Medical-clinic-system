<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\AI;

use App\Integration\AI\AiProviderException;
use App\Integration\AI\GeminiProvider;
use Cake\Core\Configure;
use Cake\Http\TestSuite\HttpClientTrait;
use PHPUnit\Framework\TestCase;
use Cake\Http\Client;

final class GeminiProviderTest extends TestCase
{
    use HttpClientTrait;

    private array $originalConfig = [];

    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-test:generateContent';

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'Gemini.apiKey',
            'Gemini.model',
            'AI.maxTokensPerMessage',
            'AI.requestTimeoutSeconds',
        ] as $key) {
            $this->originalConfig[$key] = [
                'exists' => Configure::check($key),
                'value' => Configure::read($key),
            ];
        }

        Configure::write('Gemini.apiKey', 'test-gemini-key');
        Configure::write('Gemini.model', 'gemini-test');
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

    public function testRejectsConversationStartingWithAssistantBeforeHttpRequest(): void
    {
        $messages = [
            ['role' => 'assistant', 'content' => 'Previous assistant response'],
            ['role' => 'user', 'content' => 'Hello'],
        ];

        try {
            (new GeminiProvider())->chat($messages);
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(
                AiProviderException::NOT_STARTED,
                $exception->outcome
            );
            $this->assertSame(
                'AI_REQUEST_PAYLOAD_INVALID',
                $exception->getMessage()
            );
        }
    }

    public function testReturnsContentAndTokenUsage(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->jsonResponse([
                'candidates' => [[
                    'content' => [
                        'parts' => [
                            ['text' => 'Gemini '],
                            ['text' => 'response'],
                        ],
                    ],
                ]],
                'usageMetadata' => ['totalTokenCount' => 25],
            ])
        );

        $result = (new GeminiProvider())->chat($this->messages());

        $this->assertSame('Gemini response', $result['content']);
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

    public function testClassifiesHttp429AsRejected(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(429, [], '{"error":"quota exceeded"}')
        );

        try {
            (new GeminiProvider())->chat($this->messages());
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiProviderException::REJECTED, $exception->outcome);
            $this->assertSame(
                'GEMINI_RATE_LIMIT_OR_QUOTA_EXCEEDED',
                $exception->getMessage()
            );
        }
    }

    public function testClassifiesHttp500AsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(500, [], '{"error":"server error"}')
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesInvalidJsonAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(200, [], '{invalid-json')
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesMissingCandidateAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->jsonResponse([
                'candidates' => [],
                'usageMetadata' => ['totalTokenCount' => 10],
            ])
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesMissingTextAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->jsonResponse([
                'candidates' => [[
                    'content' => ['parts' => []],
                ]],
                'usageMetadata' => ['totalTokenCount' => 10],
            ])
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testClassifiesMissingTokenUsageAsUnknown(): void
    {
        $this->mockClientPost(
            self::URL,
            $this->jsonResponse([
                'candidates' => [[
                    'content' => [
                        'parts' => [['text' => 'Response']],
                    ],
                ]],
            ])
        );

        $this->assertProviderOutcome(AiProviderException::UNKNOWN);
    }

    public function testReturnsNotStartedWhenApiKeyIsMissing(): void
    {
        Configure::delete('Gemini.apiKey');

        $this->assertProviderOutcome(AiProviderException::NOT_STARTED);
    }

    public function testReturnsNotStartedWhenModelIsMissing(): void
    {
        Configure::write('Gemini.model', '');

        $this->assertProviderOutcome(AiProviderException::NOT_STARTED);
    }

    public function testReturnsNotStartedWhenTokenLimitIsInvalid(): void
    {
        Configure::write('AI.maxTokensPerMessage', 2001);

        $this->assertProviderOutcome(AiProviderException::NOT_STARTED);
    }

    public function testClassifiesTransportExceptionAsUnknown(): void
    {
        $this->mockClientPost(
            'https://mock.invalid/unmatched',
            $this->newClientResponse(200, [], '{}')
        );

        try {
            (new GeminiProvider())->chat($this->messages());
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiProviderException::UNKNOWN, $exception->outcome);
            $this->assertSame(
                'AI_REQUEST_OUTCOME_UNKNOWN',
                $exception->getMessage()
            );
            $this->assertInstanceOf(
                \Cake\Http\Client\Exception\MissingResponseException::class,
                $exception->getPrevious()
            );
        }
    }

    private function assertProviderOutcome(string $expectedOutcome): void
    {
        try {
            (new GeminiProvider())->chat($this->messages());
            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame($expectedOutcome, $exception->outcome);
        }
    }

    private function messages(): array
    {
        return [
            ['role' => 'system', 'content' => 'System instruction'],
            ['role' => 'user', 'content' => 'Hello'],
        ];
    }

    private function jsonResponse(array $body)
    {
        return $this->newClientResponse(
            200,
            ['Content-Type: application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }
    public function testPassesConfiguredTimeoutToHttpClient(): void
    {
        Configure::write('AI.requestTimeoutSeconds', 45);

        $provider = new TestableGeminiProvider();

        $client = $provider->exposedCreateHttpClient();

        $this->assertSame(45, $client->getConfig('timeout'));
    }

    public function testReturnsNotStartedWhenRequestTimeoutIsInvalid(): void
    {
        Configure::write('AI.requestTimeoutSeconds', 'invalid');

        try {
            (new GeminiProvider())->chat($this->messages());

            self::fail('Expected AiProviderException was not thrown.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiProviderException::NOT_STARTED, $exception->outcome);
            $this->assertSame('AI_REQUEST_TIMEOUT_INVALID', $exception->getMessage());
        }
    }
}

final class TestableGeminiProvider extends GeminiProvider
{
    public function exposedCreateHttpClient(): Client
    {
        return $this->createHttpClient();
    }
}