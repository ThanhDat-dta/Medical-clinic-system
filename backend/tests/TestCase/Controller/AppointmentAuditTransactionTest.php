<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\AppointmentsController;
use App\Controller\AppController;
use App\Service\AppointmentService;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Datasource\ConnectionManager;
use Cake\Datasource\FactoryLocator;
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

final class AppointmentAuditTransactionTest extends TestCase
{
    private ?LocatorInterface $previousLocator = null;
    private ?string $previousDefaultAlias = null;
    private const CONNECTION_NAME = 'appointment_audit_unit_mock';

    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
        try {
            $this->previousLocator = FactoryLocator::get('Table');
        } catch (\InvalidArgumentException) {
            $this->previousLocator = null;
        }
        $this->previousDefaultAlias = ConnectionManager::aliases()['default'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->previousLocator === null) {
            FactoryLocator::drop('Table');
        } else {
            FactoryLocator::add('Table', $this->previousLocator);
        }
        ConnectionManager::dropAlias('default');
        if ($this->previousDefaultAlias !== null) {
            ConnectionManager::alias($this->previousDefaultAlias, 'default');
        }
        ConnectionManager::drop(self::CONNECTION_NAME);
    }

    public static function flows(): array
    {
        return [
            'confirm' => ['confirm', 'confirm_appointment'],
            'approve cancellation' => ['approve_cancellation', 'approve_doctor_cancellation'],
            'reject cancellation' => ['reject_cancellation', 'reject_doctor_cancellation'],
            'admin cancel' => ['admin_cancel', 'cancel_appointment'],
            'doctor request' => ['doctor_cancel', 'request_appointment_cancellation'],
            'patient cancel' => ['patient_cancel', 'cancel_appointment'],
            'reschedule' => ['reschedule', 'reschedule_appointment'],
        ];
    }

    #[DataProvider('flows')]
    public function testAuditAndAppointmentCommitTogether(string $flow, string $action): void
    {
        [$subject, $state] = $this->fixture($flow);
        $this->runFlow($subject, $flow);

        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertCount(1, $state->audits);
        self::assertSame($action, $state->audits[0]['action']);
        self::assertSame('Appointment', $state->audits[0]['entity_type']);
        self::assertSame(41, $state->audits[0]['entity_id']);
        self::assertSame(12, $state->audits[0]['user_id']);
        self::assertSame($this->expectedMetadata($flow), $state->audits[0]['metadata']);
        if ($flow === 'confirm') {
            self::assertSame('127.0.0.1', $state->audits[0]['ip_address']);
            self::assertSame('confirmed', $state->stored['status']);
        } else {
            self::assertNull($state->audits[0]['ip_address']);
        }
        if (in_array($flow, ['approve_cancellation', 'admin_cancel', 'patient_cancel'], true)) {
            self::assertSame('cancelled', $state->stored['status']);
        } elseif ($flow === 'doctor_cancel') {
            self::assertNotNull($state->stored['cancellation_requested_at']);
        } elseif ($flow === 'reject_cancellation') {
            self::assertNull($state->stored['cancellation_requested_at']);
        } elseif ($flow === 'reschedule') {
            self::assertSame('2099-01-03T10:00:00+00:00', $state->stored['scheduled_at']->toIso8601String());
        }
    }

    #[DataProvider('flows')]
    public function testAuditFailureRollsBackWithoutBusinessConflict(string $flow, string $action): void
    {
        [$subject, $state] = $this->fixture($flow, 'audit');
        $original = $state->stored;
        try {
            $this->runFlow($subject, $flow);
            self::fail('Audit failure must escape the business conflict handler.');
        } catch (LogicException $exception) {
            self::assertSame('APPOINTMENT_AUDIT_FAILED', $exception->getMessage());
            self::assertSame('synthetic audit failure', $exception->getPrevious()?->getMessage());
        }
        self::assertSame($original, $state->stored);
        self::assertSame([], $state->audits);
        self::assertSame(0, $state->commits);
        self::assertSame(1, $state->rollbacks);
        self::assertSame(1, $state->auditAttempts);
    }

    #[DataProvider('flows')]
    public function testRollbackExceptionAfterAuditFailureIsNotBusinessConflict(string $flow, string $action): void
    {
        [$subject, $state] = $this->fixture($flow, 'audit_rollback');
        try {
            $this->runFlow($subject, $flow);
            self::fail('Rollback failure must not become a business conflict.');
        } catch (LogicException $exception) {
            self::assertSame('APPOINTMENT_AUDIT_ROLLBACK_FAILED', $exception->getMessage());
            self::assertSame('synthetic audit failure', $exception->getPrevious()?->getMessage());
        }
        self::assertSame(1, $state->rollbacks);
        self::assertSame(0, $state->commits);
        self::assertSame(1, $state->auditAttempts);
    }

    #[DataProvider('flows')]
    public function testRejectedRequestDoesNotWriteAudit(string $flow, string $action): void
    {
        [$subject, $state] = $this->fixture($flow, 'rejected');
        if ($subject instanceof AppointmentsController) {
            $this->runFlow($subject, $flow);
            self::assertSame(409, $subject->getResponse()->getStatusCode());
        } else {
            try {
                $this->runFlow($subject, $flow);
                self::fail('Invalid appointment state must be rejected.');
            } catch (RuntimeException $exception) {
                self::assertNotSame('APPOINTMENT_AUDIT_FAILED', $exception->getMessage());
            }
        }
        self::assertSame([], $state->audits);
        self::assertSame(0, $state->auditAttempts);
        self::assertSame(0, $state->commits);
    }

    #[DataProvider('flows')]
    public function testDifferentAuditConnectionRollsBackBeforeAuditWrite(string $flow, string $action): void
    {
        [$subject, $state] = $this->fixture($flow, 'mismatch');
        $original = $state->stored;
        try {
            $this->runFlow($subject, $flow);
            self::fail('A different audit connection must be rejected.');
        } catch (LogicException $exception) {
            self::assertSame('APPOINTMENT_AUDIT_FAILED', $exception->getMessage());
            self::assertSame('AUDIT_CONNECTION_MISMATCH', $exception->getPrevious()?->getMessage());
        }
        self::assertSame($original, $state->stored);
        self::assertSame([], $state->audits);
        self::assertSame(0, $state->auditAttempts);
        self::assertSame(0, $state->commits);
        self::assertSame(1, $state->rollbacks);
    }

    public static function externalTransactionCases(): array
    {
        return [
            ['doctor_cancel', 'existing'], ['doctor_cancel', 'driver_existing'],
            ['admin_cancel', 'existing'], ['admin_cancel', 'driver_existing'],
        ];
    }

    #[DataProvider('externalTransactionCases')]
    public function testExistingTransactionIsNotNestedOrRolledBack(string $flow, string $failure): void
    {
        [$subject, $state] = $this->fixture($flow, $failure);
        try {
            $this->runFlow($subject, $flow);
            self::fail('An existing transaction must not be joined.');
        } catch (LogicException $exception) {
            self::assertSame('APPOINTMENT_TRANSACTION_ALREADY_ACTIVE', $exception->getMessage());
        }
        self::assertSame(0, $state->transactions);
        self::assertSame(0, $state->rollbacks);
    }

    public static function optionalActorFlows(): array
    {
        return [['doctor_cancel'], ['patient_cancel'], ['reschedule']];
    }

    #[DataProvider('optionalActorFlows')]
    public function testServiceWithoutActorKeepsExistingNoAuditBehavior(string $flow): void
    {
        [$service, $state] = $this->fixture($flow);
        if ($flow === 'reschedule') {
            $service->rescheduleAppointment(41, '2099-01-03 10:00:00+00:00', 'patient');
        } else {
            $service->cancelAppointment(41, $flow === 'doctor_cancel' ? 'doctor' : 'patient', 'synthetic reason');
        }
        self::assertSame(1, $state->commits);
        self::assertSame([], $state->audits);
        self::assertSame(0, $state->auditAttempts);
    }

    public function testFailureAfterAuditRollsBackAuditBeforeLaterRequest(): void
    {
        [$controller, $state] = $this->fixture('confirm', 'notification_failure');
        $controller->approve(41);
        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame('pending', $state->stored['status']);
        self::assertSame([], $state->audits);
        self::assertSame(1, $state->auditAttempts);
        self::assertSame(1, $state->rollbacks);

        $controller->approve(41);
        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertSame('confirmed', $state->stored['status']);
        self::assertCount(1, $state->audits);
        self::assertSame(2, $state->auditAttempts);
        self::assertSame(1, $state->commits);
    }

    private function fixture(string $flow, ?string $failure = null): array
    {
        $pendingCancellation = in_array($flow, ['approve_cancellation', 'reject_cancellation'], true);
        $appointment = [
            'id' => 41, 'patient_id' => 2, 'doctor_id' => 3, 'doctor_schedule_id' => 91,
            'scheduled_at' => new FrozenTime('2099-01-02 10:00:00+00:00'),
            'status' => $failure === 'rejected' ? 'completed' : ($flow === 'confirm' ? 'pending' : 'confirmed'),
            'cancellation_requested_at' => $pendingCancellation ? new FrozenTime('2099-01-01 10:00:00+00:00') : null,
            'cancel_reason' => $pendingCancellation ? 'prior reason' : null,
            'cancelled_by' => $pendingCancellation ? 'doctor' : null,
            'cancelled_at' => null, 'admin_note' => null, 'room_snapshot' => 'A',
            'appointment_type' => 'regular',
            'patient' => new Entity(['user_id' => null, 'full_name' => 'Synthetic', 'user' => new Entity(['email' => 'synthetic@example.invalid'])]),
            'doctor' => new Entity(['user_id' => null]),
        ];
        $state = (object)[
            'active' => $failure === 'existing', 'transactions' => 0, 'commits' => 0, 'rollbacks' => 0,
            'stored' => $appointment, 'pending' => null, 'audits' => [], 'pendingAudit' => null, 'auditAttempts' => 0,
            'notificationFailure' => $failure === 'notification_failure',
        ];
        $driver = $this->createMock(Driver::class);
        $driver->method('inTransaction')->willReturnCallback(fn() => $state->active || $failure === 'driver_existing');
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['getWriteDriver', 'inTransaction', 'begin', 'commit', 'rollback', 'execute'])->getMock();
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')->willReturnCallback(fn() => $state->active);
        $connection->method('begin')->willReturnCallback(function () use ($state): void {
            self::assertFalse($state->active);
            $state->transactions++;
            $state->active = true;
        });
        $connection->method('commit')->willReturnCallback(function () use ($state): bool {
            $state->stored = $state->pending ?? $state->stored;
            if ($state->pendingAudit !== null) {
                $state->audits[] = $state->pendingAudit;
            }
            $state->commits++;
            $state->active = false;
            return true;
        });
        $connection->method('rollback')->willReturnCallback(function ($toBeginning) use ($state, $failure): bool {
            self::assertFalse($toBeginning);
            $state->rollbacks++;
            if ($failure === 'audit_rollback') {
                throw new RuntimeException('synthetic rollback failure');
            }
            $state->pending = null;
            $state->pendingAudit = null;
            $state->active = false;
            return true;
        });
        $connection->method('execute')->willReturnCallback(function (string $sql) use ($state): StatementInterface {
            if ($state->notificationFailure && str_contains($sql, 'UPDATE appointments')
                && str_contains($sql, 'notification_version')
            ) {
                $state->notificationFailure = false;
                throw new RuntimeException('synthetic notification failure');
            }
            $row = false;
            if (str_contains($sql, 'FROM doctor_schedules')) {
                $row = ['id' => 91, 'doctor_id' => 3, 'room' => 'A'];
            } elseif (str_contains($sql, 'notification_version') && !str_contains($sql, 'queued_jobs')) {
                $row = ['notification_version' => 1];
            } elseif (str_contains($sql, 'INSERT INTO queued_jobs')) {
                $row = ['id' => 1];
            }
            $statement = $this->createMock(StatementInterface::class);
            $statement->method('fetch')->willReturn($row);
            return $statement;
        });

        $empty = $this->createMock(ResultSetInterface::class);
        $empty->method('valid')->willReturn(false);
        $empty->method('toArray')->willReturn([]);
        $query = $this->createMock(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('contain')->willReturnSelf();
        $query->method('all')->willReturn($empty);
        $query->method('count')->willReturn(0);
        $query->method('first')->willReturnCallback(fn() => new Entity($state->pending ?? $state->stored));
        $query->method('firstOrFail')->willReturnCallback(fn() => new Entity($state->pending ?? $state->stored));
        $appointments = $this->createMock(Table::class);
        $appointments->method('getConnection')->willReturn($connection);
        $appointments->method('get')->willReturnCallback(fn() => new Entity($state->stored));
        $appointments->method('find')->willReturn($query);
        $appointments->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $connection, $appointments) {
            self::assertTrue($state->active);
            self::assertSame($connection, $appointments->getConnection());
            self::assertSame(['atomic' => false], $options);
            $state->pending = $entity->toArray();
            $state->pending['patient'] = $entity->get('patient');
            $state->pending['doctor'] = $entity->get('doctor');
            return $entity;
        });
        $settingsQuery = $this->createMock(SelectQuery::class);
        $settingsQuery->method('firstOrFail')->willReturn(new Entity([
            'allow_online_booking' => true, 'auto_email_confirmation' => false, 'require_admin_approval' => true,
            'opening_time' => '08:00:00', 'closing_time' => '18:00:00', 'default_slot_duration_minutes' => 25,
            'max_patients_per_day' => 100,
        ]));
        $settings = $this->createMock(Table::class);
        $settings->method('find')->willReturn($settingsQuery);
        $schedules = $this->createMock(Table::class);
        $schedules->method('getConnection')->willReturn($connection);
        $audits = $this->createMock(Table::class);
        $audits->method('getConnection')->willReturn(
            $failure === 'mismatch' ? $this->createMock(Connection::class) : $connection
        );
        $audits->method('newEntity')->willReturnCallback(fn(array $data) => new Entity($data));
        $audits->method('saveOrFail')->willReturnCallback(function ($entity, array $options) use ($state, $failure, $connection, $audits) {
            self::assertTrue($state->active);
            self::assertSame($connection, $audits->getConnection());
            self::assertSame(['atomic' => false], $options);
            self::assertNotNull($state->pending);
            $state->auditAttempts++;
            if (in_array($failure, ['audit', 'audit_rollback'], true)) {
                throw new RuntimeException('synthetic audit failure');
            }
            $state->pendingAudit = $entity->toArray();
            return $entity;
        });
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['Appointments', [], $appointments], ['ClinicSettings', [], $settings],
            ['DoctorSchedules', [], $schedules], ['AuditLogs', [], $audits],
        ]);
        FactoryLocator::add('Table', $locator);
        ConnectionManager::setConfig(self::CONNECTION_NAME, $connection);
        ConnectionManager::alias(self::CONNECTION_NAME, 'default');
        if (in_array($flow, ['doctor_cancel', 'patient_cancel', 'reschedule'], true)) {
            $service = new class extends AppointmentService {
                public function findAvailableSlots(
                    int $doctorId, FrozenTime $date, string $appointmentType = 'regular',
                    ?int $ignoreAppointmentId = null, ?int $ignoreWaitlistId = null,
                    ?int $ignoreHoldId = null, bool $internalBooking = false
                ): array {
                    return [['start' => $date->toIso8601String(), 'doctor_schedule_id' => 92, 'room' => 'B']];
                }
            };
            $service->setTableLocator($locator);
            return [$service, $state];
        }
        $request = new ServerRequest([
            'url' => '/', 'method' => 'PATCH', 'post' => ['reason' => 'synthetic reason'],
            'environment' => ['REMOTE_ADDR' => '127.0.0.1'],
        ]);
        $controller = new AppointmentsController($request);
        $controller->setTableLocator($locator);
        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue($controller, ['sub' => 12, 'role' => 'admin']);
        return [$controller, $state];
    }

    private function runFlow(AppointmentsController|AppointmentService $subject, string $flow): void
    {
        match ($flow) {
            'confirm', 'approve_cancellation' => $subject->approve(41),
            'reject_cancellation' => $subject->rejectCancellation(41),
            'admin_cancel' => $subject->cancel(41),
            'doctor_cancel' => $subject->cancelAppointment(41, 'doctor', 'synthetic reason', 12),
            'patient_cancel' => $subject->cancelAppointment(41, 'patient', 'synthetic reason', 12),
            'reschedule' => $subject->rescheduleAppointment(41, '2099-01-03 10:00:00+00:00', 'patient', 12),
        };
    }

    private function expectedMetadata(string $flow): array
    {
        return match ($flow) {
            'confirm' => ['status' => 'confirmed', 'doctor_schedule_id' => 91, 'room_snapshot' => 'A'],
            'admin_cancel' => ['reason' => 'synthetic reason'],
            'doctor_cancel', 'patient_cancel' => [
                'actor_role' => $flow === 'doctor_cancel' ? 'doctor' : 'patient',
                'previous_status' => 'confirmed',
                'status' => $flow === 'doctor_cancel' ? 'confirmed' : 'cancelled',
                'scheduled_at' => '2099-01-02T10:00:00+00:00',
                'reason' => 'synthetic reason',
            ],
            'reschedule' => [
                'actor_role' => 'patient', 'previous_scheduled_at' => '2099-01-02T10:00:00+00:00',
                'scheduled_at' => '2099-01-03T10:00:00+00:00',
                'previous_status' => 'confirmed', 'status' => 'pending',
            ],
            default => [],
        };
    }
}
