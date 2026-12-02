<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\ReviewsController;
use App\Controller\AppController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use Fiber;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class ClinicReviewsModerationTest extends TestCase
{
    public function testApproveAndRejectPendingReviewWithAtomicAudit(): void
    {
        foreach (['approve' => 'approved', 'reject' => 'rejected'] as $action => $status) {
            [$controller, $state] = $this->controller();
            $controller->{$action}(501);
            self::assertSame(200, $controller->getResponse()->getStatusCode());
            self::assertSame($status, $state->stored['status']);
            self::assertSame(12, $state->stored['moderated_by']);
            self::assertNotNull($state->stored['moderated_at']);
            self::assertSame(1, $state->commits);
            self::assertSame(0, $state->rollbacks);
            self::assertCount(1, $state->audits);
            self::assertSame($action . '_clinic_review', $state->audits[0]['action']);
            self::assertSame('ClinicReview', $state->audits[0]['entity_type']);
            self::assertSame(501, $state->audits[0]['entity_id']);
            self::assertSame(['id' => 501], $state->params);
            self::assertSame('SELECT id, status FROM clinic_reviews WHERE id = :id FOR UPDATE', $state->sql);
        }
    }

    public function testSecondModerationObservesCommittedStatusAndDoesNotAuditAgain(): void
    {
        [$controller, $state] = $this->controller();
        $controller->approve(501);
        $controller->reject(501);
        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame('approved', $state->stored['status']);
        self::assertCount(1, $state->audits);
        self::assertSame(1, $state->saves);
        self::assertSame(2, $state->locks);
    }

    public function testInterleavedModerationWaitsForLockedRowBeforeCheckingStatus(): void
    {
        $shared = (object)['locked' => false, 'status' => 'pending', 'audits' => 0];
        $first = $this->concurrentController($shared, true);
        $second = $this->concurrentController($shared, false);
        $a = new Fiber(fn() => $first->approve(501));
        $b = new Fiber(fn() => $second->reject(501));

        self::assertSame('saving', $a->start());
        self::assertSame('waiting', $b->start());
        $a->resume();
        $b->resume();

        self::assertTrue($a->isTerminated());
        self::assertTrue($b->isTerminated());
        self::assertSame(200, $first->getResponse()->getStatusCode());
        self::assertSame(409, $second->getResponse()->getStatusCode());
        self::assertSame('approved', $shared->status);
        self::assertSame(1, $shared->audits);
    }

    public function testAuditFailureRollsBackReviewAndMetadata(): void
    {
        [$controller, $state] = $this->controller('audit');
        $controller->approve(501);
        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame('ROLLED_BACK', $controller->viewBuilder()->getVar('transaction_outcome'));
        self::assertSame('pending', $state->stored['status']);
        self::assertNull($state->stored['moderated_by']);
        self::assertNull($state->stored['moderated_at']);
        self::assertSame([], $state->audits);
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
    }

    public function testRollbackFailureIsReportedAsUnknown(): void
    {
        foreach ([
            'rollback', 'rollback_throw', 'rollback_connection_active', 'rollback_driver_active',
            'rollback_connection_state_error', 'rollback_driver_state_error',
        ] as $failure) {
            [$controller, $state] = $this->controller($failure);
            $controller->reject(501);
            self::assertSame(503, $controller->getResponse()->getStatusCode(), $failure);
            self::assertSame('ROLLBACK_UNKNOWN', $controller->viewBuilder()->getVar('transaction_outcome'), $failure);
            self::assertSame(1, $state->rollbacks, $failure);
            self::assertSame(0, $state->commits, $failure);
        }
    }

    public function testUnownedAndUnconfirmedTransactionsAreNotRolledBack(): void
    {
        foreach (['existing', 'begin', 'begin_uncertain'] as $failure) {
            [$controller, $state] = $this->controller($failure);
            $controller->approve(501);
            self::assertSame(503, $controller->getResponse()->getStatusCode());
            self::assertSame('BEGIN_FAILED', $controller->viewBuilder()->getVar('transaction_outcome'));
            self::assertSame(0, $state->rollbacks);
            self::assertSame(0, $state->locks);
        }
    }

    public function testUnconfirmedCommitIsNotReportedAsSuccessOrRolledBack(): void
    {
        [$controller, $state] = $this->controller('commit');
        $controller->approve(501);
        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame('COMMIT_UNKNOWN', $controller->viewBuilder()->getVar('transaction_outcome'));
        self::assertSame(0, $state->rollbacks);
    }

    private function concurrentController(object $shared, bool $pauseSave): ReviewsController
    {
        $state = (object)['active' => false, 'pending' => null, 'audit' => false];
        $driver = $this->createMock(Driver::class);
        $driver->method('inTransaction')->willReturnCallback(fn() => $state->active);
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['getWriteDriver', 'inTransaction', 'execute', 'begin', 'commit'])->getMock();
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')->willReturnCallback(fn() => $state->active);
        $connection->method('begin')->willReturnCallback(function () use ($state): void {
            $state->active = true;
        });
        $connection->method('commit')->willReturnCallback(function () use ($state, $shared): bool {
            if ($state->pending !== null) {
                $shared->status = $state->pending;
                $shared->audits += (int)$state->audit;
            }
            $shared->locked = false;
            $state->active = false;
            return true;
        });
        $statement = $this->createMock(StatementInterface::class);
        $statement->method('fetch')->willReturnCallback(fn() => ['id' => 501, 'status' => $shared->status]);
        $connection->method('execute')->willReturnCallback(
            function (string $sql) use ($shared, $statement): StatementInterface {
                self::assertSame('SELECT id, status FROM clinic_reviews WHERE id = :id FOR UPDATE', $sql);
                if ($shared->locked) {
                    Fiber::suspend('waiting');
                }
                self::assertFalse($shared->locked);
                $shared->locked = true;
                return $statement;
            }
        );
        $reviews = $this->createMock(Table::class);
        $reviews->method('getConnection')->willReturn($connection);
        $reviews->method('get')->willReturnCallback(fn() => new Entity(['id' => 501, 'status' => $shared->status]));
        $reviews->method('saveOrFail')->willReturnCallback(
            function ($entity) use ($state, $pauseSave) {
                $state->pending = $entity->get('status');
                if ($pauseSave) {
                    Fiber::suspend('saving');
                }
                return $entity;
            }
        );
        $audits = $this->createMock(Table::class);
        $audits->method('getConnection')->willReturn($connection);
        $audits->method('newEntity')->willReturnCallback(fn(array $data) => new Entity($data));
        $audits->method('saveOrFail')->willReturnCallback(function ($entity) use ($state) {
            $state->audit = true;
            return $entity;
        });
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([['ClinicReviews', [], $reviews], ['AuditLogs', [], $audits]]);
        Configure::write('App.encoding', 'UTF-8');
        $controller = new ReviewsController(new ServerRequest(['url' => '/', 'method' => 'PATCH']));
        $controller->setTableLocator($locator);
        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue($controller, ['sub' => 12, 'role' => 'admin']);
        return $controller;
    }

    private function controller(?string $failure = null): array
    {
        $state = (object)[
            'active' => $failure === 'existing', 'connectionActive' => $failure === 'existing',
            'stored' => ['id' => 501, 'status' => 'pending', 'moderated_by' => null, 'moderated_at' => null],
            'pending' => null, 'pendingAudit' => null, 'audits' => [], 'commits' => 0, 'rollbacks' => 0,
            'saves' => 0, 'locks' => 0, 'sql' => '', 'params' => [],
        ];
        $driver = $this->createMock(Driver::class);
        $driver->method('inTransaction')->willReturnCallback(function () use ($state, $failure): bool {
            if ($failure === 'rollback_driver_state_error' && $state->rollbacks > 0) {
                throw new RuntimeException('synthetic driver state failure');
            }
            return $state->active;
        });
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['getWriteDriver', 'inTransaction', 'execute', 'begin', 'commit', 'rollback'])->getMock();
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')->willReturnCallback(function () use ($state, $failure): bool {
            if ($failure === 'rollback_connection_state_error' && $state->rollbacks > 0) {
                throw new RuntimeException('synthetic connection state failure');
            }
            return $state->connectionActive;
        });
        $connection->method('begin')->willReturnCallback(function () use ($state, $failure): void {
            if ($failure === 'begin_uncertain') {
                $state->active = true;
                $state->connectionActive = true;
                throw new RuntimeException('synthetic uncertain begin');
            }
            if ($failure === 'begin') {
                throw new RuntimeException('synthetic begin failure');
            }
            $state->active = true;
            $state->connectionActive = true;
        });
        $connection->method('commit')->willReturnCallback(function () use ($state, $failure): bool {
            $state->commits++;
            if ($failure === 'commit') {
                return false;
            }
            if ($state->pending !== null) {
                $state->stored = $state->pending;
                $state->audits[] = $state->pendingAudit;
            }
            $state->pending = null;
            $state->pendingAudit = null;
            $state->active = false;
            $state->connectionActive = false;
            return true;
        });
        $connection->method('rollback')->willReturnCallback(function () use ($state, $failure): bool {
            $state->rollbacks++;
            if ($failure === 'rollback') {
                return false;
            }
            if ($failure === 'rollback_throw') {
                throw new RuntimeException('synthetic rollback failure');
            }
            $state->pending = null;
            $state->pendingAudit = null;
            $state->active = $failure === 'rollback_driver_active';
            $state->connectionActive = $failure === 'rollback_connection_active';
            return true;
        });
        $statement = $this->createMock(StatementInterface::class);
        $statement->method('fetch')->willReturnCallback(fn() => $state->stored);
        $connection->method('execute')->willReturnCallback(
            function (string $sql, array $params) use ($state, $statement): StatementInterface {
                self::assertTrue($state->active);
                $state->sql = $sql;
                $state->params = $params;
                $state->locks++;
                return $statement;
            }
        );
        $reviews = $this->createMock(Table::class);
        $reviews->method('getConnection')->willReturn($connection);
        $reviews->method('get')->willReturnCallback(function ($id) use ($state): Entity {
            self::assertTrue($state->active);
            self::assertGreaterThan(0, $state->locks);
            self::assertSame(501, $id);
            return new Entity($state->stored);
        });
        $reviews->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state) {
            self::assertTrue($state->active);
            self::assertSame(['atomic' => false], $options);
            $state->saves++;
            $state->pending = $entity->toArray();
            return $entity;
        });
        $audits = $this->createMock(Table::class);
        $audits->method('getConnection')->willReturn($connection);
        $audits->method('newEntity')->willReturnCallback(function (array $data) use ($state): Entity {
            self::assertTrue($state->active);
            return new Entity($data);
        });
        $audits->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure) {
            self::assertTrue($state->active);
            self::assertSame(['atomic' => false], $options);
            self::assertNotNull($state->pending);
            if ($failure === 'audit' || ($failure !== null && str_starts_with($failure, 'rollback'))) {
                throw new RuntimeException('synthetic audit failure');
            }
            $state->pendingAudit = $entity->toArray();
            return $entity;
        });
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([['ClinicReviews', [], $reviews], ['AuditLogs', [], $audits]]);
        Configure::write('App.encoding', 'UTF-8');
        $request = new ServerRequest(['url' => '/', 'method' => 'PATCH']);
        $controller = new ReviewsController($request);
        $controller->setTableLocator($locator);
        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue($controller, ['sub' => 12, 'role' => 'admin']);
        return [$controller, $state];
    }
}
