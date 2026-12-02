<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ChatAiService;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

class ChatAiServiceIdempotencyTest extends TestCase
{
    private const REQUEST_HASH = 'a1b2c3d4';
    private const OTHER_HASH = 'e5f6a7b8';
    private const CONVERSATION_ID = 42;

    private const EXPECTED_DISCLAIMER_EN =
        'This AI-generated information is for reference only and does not replace examination, diagnosis, or treatment by a licensed medical professional.';

    private const EXPECTED_DISCLAIMER_VI =
        'Thông tin do AI cung cấp chỉ mang tính tham khảo và không thay thế việc thăm khám, chẩn đoán hoặc điều trị bởi nhân viên y tế.';

    private function createService(
        ?Table $messagesTable = null
    ): ChatAiService {
        /** @var Table&MockObject $table */
        $table = $messagesTable ?? $this->createMock(Table::class);

        /** @var LocatorInterface&MockObject $locator */
        $locator = $this->createMock(LocatorInterface::class);

        $locator->method('get')
            ->with('ChatMessages')
            ->willReturn($table);

        $service = new ChatAiService();
        $service->setTableLocator($locator);

        return $service;
    }

    private function invokeResolver(
        ChatAiService $service,
        object $request,
        string $requestHash = self::REQUEST_HASH,
        string $language = 'en'
    ): array {
        $method = new ReflectionMethod(
            ChatAiService::class,
            'resolveExistingChatRequest'
        );

        return $method->invoke(
            $service,
            $request,
            $requestHash,
            self::CONVERSATION_ID,
            $language
        );
    }

    public function testCompletedRequestReturnsStoredAssistantResponse(): void
    {
        $response = (object)[
            'content' => 'Stored assistant response',
            'tokens_used' => 27,
        ];

        /** @var Table&MockObject $messagesTable */
        $messagesTable = $this->createMock(Table::class);

        $query = $this->getMockBuilder(\Cake\ORM\Query\SelectQuery::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['where', 'first'])
            ->getMock();

        $query->expects(self::once())
            ->method('where')
            ->with([
                'id' => 99,
                'conversation_id' => self::CONVERSATION_ID,
                'role' => 'assistant',
            ])
            ->willReturnSelf();

        $query->expects(self::once())
            ->method('first')
            ->willReturn($response);

        $messagesTable->expects(self::once())
            ->method('find')
            ->willReturn($query);

        $service = $this->createService($messagesTable);

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'completed',
            'response_message_id' => 99,
        ];

        $result = $this->invokeResolver($service, $request);

        self::assertSame(
            "Stored assistant response\n\n" . self::EXPECTED_DISCLAIMER_EN,
            $result['content']
        );
        self::assertSame(27, $result['tokensUsed']);
    }

    public function testCompletedRequestUsesVietnameseDisclaimer(): void
    {
        $response = (object)[
            'content' => 'Phản hồi đã lưu',
            'tokens_used' => 12,
        ];

        /** @var Table&MockObject $messagesTable */
        $messagesTable = $this->createMock(Table::class);

        $query = $this->getMockBuilder(\Cake\ORM\Query\SelectQuery::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['where', 'first'])
            ->getMock();

        $query->method('where')->willReturnSelf();
        $query->method('first')->willReturn($response);

        $messagesTable->method('find')->willReturn($query);

        $service = $this->createService($messagesTable);

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'completed',
            'response_message_id' => 99,
        ];

        $result = $this->invokeResolver(
            $service,
            $request,
            self::REQUEST_HASH,
            'vi'
        );

        self::assertSame(
            "Phản hồi đã lưu\n\n" . self::EXPECTED_DISCLAIMER_VI,
            $result['content']
        );
        self::assertSame(12, $result['tokensUsed']);
    }

    public function testDifferentRequestHashThrowsIdempotencyConflict(): void
    {
        $service = $this->createService();

        $request = (object)[
            'request_hash' => self::OTHER_HASH,
            'status' => 'processing',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CHAT_IDEMPOTENCY_CONFLICT');

        $this->invokeResolver($service, $request);
    }

    public function testProcessingRequestThrowsPending(): void
    {
        $service = $this->createService();

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'processing',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CHAT_REQUEST_PENDING');

        $this->invokeResolver($service, $request);
    }

    public function testUnknownRequestThrowsUnknown(): void
    {
        $service = $this->createService();

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'unknown',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CHAT_REQUEST_UNKNOWN');

        $this->invokeResolver($service, $request);
    }

    public function testFailedRequestRethrowsStoredErrorCode(): void
    {
        $service = $this->createService();

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'failed',
            'error_code' => 'OPENAI_REQUEST_REJECTED',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPENAI_REQUEST_REJECTED');

        $this->invokeResolver($service, $request);
    }

    public function testInvalidRequestStatusThrowsStateInvalid(): void
    {
        $service = $this->createService();

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'unexpected',
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CHAT_REQUEST_STATE_INVALID');

        $this->invokeResolver($service, $request);
    }

    public function testMissingStoredResponseThrowsExpired(): void
    {
        /** @var Table&MockObject $messagesTable */
        $messagesTable = $this->createMock(Table::class);

        $query = $this->getMockBuilder(\Cake\ORM\Query\SelectQuery::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['where', 'first'])
            ->getMock();

        $query->method('where')->willReturnSelf();
        $query->method('first')->willReturn(null);

        $messagesTable->method('find')->willReturn($query);

        $service = $this->createService($messagesTable);

        $request = (object)[
            'request_hash' => self::REQUEST_HASH,
            'status' => 'completed',
            'response_message_id' => 99,
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CHAT_RESULT_EXPIRED');

        $this->invokeResolver($service, $request);
    }

    public function testAllIdempotencyReplayCallSitesPassConversationLanguage(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
            . DIRECTORY_SEPARATOR . 'src'
            . DIRECTORY_SEPARATOR . 'Service'
            . DIRECTORY_SEPARATOR . 'ChatAiService.php'
        );

        self::assertNotFalse($source);

        preg_match_all(
            '/return\s+\$this->resolveExistingChatRequest\s*\((.*?)\);/s',
            $source,
            $matches
        );

        self::assertCount(
            3,
            $matches[1],
            'Expected exactly three idempotency replay call sites.'
        );

        $expectedLanguages = [
            '(string)$existingConversation->language',
            '(string)$conversation->language',
            '(string)$conversation->language',
        ];

        foreach ($matches[1] as $index => $arguments) {
            $normalizedArguments = preg_replace('/\s+/', '', $arguments);

            self::assertStringContainsString(
                $expectedLanguages[$index],
                $normalizedArguments,
                'Incorrect language argument at replay call site ' . ($index + 1)
            );
        }
    }
}