<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\AuthController;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;

class AuthControllerVerifyOtpTest extends TestCase
{
    public function testOtpExpiryQueryUsesVietnamWallClock(): void
    {
        $userStatement = $this->createMock(StatementInterface::class);
        $userStatement->method('fetch')
            ->with('assoc')
            ->willReturn(['id' => 42]);

        $otpStatement = $this->createMock(StatementInterface::class);
        $otpStatement->method('fetch')
            ->with('assoc')
            ->willReturn(null);

        $statements = [$userStatement, $otpStatement];
        $executedSql = [];

        $connection = $this->createMock(Connection::class);

        $connection->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(
                static function (callable $callback) use ($connection) {
                    return $callback($connection);
                }
            );

        $connection->expects(self::exactly(2))
            ->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (&$statements, &$executedSql): StatementInterface {
                    $executedSql[] = $sql;

                    $statement = array_shift($statements);

                    if (!$statement instanceof StatementInterface) {
                        throw new \RuntimeException(
                            'UNEXPECTED_DATABASE_EXECUTION'
                        );
                    }

                    return $statement;
                }
            );

        $userQuery = $this->createMock(SelectQuery::class);
        $userQuery->method('select')->willReturnSelf();
        $userQuery->method('where')->willReturnSelf();
        $userQuery->method('first')->willReturn(
            new Entity(['id' => 42])
        );

        $usersTable = $this->createMock(Table::class);
        $usersTable->method('getConnection')
            ->willReturn($connection);
        $usersTable->method('find')->willReturn($userQuery);
        $usersTable->expects(self::never())->method('get');
        $usersTable->expects(self::never())->method('saveOrFail');

        $otpTable = $this->createMock(Table::class);
        $otpTable->method('getConnection')
            ->willReturn($connection);
        $otpTable->expects(self::never())->method('get');
        $otpTable->expects(self::never())->method('saveOrFail');

        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(
            static function (string $alias) use (
                $usersTable,
                $otpTable
            ): Table {
                return match ($alias) {
                    'Users' => $usersTable,
                    'PhoneOtpCodes' => $otpTable,
                    default => throw new \RuntimeException(
                        'UNEXPECTED_TABLE_' . $alias
                    ),
                };
            }
        );

        $request = (new ServerRequest())
            ->withMethod('POST')
            ->withParsedBody([
                'phone' => '+84901234567',
                'code' => '123456',
            ]);

        $controller = new class($request) extends AuthController {
            public function __construct(ServerRequest $request)
            {
                parent::__construct($request);
            }
        };

        $controller->setTableLocator($locator);
        $controller->verifyOtp();

        self::assertSame(
            400,
            $controller->getResponse()->getStatusCode()
        );

        self::assertCount(2, $executedSql);

        self::assertStringContainsString(
            'SELECT id FROM users',
            preg_replace('/\s+/', ' ', $executedSql[0])
        );

        $normalizedOtpSql = preg_replace(
            '/\s+/',
            ' ',
            $executedSql[1]
        );

        self::assertStringContainsString(
            "expires_at > NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh'",
            $normalizedOtpSql
        );

        self::assertStringContainsString(
            'FOR UPDATE',
            $normalizedOtpSql
        );
    }
}