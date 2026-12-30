<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\DoctorsController;
use Cake\Collection\CollectionInterface;
use Cake\Core\Configure;
use Cake\Database\FunctionsBuilder;
use Cake\Datasource\ResultSetInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;

final class DoctorsControllerViewTest extends TestCase
{
    public function testViewReturnsSerializedAdminDoctorDetailWithStats(): void
    {
        $doctor = new Entity([
            'id' => 30,
            'license_number' => 'LIC-TEST-030',
            'primary_specialty_id' => 2,
            'employment_status' => 'active',
            'internal_notes' => 'MUST_NOT_LEAK',
            'user' => new Entity([
                'email' => 'detail@example.test',
                'phone' => '0900000030',
                'password_hash' => 'MUST_NOT_LEAK',
            ]),
            'specialty' => new Entity([
                'id' => 2,
                'name' => 'Cardiology',
                'slug' => 'cardiology',
                'private_field' => 'MUST_NOT_LEAK',
            ]),
            'doctor_profile' => new Entity([
                'display_name' => 'Detail Doctor',
                'years_of_experience' => 10,
                'consultation_fee' => 400000,
                'hospital_name' => 'Test Hospital',
                'specialty_tags' => ['Cardiology'],
                'default_room' => 'B-30',
                'biography' => 'Detail biography',
                'private_notes' => 'MUST_NOT_LEAK',
            ]),
            'doctor_qualifications' => [
                new Entity([
                    'id' => 301,
                    'qualification_type' => 'degree',
                    'institution' => 'Test University',
                    'title' => 'Medical Doctor',
                    'year' => 2015,
                    'verified_status' => 'verified',
                    'certificate_file' => 'private/path/verified.pdf',
                    'internal_notes' => 'MUST_NOT_LEAK',
                ]),
                new Entity([
                    'id' => 302,
                    'qualification_type' => 'certificate',
                    'institution' => 'Test Institute',
                    'title' => 'Specialist Certificate',
                    'year' => 2018,
                    'verified_status' => 'pending',
                    'certificate_file' => 'private/path/pending.pdf',
                ]),
                new Entity([
                    'id' => 303,
                    'qualification_type' => 'certificate',
                    'institution' => 'Another Institute',
                    'title' => 'Rejected Certificate',
                    'year' => 2019,
                    'verified_status' => 'rejected',
                    'certificate_file' => null,
                ]),
            ],
            'doctor_experiences' => [
                new Entity([
                    'id' => 401,
                    'organization' => 'Test Medical Center',
                    'position' => 'Doctor',
                    'private_notes' => 'MUST_NOT_LEAK',
                ]),
            ],
            'doctor_schedules' => [
                new Entity([
                    'id' => 501,
                    'day_of_week' => 1,
                    'shift' => 'morning',
                    'start_time' => '08:00:00',
                    'end_time' => '12:00:00',
                    'room' => 'B-30',
                    'status' => 'approved',
                    'is_active' => true,
                    'internal_notes' => 'MUST_NOT_LEAK',
                ]),
                new Entity([
                    'id' => 502,
                    'day_of_week' => 2,
                    'shift' => 'afternoon',
                    'start_time' => '13:00:00',
                    'end_time' => '17:00:00',
                    'room' => 'B-31',
                    'status' => 'pending',
                    'is_active' => false,
                ]),
                new Entity([
                    'id' => 503,
                    'day_of_week' => 3,
                    'shift' => 'morning',
                    'start_time' => '08:00:00',
                    'end_time' => '12:00:00',
                    'room' => 'B-32',
                    'status' => 'rejected',
                    'is_active' => false,
                ]),
            ],
        ]);

        $doctorsTable = $this->createMock(Table::class);
        $doctorsTable->expects(self::once())
            ->method('get')
            ->willReturnCallback(
                static function (...$args) use ($doctor): Entity {
                    self::assertSame(30, $args[0] ?? null);

                    self::assertSame(
                        [
                            "Users",
                            "Specialties",
                            "DoctorProfiles",
                            "DoctorQualifications",
                            "DoctorExperiences",
                            "DoctorSchedules",
                        ],
                        $args["contain"] ?? null
                    );

                    return $doctor;
                }
            );

        $reviewsQuery = $this->queryMock();
        $reviewsQuery->method('all')->willReturn(
            $this->indexedResultSet([
                30 => new Entity([
                    'doctor_id' => 30,
                    'avg_rating' => 4.8,
                    'review_count' => 15,
                ]),
            ])
        );

        $appointmentsQuery = $this->queryMock();
        $appointmentsQuery->method('all')->willReturnOnConsecutiveCalls(
            $this->indexedResultSet([
                30 => new Entity([
                    'doctor_id' => 30,
                    'total' => 42,
                ]),
            ]),
            $this->indexedResultSet([
                30 => new Entity([
                    'doctor_id' => 30,
                    'total' => 9,
                ]),
            ])
        );

        $reviewsTable = $this->tableMock($reviewsQuery);
        $appointmentsTable = $this->tableMock($appointmentsQuery);

        $locator = $this->locator([
            'Doctors' => $doctorsTable,
            'DoctorReviews' => $reviewsTable,
            'Appointments' => $appointmentsTable,
        ]);

        $controller = $this->controller($locator);
        $controller->view(30);

        self::assertSame(
            200,
            $controller->getResponse()->getStatusCode()
        );

        $viewVars = $controller->viewBuilder()->getVars();

        self::assertArrayHasKey('doctor', $viewVars);

        $serialized = $viewVars['doctor'];

        self::assertIsArray($serialized);
        self::assertSame(30, $serialized['id']);
        self::assertSame('LIC-TEST-030', $serialized['license_number']);

        self::assertSame(4.8, $serialized['rating_average']);
        self::assertSame(15, $serialized['rating_count']);
        self::assertSame(42, $serialized['total_patients']);
        self::assertSame(9, $serialized['appointments_this_week']);

        self::assertSame(
            'detail@example.test',
            $serialized['user']['email']
        );
        self::assertSame(
            'Cardiology',
            $serialized['specialty']['name']
        );
        self::assertSame(
            'Detail Doctor',
            $serialized['doctor_profile']['display_name']
        );

        // Admin detail includes every qualification status.
        self::assertCount(3, $serialized['doctor_qualifications']);
        self::assertSame(
            ['verified', 'pending', 'rejected'],
            array_column(
                $serialized['doctor_qualifications'],
                'verified_status'
            )
        );

        self::assertTrue(
            $serialized['doctor_qualifications'][0]['has_certificate_file']
        );
        self::assertTrue(
            $serialized['doctor_qualifications'][1]['has_certificate_file']
        );
        self::assertFalse(
            $serialized['doctor_qualifications'][2]['has_certificate_file']
        );

        foreach ($serialized['doctor_qualifications'] as $qualification) {
            self::assertArrayNotHasKey('certificate_file', $qualification);
            self::assertArrayNotHasKey('internal_notes', $qualification);
        }

        // Admin detail includes schedules regardless of status.
        self::assertCount(3, $serialized['doctor_schedules']);
        self::assertSame(
            ['approved', 'pending', 'rejected'],
            array_column($serialized['doctor_schedules'], 'status')
        );
        self::assertArrayNotHasKey(
            'internal_notes',
            $serialized['doctor_schedules'][0]
        );

        self::assertCount(1, $serialized['doctor_experiences']);
        self::assertSame(
            'Test Medical Center',
            $serialized['doctor_experiences'][0]['organization']
        );
        self::assertArrayNotHasKey(
            'private_notes',
            $serialized['doctor_experiences'][0]
        );

        // Sensitive and non-allowlisted fields must not leak.
        self::assertArrayNotHasKey('internal_notes', $serialized);
        self::assertArrayNotHasKey(
            'password_hash',
            $serialized['user']
        );
        self::assertArrayNotHasKey(
            'private_field',
            $serialized['specialty']
        );
        self::assertArrayNotHasKey(
            'private_notes',
            $serialized['doctor_profile']
        );

        self::assertSame(
            ['doctor'],
            $controller->viewBuilder()->getOptions()['serialize']
        );
    }

