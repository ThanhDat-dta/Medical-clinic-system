<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\SettingsController;
use App\Controller\AppController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Cake\Http\ServerRequest;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class SettingsControllerTransactionTest extends TestCase
{
    public function testSettingsAndAuditAreWrittenWithinSameTransaction(): void
    {
        $connection = $this->transactionMock();

        $settings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 10,
            'late_arrival_second_threshold_minutes' => 20,
        ]);

        $savedSettings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 12,
            'late_arrival_second_threshold_minutes' => 25,
        ]);

        $query = $this->createMock(SelectQuery::class);
        $query->expects(self::once())
            ->method('firstOrFail')
            ->willReturn($settings);

        $settingsTable = $this->createMock(Table::class);
        $settingsTable->method('find')->willReturn($query);
        $settingsTable->method('getConnection')->willReturn($connection);
        $settingsTable->expects(self::once())
            ->method('patchEntity')
            ->with($settings, [
                'late_arrival_first_threshold_minutes' => 12,
                'late_arrival_second_threshold_minutes' => 25,
            ])
            ->willReturn($settings);
        $settingsTable->expects(self::once())
            ->method('saveOrFail')
            ->with($settings, ['atomic' => false])
            ->willReturnCallback(
                function () use ($connection, $savedSettings) {
                    self::assertTrue($connection->inTransaction());
                    self::assertTrue(
                        $connection->getWriteDriver()->inTransaction()
                    );

                    return $savedSettings;
                }
            );

        $auditEntity = new Entity();
        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $auditTable->expects(self::once())
            ->method('newEntity')
            ->willReturn($auditEntity);
        $auditTable->expects(self::once())
            ->method('saveOrFail')
            ->with($auditEntity, ['atomic' => false])
            ->willReturnCallback(
                function () use ($connection, $auditEntity) {
                    self::assertTrue($connection->inTransaction());
                    self::assertTrue(
                        $connection->getWriteDriver()->inTransaction()
                    );

                    return $auditEntity;
                }
            );

        $controller = $this->controller(
            $settingsTable,
            $auditTable,
            [
                'late_arrival_first_threshold_minutes' => 12,
                'late_arrival_second_threshold_minutes' => 25,
            ]
        );

        $controller->update();
    }

    public function testAuditFailureRollsBackSettingsTransaction(): void
    {
        $connection = $this->transactionMock(false);

        $settings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 10,
            'late_arrival_second_threshold_minutes' => 20,
        ]);

        $savedSettings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 12,
            'late_arrival_second_threshold_minutes' => 25,
        ]);

        $query = $this->createMock(SelectQuery::class);
        $query->method('firstOrFail')->willReturn($settings);

        $settingsTable = $this->createMock(Table::class);
        $settingsTable->method('find')->willReturn($query);
        $settingsTable->method('getConnection')->willReturn($connection);
        $settingsTable->method('patchEntity')->willReturn($settings);
        $settingsTable->expects(self::once())
            ->method('saveOrFail')
            ->with($settings, ['atomic' => false])
            ->willReturn($savedSettings);

        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $auditTable->method('newEntity')->willReturn(new Entity());
        $auditTable->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException(new RuntimeException('synthetic audit failure'));

        $controller = $this->controller(
            $settingsTable,
            $auditTable,
            [
                'late_arrival_first_threshold_minutes' => 12,
                'late_arrival_second_threshold_minutes' => 25,
            ]
        );

        $controller->update();

        self::assertSame(503, $controller->getResponse()->getStatusCode());

        $responseData = $controller->viewBuilder()->getVars();

        self::assertSame(
            \App\Service\ClinicTransactionOutcomeException::ROLLED_BACK,
            $responseData['transaction_outcome'] ?? null
        );
        self::assertFalse($responseData['automatic_retry'] ?? true);
        self::assertArrayHasKey('error', $responseData);
    }

    public function testCommitUnknownIsReportedAsUncertainOutcome(): void
    {
        $connection = $this->transactionMock(true, 'COMMIT_UNKNOWN');

        $settings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 10,
            'late_arrival_second_threshold_minutes' => 20,
        ]);

        $query = $this->createMock(SelectQuery::class);
        $query->method('firstOrFail')->willReturn($settings);

        $settingsTable = $this->createMock(Table::class);
        $settingsTable->method('find')->willReturn($query);
        $settingsTable->method('getConnection')->willReturn($connection);
        $settingsTable->method('patchEntity')->willReturn($settings);
        $settingsTable->expects(self::once())
            ->method('saveOrFail')
            ->willReturn($settings);

        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $auditTable->method('newEntity')->willReturn(new Entity());
        $auditTable->expects(self::once())
            ->method('saveOrFail')
            ->willReturn(new Entity(['id' => 1]));

        $controller = $this->controller(
            $settingsTable,
            $auditTable,
            [
                'late_arrival_first_threshold_minutes' => 12,
                'late_arrival_second_threshold_minutes' => 25,
            ]
        );

        $controller->update();

        self::assertSame(503, $controller->getResponse()->getStatusCode());

        $responseData = $controller->viewBuilder()->getVars();

        self::assertSame(
            \App\Service\ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
            $responseData['transaction_outcome'] ?? null
        );
        self::assertFalse($responseData['automatic_retry'] ?? true);
        self::assertArrayHasKey('error', $responseData);
    }

    public function testRollbackUnknownIsReportedAsUncertainOutcome(): void
    {
        $connection = $this->transactionMock(false, 'ROLLBACK_UNKNOWN');

        $settings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 10,
            'late_arrival_second_threshold_minutes' => 20,
        ]);

        $query = $this->createMock(SelectQuery::class);
        $query->method('firstOrFail')->willReturn($settings);

        $settingsTable = $this->createMock(Table::class);
        $settingsTable->method('find')->willReturn($query);
        $settingsTable->method('getConnection')->willReturn($connection);
        $settingsTable->method('patchEntity')->willReturn($settings);
        $settingsTable->expects(self::once())
            ->method('saveOrFail')
            ->willReturn($settings);

        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $auditTable->method('newEntity')->willReturn(new Entity());
        $auditTable->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException(new RuntimeException('synthetic audit failure'));

        $controller = $this->controller(
            $settingsTable,
            $auditTable,
            [
                'late_arrival_first_threshold_minutes' => 12,
                'late_arrival_second_threshold_minutes' => 25,
            ]
        );

        $controller->update();

        self::assertSame(503, $controller->getResponse()->getStatusCode());

        $responseData = $controller->viewBuilder()->getVars();

        self::assertSame(
            \App\Service\ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
            $responseData['transaction_outcome'] ?? null
        );
        self::assertFalse($responseData['automatic_retry'] ?? true);
        self::assertArrayHasKey('error', $responseData);
    }

    public function testBeginFailureIsReportedWhenNoTransactionWasStarted(): void
    {
        $connection = $this->transactionMock(false, 'BEGIN_FAILED');

        $settings = new Entity([
            'id' => 7,
            'opening_time' => '08:00:00',
            'closing_time' => '17:00:00',
            'late_arrival_first_threshold_minutes' => 10,
            'late_arrival_second_threshold_minutes' => 20,
        ]);

        $query = $this->createMock(SelectQuery::class);
        $query->method('firstOrFail')->willReturn($settings);

        $settingsTable = $this->createMock(Table::class);
        $settingsTable->method('find')->willReturn($query);
        $settingsTable->method('getConnection')->willReturn($connection);
        $settingsTable->method('patchEntity')->willReturn($settings);
        $settingsTable->expects(self::never())->method('saveOrFail');

        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);

        $controller = $this->controller(
            $settingsTable,
            $auditTable,
            [
                'late_arrival_first_threshold_minutes' => 12,
                'late_arrival_second_threshold_minutes' => 25,
            ]
        );

        
        $controller->update();

        self::assertSame(503, $controller->getResponse()->getStatusCode());

        $responseData = $controller->viewBuilder()->getVars();

        self::assertSame(
            \App\Service\ClinicTransactionOutcomeException::BEGIN_FAILED,
            $responseData['transaction_outcome'] ?? null
        );
        self::assertFalse($responseData['automatic_retry'] ?? true);
        self::assertArrayHasKey('error', $responseData);
    }

    private function controller(
        Table $settingsTable,
        Table $auditTable,
        array $data
    ): SettingsController {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['ClinicSettings', [], $settingsTable],
            ['AuditLogs', [], $auditTable],
        ]);

        $request = new ServerRequest([
            'url' => '/',
            'environment' => [],
            'method' => 'POST',
            'params' => [
                'controller' => 'Settings',
                'action' => 'update',
            ],
            'post' => $data,
        ]);

        Configure::write('App.encoding', 'UTF-8');
        $controller = new SettingsController($request);
        $controller->setTableLocator($locator);

        (new ReflectionProperty(AppController::class, 'currentUser'))
            ->setValue($controller, ['sub' => 12, 'role' => 'admin']);

        return $controller;
    }

    private function transactionMock(
        bool $expectCommit = true,
        ?string $failure = null
    ): Connection {
        $connectionActive = false;
        $driverActive = false;

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'begin',
                'commit',
                'rollback',
                'inTransaction',
                'getWriteDriver',
            ])
            ->getMock();

        $connection->expects(self::once())
            ->method('begin')
            ->willReturnCallback(
                function () use (
                    &$connectionActive,
                    &$driverActive,
                    $failure
                ): bool {
                    if ($failure === 'BEGIN_FAILED') {
                        throw new RuntimeException('synthetic begin failure');
                    }

                    $connectionActive = true;
                    $driverActive = true;

                    return true;
                }
            );

        $connection->expects(
            $expectCommit ? self::once() : self::never()
        )->method('commit')
            ->willReturnCallback(
                function () use (
                    &$connectionActive,
                    &$driverActive,
                    $failure
                ): bool {
                    if ($failure === 'COMMIT_UNKNOWN') {
                        return false;
                    }

                    $connectionActive = false;
                    $driverActive = false;

                    return true;
                }
            );

        if ($failure === 'BEGIN_FAILED') {
            $connection->expects(self::never())
                ->method('rollback');
        } elseif (!$expectCommit) {
            $connection->expects(self::once())
                ->method('rollback')
                ->willReturnCallback(
                    function () use (
                        &$connectionActive,
                        &$driverActive,
                        $failure
                    ): bool {
                        if ($failure === 'ROLLBACK_UNKNOWN') {
                            $connectionActive = false;
                            return true;
                        }

                        $connectionActive = false;
                        $driverActive = false;

                        return true;
                    }
                );
        }

        $connection->method('inTransaction')
            ->willReturnCallback(
                function () use (&$connectionActive): bool {
                    return $connectionActive;
                }
            );

        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')
            ->willReturnCallback(
                function () use (&$driverActive): bool {
                    return $driverActive;
                }
            );

        $connection->method('getWriteDriver')
            ->willReturn($driver);

        return $connection;
    }
}
