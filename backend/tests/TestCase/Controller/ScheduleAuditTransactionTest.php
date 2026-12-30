<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\SchedulesController;
use App\Controller\Api\Doctor\ScheduleController;
use App\Controller\AppController;
use App\Service\DoctorScheduleExceptionService;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Datasource\ResultSetInterface;
use Cake\Http\ServerRequest;
use Cake\I18n\FrozenTime;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Cake\Http\Exception\ForbiddenException;

final class ScheduleAuditTransactionTest extends TestCase
{
    public static function receptionistMutationActions(): array
    {
        return [['add'], ['edit'], ['delete']];
    }

    #[DataProvider('receptionistMutationActions')]
    public function testReceptionistCannotMutateRecurringSchedules(string $action): void
    {
        $request = new ServerRequest([
            'url' => '/',
            'method' => 'POST',
            'post' => [],
        ]);

        $controller = new SchedulesController($request);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('get');
        $controller->setTableLocator($locator);

        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue(
            $controller,
            ['sub' => 12, 'role' => 'receptionist']
        );

        try {
            match ($action) {
                'add' => $controller->add(),
                'edit' => $controller->edit(101),
                'delete' => $controller->delete(101),
            };
            self::fail("Receptionist must not execute schedules.$action.");
        } catch (ForbiddenException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }
    public static function flows(): array
    {
        return [
            ['admin_add', 'create_doctor_schedule', 'DoctorSchedule'],
            ['admin_edit', 'update_doctor_schedule', 'DoctorSchedule'],
            ['admin_delete', 'delete_doctor_schedule', 'DoctorSchedule'],
            ['doctor_add', 'request_doctor_schedule', 'DoctorSchedule'],
            ['doctor_delete', 'delete_doctor_schedule', 'DoctorSchedule'],
            ['admin_exception_add', 'create_doctor_schedule_exception', 'DoctorScheduleException'],
            ['admin_exception_approve', 'approve_doctor_schedule_exception', 'DoctorScheduleException'],
            ['admin_exception_reject', 'reject_doctor_schedule_exception', 'DoctorScheduleException'],
            ['admin_exception_delete', 'delete_doctor_schedule_exception', 'DoctorScheduleException'],
            ['doctor_exception_add', 'request_doctor_schedule_exception', 'DoctorScheduleException'],
            ['doctor_exception_delete', 'delete_doctor_schedule_exception_request', 'DoctorScheduleException'],
        ];
    }

    #[DataProvider('flows')]
    public function testAuditCommitsWithEveryMutation(string $flow, string $action, string $entityType): void
    {
        [$subject, $state] = $this->fixture($flow);
        $this->runFlow($subject, $flow);
        self::assertSame(str_ends_with($flow, '_add') ? 201 : 200, $subject->getResponse()->getStatusCode());
        self::assertSame(1, $state->transactions);
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);
        $count = in_array($flow, ['admin_add', 'doctor_add'], true) ? 2 : 1;
        self::assertCount($count, $state->audits);
        foreach ($state->audits as $index => $audit) {
            self::assertSame(12, $audit['user_id']);
            self::assertSame($action, $audit['action']);
            self::assertSame($entityType, $audit['entity_type']);
            self::assertSame($entityType === 'DoctorScheduleException' ? 201 : 101 + $index, $audit['entity_id']);
            self::assertNull($audit['ip_address']);
            if ($flow === 'admin_add') {
                self::assertSame(['doctor_id' => 3, 'day_of_week' => $index + 1], $audit['metadata']);
            } elseif ($flow === 'admin_exception_add') {
                self::assertSame(['doctor_id' => 3, 'exception_type' => 'leave'], $audit['metadata']);
            } elseif ($flow === 'admin_edit') {
                self::assertSame('08:00', $audit['metadata']['before']['start_time']);
                self::assertSame('09:00', $audit['metadata']['after']['start_time']);
                self::assertSame($state->schedules[101], $audit['metadata']['after']);
            } else {
                self::assertSame([], $audit['metadata']);
            }
        }
    }

    #[DataProvider('flows')]
    public function testAuditFailureRollsBackMutation(string $flow, string $action, string $entityType): void
    {
        [$subject, $state] = $this->fixture($flow, 'audit');
        $originalSchedules = $state->schedules;
        $originalExceptions = $state->exceptions;
        try {
            $this->runFlow($subject, $flow);
            self::fail('Audit failure must escape the business error handler.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_AUDIT_FAILED', $exception->getMessage());
            self::assertSame('SCHEDULE_HAS_BOOKINGS', $exception->getPrevious()?->getMessage());
        }
        self::assertSame($originalSchedules, $state->schedules);
        self::assertSame($originalExceptions, $state->exceptions);
        self::assertSame([], $state->audits);
        self::assertSame(0, $state->commits);
        self::assertSame(1, $state->rollbacks);
        self::assertSame(in_array($flow, ['admin_add', 'doctor_add'], true) ? 2 : 1, $state->auditAttempts);
    }

