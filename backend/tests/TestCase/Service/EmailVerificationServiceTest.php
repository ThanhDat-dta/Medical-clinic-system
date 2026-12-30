<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Model\Table\EmailVerificationTokensTable;
use App\Service\EmailVerificationService;
use App\Service\QueueService;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\I18n\DateTime;
use Cake\ORM\Entity;
use Cake\TestSuite\TestCase;
use RuntimeException;
use Throwable;

class EmailVerificationServiceTest extends TestCase
{
    private const TEST_SECRET = 'phase1-unit-test-secret';

    private Connection $defaultConnection;
    private string $testConnectionName;
    private ?string $originalDefaultAlias = null;
    private mixed $originalSecuritySalt = null;
    private bool $hadSecuritySalt = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultAlias =
            ConnectionManager::aliases()['default'] ?? null;

        $this->hadSecuritySalt = Configure::check('Security.salt');
        $this->originalSecuritySalt = Configure::read('Security.salt');

        $this->testConnectionName =
            'email_verification_unit_' . spl_object_id($this);

        $this->defaultConnection = $this->createMock(Connection::class);

        ConnectionManager::setConfig(
            $this->testConnectionName,
            $this->defaultConnection
        );

        ConnectionManager::alias(
            $this->testConnectionName,
            'default'
        );

