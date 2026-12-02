<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\ScheduleRequestsController;
use App\Controller\AppController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class ScheduleRequestsControllerTest extends TestCase
{
    public function testSingleApprovalAndRejectionWriteAuditInTransaction(): void
    {
        foreach (['approve' => 'approved', 'reject' => 'rejected'] as $action => $status) {
            [$controller, $state, $entities] = $this->controller([501 => 'pending']);
            $controller->{$action}(501);
            self::assertSame(200, $controller->getResponse()->getStatusCode());
            self::assertSame($status, $entities[501]->get('status'));
            self::assertSame(12, $entities[501]->get('reviewed_by'));
            self::assertNotNull($entities[501]->get('reviewed_at'));
            self::assertSame(1, $state->commits);
            self::assertSame(0, $state->rollbacks);
            self::assertSame($action . '_schedule', $state->audits[0]['action']);
            self::assertSame('DoctorSchedule', $state->audits[0]['entity_type']);
            self::assertSame(501, $state->audits[0]['entity_id']);
            self::assertStringContainsString('FOR UPDATE', $state->sql);
        }
    }

    public function testProcessedRequestsCannotBeReviewedAgain(): void
    {
        foreach (['approve', 'reject'] as $action) {
            [$controller, $state, $entities] = $this->controller([501 => 'approved']);
            $controller->{$action}(501);
            self::assertSame(409, $controller->getResponse()->getStatusCode());
            self::assertSame('approved', $entities[501]->get('status'));
            self::assertSame([], $state->audits);
            self::assertSame(0, $state->saves);
        }
    }

    public function testMissingRequestReturnsNotFound(): void
    {
        [$controller, $state] = $this->controller([]);
        $controller->approve(999);
        self::assertSame(404, $controller->getResponse()->getStatusCode());
        self::assertSame([], $state->audits);
    }

    public function testBatchUsesExistingFilterAndAuditsEachPendingRow(): void
    {
        foreach (['approveAll' => 'approved', 'rejectAll' => 'rejected'] as $action => $status) {
            [$controller, $state, $entities] = $this->controller([501 => 'pending', 502 => 'pending'], true);
            $controller->{$action}();
            self::assertSame(200, $controller->getResponse()->getStatusCode());
            self::assertSame(['doctor_id' => 401, 'submitted_date' => '2030-01-03'], $state->params);
            self::assertStringContainsString("status = 'pending'", $state->sql);
            self::assertStringContainsString('DATE(created_at) = :submitted_date', $state->sql);
            self::assertStringContainsString('ORDER BY id ASC FOR UPDATE', $state->sql);
            self::assertSame($status, $entities[501]->get('status'));
            self::assertSame($status, $entities[502]->get('status'));
            self::assertCount(2, $state->audits);
            self::assertSame(1, $state->commits);
            self::assertSame(0, $state->rollbacks);
        }
    }

    public function testBatchValidationRejectsInvalidInputBeforeTransaction(): void
    {
        $invalidInputs = [
            ['doctor_id' => 'invalid', 'submitted_date' => '2030-01-03'],
            ['doctor_id' => 0, 'submitted_date' => '2030-01-03'],
            ['doctor_id' => -1, 'submitted_date' => '2030-01-03'],
            ['doctor_id' => 401, 'submitted_date' => '2030-02-30'],
            ['doctor_id' => 401, 'submitted_date' => '03-01-2030'],
            ['doctor_id' => 401, 'submitted_date' => ''],
        ];

        foreach ($invalidInputs as $post) {
            [$controller, $state] = $this->controller(
                [501 => 'pending'],
                true,
                null,
                $post
            );

            $controller->approveAll();

            self::assertSame(400, $controller->getResponse()->getStatusCode());
            self::assertSame(0, $state->begins);
            self::assertSame(0, $state->commits);
            self::assertSame(0, $state->rollbacks);
            self::assertSame(0, $state->saves);
            self::assertSame([], $state->audits);
        }
    }

    public function testBatchSaveFailureRollsBackWithoutCommit(): void
    {
        [$controller, $state] = $this->controller([501 => 'pending', 502 => 'pending'], true, 'save');
        $controller->approveAll();
        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
        self::assertCount(1, $state->audits);
    }

    public function testBatchAuditFailureRollsBackWithoutCommit(): void
    {
        [$controller, $state] = $this->controller([501 => 'pending', 502 => 'pending'], true, 'audit');
        $controller->rejectAll();
        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
        self::assertCount(2, $state->audits);
    }

    public function testUncertainCommitAndRollbackAreNotReportedAsSuccess(): void
    {
        [$commitController] = $this->controller([501 => 'pending'], false, 'commit');
        $commitController->approve(501);
        self::assertSame(503, $commitController->getResponse()->getStatusCode());
        self::assertSame('COMMIT_UNKNOWN', $commitController->viewBuilder()->getVar('transaction_outcome'));

        [$rollbackController, $rollbackState] = $this->controller(
            [501 => 'pending', 502 => 'pending'],
            true,
            'rollback'
        );
        $rollbackController->approveAll();
        self::assertSame(503, $rollbackController->getResponse()->getStatusCode());
        self::assertSame('ROLLBACK_UNKNOWN', $rollbackController->viewBuilder()->getVar('transaction_outcome'));
        self::assertSame(1, $rollbackState->rollbacks);
        self::assertTrue($rollbackState->active);
        self::assertFalse($rollbackState->connectionActive);
    }

    private function controller(
        array $statuses,
        bool $batch = false,
        ?string $failure = null,
        ?array $post = null
    ): array {
        $state = (object)[
            'active' => false, 'connectionActive' => false, 'commits' => 0, 'rollbacks' => 0, 'saves' => 0,
            'audits' => [], 'sql' => '', 'params' => [], 'begins' => 0,
        ];
        $driver = $this->createMock(Driver::class);
        $driver->method('inTransaction')->willReturnCallback(fn() => $state->active);
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['getWriteDriver', 'inTransaction', 'execute', 'begin', 'commit', 'rollback'])->getMock();
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')->willReturnCallback(fn() => $state->connectionActive);
        $connection->method('begin')->willReturnCallback(function () use ($state): void {
            $state->active = true;
            $state->connectionActive = true;
            $state->begins++;
        });
        $connection->method('commit')->willReturnCallback(function () use ($state, $failure): bool {
            $state->commits++;
            if ($failure === 'commit') {
                return false;
            }
            $state->active = false;
            $state->connectionActive = false;
            return true;
        });
        $connection->method('rollback')->willReturnCallback(function () use ($state, $failure): bool {
            $state->rollbacks++;

            // CakePHP resets its internal transaction state before Driver rollback.
            $state->connectionActive = false;

            if ($failure === 'rollback') {
                // Simulate Driver/PDO rollback failure: transaction remains active.
                return true;
            }

            $state->active = false;
            return true;
        });

        $rows = array_map(fn($id) => ['id' => $id], array_keys($statuses));
        $statement = $this->createMock(StatementInterface::class);
        $statement->method('fetch')->willReturn($rows[0] ?? false);
        $statement->method('fetchAll')->willReturn($rows);
        $connection->method('execute')->willReturnCallback(
            function (string $sql, array $params) use ($state, $statement): StatementInterface {
                self::assertTrue($state->active);
                $state->sql = $sql;
                $state->params = $params;
                return $statement;
            }
        );

        $entities = [];
        foreach ($statuses as $id => $status) {
            $entities[$id] = new Entity(['id' => $id, 'doctor_id' => 401, 'status' => $status]);
        }
        $schedules = $this->createMock(Table::class);
        $schedules->method('getConnection')->willReturn($connection);
        $schedules->method('get')->willReturnCallback(fn($id) => $entities[$id]);
        $schedules->method('saveOrFail')->willReturnCallback(
            function ($entity, array $options) use ($state, $failure) {
                self::assertTrue($state->active);
                self::assertSame(['atomic' => false], $options);
                $state->saves++;
                if (in_array($failure, ['save', 'rollback'], true) && $state->saves === 2) {
                    throw new RuntimeException('synthetic save failure');
                }
                return $entity;
            }
        );
        $audits = $this->createMock(Table::class);
        $audits->method('getConnection')->willReturn($connection);
        $audits->method('newEntity')->willReturnCallback(function (array $data) use ($state): Entity {
            self::assertTrue($state->active);
            $state->audits[] = $data;
            return new Entity($data);
        });
        $audits->method('saveOrFail')->willReturnCallback(
            function ($entity, array $options) use ($state, $failure) {
                self::assertTrue($state->active);
                self::assertSame(['atomic' => false], $options);
                if ($failure === 'audit' && count($state->audits) === 2) {
                    throw new RuntimeException('synthetic audit failure');
                }
                return $entity;
            }
        );
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['DoctorSchedules', [], $schedules],
            ['AuditLogs', [], $audits],
        ]);
        $request = new ServerRequest([
            'url' => '/',
            'environment' => ['REMOTE_ADDR' => '127.0.0.1'],
            'method' => 'PATCH',
            'params' => ['controller' => 'ScheduleRequests', 'action' => $batch ? 'approveAll' : 'approve'],
            'post' => $post ?? [
                'doctor_id' => 401,
                'submitted_date' => '2030-01-03',
            ],
        ]);
        Configure::write('App.encoding', 'UTF-8');
        $controller = new ScheduleRequestsController($request);
        $controller->setTableLocator($locator);
        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue($controller, ['sub' => 12, 'role' => 'admin']);

        return [$controller, $state, $entities];
    }
}
