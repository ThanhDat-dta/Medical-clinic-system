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

class AuthControllerLoginTest extends TestCase
{
    private function controller(
        mixed $user,
        array $input,
        ?array &$whereCaptured
    ): AuthController {
        $query = $this->createMock(SelectQuery::class);
        $query->expects(self::once())
            ->method('where')
            ->willReturnCallback(function (array $conditions) use (
                &$whereCaptured,
                $query
            ) {
                $whereCaptured = $conditions;
                return $query;
            });
        $query->method('first')->willReturn($user);

        $users = $this->createMock(Table::class);
        $users->method('find')->willReturn($query);

        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(
            static function (string $alias) use ($users): Table {
                if ($alias !== 'Users') {
                    throw new \RuntimeException('UNEXPECTED_TABLE_' . $alias);
                }
                return $users;
            }
        );

        $request = (new ServerRequest())
            ->withMethod('POST')
            ->withParsedBody($input);

        $controller = new class($request) extends AuthController {
            public function __construct(ServerRequest $request)
            {
                parent::__construct($request);
            }
        };
        $controller->setTableLocator($locator);

        return $controller;
    }

    private function responseData(AuthController $controller): array
    {
        return $controller->viewBuilder()->getVars();
    }

    public function testNormalizesEmailBeforeLookup(): void
    {
        $where = null;
        $controller = $this->controller(
            null,
            [
                'email' => '  DOCTOR@EXAMPLE.TEST  ',
                'password' => 'temporary-password',
            ],
            $where
        );

        $controller->login();

        self::assertSame(401, $controller->getResponse()->getStatusCode());
        self::assertSame(
            ['OR' => [
                'email' => 'doctor@example.test',
                'phone' => 'doctor@example.test',
            ]],
            $where
        );
    }

    public function testDoesNotLowercasePhoneIdentifier(): void
    {
        $where = null;
        $controller = $this->controller(
            null,
            [
                'phone' => '+84ABC123',
                'password' => 'temporary-password',
            ],
            $where
        );

        $controller->login();

        self::assertSame(401, $controller->getResponse()->getStatusCode());
        self::assertSame(
            ['OR' => [
                'email' => '+84ABC123',
                'phone' => '+84ABC123',
            ]],
            $where
        );
    }

    public function testUnverifiedAccountCannotLogin(): void
    {
        $where = null;
        $user = new Entity([
            'id' => 42,
            'email' => 'doctor@example.test',
            'phone' => null,
            'password_hash' => password_hash('temporary-password', PASSWORD_BCRYPT),
            'role' => 'doctor',
            'is_active' => true,
            'email_verified_at' => null,
            'phone_verified_at' => null,
        ]);

        $controller = $this->controller(
            $user,
            [
                'email' => 'DOCTOR@EXAMPLE.TEST',
                'password' => 'temporary-password',
            ],
            $where
        );

        $controller->login();

        self::assertSame(403, $controller->getResponse()->getStatusCode());
        self::assertTrue($this->responseData($controller)['requires_verification']);
    }

    public function testDoctorWithVerifiedPhoneButUnverifiedEmailCannotLogin(): void
    {
        $where = null;

        $user = new Entity([
            'id' => 42,
            'email' => 'doctor@example.test',
            'phone' => '+84901234567',
            'password_hash' => password_hash(
                'temporary-password',
                PASSWORD_BCRYPT
            ),
            'role' => 'doctor',
            'is_active' => true,
            'email_verified_at' => null,
            'phone_verified_at' => new \Cake\I18n\FrozenTime(),
        ]);

        $controller = $this->controller(
            $user,
            [
                'email' => 'doctor@example.test',
                'password' => 'temporary-password',
            ],
            $where
        );

        $controller->login();

        self::assertSame(403, $controller->getResponse()->getStatusCode());
        self::assertTrue(
            $this->responseData($controller)['requires_verification']
        );
    }
}