        Configure::write('Security.salt', self::TEST_SECRET);
    }

    protected function tearDown(): void
    {
        ConnectionManager::dropAlias('default');

        if ($this->originalDefaultAlias !== null) {
            ConnectionManager::alias(
                $this->originalDefaultAlias,
                'default'
            );
        }

        ConnectionManager::drop($this->testConnectionName);

        if ($this->hadSecuritySalt) {
            Configure::write(
                'Security.salt',
                $this->originalSecuritySalt
            );
        } else {
            Configure::delete('Security.salt');
        }

        parent::tearDown();
    }

    private function createTokensTable(
        ?Connection $connection = null
    ): EmailVerificationTokensTable {
        $connection ??= $this->defaultConnection;

        $table = $this->createMock(
            EmailVerificationTokensTable::class
        );

        $table->method('getConnection')
            ->willReturn($connection);

        return $table;
    }

    private function createService(
        EmailVerificationTokensTable $table,
        ?QueueService $queue = null
    ): EmailVerificationService {
        $queue ??= $this->createMock(QueueService::class);

        $queue->method('usesConnection')
            ->willReturnCallback(
                fn(Connection $connection): bool =>
                    $connection === $this->defaultConnection
            );

        return new EmailVerificationService($table, $queue);
    }

    private function invokeTransactionCallback(): void
    {
        $connection = $this->defaultConnection;

        $connection->expects($this->once())
            ->method('transactional')
            ->willReturnCallback(
                static fn(callable $callback) =>
                    $callback($connection)
            );
    }

    private function expectEligibleUserAndTokenInvalidationQueries(): void
    {
        $statement = $this->createMock(
            \Cake\Database\StatementInterface::class
        );

        $statement->method('fetch')
            ->with('assoc')
            ->willReturn([
                'id' => 42,
                'email' => 'doctor@example.test',
                'email_verified_at' => null,
                'is_active' => true,
            ]);

        $this->defaultConnection
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use ($statement) {
                    if (str_contains($sql, 'FOR UPDATE')) {
                        return $statement;
                    }

                    if (
                        str_contains($sql, 'UPDATE email_verification_tokens')
                        && str_contains(
                            $sql,
                            "SET expires_at = NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh'"
                        )
                        && str_contains(
                            $sql,
                            "AND expires_at > NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh'"
                        )
                    ) {
                        return $statement;
                    }

                    throw new RuntimeException(
                        'UNEXPECTED_EMAIL_VERIFICATION_SQL'
                    );
                }
            );
    }

    public function testRejectsInvalidUserIdBeforeTransaction(): void
    {
        $this->defaultConnection
            ->expects($this->never())
            ->method('transactional');

        $service = $this->createService(
            $this->createTokensTable()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'INVALID_EMAIL_VERIFICATION_REQUEST'
        );

        $service->issue(0, 'doctor@example.test');
    }

    public function testRejectsBlankEmailBeforeTransaction(): void
    {
        $this->defaultConnection
            ->expects($this->never())
            ->method('transactional');

        $service = $this->createService(
            $this->createTokensTable()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'INVALID_EMAIL_VERIFICATION_REQUEST'
        );

        $service->issue(1, '   ');
    }

    public function testRejectsMissingSecretBeforeTransaction(): void
    {
        Configure::write('Security.salt', '');

        $this->defaultConnection
            ->expects($this->never())
            ->method('transactional');

        $service = $this->createService(
            $this->createTokensTable()
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'VERIFICATION_SECRET_NOT_CONFIGURED'
        );

        $service->issue(1, 'doctor@example.test');
    }

    public function testRejectsConnectionMismatch(): void
    {
        $otherConnection = $this->createMock(Connection::class);

        $table = $this->createTokensTable($otherConnection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'VERIFICATION_QUEUE_CONNECTION_MISMATCH'
        );

        $this->createService($table);
    }

    public function testIssuesTokenAndEnqueuesEmailInsideTransaction(): void
    {
        $insideTransaction = false;
        $savedEntity = null;
        $queuedCode = null;

        $table = $this->createTokensTable();

        $table->expects($this->once())
            ->method('newEntity')
            ->with($this->callback(
                static function (array $data): bool {
                    return $data['user_id'] === 42
                        && is_string($data['token_hash'])
                        && strlen($data['token_hash']) === 64
                        && $data['expires_at'] instanceof DateTime;
                }
            ))
            ->willReturnCallback(
                static function (array $data) use (&$savedEntity): Entity {
                    $savedEntity = new Entity($data);

                    return $savedEntity;
                }
            );

        $table->expects($this->once())
            ->method('saveOrFail')
            ->willReturnCallback(
                static function (Entity $entity) use (
                    &$insideTransaction
                ): Entity {
                    if (!$insideTransaction) {
                        throw new RuntimeException(
                            'TOKEN_SAVE_OUTSIDE_TRANSACTION'
                        );
                    }

                    return $entity;
                }
            );

        $queue = $this->createMock(QueueService::class);

        $queue->expects($this->once())
            ->method('enqueueVerificationEmail')
            ->with(
                'doctor@example.test',
                $this->callback(
                    static function (string $code) use (
                        &$insideTransaction,
                        &$queuedCode
                    ): bool {

                        $queuedCode = $code;

                        return preg_match('/^\d{6}$/', $code) === 1;
                    }
                )
            )
            ->willReturnCallback(
                static function (string $email, string $code) use (
                    &$insideTransaction
                ): bool {
                    if (!$insideTransaction) {
                        throw new RuntimeException(
                            'QUEUE_OUTSIDE_TRANSACTION'
                        );
                    }

                    return true;
                }
            );

        $connection = $this->defaultConnection;

        $connection->expects($this->once())
            ->method('transactional')
            ->willReturnCallback(
                static function (callable $callback) use (
                    &$insideTransaction,
                    $connection
                ) {
                    $insideTransaction = true;

                    try {
                        return $callback($connection);
                    } finally {
                        $insideTransaction = false;
                    }
                }
            );

        $this->expectEligibleUserAndTokenInvalidationQueries();

        $service = $this->createService($table, $queue);

        $service->issue(42, ' doctor@example.test ');

        $this->assertNotNull($savedEntity);
        $this->assertNotNull($queuedCode);
        $this->assertSame(42, $savedEntity->user_id);

        $this->assertSame(
            hash_hmac(
                'sha256',
                $queuedCode,
                self::TEST_SECRET
            ),
            $savedEntity->token_hash
        );

        $this->assertInstanceOf(
            DateTime::class,
            $savedEntity->expires_at
        );
    }

    public function testEnqueueFailureThrowsInsideTransaction(): void
    {
        $table = $this->createTokensTable();

        $table->method('newEntity')
            ->willReturnCallback(
                static fn(array $data) => new Entity($data)
            );

        $table->expects($this->once())
            ->method('saveOrFail');

        $queue = $this->createMock(QueueService::class);

        $queue->expects($this->once())
            ->method('enqueueVerificationEmail')
            ->willReturn(false);

        $this->expectEligibleUserAndTokenInvalidationQueries();

        $this->invokeTransactionCallback();

        $service = $this->createService($table, $queue);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'EMAIL_VERIFICATION_QUEUE_ENQUEUE_FAILED'
        );

        $service->issue(42, 'doctor@example.test');
    }

    public function testQueueExceptionBubblesOutOfTransaction(): void
    {
        $table = $this->createTokensTable();

        $table->method('newEntity')
            ->willReturnCallback(
                static fn(array $data) => new Entity($data)
            );

        $table->expects($this->once())
            ->method('saveOrFail');

        $queue = $this->createMock(QueueService::class);

        $expected = new RuntimeException('QUEUE_TEST_FAILURE');

        $queue->expects($this->once())
            ->method('enqueueVerificationEmail')
            ->willThrowException($expected);

        $this->expectEligibleUserAndTokenInvalidationQueries();

        $this->invokeTransactionCallback();

        $service = $this->createService($table, $queue);

        try {
            $service->issue(42, 'doctor@example.test');
            $this->fail('Expected queue exception was not thrown.');
        } catch (Throwable $actual) {
            $this->assertSame($expected, $actual);
        }
    }

    public function testRejectsQueueConnectionMismatch(): void
    {
        $otherConnection = $this->createMock(Connection::class);

        $queue = $this->createMock(QueueService::class);
        $queue->expects($this->once())
            ->method('usesConnection')
            ->with($this->defaultConnection)
            ->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'VERIFICATION_QUEUE_CONNECTION_MISMATCH'
        );

        new EmailVerificationService(
            $this->createTokensTable(),
            $queue
        );
    }
}