    #[DataProvider('flows')]
    public function testAuditRollbackExceptionIsNotMappedToBusinessConflict(string $flow, string $action, string $entityType): void
    {
        [$subject, $state] = $this->fixture($flow, 'audit_rollback');
        try {
            $this->runFlow($subject, $flow);
            self::fail('Rollback failure must not be reported as a business error.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_AUDIT_ROLLBACK_FAILED', $exception->getMessage());
            self::assertSame('SCHEDULE_HAS_BOOKINGS', $exception->getPrevious()?->getMessage());
        }
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
    }

    public static function mismatchFlows(): array
    {
        return [['admin_add'], ['doctor_delete'], ['admin_exception_approve'], ['doctor_exception_delete']];
    }

    #[DataProvider('mismatchFlows')]
    public function testDifferentAuditConnectionRollsBack(string $flow): void
    {
        [$subject, $state] = $this->fixture($flow, 'mismatch');
        $schedules = $state->schedules;
        $exceptions = $state->exceptions;
        try {
            $this->runFlow($subject, $flow);
            self::fail('Audit connection mismatch must fail.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_AUDIT_FAILED', $exception->getMessage());
            self::assertSame('AUDIT_CONNECTION_MISMATCH', $exception->getPrevious()?->getMessage());
        }
        self::assertSame($schedules, $state->schedules);
        self::assertSame($exceptions, $state->exceptions);
        self::assertSame(0, $state->auditAttempts);
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
    }

    public function testAlreadyReviewedExceptionDoesNotWriteAudit(): void
    {
        [$controller, $state] = $this->fixture('admin_exception_approve', 'reviewed');
        $controller->approveException(201);
        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame(0, $state->auditAttempts);
        self::assertSame([], $state->audits);
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
    }

    #[DataProvider('flows')]
    public function testMutationFailureDoesNotInvokeAudit(string $flow, string $action, string $entityType): void
    {
        [$subject, $state] = $this->fixture($flow, 'mutation');
        $schedules = $state->schedules;
        $exceptions = $state->exceptions;
        try {
            $this->runFlow($subject, $flow);
            self::assertSame(422, $subject->getResponse()->getStatusCode());
        } catch (RuntimeException $exception) {
            self::assertSame('synthetic mutation failure', $exception->getMessage());
        }
        self::assertSame($schedules, $state->schedules);
        self::assertSame($exceptions, $state->exceptions);
        self::assertSame(0, $state->auditAttempts);
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
    }

    public static function legacyFlows(): array
    {
        return [['create'], ['review'], ['delete']];
    }

    #[DataProvider('legacyFlows')]
    public function testLegacyServiceCallWithoutAuditCallback(string $operation): void
    {
        [$subject, $state, $service] = $this->fixture('admin_exception_approve');
        if ($operation === 'create') {
            $result = $service->create(3, '2099-01-03T09:00', '2099-01-03T10:00', 'leave', 'Synthetic', 12, false);
            self::assertSame('pending', $result['status']);
        } elseif ($operation === 'review') {
            $result = $service->review(201, 12, false);
            self::assertSame('rejected', $result['status']);
        } else {
            $service->delete(201);
            self::assertArrayNotHasKey(201, $state->exceptions);
        }
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertSame(0, $state->auditAttempts);
        self::assertSame([], $state->audits);
    }

    public static function externalTransactionFlows(): array
    {
        return [
            ['admin_add', 'existing'], ['doctor_add', 'existing'],
            ['admin_exception_approve', 'existing'], ['doctor_exception_delete', 'existing'],
            ['admin_add', 'driver_existing'], ['doctor_add', 'driver_existing'],
            ['admin_exception_approve', 'driver_existing'], ['doctor_exception_delete', 'driver_existing'],
        ];
    }

    #[DataProvider('externalTransactionFlows')]
    public function testExistingTransactionIsNotNestedOrRolledBack(string $flow, string $failure): void
    {
        [$subject, $state] = $this->fixture($flow, $failure);
        try {
            $this->runFlow($subject, $flow);
            self::fail('External transaction must not be nested.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_ALREADY_ACTIVE', $exception->getMessage());
        }
        self::assertSame(0, $state->transactions);
        self::assertSame(0, $state->rollbacks);
    }

    #[DataProvider('flows')]
    public function testUnconfirmedBeginStopsBeforeMutation(string $flow, string $action, string $entityType): void
    {
        [$subject, $state] = $this->fixture($flow, 'begin_unconfirmed');
        try {
            $this->runFlow($subject, $flow);
            self::fail('Unconfirmed transaction must stop before mutation.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_NOT_ACTIVE', $exception->getMessage());
        }
        self::assertSame(0, $state->mutations);
        self::assertSame(0, $state->auditAttempts);
        self::assertSame(0, $state->commits);
    }

