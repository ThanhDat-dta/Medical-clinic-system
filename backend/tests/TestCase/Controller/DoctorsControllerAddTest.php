<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\DoctorsController;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\Exception\QueryException;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PDOException;
use PHPUnit\Framework\TestCase;
use Throwable;
use Cake\Core\Configure;
use Cake\Database\FunctionsBuilder;
use Cake\ORM\Query\SelectQuery;
use Cake\Datasource\ResultSetInterface;

final class DoctorsControllerAddTest extends TestCase
{
    private const INPUT = [
        'email' => 'new.doctor@example.test',
        'phone' => '0900000001',
        'temporary_password' => 'TemporaryPass123',
        'license_number' => 'LIC-TEST-001',
        'primary_specialty_id' => 1,
        'display_name' => 'Test Doctor',
        'years_of_experience' => 5,
    ];

    public function testExistingEmailReturns409WithoutStartingTransaction(): void
    {
        $fixture = $this->fixture();
        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(true);

        $fixture['connection']->expects(self::never())
            ->method('transactional');

        $controller = $this->controller($fixture['locator']);

        $controller->add();

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame([], $fixture['trace']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testSuccessfulCreationCreatesNewUserDoctorProfileAndAudit(): void
    {
        $fixture = $this->fixture();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $input = self::INPUT;

        $controller = $this->controller($fixture['locator'], $input);

        $controller->add();

        self::assertSame(201, $controller->getResponse()->getStatusCode());
        $response = $controller->viewBuilder()->getVars();

        self::assertArrayHasKey('doctor', $response);
        self::assertArrayHasKey('credentials', $response);

        self::assertSame(202, $response['doctor']['id']);
        self::assertArrayNotHasKey('password_hash', $response['doctor']);

        self::assertArrayHasKey('user', $response['doctor']);
        self::assertArrayHasKey('specialty', $response['doctor']);
        self::assertArrayHasKey('doctor_profile', $response['doctor']);
        self::assertArrayHasKey('doctor_qualifications', $response['doctor']);
        self::assertArrayHasKey('doctor_experiences', $response['doctor']);
        self::assertArrayHasKey('doctor_schedules', $response['doctor']);

        self::assertSame(
            self::INPUT['email'],
            $response['doctor']['user']['email']
        );

        self::assertSame(
            self::INPUT['email'],
            $response['credentials']['login']
        );
        self::assertSame(
            self::INPUT['temporary_password'],
            $response['credentials']['temporary_password']
        );
        self::assertSame(
            ['transaction_begin', 'transaction_commit'],
            $fixture['trace']
        );

        self::assertInstanceOf(Entity::class, $fixture['savedUser']);
        self::assertSame(self::INPUT['email'], $fixture['savedUser']->email);
        self::assertSame('doctor', $fixture['savedUser']->role);
        self::assertTrue($fixture['savedUser']->is_active);
        self::assertNull($fixture['savedUser']->email_verified_at);
        self::assertTrue(
            password_verify(
                self::INPUT['temporary_password'],
                $fixture['savedUser']->password_hash
            )
        );

        self::assertSame(1, $fixture['userSaveCount']);
        self::assertSame(1, $fixture['doctorSaveCount']);
        self::assertSame(1, $fixture['profileSaveCount']);
        self::assertSame(1, $fixture['auditSaveCount']);
        self::assertSame(1, $fixture['doctorReloadCount']);
    }

    public function testDuplicateEmailRaceConditionReturns409AfterRollback(): void
    {
        $fixture = $this->fixture();
        $exception = $this->uniqueViolation();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $fixture['users']->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException($exception);

        $controller = $this->controller($fixture['locator']);

        $controller->add();

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame(
            ['transaction_begin', 'transaction_rollback'],
            $fixture['trace']
        );

        self::assertSame(0, $fixture['doctorSaveCount']);
        self::assertSame(0, $fixture['profileSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testUnrelatedUniqueViolationIsRethrown(): void
    {
        $fixture = $this->fixture();
        $exception = $this->uniqueViolation();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $fixture['doctors']->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException($exception);

        $controller = $this->controller($fixture['locator']);

        try {
            $controller->add();
            self::fail('Unrelated unique violation must be rethrown.');
        } catch (QueryException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(
            ['transaction_begin', 'transaction_rollback'],
            $fixture['trace']
        );

        self::assertSame(1, $fixture['userSaveCount']);
        self::assertSame(0, $fixture['profileSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testEmailVerificationDependencyFailureReturns503AfterCommit(): void
    {
        $fixture = $this->fixture();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $controller = $this->controller(
            $fixture['locator'],
            null,
            true
        );

        $controller->add();

        self::assertSame(503, $controller->getResponse()->getStatusCode());

        // Dữ liệu bác sĩ đã commit trước khi dependency xác thực email thất bại.
        self::assertSame(
            ['transaction_begin', 'transaction_commit'],
            $fixture['trace']
        );

        self::assertSame(1, $fixture['userSaveCount']);
        self::assertSame(1, $fixture['doctorSaveCount']);
        self::assertSame(1, $fixture['profileSaveCount']);
        self::assertSame(1, $fixture['auditSaveCount']);
        self::assertSame(0, $fixture['doctorReloadCount']);
    }

    private function fixture(): array
    {
        $trace = [];
        $auditSaveCount = 0;
        $auditFailure = null;
        $userSaveCount = 0;
        $doctorSaveCount = 0;
        $profileSaveCount = 0;
        $doctorReloadCount = 0;
        $savedUser = null;

        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);

        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);

        $connection->method('transactional')->willReturnCallback(
            static function (callable $callback) use (
                &$trace
            ) {
                $trace[] = 'transaction_begin';

                try {
                    $result = $callback();
                    $trace[] = 'transaction_commit';
                    return $result;
                } catch (Throwable $exception) {
                    $trace[] = 'transaction_rollback';
                    throw $exception;
                }
            }
        );

        $users = $this->createMock(Table::class);
        $users->method('getConnection')->willReturn($connection);
        $users->method('newEntity')->willReturnCallback(
            static function (array $data) use (&$savedUser): Entity {
                $savedUser = new Entity($data);
                return $savedUser;
            }
        );
        $users->method('saveOrFail')->willReturnCallback(
            static function (Entity $entity) use (
                &$userSaveCount
            ): Entity {
                $userSaveCount++;
                $entity->id = 101;
                return $entity;
            }
        );

        $doctors = $this->createMock(Table::class);
        $doctors->method('getConnection')->willReturn($connection);
        $doctors->method('newEntity')->willReturnCallback(
            static fn(array $data): Entity => new Entity($data)
        );
        $doctors->method('saveOrFail')->willReturnCallback(
            static function (Entity $entity) use (
                &$doctorSaveCount
            ): Entity {
                $doctorSaveCount++;
                $entity->id = 202;
                return $entity;
            }
        );

        $createdDoctor = new Entity([
            'id' => 202,
            'user' => new Entity([
                'id' => 101,
                'email' => self::INPUT['email'],
                'phone' => self::INPUT['phone'],
                'role' => 'doctor',
                'is_active' => true,
            ]),
            'specialty' => new Entity([
                'id' => 1,
                'name' => 'Test Specialty',
            ]),
            'doctor_profile' => new Entity([]),
            'doctor_qualifications' => [],
            'doctor_experiences' => [],
            'doctor_schedules' => [],
        ]);

        $doctors->method('get')->willReturnCallback(
            static function (int $id, array $options) use (
                &$doctorReloadCount,
                $createdDoctor
            ): Entity {
                $doctorReloadCount++;

                self::assertSame(202, $id);

                self::assertSame(
                    [
                        'contain' => [
                            'Users',
                            'Specialties',
                            'DoctorProfiles',
                            'DoctorQualifications',
                            'DoctorExperiences',
                            'DoctorSchedules',
                        ],
                    ],
                    $options
                );

                return $createdDoctor;
            }
        );

        $profiles = $this->createMock(Table::class);
        $profiles->method('getConnection')->willReturn($connection);
        $profiles->method('newEntity')->willReturnCallback(
            static fn(array $data): Entity => new Entity($data)
        );
        $profiles->method('saveOrFail')->willReturnCallback(
            static function (Entity $entity) use (
                &$profileSaveCount
            ): Entity {
                $profileSaveCount++;
                return $entity;
            }
        );

        $audit = $this->createMock(Table::class);
        $audit->method('getConnection')->willReturn($connection);
        $audit->method('newEntity')->willReturnCallback(
            static fn(array $data): Entity => new Entity($data)
        );
        $audit->method('saveOrFail')->willReturnCallback(
            static function (Entity $entity, array $options = []) use (
                &$auditSaveCount,
                &$auditFailure
            ): Entity {
                if ($options !== ['atomic' => false]) {
                    throw new \RuntimeException('UNEXPECTED_AUDIT_OPTIONS');
                }

                if ($auditFailure instanceof \Throwable) {
                    throw $auditFailure;
                }

                $auditSaveCount++;

                return $entity;
            }
        );

        $specialties = $this->createMock(Table::class);
        $specialties->method('exists')->willReturnCallback(
            static function (array $conditions): bool {
                self::assertSame(['id'], array_keys($conditions));

                return $conditions['id'] === self::INPUT['primary_specialty_id'];
            }
        );

        $emptyResults = $this->createMock(ResultSetInterface::class);
        $emptyResults->method('indexBy')->willReturnSelf();
        $emptyResults->method('toArray')->willReturn([]);

        $createStatsTable = function () use ($emptyResults): Table {
            $query = $this->createMock(SelectQuery::class);

            $query->method('func')->willReturn(new FunctionsBuilder());
            $query->method('select')->willReturnSelf();
            $query->method('where')->willReturnSelf();
            $query->method('group')->willReturnSelf();
            $query->method('all')->willReturn($emptyResults);

            $table = $this->createMock(Table::class);
            $table->method('find')->willReturn($query);

            return $table;
        };

        $appointments = $createStatsTable();
        $doctorReviews = $createStatsTable();

        $locator = $this->locator([
            'Users' => $users,
            'Doctors' => $doctors,
            'DoctorProfiles' => $profiles,
            'AuditLogs' => $audit,
            'Specialties' => $specialties,
            'Appointments' => $appointments,
            'DoctorReviews' => $doctorReviews,
        ]);

        return [
            'trace' => &$trace,
            'connection' => $connection,
            'users' => $users,
            'doctors' => $doctors,
            'profiles' => $profiles,
            'audit' => $audit,
            'locator' => $locator,
            'savedUser' => &$savedUser,
            'userSaveCount' => &$userSaveCount,
            'doctorSaveCount' => &$doctorSaveCount,
            'doctorReloadCount' => &$doctorReloadCount,
            'profileSaveCount' => &$profileSaveCount,
            'auditSaveCount' => &$auditSaveCount,
            'auditFailure' => &$auditFailure,
        ];
    }

    private function locator(array $tables): LocatorInterface
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(
            static function (string $alias) use ($tables): Table {
                if (!isset($tables[$alias])) {
                    throw new \RuntimeException('UNEXPECTED_TABLE_' . $alias);
                }

                return $tables[$alias];
            }
        );

        return $locator;
    }

    private function controller(
        LocatorInterface $locator,
        ?array $input = null,
        bool $verificationFails = false
    ): DoctorsController {
        Configure::write('App.encoding', 'UTF-8');

        $request = (new ServerRequest())
            ->withParsedBody($input ?? self::INPUT);

        $controller = new class($request, $verificationFails)
            extends DoctorsController {
            public function __construct(
                ServerRequest $request,
                private bool $verificationFails
            ) {
                parent::__construct($request);
            }

            public function authenticate(): void
            {
                $this->currentUser = ['sub' => 7, 'role' => 'admin'];
            }

            protected function issueEmailVerification(
                int $userId,
                string $email
            ): void {
                if ($this->verificationFails) {
                    throw new \RuntimeException('TEST_VERIFICATION_FAILURE');
                }

                if ($userId !== 101 || $email === '') {
                    throw new \RuntimeException('UNEXPECTED_VERIFICATION_ARGUMENTS');
                }
            }
        };

        $controller->setTableLocator($locator);

        return $controller;
    }

    private function uniqueViolation(): QueryException
    {
        return new QueryException(
            'INSERT INTO test_table (...) VALUES (...)',
            new PDOException(
                'duplicate key value violates unique constraint',
                23505
            )
        );
    }

    private function licenseUniqueViolation(): QueryException
    {
        return new QueryException(
            'INSERT INTO doctors (...) VALUES (...)',
            new PDOException(
                'duplicate key value violates unique constraint "doctors_license_number_key"',
                23505
            )
        );
    }

    public function testDuplicatePhoneReturns409AfterRollback(): void
    {
        $fixture = $this->fixture();
        $exception = $this->uniqueViolation();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => 'duplicate-phone@example.test'])
            ->willReturn(false);

        $fixture['users']->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException($exception);

        $input = self::INPUT;
        $input['email'] = 'duplicate-phone@example.test';

        $controller = $this->controller($fixture['locator'], $input);
        $controller->add();

        self::assertSame(409, $controller->getResponse()->getStatusCode());

        self::assertSame(
            ['transaction_begin', 'transaction_rollback'],
            $fixture['trace']
        );

        self::assertSame(0, $fixture['doctorSaveCount']);
        self::assertSame(0, $fixture['profileSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testAuditFailureRollsBackDoctorCreation(): void
    {
        $fixture = $this->fixture();
        $exception = new \RuntimeException('TEST_AUDIT_WRITE_FAILURE');

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $fixture['auditFailure'] = $exception;

        $controller = $this->controller($fixture['locator']);

        try {
            $controller->add();
            self::fail('Audit failure must abort doctor creation.');
        } catch (\RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(
            ['transaction_begin', 'transaction_rollback'],
            $fixture['trace']
        );

        self::assertSame(1, $fixture['userSaveCount']);
        self::assertSame(1, $fixture['doctorSaveCount']);
        self::assertSame(1, $fixture['profileSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testProfileUniqueViolationIsRethrown(): void
    {
        $fixture = $this->fixture();
        $exception = $this->uniqueViolation();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $fixture['profiles']->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException($exception);

        $controller = $this->controller($fixture['locator']);

        try {
            $controller->add();
            self::fail('Profile unique violation must be rethrown.');
        } catch (QueryException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(
            ['transaction_begin', 'transaction_rollback'],
            $fixture['trace']
        );

        self::assertSame(1, $fixture['userSaveCount']);
        self::assertSame(1, $fixture['doctorSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testUnknownSpecialtyReturns422WithoutStartingTransaction(): void
    {
        $fixture = $this->fixture();

        $input = self::INPUT;
        $input['primary_specialty_id'] = 999;

        $controller = $this->controller($fixture['locator'], $input);
        $controller->add();

        self::assertSame(422, $controller->getResponse()->getStatusCode());
        self::assertSame([], $fixture['trace']);
        self::assertSame(0, $fixture['userSaveCount']);
        self::assertSame(0, $fixture['doctorSaveCount']);
        self::assertSame(0, $fixture['profileSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }

    public function testDuplicateLicenseReturns409AfterRollback(): void
    {
        $fixture = $this->fixture();
        $exception = $this->licenseUniqueViolation();

        $fixture['users']->expects(self::once())
            ->method('exists')
            ->with(['email' => self::INPUT['email']])
            ->willReturn(false);

        $fixture['doctors']->expects(self::once())
            ->method('saveOrFail')
            ->willThrowException($exception);

        $controller = $this->controller($fixture['locator']);
        $controller->add();

        self::assertSame(409, $controller->getResponse()->getStatusCode());

        self::assertSame(
            ['transaction_begin', 'transaction_rollback'],
            $fixture['trace']
        );

        self::assertSame(1, $fixture['userSaveCount']);
        self::assertSame(0, $fixture['profileSaveCount']);
        self::assertSame(0, $fixture['auditSaveCount']);
    }
}