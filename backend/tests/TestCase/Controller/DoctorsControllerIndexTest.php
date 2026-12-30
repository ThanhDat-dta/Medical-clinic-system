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

final class DoctorsControllerIndexTest extends TestCase
{
    public function testIndexReturnsSerializedAdminDoctorListWithStats(): void
    {
        $doctor = new Entity([
            'id' => 10,
            'license_number' => 'LIC-TEST-010',
            'primary_specialty_id' => 2,
            'employment_status' => 'active',
            'internal_notes' => 'MUST_NOT_LEAK',
            'user' => new Entity([
                'email' => 'doctor@example.test',
                'phone' => '0900000010',
                'password_hash' => 'MUST_NOT_LEAK',
            ]),
            'specialty' => new Entity([
                'id' => 2,
                'name' => 'Cardiology',
                'slug' => 'cardiology',
            ]),
            'doctor_profile' => new Entity([
                'display_name' => 'Test Doctor',
                'years_of_experience' => 8,
                'consultation_fee' => 300000,
                'hospital_name' => 'Test Hospital',
                'specialty_tags' => ['Cardiology'],
                'default_room' => 'A-10',
                'biography' => 'Test biography',
                'private_notes' => 'MUST_NOT_LEAK',
            ]),
        ]);

        $doctorsQuery = $this->queryMock();
        $doctorsQuery->method('contain')
            ->with(['Users', 'Specialties', 'DoctorProfiles'])
            ->willReturnSelf();
        $doctorsQuery->method('all')->willReturn(
            $this->resultSet([$doctor])
        );

        $reviewsQuery = $this->queryMock();
        $reviewsQuery->method('all')->willReturn(
            $this->indexedResultSet([
                10 => new Entity([
                    'doctor_id' => 10,
                    'avg_rating' => 4.7,
                    'review_count' => 12,
                ]),
            ])
        );

        $appointmentsQuery = $this->queryMock();
        $appointmentsQuery->method('all')->willReturnOnConsecutiveCalls(
            $this->indexedResultSet([
                10 => new Entity([
                    'doctor_id' => 10,
                    'total' => 35,
                ]),
            ]),
            $this->indexedResultSet([
                10 => new Entity([
                    'doctor_id' => 10,
                    'total' => 8,
                ]),
            ])
        );

        $doctorsTable = $this->tableMock($doctorsQuery);
        $reviewsTable = $this->tableMock($reviewsQuery);
        $appointmentsTable = $this->tableMock($appointmentsQuery);

        $locator = $this->locator([
            'Doctors' => $doctorsTable,
            'DoctorReviews' => $reviewsTable,
            'Appointments' => $appointmentsTable,
        ]);

        $controller = $this->controller($locator);
        $controller->index();

        self::assertSame(
            200,
            $controller->getResponse()->getStatusCode()
        );

        $viewVars = $controller->viewBuilder()->getVars();

        self::assertArrayHasKey('doctors', $viewVars);
        self::assertCount(1, $viewVars['doctors']);

        $serialized = $viewVars['doctors'][0];

        self::assertIsArray($serialized);

        self::assertSame(10, $serialized['id']);
        self::assertSame('LIC-TEST-010', $serialized['license_number']);

        self::assertSame(4.7, $serialized['rating_average']);
        self::assertSame(12, $serialized['rating_count']);
        self::assertSame(35, $serialized['total_patients']);
        self::assertSame(8, $serialized['appointments_this_week']);

        self::assertSame(
            'doctor@example.test',
            $serialized['user']['email']
        );
        self::assertSame(
            'Cardiology',
            $serialized['specialty']['name']
        );
        self::assertSame(
            'Test Doctor',
            $serialized['doctor_profile']['display_name']
        );

        self::assertArrayNotHasKey('password_hash', $serialized['user']);
        self::assertArrayNotHasKey('internal_notes', $serialized);
        self::assertArrayNotHasKey(
            'private_notes',
            $serialized['doctor_profile']
        );

        self::assertSame(
            ['doctors'],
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

    private function resultSet(array $rows): ResultSetInterface
    {
        $result = $this->createMock(ResultSetInterface::class);

        $result->method('toArray')->willReturn($rows);

        return $result;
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
