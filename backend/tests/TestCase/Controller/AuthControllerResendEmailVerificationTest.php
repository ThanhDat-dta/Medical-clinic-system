<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\AuthController;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;

class AuthControllerResendEmailVerificationTest extends TestCase
{
    private function queryMock(mixed $result): SelectQuery
    {
        $query = $this->createMock(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('first')->willReturn($result);

        return $query;
    }

    private function tableMock(SelectQuery $query): Table
    {
        $table = $this->createMock(Table::class);
        $table->method('find')->willReturn($query);

        return $table;
    }

    private function controller(
        array $tables,
        array $input = [],
        bool $failIssue = false
    ): AuthController {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(
            static function (string $alias) use ($tables): Table {
                if (!isset($tables[$alias])) {
                    throw new \RuntimeException('UNEXPECTED_TABLE_' . $alias);
                }

                return $tables[$alias];
            }
        );

        $request = (new ServerRequest())
            ->withMethod('POST')
            ->withParsedBody($input);

        $controller = new class($request, $failIssue) extends AuthController {
            public int $issueCalls = 0;
            public array $issuedArguments = [];

            public function __construct(
                ServerRequest $request,
                private bool $failIssue
            ) {
                parent::__construct($request);
            }

            protected function issueEmailVerification(
                int $userId,
                string $email
            ): void {
                $this->issueCalls++;
                $this->issuedArguments = [$userId, $email];

                if ($this->failIssue) {
                    throw new \RuntimeException('QUEUE_FAILURE');
                }
            }
        };

        $controller->setTableLocator($locator);

        return $controller;
    }

    private function responseData(AuthController $controller): array
    {
        return json_decode(
            (string)$controller->getResponse()->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    public function testRejectsInvalidEmailWithoutDatabaseAccess(): void
    {
        $controller = $this->controller([], ['email' => 'invalid']);

        $controller->resendEmailVerification();

        self::assertSame(422, $controller->getResponse()->getStatusCode());
        self::assertSame(0, $controller->issueCalls);
    }

    public function testReturnsGenericResponseForUnknownEmail(): void
    {
        $users = $this->tableMock($this->queryMock(null));

        $controller = $this->controller(
            ['Users' => $users],
            ['email' => 'unknown@example.test']
        );

        $controller->resendEmailVerification();

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertSame(0, $controller->issueCalls);
    }

    public function testIssuesVerificationForActiveUnverifiedUser(): void
    {
        $user = new Entity([
            'id' => 42,
            'email_verified_at' => null,
            'is_active' => true,
        ]);

        $users = $this->tableMock($this->queryMock($user));
        $tokens = $this->tableMock($this->queryMock(null));

        $controller = $this->controller(
            [
                'Users' => $users,
                'EmailVerificationTokens' => $tokens,
            ],
            ['email' => '  DOCTOR@example.test  ']
        );

        $controller->resendEmailVerification();

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $controller->issueCalls);
        self::assertSame(
            [42, 'doctor@example.test'],
            $controller->issuedArguments
        );
    }

    public function testDoesNotIssueWhenRecentTokenExists(): void
    {
        $user = new Entity([
            'id' => 42,
            'email_verified_at' => null,
            'is_active' => true,
        ]);

        $users = $this->tableMock($this->queryMock($user));
        $tokens = $this->tableMock(
            $this->queryMock(new Entity(['id' => 99]))
        );

        $controller = $this->controller(
            [
                'Users' => $users,
                'EmailVerificationTokens' => $tokens,
            ],
            ['email' => 'doctor@example.test']
        );

        $controller->resendEmailVerification();

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertSame(0, $controller->issueCalls);
    }

    public function testReturns503WhenIssuingVerificationFails(): void
    {
        $user = new Entity([
            'id' => 42,
            'email_verified_at' => null,
            'is_active' => true,
        ]);

        $users = $this->tableMock($this->queryMock($user));
        $tokens = $this->tableMock($this->queryMock(null));

        $controller = $this->controller(
            [
                'Users' => $users,
                'EmailVerificationTokens' => $tokens,
            ],
            ['email' => 'doctor@example.test'],
            true
        );

        $controller->resendEmailVerification();

        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $controller->issueCalls);
    }
}
