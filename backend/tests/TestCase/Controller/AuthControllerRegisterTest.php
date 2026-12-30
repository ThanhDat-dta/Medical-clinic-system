<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\AuthController;
use Cake\Database\Connection;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;

class AuthControllerRegisterTest extends TestCase
{
    public function testAccountRemainsCreatedWhenVerificationIssueFails(): void
    {
        $trace = [];
        $userSaveCount = 0;
        $patientSaveCount = 0;
        $savedUser = null;

        $connection = $this->createMock(Connection::class);

        $connection->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(
                static function (callable $callback) use (&$trace) {
                    $trace[] = 'transaction_begin';

                    try {
                        $result = $callback();
                        $trace[] = 'transaction_commit';
                        return $result;
                    } catch (\Throwable $exception) {
                        $trace[] = 'transaction_rollback';
                        throw $exception;
                    }
                }
            );

        $query = $this->createMock(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('first')->willReturn(null);

        $users = $this->createMock(Table::class);
        $users->method('getConnection')->willReturn($connection);
        $users->method('find')->willReturn($query);

        $users->method('newEntity')->willReturnCallback(
            static function (array $data) use (&$savedUser): Entity {
                $savedUser = new Entity($data);
                return $savedUser;
            }
        );

        $users->expects(self::once())
            ->method('saveOrFail')
            ->willReturnCallback(
                static function (Entity $entity) use (
                    &$trace,
                    &$userSaveCount
                ): Entity {
                    $userSaveCount++;
                    $entity->id = 101;
                    $trace[] = 'user_saved';
                    return $entity;
                }
            );

        $patients = $this->createMock(Table::class);
        $patients->method('newEntity')->willReturnCallback(
            static fn(array $data): Entity => new Entity($data)
        );

        $patients->expects(self::once())
            ->method('saveOrFail')
            ->willReturnCallback(
                static function (Entity $entity) use (
                    &$trace,
                    &$patientSaveCount
                ): Entity {
                    $patientSaveCount++;
                    $trace[] = 'patient_saved';
                    return $entity;
                }
            );

        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(
            static function (string $alias) use ($users, $patients): Table {
                return match ($alias) {
                    'Users' => $users,
                    'Patients' => $patients,
                    default => throw new \RuntimeException(
                        'UNEXPECTED_TABLE_' . $alias
                    ),
                };
            }
        );

        $request = (new ServerRequest())
            ->withMethod('POST')
            ->withParsedBody([
                'email' => '  PATIENT@example.test  ',
                'password' => 'temporary-password',
                'full_name' => 'Test Patient',
            ]);

        $controller = new class($request, $trace) extends AuthController {
            public array $trace;

            public int $issueCalls = 0;

            public function __construct(
                ServerRequest $request,
                array &$trace
            ) {
                parent::__construct($request);
                $this->trace = &$trace;
            }

            protected function issueEmailVerification(
                int $userId,
                string $email
            ): void {
                $this->issueCalls++;
                $this->trace[] = 'verification_issue';

                if ($userId !== 101 || $email !== 'patient@example.test') {
                    throw new \RuntimeException('UNEXPECTED_VERIFICATION_ARGUMENTS');
                }

                throw new \RuntimeException('QUEUE_FAILURE');
            }
        };

        $controller->setTableLocator($locator);

        $controller->register();

        self::assertSame(503, $controller->getResponse()->getStatusCode());

        $response = $controller->viewBuilder()->getVars();

        self::assertTrue($response['verification_required'] ?? false);
        self::assertArrayHasKey('error', $response);

        self::assertSame(1, $userSaveCount);
        self::assertSame(1, $patientSaveCount);
        self::assertSame(1, $controller->issueCalls);

        self::assertSame([
            'transaction_begin',
            'user_saved',
            'patient_saved',
            'transaction_commit',
            'verification_issue',
        ], $trace);

        self::assertSame('patient@example.test', $savedUser->email);
        self::assertNotSame(
            'temporary-password',
            $savedUser->password_hash
        );
    }
}