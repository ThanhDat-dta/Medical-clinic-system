<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\AppController;
use App\Controller\Api\Admin\MedicationsController;
use App\Controller\Api\AppointmentsController;
use App\Controller\Api\Doctor\ClinicOperationsController;
use App\Controller\Api\Doctor\OverviewController;
use App\Controller\Api\Doctor\PatientsController;
use App\Controller\Api\MedicalImagesController;
use App\Controller\Api\MedicalRecordsController;
use App\Controller\Api\PatientsController as PatientSelfController;
use App\Service\ClinicOperationsService;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\Datasource\ResultSetInterface;
use Cake\Event\Event;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\ServerRequest;
use Cake\I18n\FrozenTime;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Closure;
use ReflectionMethod;

final class ClinicalAccessBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
    }

    public static function grants(): array
    {
        return [
            'no grant' => [null, 403],
            'valid grant' => [['admin_user_id' => 7, 'patient_id' => 3, 'revoked_at' => null, 'expires_at' => null], 200],
            'out of scope' => [['admin_user_id' => 7, 'patient_id' => 4, 'revoked_at' => null, 'expires_at' => null], 403],
            'revoked' => [['admin_user_id' => 7, 'patient_id' => 3, 'revoked_at' => '2026-01-01', 'expires_at' => null], 403],
        ];
    }

    #[DataProvider('grants')]
    public function testAdminRecordLookupRequiresLivePatientScopedGrant(?array $grant, int $status): void
    {
        $record = new Entity([
            'id' => 31, 'doctor_id' => 8, 'is_published' => false,
            'appointment' => new Entity(['patient_id' => 3]),
        ]);
        $records = $this->createStub(Table::class);
        $records->method('find')->willReturn($this->query($record));
        $grantQuery = $this->createMock(SelectQuery::class);
        $conditions = null;
        $grantQuery->expects(self::once())->method('where')->willReturnCallback(
            static function (array $where) use (&$conditions, $grantQuery): SelectQuery {
                self::assertSame(7, $where['admin_user_id']);
                self::assertSame(3, $where['patient_id']);
                self::assertNull($where['revoked_at IS']);
                self::assertNull($where['OR']['expires_at IS']);
                self::assertInstanceOf(FrozenTime::class, $where['OR']['expires_at >']);
                $conditions = $where;
                return $grantQuery;
            }
        );
        $grantQuery->method('first')->willReturnCallback(static function () use ($grant, &$conditions): ?Entity {
            if ($grant === null || $grant['admin_user_id'] !== $conditions['admin_user_id']
                || $grant['patient_id'] !== $conditions['patient_id']
                || $grant['revoked_at'] !== null
                || ($grant['expires_at'] !== null && $grant['expires_at'] <= $conditions['OR']['expires_at >'])
            ) {
                return null;
            }
            return new Entity($grant);
        });
        $grants = $this->createStub(Table::class);
        $grants->method('find')->willReturn($grantQuery);
        $controller = new class(new ServerRequest()) extends MedicalRecordsController {
            public array $audit = [];
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'admin']; }
            protected function logSensitiveAccess(string $action, string $resourceType, ?int $resourceId, bool $allowed, ?Connection $connection = null): void
            {
                $this->audit[] = [$action, $resourceType, $resourceId, $allowed];
            }
        };
        $controller->setTableLocator($this->locator(['MedicalRecords' => $records, 'AdminClinicalRecordGrants' => $grants]));
        $controller->authenticate();
        $controller->view(31);

        self::assertSame($status, $controller->getResponse()->getStatusCode());
        self::assertSame([['view_medical_record', 'MedicalRecord', 31, $status === 200]], $controller->audit);
        self::assertSame($status === 200 ? $record : null, $controller->viewBuilder()->getVar('medical_record'));
    }

    public function testReceptionistCannotReadRecord(): void
    {
        $controller = new class(new ServerRequest()) extends MedicalRecordsController {
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'receptionist']; }
            protected function logSensitiveAccess(string $action, string $resourceType, ?int $resourceId, bool $allowed, ?Connection $connection = null): void {}
        };
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('get');
        $controller->setTableLocator($locator);
        $controller->authenticate();
        $controller->view(31);

        self::assertSame(403, $controller->getResponse()->getStatusCode());
        self::assertNull($controller->viewBuilder()->getVar('medical_record'));
    }

    public static function patientRecordCases(): array
    {
        return [
            'own published' => [3, true, 200],
            'own draft' => [3, false, 403],
            'other patient' => [4, true, 403],
        ];
    }

    #[DataProvider('patientRecordCases')]
    public function testPatientCanReadOnlyOwnPublishedRecord(int $owner, bool $published, int $status): void
    {
        $record = new Entity([
            'id' => 31, 'is_published' => $published, 'appointment' => new Entity(['patient_id' => $owner]),
        ]);
        $records = $this->createStub(Table::class);
        $records->method('find')->willReturn($this->query($record));
        $patients = $this->createStub(Table::class);
        $patients->method('find')->willReturn($this->query(new Entity(['id' => 3])));
        $controller = new class(new ServerRequest()) extends MedicalRecordsController {
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'patient']; }
            protected function logSensitiveAccess(string $action, string $resourceType, ?int $resourceId, bool $allowed, ?Connection $connection = null): void {}
        };
        $controller->setTableLocator($this->locator(['MedicalRecords' => $records, 'Patients' => $patients]));
        $controller->authenticate();
        $controller->view(31);

        self::assertSame($status, $controller->getResponse()->getStatusCode());
        self::assertSame($status === 200 ? $record : null, $controller->viewBuilder()->getVar('medical_record'));
    }

    public function testAdminAppointmentDoesNotSerializeClinicalAssociationOrVisitNote(): void
    {
        $appointment = new Entity(['id' => 41, 'doctor_visit_note' => 'Synthetic clinical note']);
        $table = $this->createMock(Table::class);
        $table->expects(self::once())->method('get')->willReturnCallback(
            static function ($id, $finder, $cache, $cacheKey, ...$args) use ($appointment): Entity {
                self::assertSame(41, $id);
                $contain = $args['contain'] ?? $args[0];
                self::assertNotContains('MedicalRecords', $contain);
                self::assertArrayNotHasKey('MedicalRecords', $contain);
                return $appointment;
            }
        );
        $controller = new class(new ServerRequest()) extends AppointmentsController {
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'admin']; }
        };
        $controller->setTableLocator($this->locator(['Appointments' => $table]));
        $controller->authenticate();
        $controller->view(41);

        self::assertNull($controller->viewBuilder()->getVar('appointment')->doctor_visit_note);
    }

    public function testInactiveDoctorWithAuthenticatedIdentityIsDenied(): void
    {
        $doctors = $this->createMock(Table::class);
        $doctors->expects(self::once())->method('exists')
            ->with(['user_id' => 7, 'employment_status' => 'active'])->willReturn(false);
        $controller = new class(new ServerRequest()) extends AppController {
            public function guard(): void
            {
                $this->currentUser = ['sub' => 7, 'role' => 'doctor'];
                $this->requireActiveDoctor();
            }
        };
        $controller->setTableLocator($this->locator(['Doctors' => $doctors]));

        $this->expectException(ForbiddenException::class);
        $controller->guard();
    }

    public function testActiveDoctorPassesClinicalGuard(): void
    {
        $doctors = $this->createMock(Table::class);
        $doctors->expects(self::once())->method('exists')
            ->with(['user_id' => 7, 'employment_status' => 'active'])->willReturn(true);
        $controller = new class(new ServerRequest()) extends AppController {
            public function guard(): void
            {
                $this->currentUser = ['sub' => 7, 'role' => 'doctor'];
                $this->requireActiveDoctor();
            }
        };
        $controller->setTableLocator($this->locator(['Doctors' => $doctors]));
        $controller->guard();
    }

    public function testEncounterClinicalJoinRequiresRecordDoctorToMatch(): void
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('fetch')->willReturn(false);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('execute')->with(
            self::stringContains('mr.encounter_id = e.id AND mr.doctor_id = e.doctor_id'),
            ['encounter_id' => 14, 'doctor_id' => 8]
        )->willReturn($statement);
        $encounters = $this->createStub(Table::class);
        $encounters->method('getConnection')->willReturn($connection);
        $service = new ClinicOperationsService();
        $service->setTableLocator($this->locator(['Encounters' => $encounters]));
        self::assertNull($service->encounter(14, 8));
    }

    public function testPatientPrescriptionListRequiresOwnPublishedRecords(): void
    {
        $patientQuery = $this->createStub(SelectQuery::class);
        $patientQuery->method('where')->willReturnSelf();
        $patientQuery->method('firstOrFail')->willReturn(new Entity(['id' => 3]));
        $patients = $this->createStub(Table::class);
        $patients->method('find')->willReturn($patientQuery);
        $scope = $this->createMock(SelectQuery::class);
        $scope->expects(self::once())->method('where')->with(['Appointments.patient_id' => 3])->willReturnSelf();
        $result = $this->createStub(ResultSetInterface::class);
        $result->method('toArray')->willReturn([]);
        $query = $this->createMock(SelectQuery::class);
        $query->method('contain')->willReturnSelf();
        $query->method('order')->willReturnSelf();
        $query->method('all')->willReturn($result);
        $query->expects(self::once())->method('where')->with(['MedicalRecords.is_published' => true])->willReturnSelf();
        $query->expects(self::once())->method('matching')->willReturnCallback(
            static function (string $association, Closure $callback) use ($scope, $query): SelectQuery {
                self::assertSame('MedicalRecords.Appointments', $association);
                $callback($scope);
                return $query;
            }
        );
        $prescriptions = $this->createStub(Table::class);
        $prescriptions->method('find')->willReturn($query);
        $controller = new class(new ServerRequest()) extends PatientSelfController {
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'patient']; }
        };
        $controller->setTableLocator($this->locator(['Patients' => $patients, 'Prescriptions' => $prescriptions]));
        $controller->authenticate();
        $controller->myPrescriptions();
        self::assertSame([], $controller->viewBuilder()->getVar('prescriptions'));
    }

    public function testPatientCanPassMedicalRecordsBeforeFilterWithoutDoctorLookup(): void
    {
        $key = bin2hex(random_bytes(32));
        Configure::write('Jwt.secret', $key);

        $token = JWT::encode([
            'sub' => 7,
            'role' => 'patient',
            'iat' => time(),
            'exp' => time() + 300,
        ], $key, 'HS256');

        $request = (new ServerRequest([
            'params' => ['action' => 'index'],
        ]))->withHeader('Authorization', 'Bearer ' . $token);

        $userQuery = $this->createStub(SelectQuery::class);
        $userQuery->method('select')->willReturnSelf();
        $userQuery->method('where')->willReturnSelf();
        $userQuery->method('first')->willReturn(
            new Entity([
                'id' => 7,
                'role' => 'patient',
                'is_active' => true,
            ])
        );

        $users = $this->createStub(Table::class);
        $users->method('find')->willReturn($userQuery);

        $doctors = $this->createMock(Table::class);
        $doctors->expects(self::never())->method('exists');

        $controller = new MedicalRecordsController($request);
        $controller->setTableLocator(
            $this->locator([
                'Users' => $users,
                'Doctors' => $doctors,
            ])
        );

        $controller->beforeFilter(
            new Event('Controller.beforeFilter', $controller)
        );

        self::assertSame(200, $controller->getResponse()->getStatusCode());
    }

    public static function protectedDoctorControllers(): array
    {
        return [
            [AppointmentsController::class],
            [MedicalRecordsController::class],
            [MedicalImagesController::class],
            [PatientsController::class],
            [OverviewController::class],
            [ClinicOperationsController::class],
        ];
    }

    #[DataProvider('protectedDoctorControllers')]
    public function testValidDoctorTokenIsDeniedAfterDeactivation(string $class): void
    {
        $key = bin2hex(random_bytes(32));
        Configure::write('Jwt.secret', $key);
        $token = JWT::encode(['sub' => 7, 'role' => 'doctor', 'iat' => time(), 'exp' => time() + 300], $key, 'HS256');
        $request = (new ServerRequest(['params' => ['action' => 'view']]))
            ->withHeader('Authorization', 'Bearer ' . $token);
        $userQuery = $this->createStub(SelectQuery::class);
        $userQuery->method('select')->willReturnSelf();
        $userQuery->method('where')->willReturnSelf();
        $userQuery->method('first')->willReturn(new Entity(['id' => 7, 'role' => 'doctor', 'is_active' => true]));
        $users = $this->createStub(Table::class);
        $users->method('find')->willReturn($userQuery);
        $doctors = $this->createMock(Table::class);
        $doctors->expects(self::once())->method('exists')
            ->with(['user_id' => 7, 'employment_status' => 'active'])->willReturn(false);
        $controller = new $class($request);
        $controller->setTableLocator($this->locator(['Users' => $users, 'Doctors' => $doctors]));

        $this->expectException(ForbiddenException::class);
        $controller->beforeFilter(new Event('Controller.beforeFilter', $controller));
    }

    public function testDispensingProjectionExcludesRecordAndAllergyDetails(): void
    {
        $patient = new Entity([
            'full_name' => 'Synthetic patient',
            'patient_allergies' => [new Entity(['allergen' => 'synthetic allergen', 'reaction' => 'secret reaction'])],
        ]);
        $record = new Entity([
            'clinical_notes' => 'secret note',
            'diagnosis' => 'secret diagnosis',
            'encounter' => new Entity(['patient' => $patient]),
            'doctor' => new Entity(['doctor_profile' => new Entity(['display_name' => 'Synthetic doctor'])]),
        ]);
        $prescription = new Entity([
            'id' => 10, 'created_at' => '2026-01-01', 'dispensing_status' => 'prescribed',
            'medical_record' => $record,
            'prescription_items' => [new Entity([
                'id' => 11, 'medication_id' => 12, 'medication_name' => 'Synthetic medicine',
                'dosage' => '1', 'instructions' => 'daily', 'total_quantity' => 2,
                'medication' => new Entity([
                    'name' => 'Synthetic medicine', 'generic_name' => 'synthetic allergen',
                    'description' => null, 'indication' => 'synthetic', 'dispensing_unit' => 'unit',
                ]),
            ])],
        ]);
        $controller = new MedicationsController(new ServerRequest());
        $data = (new ReflectionMethod(MedicationsController::class, 'dispensingData'))->invoke($controller, $prescription);

        self::assertSame('Synthetic patient', $data['patient_name']);
        self::assertSame(['Synthetic medicine'], $data['allergy_warnings']);
        self::assertArrayNotHasKey('medical_record', $data);
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret note', $json);
        self::assertStringNotContainsString('secret diagnosis', $json);
        self::assertStringNotContainsString('synthetic allergen', $json);
        self::assertStringNotContainsString('secret reaction', $json);
    }

    private function query(Entity $entity): SelectQuery
    {
        $query = $this->createStub(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('contain')->willReturnSelf();
        $query->method('first')->willReturn($entity);
        return $query;
    }

    private function locator(array $tables): LocatorInterface
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(static fn(string $alias) => $tables[$alias]);
        return $locator;
    }
}
