<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\ReviewsController;
use App\Controller\AppController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class ClinicReviewsSubmissionTest extends TestCase
{
    public function testBooleansAndOmittedFieldAreSaved(): void
    {
        foreach ([['is_anonymous' => true], ['is_anonymous' => false], []] as $input) {
            [$controller, $state] = $this->controller($input);
            $controller->add();
            self::assertSame(201, $controller->getResponse()->getStatusCode());
            self::assertSame($input['is_anonymous'] ?? true, $state->fields['is_anonymous']);
            self::assertSame(1, $state->saves);
        }
    }

    public function testInvalidValuesAreRejectedBeforeReviewWrites(): void
    {
        foreach (['unexpected', 'true', 'false', '', [], 0, 1, 0.0, null] as $value) {
            [$controller, $state] = $this->controller(['is_anonymous' => $value]);
            $controller->add();
            self::assertSame(422, $controller->getResponse()->getStatusCode());
            self::assertSame(0, $state->saves);
            self::assertSame(0, $state->transactions);
        }
    }

    private function controller(array $input): array
    {
        $state = (object)['fields' => null, 'saves' => 0, 'transactions' => 0];
        $patientQuery = $this->createMock(SelectQuery::class);
        $patientQuery->method('where')->willReturnSelf();
        $patientQuery->method('firstOrFail')->willReturn(new Entity(['id' => 21]));
        $patients = $this->createMock(Table::class);
        $patients->method('find')->willReturn($patientQuery);
        $appointmentQuery = $this->createMock(SelectQuery::class);
        $appointmentQuery->method('where')->willReturnSelf();
        $appointmentQuery->method('first')->willReturn(new Entity(['id' => 41, 'doctor_id' => 31]));
        $appointments = $this->createMock(Table::class);
        $appointments->method('find')->willReturn($appointmentQuery);
        $reviewQuery = $this->createMock(SelectQuery::class);
        $reviewQuery->method('where')->willReturnSelf();
        $reviewQuery->method('first')->willReturn(null);
        $statement = $this->createMock(StatementInterface::class);
        $connection = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])->getMock();
        $connection->method('execute')->willReturn($statement);
        $connection->method('transactional')->willReturnCallback(function ($callback) use ($connection, $state) {
            $state->transactions++;
            return $callback($connection);
        });
        $reviews = $this->createMock(Table::class);
        $reviews->method('getConnection')->willReturn($connection);
        $reviews->method('find')->willReturn($reviewQuery);
        $reviews->method('newEntity')->willReturnCallback(function (array $fields) use ($state): Entity {
            $state->fields = $fields;
            return new Entity($fields);
        });
        $reviews->method('save')->willReturnCallback(function ($entity) use ($state) {
            $state->saves++;
            return $entity;
        });
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['Patients', [], $patients], ['Appointments', [], $appointments], ['ClinicReviews', [], $reviews],
        ]);
        Configure::write('App.encoding', 'UTF-8');
        $request = new ServerRequest([
            'url' => '/', 'method' => 'POST',
            'post' => $input + ['appointment_id' => 41, 'rating' => 5, 'comment' => 'Synthetic review'],
        ]);
        $controller = new ReviewsController($request);
        $controller->setTableLocator($locator);
        (new ReflectionProperty(AppController::class, 'currentUser'))->setValue($controller, ['sub' => 11, 'role' => 'patient']);
        return [$controller, $state];
    }
}
