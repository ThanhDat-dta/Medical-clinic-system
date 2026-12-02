<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ChatAiService;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

class ChatAiServiceTransactionTest extends TestCase
{
    public function testRetrieveClinicKnowledgeRethrowsTransactionOutcome(): void
    {
        $failure = new ClinicTransactionOutcomeException(
            ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
            'TRANSACTION_EXECUTION_OUTCOME_UNKNOWN'
        );

        /** @var Connection&MockObject $connection */
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('execute')
            ->willThrowException($failure);

        /** @var Table&MockObject $table */
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);

        /** @var LocatorInterface&MockObject $locator */
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())
            ->method('get')
            ->willReturn($table);

        $service = new ChatAiService();
        $service->setTableLocator($locator);

        $searchTerms = new ReflectionMethod(
            ChatAiService::class,
            'searchTerms'
        );

        self::assertNotEmpty(
            $searchTerms->invoke($service, 'appointment schedule')
        );

        $method = new ReflectionMethod(
            ChatAiService::class,
            'retrieveClinicKnowledge'
        );

        try {
            $method->invoke($service, 'appointment schedule');
            self::fail('Expected ClinicTransactionOutcomeException.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testBeginFailureDoesNotRunCallbackOrRollback(): void
    {
        $failure = new ClinicTransactionOutcomeException(
            ClinicTransactionOutcomeException::BEGIN_FAILED,
            'TRANSACTION_BEGIN_FAILED'
        );

        $harness = $this->createHarness([false], [false]);

        $harness['connection']->expects(self::once())
            ->method('begin')
            ->willThrowException($failure);

        $harness['connection']->expects(self::never())
            ->method('rollback');

        $harness['connection']->expects(self::never())
            ->method('commit');

        $callbackCalled = false;

        try {
            $this->invokeTransaction(
                $harness['service'],
                function () use (&$callbackCalled) {
                    $callbackCalled = true;
                    return 'unexpected';
                }
            );

            self::fail('Expected begin failure.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertFalse($callbackCalled);
    }

    public function testCallbackFailureRollsBackAndRethrowsOriginalFailure(): void
    {
        $harness = $this->createHarness();
        $failure = new RuntimeException('CALLBACK_FAILED');

        $harness['connection']->expects(self::once())
            ->method('begin');

        $harness['connection']->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willReturn(true);

        $harness['connection']->expects(self::never())
            ->method('commit');

        try {
            $this->invokeTransaction(
                $harness['service'],
                static function () use ($failure) {
                    throw $failure;
                }
            );

            self::fail('Expected callback failure.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testTransactionOutcomeExceptionFromCallbackIsNotRolledBackAgain(): void
    {
        $harness = $this->createHarness();

        $failure = new ClinicTransactionOutcomeException(
            ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
            'CALLBACK_TRANSACTION_OUTCOME_UNKNOWN'
        );

        $harness['connection']->expects(self::once())
            ->method('begin');

        $harness['connection']->expects(self::never())
            ->method('rollback');

        $harness['connection']->expects(self::never())
            ->method('commit');

        try {
            $this->invokeTransaction(
                $harness['service'],
                static function () use ($failure) {
                    throw $failure;
                }
            );

            self::fail('Expected transaction outcome exception.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testRollbackFailureIsPropagated(): void
    {
        $harness = $this->createHarness();

        $callbackFailure = new RuntimeException('CALLBACK_FAILED');
        $rollbackFailure = new ClinicTransactionOutcomeException(
            ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
            'TRANSACTION_ROLLBACK_UNKNOWN'
        );

        $harness['connection']->expects(self::once())
            ->method('begin');

        $harness['connection']->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willThrowException($rollbackFailure);

        $harness['connection']->expects(self::never())
            ->method('commit');

        try {
            $this->invokeTransaction(
                $harness['service'],
                static function () use ($callbackFailure) {
                    throw $callbackFailure;
                }
            );

            self::fail('Expected rollback failure.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame($rollbackFailure, $exception);
        }
    }

    public function testCommitOutcomeExceptionIsPropagatedUnchanged(): void
    {
        $harness = $this->createHarness();

        $failure = new ClinicTransactionOutcomeException(
            ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
            'TRANSACTION_COMMIT_UNKNOWN'
        );

        $harness['connection']->expects(self::once())
            ->method('begin');

        $harness['connection']->expects(self::never())
            ->method('rollback');

        $harness['connection']->expects(self::once())
            ->method('commit')
            ->willThrowException($failure);

        try {
            $this->invokeTransaction(
                $harness['service'],
                static fn () => 'result'
            );

            self::fail('Expected commit outcome exception.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testCommitReturningFalseThrowsLogicException(): void
    {
        $harness = $this->createHarness();

        $harness['connection']->expects(self::once())
            ->method('begin');

        $harness['connection']->expects(self::once())
            ->method('commit')
            ->willReturn(false);

        $harness['connection']->expects(self::never())
            ->method('rollback');

        try {
            $this->invokeTransaction(
                $harness['service'],
                static fn () => 'result'
            );

            self::fail('Expected commit-not-executed exception.');
        } catch (\LogicException $exception) {
            self::assertSame(
                'CHAT_TRANSACTION_COMMIT_NOT_EXECUTED',
                $exception->getMessage()
            );
        }
    }

    public function testSuccessfulTransactionReturnsCallbackResult(): void
    {
        $harness = $this->createHarness();

        $harness['connection']->expects(self::once())
            ->method('begin');

        $harness['connection']->expects(self::once())
            ->method('commit')
            ->willReturn(true);

        $harness['connection']->expects(self::never())
            ->method('rollback');

        $result = $this->invokeTransaction(
            $harness['service'],
            static fn () => 'chat-result'
        );

        self::assertSame('chat-result', $result);
    }

    /**
     * @return array{
     *     service: ChatAiService,
     *     connection: Connection&MockObject,
     *     driver: Driver&MockObject
     * }
     */
    private function createHarness(
        array $connectionStates = [false, true],
        array $driverStates = [false, true]
    ): array {
        /** @var Driver&MockObject $driver */
        $driver = $this->createMock(Driver::class);
        $driver->expects(self::exactly(count($driverStates)))
            ->method('inTransaction')
            ->willReturn(...$driverStates);

        /** @var Connection&MockObject $connection */
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(count($connectionStates)))
            ->method('inTransaction')
            ->willReturn(...$connectionStates);

        $connection->expects(self::once())
            ->method('getWriteDriver')
            ->willReturn($driver);

        /** @var Table&MockObject $table */
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);

        /** @var LocatorInterface&MockObject $locator */
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())
            ->method('get')
            ->with('ChatMessages')
            ->willReturn($table);

        $service = new ChatAiService();
        $service->setTableLocator($locator);

        return [
            'service' => $service,
            'connection' => $connection,
            'driver' => $driver,
        ];
    }

    private function invokeTransaction(
        ChatAiService $service,
        callable $callback
    ): mixed {
        $method = new ReflectionMethod(
            ChatAiService::class,
            'runChatTransaction'
        );

        return $method->invoke($service, $callback);
    }
}
