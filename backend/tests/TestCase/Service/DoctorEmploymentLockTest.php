<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Controller\Api\Admin\DoctorsController;
use App\Service\AppointmentService;
use App\Service\DoctorEmploymentLock;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Datasource\FactoryLocator;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DoctorEmploymentLockTest extends TestCase
{
    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
    }

    public function testLockRequiresActiveTransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(false);
        $connection->expects(self::never())->method('execute');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('DOCTOR_EMPLOYMENT_TRANSACTION_REQUIRED');
        DoctorEmploymentLock::acquire($connection, 52);
    }

    public static function deactivationActions(): array
    {
        return [['edit'], ['delete']];
    }

    #[DataProvider('deactivationActions')]
    public function testDoctorStatusWritersAcquireTheSameLockBeforeReading(string $action): void
    {
        $trace = [];
        $connection = $this->connection($trace);
        $doctor = new Entity(['id' => 52, 'employment_status' => 'active']);
        $doctors = $this->createMock(Table::class);
        $doctors->method('getConnection')->willReturn($connection);
        $doctors->expects(self::once())->method('get')->willReturnCallback(
            static function () use (&$trace, $doctor): Entity {
                $trace[] = 'get_doctor';
                return $doctor;
            }
        );
        if ($action === 'edit') {
            $doctors->expects(self::once())->method('patchEntity')->willReturnCallback(
                static function ($entity, array $data) {
                    $entity->employment_status = $data['employment_status'];
                    return $entity;
                }
            );
        }
        $doctors->expects(self::once())->method('saveOrFail')->willReturn($doctor);

        $profiles = $this->createStub(Table::class);
        $profiles->method('getConnection')->willReturn($connection);

        $audit = $this->createStub(Table::class);
        $audit->method('getConnection')->willReturn($connection);

        $auditEntity = new Entity();
        $audit->method('newEntity')->willReturn($auditEntity);
        $audit->method('saveOrFail')->willReturn($auditEntity);

        $locator = $this->locator([
            'Doctors' => $doctors,
            'DoctorProfiles' => $profiles,
            'AuditLogs' => $audit,
        ]);
        $request = (new ServerRequest())->withParsedBody(['employment_status' => 'inactive']);
        $controller = new class($request) extends DoctorsController {
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'admin']; }
        };
        $controller->setTableLocator($locator);
        $controller->authenticate();
        try {
            $previous = FactoryLocator::get('Table');
        } catch (\InvalidArgumentException) {
            $previous = null;
        }
        FactoryLocator::add('Table', $locator);
        try {
            $controller->$action(52);
        } finally {
            if ($previous === null) {
                FactoryLocator::drop('Table');
            } else {
                FactoryLocator::add('Table', $previous);
            }
        }

        self::assertSame(['lock:mcs:doctor-employment:52', 'get_doctor'], $trace);
        self::assertSame('inactive', $doctor->employment_status);
        self::assertSame(200, $controller->getResponse()->getStatusCode());
    }

    public static function transferConnectionCases(): array
    {
        return [
            'same connection' => [true, 'DOCTOR_NOT_AVAILABLE'],
            'different connection' => [false, 'DOCTOR_CONNECTION_MISMATCH'],
        ];
    }

    #[DataProvider('transferConnectionCases')]
    public function testTransferLocksEmploymentBeforeCheckingActiveStatus(bool $sameConnection, string $expected): void
    {
        $trace = [];
        $connection = $this->connection($trace);
        $appointment = new Entity([
            'doctor_id' => 51, 'patient_id' => 3, 'status' => 'confirmed',
            'cancellation_requested_at' => null,
        ]);
        $appointments = $this->createMock(Table::class);
        $appointments->method('getConnection')->willReturn($connection);
        $appointments->method('get')->willReturn($appointment);
        $appointments->expects(self::never())->method('saveOrFail');
        $doctorQuery = $this->createMock(SelectQuery::class);
        $doctorQuery->expects($sameConnection ? self::once() : self::never())->method('where')
            ->with(['id' => 52, 'employment_status' => 'active'])->willReturnSelf();
        $doctorQuery->method('first')->willReturn(null);
        $doctors = $this->createStub(Table::class);
        $doctors->method('getConnection')->willReturn($sameConnection ? $connection : $this->createMock(Connection::class));
        $doctors->method('find')->willReturn($doctorQuery);
        $settings = $this->createStub(Table::class);
        $settings->method('find')->willReturn($this->query(new Entity(['allow_online_booking' => true])));
        $service = new AppointmentService();
        $service->setTableLocator($this->locator([
            'Appointments' => $appointments, 'Doctors' => $doctors, 'ClinicSettings' => $settings,
        ]));

        try {
            $service->transferAppointmentDoctor(41, 52, null, null, 'admin', 7);
            self::fail('An inactive doctor must be rejected.');
        } catch (RuntimeException|LogicException $exception) {
            self::assertSame($expected, $exception->getMessage());
            self::assertInstanceOf($sameConnection ? RuntimeException::class : LogicException::class, $exception);
        }
        self::assertSame(['lock:mcs:doctor-employment:52', 'appointment'], $trace);
    }

    private function connection(array &$trace): Connection
    {
        $statement = $this->createStub(StatementInterface::class);
        $connection = $this->createMock(Connection::class);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $callback) => $callback($connection));
        $connection->method('execute')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$trace, $statement): StatementInterface {
                if (str_contains($sql, 'pg_advisory_xact_lock')) {
                    $trace[] = 'lock:' . $params['lock_key'];
                } else {
                    $trace[] = 'appointment';
                }
                return $statement;
            }
        );
        return $connection;
    }

    private function query(Entity $entity): SelectQuery
    {
        $query = $this->createStub(SelectQuery::class);
        $query->method('first')->willReturn($entity);
        $query->method('firstOrFail')->willReturn($entity);
        return $query;
    }

    private function locator(array $tables): LocatorInterface
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(static fn(string $alias) => $tables[$alias]);
        return $locator;
    }
}