    private function queryMock(): SelectQuery
    {
        $query = $this->createMock(SelectQuery::class);

        $query->method('select')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('group')->willReturnSelf();
        $query->method('func')->willReturn(
            new FunctionsBuilder()
        );

        return $query;
    }

    private function indexedResultSet(array $rows): ResultSetInterface
    {
        $collection = $this->createMock(CollectionInterface::class);
        $collection->method('toArray')->willReturn($rows);

        $result = $this->createMock(ResultSetInterface::class);
        $result->method('indexBy')
            ->with('doctor_id')
            ->willReturn($collection);

        return $result;
    }

    private function tableMock(SelectQuery $query): Table
    {
        $table = $this->createMock(Table::class);
        $table->method('find')->willReturn($query);

        return $table;
    }

    private function locator(array $tables): LocatorInterface
    {
        $locator = $this->createStub(LocatorInterface::class);

        $locator->method('get')->willReturnCallback(
            static function (string $alias) use ($tables): Table {
                if (!isset($tables[$alias])) {
                    throw new \RuntimeException(
                        'UNEXPECTED_TABLE_' . $alias
                    );
                }

                return $tables[$alias];
            }
        );

        return $locator;
    }

    private function controller(LocatorInterface $locator): DoctorsController
    {
        Configure::write('App.encoding', 'UTF-8');

        $request = new ServerRequest();

        $controller = new class($request) extends DoctorsController {
            public function authenticate(): void
            {
                $this->currentUser = [
                    'sub' => 7,
                    'role' => 'admin',
                ];
            }
        };

        $controller->setTableLocator($locator);
        $controller->authenticate();

        return $controller;
    }
}