    private function fixture(string $flow, ?string $failure = null): array
    {
        $schedule = [
            'id' => 101, 'doctor_id' => 3, 'day_of_week' => 1, 'shift' => 'morning',
            'start_time' => '08:00', 'end_time' => '11:00', 'slot_duration_minutes' => 20,
            'max_capacity_percent' => 90, 'room' => 'A', 'status' => 'approved', 'is_active' => true,
        ];
        $exception = [
            'id' => 201, 'doctor_id' => 3, 'starts_at' => new FrozenTime('2099-01-03 09:00:00'),
            'ends_at' => new FrozenTime('2099-01-03 10:00:00'), 'exception_type' => 'leave',
            'status' => $failure === 'reviewed' ? 'approved' : 'pending', 'created_by' => 12, 'reason' => 'Synthetic',
        ];
        $state = (object)[
            'active' => $failure === 'existing', 'transactions' => 0, 'commits' => 0, 'rollbacks' => 0,
            'schedules' => in_array($flow, ['admin_add', 'doctor_add'], true) ? [] : [101 => $schedule],
            'exceptions' => [201 => $exception], 'pendingSchedules' => [], 'pendingExceptions' => [],
            'audits' => [], 'pendingAudits' => [], 'auditAttempts' => 0, 'nextScheduleId' => 101, 'mutations' => 0,
        ];
        $driver = $this->createMock(Driver::class);
        $driver->method('inTransaction')->willReturnCallback(
            fn() => $failure === 'driver_existing' || ($state->active && $failure !== 'begin_unconfirmed')
        );
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['getWriteDriver', 'inTransaction', 'begin', 'commit', 'rollback', 'execute'])->getMock();
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')->willReturnCallback(fn() => $state->active);
        $connection->method('begin')->willReturnCallback(function () use ($state): void {
            self::assertFalse($state->active);
            $state->transactions++;
            $state->active = true;
            $state->pendingSchedules = $state->schedules;
            $state->pendingExceptions = $state->exceptions;
        });
        $connection->method('commit')->willReturnCallback(function () use ($state): bool {
            $state->schedules = $state->pendingSchedules;
            $state->exceptions = $state->pendingExceptions;
            $state->audits = array_merge($state->audits, $state->pendingAudits);
            $state->pendingAudits = [];
            $state->commits++;
            $state->active = false;
            return true;
        });
        $connection->method('rollback')->willReturnCallback(function ($toBeginning) use ($state, $failure): bool {
            self::assertFalse($toBeginning);
            $state->rollbacks++;
            if ($failure === 'audit_rollback') {
                throw new RuntimeException('SCHEDULE_HAS_BOOKINGS');
            }
            $state->pendingAudits = [];
            $state->active = false;
            return true;
        });
        $connection->method('execute')->willReturnCallback(function (string $sql): StatementInterface {
            $row = false;
            if (str_contains($sql, 'SELECT doctor_id, day_of_week FROM doctor_schedules')) {
                $row = ['doctor_id' => 3, 'day_of_week' => 1];
            } elseif (str_contains($sql, 'SELECT id FROM doctor_schedules WHERE')) {
                $row = ['id' => 101];
            } elseif (str_contains($sql, 'SELECT doctor_id FROM doctor_schedule_exceptions')) {
                $row = ['doctor_id' => 3];
            }
            $statement = $this->createMock(StatementInterface::class);
            $statement->method('fetch')->willReturn($row);
            return $statement;
        });
        $empty = $this->createMock(ResultSetInterface::class);
        $empty->method('valid')->willReturn(false);
        $query = $this->createMock(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('all')->willReturn($empty);
        $doctorsQuery = $this->createMock(SelectQuery::class);
        $doctorsQuery->method('where')->willReturnSelf();
        $doctorsQuery->method('first')->willReturn(new Entity(['id' => 3]));
        $doctorsQuery->method('firstOrFail')->willReturn(new Entity(['id' => 3]));
        $doctors = $this->createMock(Table::class);
        $doctors->method('find')->willReturn($doctorsQuery);
        $appointments = $this->createMock(Table::class);
        $appointments->method('find')->willReturn($query);
        $appointments->method('getConnection')->willReturn($connection);
        $schedules = $this->createMock(Table::class);
        $schedules->method('getConnection')->willReturn($connection);
        $schedules->method('find')->willReturn($query);
        $schedules->method('newEmptyEntity')->willReturnCallback(fn() => new Entity());
        $schedules->method('newEntity')->willReturnCallback(fn(array $data) => new Entity($data));
        $schedules->method('patchEntity')->willReturnCallback(function ($entity, array $data) {
            $entity->set($data);
            return $entity;
        });
        $schedules->method('get')->willReturnCallback(fn($id) => new Entity($state->pendingSchedules[$id]));
        $schedules->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure) {
            self::assertTrue($state->active);
            self::assertSame(['atomic' => false], $options);
            if ($failure === 'mutation') {
                throw new RuntimeException('synthetic mutation failure');
            }
            $state->mutations++;
            if (!$entity->id) {
                $entity->id = $state->nextScheduleId++;
            }
            $state->pendingSchedules[$entity->id] = $entity->toArray();
            return $entity;
        });
        $schedules->method('deleteOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure): bool {
            self::assertTrue($state->active);
            self::assertSame(['atomic' => false], $options);
            if ($failure === 'mutation') {
                throw new RuntimeException('synthetic mutation failure');
            }
            $state->mutations++;
            unset($state->pendingSchedules[$entity->id]);
            return true;
        });
        $exceptions = $this->createMock(Table::class);
        $exceptions->method('getConnection')->willReturn($connection);
        $exceptions->method('newEntity')->willReturnCallback(fn(array $data) => new Entity($data));
        $exceptions->method('get')->willReturnCallback(fn($id) => new Entity($state->pendingExceptions[$id]));
        $exceptions->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure) {
            self::assertTrue($state->active);
            self::assertSame(['atomic' => false], $options);
            if ($failure === 'mutation') {
                throw new RuntimeException('synthetic mutation failure');
            }
            $state->mutations++;
            $entity->id = 201;
            $state->pendingExceptions[201] = $entity->toArray();
            return $entity;
        });
        $exceptions->method('deleteOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure): bool {
            self::assertTrue($state->active);
            self::assertSame(['atomic' => false], $options);
            if ($failure === 'mutation') {
                throw new RuntimeException('synthetic mutation failure');
            }
            $state->mutations++;
            unset($state->pendingExceptions[$entity->id]);
            return true;
        });
        $audits = $this->createMock(Table::class);
        $audits->method('getConnection')->willReturn(
            $failure === 'mismatch' ? $this->createMock(Connection::class) : $connection
        );
        $audits->method('newEntity')->willReturnCallback(fn(array $data) => new Entity($data));
        $audits->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure, $flow, $connection, $audits) {
            self::assertTrue($state->active);
            self::assertGreaterThan(0, $state->mutations);
            self::assertSame($connection, $audits->getConnection());
            self::assertSame(['atomic' => false], $options);
            $state->auditAttempts++;
            $failAt = in_array($flow, ['admin_add', 'doctor_add'], true) ? 2 : 1;
            if (in_array($failure, ['audit', 'audit_rollback'], true) && $state->auditAttempts === $failAt) {
                throw new RuntimeException('SCHEDULE_HAS_BOOKINGS');
            }
            $state->pendingAudits[] = $entity->toArray();
            return $entity;
        });
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['Doctors', [], $doctors], ['DoctorSchedules', [], $schedules],
            ['DoctorScheduleExceptions', [], $exceptions], ['Appointments', [], $appointments],
            ['AuditLogs', [], $audits],
        ]);
        $service = new DoctorScheduleExceptionService();
        $service->setTableLocator($locator);
        Configure::write('App.encoding', 'UTF-8');
        $request = new ServerRequest([
            'url' => '/', 'method' => 'POST', 'post' => [
                'doctor_id' => 3, 'days_of_week' => $flow === 'admin_edit' ? [1] : [1, 2], 'shift' => 'morning',
                'start_time' => '09:00', 'end_time' => '11:00', 'room' => 'B',
                'starts_at' => '2099-01-03T09:00', 'ends_at' => '2099-01-03T10:00',
                'exception_type' => 'leave', 'reason' => 'Synthetic',
            ],
        ]);
        $doctor = str_starts_with($flow, 'doctor_');
        $controller = $doctor ? new ScheduleController($request) : new SchedulesController($request);
        $controller->setTableLocator($locator);
        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue(
            $controller,
            ['sub' => 12, 'role' => $doctor ? 'doctor' : 'admin']
        );
        return [$controller, $state, $service];
    }

    private function runFlow(SchedulesController|ScheduleController $subject, string $flow): void
    {
        match ($flow) {
            'admin_add', 'doctor_add' => $subject->add(),
            'admin_edit' => $subject->edit(101),
            'admin_delete', 'doctor_delete' => $subject->delete(101),
            'admin_exception_add', 'doctor_exception_add' => $subject->addException(),
            'admin_exception_approve' => $subject->approveException(201),
            'admin_exception_reject' => $subject->rejectException(201),
            'admin_exception_delete', 'doctor_exception_delete' => $subject->removeException(201),
        };
    }
}
