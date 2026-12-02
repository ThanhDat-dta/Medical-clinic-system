<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsService;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class ClinicOperationsQueueTransitionTest extends TestCase
{
    public function testFailedConditionalUpdateDoesNotInsertEvent(): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())->method('rowCount')->willReturn(0);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('execute')
            ->with(self::stringContains('UPDATE queue_entries'))
            ->willReturn($statement);

        $transition = new ReflectionMethod(ClinicOperationsService::class, 'transitionQueue');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPERATION_CONFLICT');
        $transition->invoke(
            new ClinicOperationsService(),
            $connection,
            ['id' => 42, 'status' => 'called', 'queue_number' => 7, 'version' => 2],
            'skipped',
            'skipped',
            9,
            'Synthetic reason'
        );
    }

    public function testSuccessfulConditionalUpdateInsertsOneEvent(): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())->method('rowCount')->willReturn(1);
        $eventStatement = $this->createStub(StatementInterface::class);
        $connection = $this->createMock(Connection::class);
        $queries = [];
        $connection->expects(self::exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (string $sql, array $params = []) use (
                &$queries,
                $statement,
                $eventStatement
            ): StatementInterface {
                $queries[] = [$sql, $params];
                return count($queries) === 1 ? $statement : $eventStatement;
            });

        $transition = new ReflectionMethod(ClinicOperationsService::class, 'transitionQueue');
        $transition->invoke(
            new ClinicOperationsService(),
            $connection,
            ['id' => 42, 'status' => 'called', 'queue_number' => 7, 'version' => 2],
            'skipped',
            'skipped',
            9,
            'Synthetic reason'
        );

        self::assertStringContainsString('UPDATE queue_entries', $queries[0][0]);
        self::assertStringContainsString('INSERT INTO queue_entry_events', $queries[1][0]);
        self::assertSame(42, $queries[1][1]['queue_entry_id']);
        self::assertSame(9, $queries[1][1]['actor_user_id']);
        self::assertSame('Synthetic reason', $queries[1][1]['reason']);
        self::assertSame('queue:42:version:3:skipped', $queries[1][1]['event_key']);
        self::assertSame('called', $queries[1][1]['from_status']);
        self::assertSame('skipped', $queries[1][1]['to_status']);
        self::assertSame('skipped', $queries[1][1]['event_type']);
        self::assertSame(7, $queries[1][1]['number_before']);
        self::assertSame(7, $queries[1][1]['number_after']);
    }

    public function testUnexpectedMultipleUpdatedRowsDoNotInsertEvent(): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())->method('rowCount')->willReturn(2);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('execute')
            ->with(self::stringContains('UPDATE queue_entries'))
            ->willReturn($statement);

        $transition = new ReflectionMethod(ClinicOperationsService::class, 'transitionQueue');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPERATION_CONFLICT');
        $transition->invoke(
            new ClinicOperationsService(),
            $connection,
            ['id' => 42, 'status' => 'called', 'queue_number' => 7, 'version' => 2],
            'skipped',
            'skipped',
            9,
            'Synthetic reason'
        );
    }

    public function testRejectedTransitionPerformsNoDatabaseWrites(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('execute');

        $transition = new ReflectionMethod(ClinicOperationsService::class, 'transitionQueue');
        $this->expectException(\DomainException::class);
        $transition->invoke(
            new ClinicOperationsService(),
            $connection,
            ['id' => 42, 'status' => 'skipped', 'queue_number' => 7, 'version' => 2],
            'waiting',
            'requeued',
            9,
            'Synthetic reason'
        );
    }

    public function testEventInsertFailureIsPropagated(): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())->method('rowCount')->willReturn(1);
        $error = new RuntimeException('synthetic event failure');
        $connection = $this->createMock(Connection::class);
        $count = 0;
        $connection->expects(self::exactly(2))
            ->method('execute')
            ->willReturnCallback(static function (string $sql) use ($statement, $error, &$count): StatementInterface {
                $count++;
                if ($count === 1) {
                    self::assertStringContainsString('UPDATE queue_entries', $sql);
                    return $statement;
                }
                self::assertStringContainsString('INSERT INTO queue_entry_events', $sql);
                throw $error;
            });

        $transition = new ReflectionMethod(ClinicOperationsService::class, 'transitionQueue');
        try {
            $transition->invoke(
                new ClinicOperationsService(),
                $connection,
                ['id' => 42, 'status' => 'called', 'queue_number' => 7, 'version' => 2],
                'skipped',
                'skipped',
                9,
                'Synthetic reason'
            );
            self::fail('Expected the original event insertion error.');
        } catch (RuntimeException $exception) {
            self::assertSame($error, $exception);
        }
    }
}
