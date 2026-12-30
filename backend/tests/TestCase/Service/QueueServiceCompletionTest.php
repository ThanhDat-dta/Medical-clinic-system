<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\QueueService;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\Datasource\ConnectionManager;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Cake\Core\Configure;

final class QueueServiceCompletionTest extends TestCase
{
    private const CONNECTION_NAME = 'queue_completion_unit_mock';

    private ?string $previousDefaultAlias = null;
    private ?string $previousAuditAlias = null;

    private mixed $previousSecuritySalt = null;
    private bool $hadPreviousSecuritySalt = false;
    protected function setUp(): void
    {
        parent::setUp();

        $this->hadPreviousSecuritySalt = Configure::check('Security.salt');
        $this->previousSecuritySalt = Configure::read('Security.salt');

        Configure::write('Security.salt', 'synthetic-queue-test-secret');
        $this->previousDefaultAlias =
            ConnectionManager::aliases()['default'] ?? null;

        $this->previousAuditAlias =
            ConnectionManager::aliases()['notification_audit'] ?? null;
    }

    protected function tearDown(): void
    {
        ConnectionManager::dropAlias('default');

        if ($this->previousDefaultAlias !== null) {
            ConnectionManager::alias(
                $this->previousDefaultAlias,
                'default'
            );
        }

        ConnectionManager::dropAlias('notification_audit');

        if ($this->previousAuditAlias !== null) {
            ConnectionManager::alias(
                $this->previousAuditAlias,
                'notification_audit'
            );
        }

        ConnectionManager::drop(self::CONNECTION_NAME);

        if ($this->hadPreviousSecuritySalt) {
            Configure::write('Security.salt', $this->previousSecuritySalt);
        } else {
            Configure::delete('Security.salt');
        }

        parent::tearDown();
    }

    public function testCompletionSqlOnlyRedactsEmailVerificationPayload(): void
    {
        $result = $this->invokeMarkCompleted(1, null);

        self::assertSame(1, $result['execute_count']);
        self::assertStringContainsString(
            "AND job_type = 'email_verification'",
            $result['sql']
        );
        self::assertStringContainsString(
            "jsonb_typeof(payload) = 'object'",
            $result['sql']
        );
        self::assertStringContainsString(
            "THEN payload - 'token'",
            $result['sql']
        );
        self::assertStringContainsString(
            'ELSE payload',
            $result['sql']
        );

        self::assertSame(
            [
                'redact_token' => 1,
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'attempt_id' => 7,
            ],
            $result['params']
        );
    }

    public function testLostLeaseThrowsBeforeAttemptUpdate(): void
    {
        $result = $this->invokeMarkCompleted(0, 'completed');

        self::assertInstanceOf(RuntimeException::class, $result['exception']);

        self::assertStringContainsString(
            'Lease for queue job 15 was lost',
            $result['exception']->getMessage()
        );

        self::assertSame(1, $result['execute_count']);

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    public function testAttemptOutcomeIsUpdatedAfterSuccessfulCompletion(): void
    {
        $result = $this->invokeMarkCompleted(1, 'completed');

        self::assertSame(2, $result['execute_count']);

        $jobUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        $attemptUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        $normalizedAttemptSql = preg_replace(
            '/\s+/',
            ' ',
            trim($attemptUpdate['sql'])
        );

        self::assertStringContainsString(
            'WHERE id = :id',
            $normalizedAttemptSql
        );

        self::assertStringContainsString(
            'AND job_id = :job_id',
            $normalizedAttemptSql
        );

        self::assertStringContainsString(
            "AND outcome IN ('started', 'sending')",
            $normalizedAttemptSql
        );

        self::assertSame(7, $attemptUpdate['params']['id']);
        self::assertSame(15, $attemptUpdate['params']['job_id']);
        self::assertSame('completed', $attemptUpdate['params']['outcome']);

        self::assertStringContainsString(
            'UPDATE queued_jobs',
            $jobUpdate['sql']
        );
    }

    public function testCompletionThrowsWhenAttemptUpdateFails(): void
    {
        $result = $this->invokeMarkCompleted(
            1,
            'completed',
            'email_verification',
            0
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);

        self::assertStringContainsString(
            'Could not finalize attempt 7 for queue job 15.',
            $result['exception']->getMessage()
        );

        self::assertSame(2, $result['execute_count']);

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_jobs')
        );

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    public function testCompletionDoesNotRedactOtherEmailPayloads(): void
    {
        $result = $this->invokeMarkCompleted(
            1,
            null,
            'email_result_ready'
        );

        self::assertSame(0, $result['params']['redact_token']);
    }

    public function testReconciliationSentRedactsVerificationToken(): void
    {
        $result = $this->invokeReconciliation('sent');

        self::assertSame(1, $result['params']['redact_token']);
        self::assertSame(1, $result['transaction_count']);

        $attemptLookup = $this->findCall(
            $result['calls'],
            'SELECT outcome FROM queued_job_attempts'
        );

        self::assertStringContainsString(
            'AND job_id = :job_id',
            $attemptLookup['sql']
        );
        self::assertSame(15, $attemptLookup['params']['job_id']);
        self::assertStringContainsString(
            "THEN payload - 'token'",
            $result['sql']
        );
        self::assertStringContainsString(
            "job_type = 'email_verification'",
            $result['sql']
        );
        self::assertStringContainsString(
            "AND status = 'delivery_unknown'",
            $result['sql']
        );
    }

    public function testReconciliationRetryPreservesVerificationToken(): void
    {
        $result = $this->invokeReconciliation('retry');

        self::assertSame(0, $result['params']['redact_token']);
        self::assertSame(1, $result['transaction_count']);

        $attemptLookup = $this->findCall(
            $result['calls'],
            'SELECT outcome FROM queued_job_attempts'
        );

        self::assertStringContainsString(
            'AND job_id = :job_id',
            $attemptLookup['sql']
        );
        self::assertStringContainsString(
            "AND status = 'delivery_unknown'",
            $result['sql']
        );
        self::assertSame(15, $attemptLookup['params']['job_id']);
    }

    public function testRecordAttemptOutcomeRequiresCurrentJobOwnership(): void
    {
        $result = $this->invokeRecordAttemptOutcome(false, 1);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Lease for queue job 15 was lost',
            $result['exception']->getMessage()
        );
        self::assertSame(1, $result['transaction_count']);

        $ownership = $this->findCall(
            $result['calls'],
            'SELECT id FROM queued_jobs'
        );

        self::assertStringContainsString(
            "AND status = 'running'",
            $ownership['sql']
        );
        self::assertStringContainsString(
            'AND lock_token = :lock_token',
            $ownership['sql']
        );
        self::assertStringContainsString(
            'AND active_attempt_id = :attempt_id',
            $ownership['sql']
        );
        self::assertStringContainsString(
            'AND lease_until > NOW()',
            $ownership['sql']
        );

        self::assertSame(15, $ownership['params']['job_id']);
        self::assertSame('synthetic-lock', $ownership['params']['lock_token']);
        self::assertSame(7, $ownership['params']['attempt_id']);

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    public function testRecordAttemptOutcomeUpdatesOnlySendingAttempt(): void
    {
        $result = $this->invokeRecordAttemptOutcome(true, 1);

        $ownership = $this->findCall(
            $result['calls'],
            'SELECT id FROM queued_jobs'
        );

        $attempt = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        self::assertSame(15, $ownership['params']['job_id']);
        self::assertSame('synthetic-lock', $ownership['params']['lock_token']);
        self::assertSame(7, $ownership['params']['attempt_id']);

        $normalizedAttemptSql = preg_replace('/\s+/', ' ', trim($attempt['sql']));

        self::assertStringContainsString('WHERE id = :attempt_id', $normalizedAttemptSql);
        self::assertStringContainsString('AND job_id = :job_id', $normalizedAttemptSql);
        self::assertStringContainsString(
            "AND outcome = 'sending'",
            $normalizedAttemptSql
        );

        self::assertSame(7, $attempt['params']['attempt_id']);
        self::assertSame(15, $attempt['params']['job_id']);
        self::assertSame('accepted', $attempt['params']['outcome']);
    }

    public function testRecordAttemptOutcomeThrowsWhenAttemptIsNoLongerSending(): void
    {
        $result = $this->invokeRecordAttemptOutcome(true, 0);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Could not record outcome for queue attempt 7',
            $result['exception']->getMessage()
        );

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    private function invokeRecordAttemptOutcome(
        bool $ownershipFound,
        int $attemptRowCount
    ): array {
        $calls = [];
        $transactionCount = 0;

        $ownershipStatement = $this->createMock(StatementInterface::class);
        $ownershipStatement->method('fetch')->willReturn(
            $ownershipFound ? ['id' => 15] : false
        );

        $attemptStatement = $this->createMock(StatementInterface::class);
        $attemptStatement->method('rowCount')->willReturn($attemptRowCount);

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use (
                    $connection,
                    &$transactionCount
                ) {
                    $transactionCount++;

                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$calls,
                    $ownershipStatement,
                    $attemptStatement
                ): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    $normalizedSql = preg_replace('/\s+/', ' ', trim($sql));

                    if (str_contains($normalizedSql, 'SELECT id FROM queued_jobs')) {
                        return $ownershipStatement;
                    }

                    if (str_contains($sql, 'UPDATE queued_job_attempts')) {
                        return $attemptStatement;
                    }

                    throw new RuntimeException(
                        'Unexpected SQL in recordAttemptOutcome test.'
                    );
                }
            );

        $service = new QueueService($connection);

        $method = new ReflectionMethod(
            QueueService::class,
            'recordAttemptOutcome'
        );

        $exception = null;

        try {
            $method->invoke(
                $service,
                [
                    'id' => 15,
                    'lock_token' => 'synthetic-lock',
                    'active_attempt_id' => 7,
                ],
                7,
                'accepted',
                [['code' => '250']],
                null,
                null,
                'synthetic@test.local'
            );
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        return [
            'calls' => $calls,
            'transaction_count' => $transactionCount,
            'exception' => $exception,
        ];
    }

    public function testMarkAttemptSendingFencesAttemptAndJobOwnership(): void
    {
        $result = $this->invokeMarkAttemptSending(1);

        self::assertTrue($result['result']);
        self::assertCount(1, $result['calls']);

        $call = $result['calls'][0];

        $normalizedSql = preg_replace(
            '/\s+/',
            ' ',
            trim($call['sql'])
        );

        foreach ([
            'attempt.id = :attempt_id',
            "attempt.outcome = 'started'",
            'job.id = :job_id',
            "job.status = 'running'",
            'job.lock_token = :lock_token',
            'job.active_attempt_id = attempt.id',
            'job.lease_until > NOW()',
        ] as $condition) {
            self::assertStringContainsString(
                $condition,
                $normalizedSql
            );
        }

        self::assertSame(7, $call['params']['attempt_id']);
        self::assertSame(15, $call['params']['job_id']);
        self::assertSame('synthetic-lock', $call['params']['lock_token']);
    }

    public function testMarkAttemptSendingReturnsFalseWhenNoRowIsUpdated(): void
    {
        $result = $this->invokeMarkAttemptSending(0);

        self::assertFalse($result['result']);
        self::assertCount(1, $result['calls']);
    }

    public function testClaimNextLeaseIsAtLeastTimeoutPlusTenSeconds(): void
    {
        $this->assertClaimLeaseConfiguration(
            timeoutSeconds: 30,
            configuredLeaseSeconds: 20,
            expectedLeaseSeconds: 40
        );
    }

    public function testClaimNextUsesConfiguredLeaseWhenItExceedsMinimum(): void
    {
        $this->assertClaimLeaseConfiguration(
            timeoutSeconds: 30,
            configuredLeaseSeconds: 75,
            expectedLeaseSeconds: 75
        );
    }

    public function testClaimNextReturnsNullWhenNoEligibleJobExists(): void
    {
        $result = $this->invokeClaimNext([
            'locked_row' => false,
        ]);

        self::assertNull($result['exception']);
        self::assertNull($result['return_value']);
        self::assertSame(1, $result['transaction_count']);
        self::assertCount(1, $result['calls']);

        $select = $result['calls'][0];

        self::assertStringContainsString(
            'FOR UPDATE SKIP LOCKED',
            $select['sql']
        );
        self::assertSame(
            ['queue' => 'synthetic'],
            $select['params']
        );
    }

    public function testClaimNextClaimsJobAndLinksAttempt(): void
    {
        $result = $this->invokeClaimNext();

        self::assertNull($result['exception']);
        self::assertSame(1, $result['transaction_count']);
        self::assertCount(4, $result['calls']);

        $select = $this->findCall(
            $result['calls'],
            'SELECT id FROM queued_jobs'
        );

        self::assertStringContainsString(
            "status IN ('queued', 'retry_wait')",
            $select['sql']
        );
        self::assertStringContainsString(
            'FOR UPDATE SKIP LOCKED',
            $select['sql']
        );
        self::assertStringContainsString(
            'queue = :queue',
            $select['sql']
        );
        self::assertStringContainsString(
            "available_at <= NOW()",
            $select['sql']
        );
        self::assertStringContainsString(
            'ORDER BY priority DESC, created_at ASC',
            $select['sql']
        );
        self::assertSame('synthetic', $select['params']['queue']);

        $claim = $this->findCall(
            $result['calls'],
            "SET status = 'running'"
        );

        self::assertStringContainsString(
            'attempts = attempts + 1',
            $claim['sql']
        );
        self::assertStringContainsString(
            'lease_until = NOW() + make_interval',
            $claim['sql']
        );
        self::assertStringContainsString(
            'AND status IN (\'queued\', \'retry_wait\')',
            $claim['sql']
        );
        self::assertSame(15, $claim['params']['id']);
        self::assertGreaterThanOrEqual(
            1,
            $claim['params']['lease_seconds']
        );
        self::assertMatchesRegularExpression(
            '/^[a-f0-9]{48}$/',
            $claim['params']['lock_token']
        );

        $insert = $this->findCall(
            $result['calls'],
            'INSERT INTO queued_job_attempts'
        );

        self::assertStringContainsString(
            "'delivery', 'started'",
            $insert['sql']
        );
        self::assertStringContainsString(
            'RETURNING id',
            $insert['sql']
        );
        self::assertSame(15, $insert['params']['job_id']);
        self::assertSame(
            'synthetic-event-15',
            $insert['params']['event_id']
        );

        $link = $this->findCall(
            $result['calls'],
            'SET active_attempt_id = :attempt_id'
        );

        self::assertStringContainsString(
            "status = 'running'",
            $link['sql']
        );
        self::assertStringContainsString(
            'lock_token = :lock_token',
            $link['sql']
        );
        self::assertSame(7, $link['params']['attempt_id']);
        self::assertSame(15, $link['params']['job_id']);
        self::assertSame(
            $claim['params']['lock_token'],
            $link['params']['lock_token']
        );

        self::assertSame(7, $result['return_value']['active_attempt_id']);
    }

    public function testClaimNextReturnsNullWhenClaimUpdateReturnsNoJob(): void
    {
        $result = $this->invokeClaimNext([
            'claimed_job' => false,
        ]);

        self::assertNull($result['exception']);
        self::assertNull($result['return_value']);
        self::assertCount(2, $result['calls']);

        self::assertTrue(
            $this->hasCall(
                $result['calls'],
                'SELECT id FROM queued_jobs'
            )
        );
        self::assertTrue(
            $this->hasCall(
                $result['calls'],
                "SET status = 'running'"
            )
        );
        self::assertFalse(
            $this->hasCall(
                $result['calls'],
                'INSERT INTO queued_job_attempts'
            )
        );
    }

    public function testClaimNextThrowsWhenAttemptInsertReturnsNoId(): void
    {
        $result = $this->invokeClaimNext([
            'attempt' => false,
        ]);

        self::assertInstanceOf(
            RuntimeException::class,
            $result['exception']
        );
        self::assertStringContainsString(
            'Could not create an attempt record for queue job 15',
            $result['exception']->getMessage()
        );

        self::assertTrue(
            $this->hasCall(
                $result['calls'],
                'INSERT INTO queued_job_attempts'
            )
        );
        self::assertFalse(
            $this->hasCall(
                $result['calls'],
                'SET active_attempt_id = :attempt_id'
            )
        );
    }

    public function testClaimNextThrowsWhenAttemptLinkUpdatesNoRows(): void
    {
        $result = $this->invokeClaimNext([
            'link_row_count' => 0,
        ]);

        self::assertInstanceOf(
            RuntimeException::class,
            $result['exception']
        );
        self::assertStringContainsString(
            'Could not link attempt to claimed queue job 15',
            $result['exception']->getMessage()
        );

        self::assertTrue(
            $this->hasCall(
                $result['calls'],
                'INSERT INTO queued_job_attempts'
            )
        );
        self::assertTrue(
            $this->hasCall(
                $result['calls'],
                'SET active_attempt_id = :attempt_id'
            )
        );
    }
 
    private function hasCall(array $calls, string $sqlFragment): bool
    {
        $normalizedFragment = preg_replace(
            '/\s+/',
            ' ',
            trim($sqlFragment)
        );

        foreach ($calls as $call) {
            $normalizedSql = preg_replace(
                '/\s+/',
                ' ',
                trim($call['sql'])
            );

            if (str_contains($normalizedSql, $normalizedFragment)) {
                return true;
            }
        }

        return false;
    }

    private function invokeProcessClaimedJob(
        array $delivery,
        ?array $payload = null,
        int $sendingRowCount = 1,
        ?array $verificationRecord = null
    ): array {
        $verificationRecord ??= [
            'id' => 1,
            'email_verified_at' => null,
            'token_id' => 10,
            'token_hash' => hash_hmac(
                'sha256',
                'synthetic-verification-token',
                'synthetic-queue-test-secret'
            ),
            'attempts' => 0,
            'is_active' => true,
        ];
        $calls = [];
        $attemptOutcome = 'started';

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use ($connection) {
                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$calls,
                    $delivery,
                    $sendingRowCount,
                    $verificationRecord,
                    &$attemptOutcome
                ): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    $normalizedSql = preg_replace(
                        '/\s+/',
                        ' ',
                        trim($sql)
                    );

                    if (
                        str_contains($normalizedSql, 'SET outcome = :outcome')
                        && isset($params['outcome'])
                    ) {
                        $attemptOutcome = (string)$params['outcome'];
                    }

                    $rowCount = str_contains(
                        $normalizedSql,
                        "SET outcome = 'sending'"
                    ) ? $sendingRowCount : 1;

                    $statement = $this->createMock(StatementInterface::class);
                    $statement->method('rowCount')->willReturn($rowCount);

                    if (str_contains(
                        $normalizedSql,
                        'SELECT id FROM queued_jobs'
                    )) {
                        $statement->method('fetch')->willReturn(['id' => 15]);
                    } elseif (
                        str_contains($normalizedSql, 'FROM users u')
                        && str_contains(
                            $normalizedSql,
                            'email_verification_tokens'
                        )
                    ) {
                        $statement->method('fetch')->willReturn(
                            ($verificationRecord['is_active'] ?? true) === true
                                ? $verificationRecord
                                : false
                        );
                    } elseif (str_contains(
                        $normalizedSql,
                        'SELECT outcome FROM queued_job_attempts'
                    )) {
                        $statement->method('fetch')->willReturn([
                            'outcome' => $attemptOutcome,
                        ]);
                    } else {
                        $statement->method('fetch')->willReturn(false);
                    }

                    return $statement;
                }
            );

        ConnectionManager::setConfig(
            self::CONNECTION_NAME,
            $connection
        );

        ConnectionManager::alias(
            self::CONNECTION_NAME,
            'default'
        );

        $service = new class($connection, $delivery) extends QueueService {
            public bool $smtpCalled = false;

            public function __construct(
                Connection $connection,
                private array $delivery
            ) {
                parent::__construct($connection);
            }

            protected function sendVerificationEmailDetailed(
                string $email,
                string $token
            ): array {
                $this->smtpCalled = true;

                return $this->delivery;
            }
        };

        $method = new ReflectionMethod(
            QueueService::class,
            'processClaimedJob'
        );

        $method->invoke($service, [
            'id' => 15,
            'job_type' => 'email_verification',
            'payload' => $payload ?? [
                'email' => 'synthetic@example.test',
                'token' => 'synthetic-verification-token',
            ],
            'lock_token' => 'synthetic-lock',
            'active_attempt_id' => 7,
            'attempts' => 1,
            'max_attempts' => 3,
        ]);

        return [
            'calls' => $calls,
            'smtp_called' => $service->smtpCalled,
        ];
    }

    private function findCall(array $calls, string $sqlFragment): array
    {
        $normalizedFragment = preg_replace('/\s+/', ' ', trim($sqlFragment));

        foreach ($calls as $call) {
            $normalizedSql = preg_replace('/\s+/', ' ', trim($call['sql']));

            if (str_contains($normalizedSql, $normalizedFragment)) {
                return $call;
            }
        }

        self::fail('SQL call not found: ' . $sqlFragment);

        return [];
    }

    private function invokeMarkCompleted(
        int $rowCount,
        ?string $attemptOutcome,
        string $jobType = 'email_verification',
        int $attemptRowCount = 1
    ): array {
        $calls = [];
        $allSql = [];

        $jobStatement = $this->createMock(StatementInterface::class);
        $jobStatement->method('rowCount')->willReturn($rowCount);

        $attemptStatement = $this->createMock(StatementInterface::class);
        $attemptStatement->method('rowCount')->willReturn($attemptRowCount);

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use ($connection) {
                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$calls,
                    &$allSql,
                    $jobStatement,
                    $attemptStatement
                ): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    $allSql[] = $sql;

                    if (str_contains($sql, 'UPDATE queued_jobs')) {
                        return $jobStatement;
                    }

                    if (str_contains($sql, 'UPDATE queued_job_attempts')) {
                        return $attemptStatement;
                    }

                    throw new RuntimeException(
                        'Unexpected SQL in markCompleted test.'
                    );
                }
            );

        ConnectionManager::setConfig(self::CONNECTION_NAME, $connection);
        ConnectionManager::alias(self::CONNECTION_NAME, 'default');

        $service = new QueueService($connection);

        $method = new ReflectionMethod(QueueService::class, 'markCompleted');

        $exception = null;

        try {
            $method->invoke(
                $service,
                [
                    'id' => 15,
                    'lock_token' => 'synthetic-lock',
                    'active_attempt_id' => 7,
                    'job_type' => $jobType,
                ],
                $attemptOutcome
            );
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        return [
            'execute_count' => count($calls),
            'sql' => $calls[0]['sql'] ?? '',
            'params' => $calls[0]['params'] ?? [],
            'all_sql' => implode("\n", $allSql),
            'calls' => $calls,
            'exception' => $exception,
        ];
    }

    public function testVerificationAcceptedCompletesJobAndRedactsToken(): void
    {
        $result = $this->invokeProcessClaimedJob([
            'outcome' => 'accepted',
            'smtp_response' => [['code' => '250']],
            'message_id' => 'verification@test.local',
            'provider_message_id' => null,
            'error' => null,
        ]);

        $verificationQuery = $this->findCall(
            $result['calls'],
            'FROM users u'
        );

        $normalizedVerificationSql = preg_replace(
            '/\s+/',
            ' ',
            trim($verificationQuery['sql'])
        );

        self::assertStringContainsString(
            "t.expires_at > NOW() AT TIME ZONE 'Asia/Ho_Chi_Minh'",
            $normalizedVerificationSql
        );

        $attempt = $this->findCall(
            $result['calls'],
            'SET outcome = :outcome'
        );

        self::assertSame('accepted', $attempt['params']['outcome']);

        $completion = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertSame(1, $completion['params']['redact_token']);
        self::assertStringContainsString(
            "THEN payload - 'token'",
            $completion['sql']
        );
    }

    public function testVerificationRejectedPreservesTokenAndSchedulesRetry(): void
    {
        $result = $this->invokeProcessClaimedJob([
            'outcome' => 'rejected',
            'smtp_response' => [['code' => '550']],
            'message_id' => null,
            'provider_message_id' => null,
            'error' => 'SMTP rejected',
        ]);

        $attempt = $this->findCall(
            $result['calls'],
            'SET outcome = :outcome'
        );

        self::assertSame('rejected', $attempt['params']['outcome']);

        $failure = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertSame(0, $failure['params']['uncertain']);
        self::assertStringContainsString(
            "WHEN :uncertain = 1 THEN 'delivery_unknown'",
            $failure['sql']
        );
        self::assertStringContainsString(
            "WHEN attempts < max_attempts THEN 'retry_wait'",
            $failure['sql']
        );
        self::assertStringNotContainsString(
            "THEN payload - 'token'",
            $failure['sql']
        );
    }

    public function testVerificationUnknownPreservesTokenAndRequiresReconciliation(): void
    {
        $result = $this->invokeProcessClaimedJob([
            'outcome' => 'unknown',
            'smtp_response' => [],
            'message_id' => null,
            'provider_message_id' => null,
            'error' => 'SMTP response unavailable',
        ]);

        $attempt = $this->findCall(
            $result['calls'],
            'SET outcome = :outcome'
        );

        self::assertSame('unknown', $attempt['params']['outcome']);

        $failure = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertSame(1, $failure['params']['uncertain']);
        self::assertStringContainsString(
            "WHEN :uncertain = 1 THEN 'delivery_unknown'",
            $failure['sql']
        );
        self::assertStringNotContainsString(
            "THEN payload - 'token'",
            $failure['sql']
        );
    }

    public function testProcessNextProcessesOnlyTheConfiguredLimit(): void
    {
        $calls = [];
        $claimIndex = 0;
        $attemptIndex = 0;

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use ($connection) {
                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (&$calls, &$claimIndex, &$attemptIndex): StatementInterface {
                    $normalizedSql = preg_replace('/\s+/', ' ', trim($sql));

                    $type = null;
                    $fetchResult = null;
                    $rowCount = 1;

                    if (str_starts_with($normalizedSql, 'WITH expired AS')) {
                        $type = 'recovery';
                        $fetchResult = ['recovered' => 0];
                    } elseif (
                        str_starts_with($normalizedSql, 'SELECT id FROM queued_jobs')
                        && str_contains($normalizedSql, 'ORDER BY priority')
                    ) {
                        $type = 'claim_select';
                        $claimIndex++;
                        $fetchResult = ['id' => 100 + $claimIndex];
                    } elseif (
                        str_starts_with($normalizedSql, 'UPDATE queued_jobs')
                        && str_contains($normalizedSql, 'RETURNING *')
                    ) {
                        $type = 'claim_update';
                        $fetchResult = [
                            'id' => (int)$params['id'],
                            'job_type' => 'synthetic_unsupported',
                            'attempts' => 1,
                            'max_attempts' => 3,
                            'lock_token' => (string)$params['lock_token'],
                            'dedupe_key' => null,
                        ];
                    } elseif (
                        str_starts_with($normalizedSql, 'INSERT INTO queued_job_attempts')
                    ) {
                        $type = 'attempt_insert';
                        $attemptIndex++;
                        $fetchResult = ['id' => 500 + $attemptIndex];
                    } elseif (
                        str_starts_with($normalizedSql, 'UPDATE queued_jobs')
                        && str_contains($normalizedSql, 'SET active_attempt_id')
                    ) {
                        $type = 'attempt_link';
                    } elseif (
                        str_starts_with($normalizedSql, 'SELECT id FROM queued_jobs')
                        && str_contains($normalizedSql, 'FOR UPDATE')
                    ) {
                        $type = 'failure_ownership';
                        $fetchResult = ['id' => (int)$params['id']];
                    } elseif (
                        str_starts_with($normalizedSql, 'SELECT outcome FROM queued_job_attempts')
                    ) {
                        $type = 'failure_attempt_select';
                        $fetchResult = ['outcome' => 'started'];
                    } elseif (
                        str_starts_with($normalizedSql, 'UPDATE queued_job_attempts')
                    ) {
                        $type = 'attempt_failure';
                    } elseif (
                        str_starts_with($normalizedSql, 'UPDATE queued_jobs')
                    ) {
                        $type = 'job_failure';
                    } else {
                        throw new RuntimeException(
                            'Unexpected SQL in processNext limit test: ' . $normalizedSql
                        );
                    }

                    $calls[] = [
                        'type' => $type,
                        'sql' => $normalizedSql,
                        'params' => $params,
                    ];

                    $statement = $this->createMock(StatementInterface::class);
                    $statement->method('fetch')->willReturn($fetchResult);
                    $statement->method('rowCount')->willReturn($rowCount);

                    return $statement;
                }
            );

        $service = new QueueService($connection);
        $result = $service->processNext('synthetic', 2);

        self::assertSame(2, $result);
        self::assertCount(17, $calls);

        $types = array_column($calls, 'type');

        self::assertSame(1, count(array_filter(
            $types,
            static fn(string $type): bool => $type === 'recovery'
        )));

        foreach ([
            'claim_select',
            'claim_update',
            'attempt_insert',
            'attempt_link',
            'failure_ownership',
            'failure_attempt_select',
            'attempt_failure',
            'job_failure',
        ] as $type) {
            self::assertSame(
                2,
                count(array_filter(
                    $types,
                    static fn(string $actual): bool => $actual === $type
                )),
                'Unexpected call count for ' . $type
            );
        }

        $claimSelects = array_values(array_filter(
            $calls,
            static fn(array $call): bool => $call['type'] === 'claim_select'
        ));

        self::assertSame(
            ['synthetic', 'synthetic'],
            array_column(array_column($claimSelects, 'params'), 'queue')
        );

        foreach ($calls as $call) {
            if (in_array($call['type'], ['recovery', 'claim_select'], true)) {
                self::assertSame('synthetic', $call['params']['queue']);
            }
        }

        $claimUpdates = array_values(array_filter(
            $calls,
            static fn(array $call): bool => $call['type'] === 'claim_update'
        ));

        self::assertSame(
            [101, 102],
            array_column(array_column($claimUpdates, 'params'), 'id')
        );

        $attemptInserts = array_values(array_filter(
            $calls,
            static fn(array $call): bool => $call['type'] === 'attempt_insert'
        ));

        self::assertSame(
            [101, 102],
            array_column(array_column($attemptInserts, 'params'), 'job_id')
        );

        $attemptLinks = array_values(array_filter(
            $calls,
            static fn(array $call): bool => $call['type'] === 'attempt_link'
        ));

        self::assertSame(
            [501, 502],
            array_column(array_column($attemptLinks, 'params'), 'attempt_id')
        );

        $failureUpdates = array_values(array_filter(
            $calls,
            static fn(array $call): bool => $call['type'] === 'job_failure'
        ));

        self::assertSame(
            [101, 102],
            array_column(array_column($failureUpdates, 'params'), 'id')
        );
    }
    public function testProcessNextRecoversOnceAndStopsWhenNoJobCanBeClaimed(): void
    {
        $calls = [];

        $recoveryStatement = $this->createMock(StatementInterface::class);
        $recoveryStatement->method('fetch')->willReturn(['recovered' => 0]);

        $claimStatement = $this->createMock(StatementInterface::class);
        $claimStatement->method('fetch')->willReturn(null);

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use ($connection) {
                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (&$calls, $recoveryStatement, $claimStatement): StatementInterface {
                    $normalizedSql = preg_replace('/\s+/', ' ', trim($sql));

                    if (str_starts_with($normalizedSql, 'WITH expired AS')) {
                        $calls[] = [
                            'type' => 'recovery',
                            'params' => $params,
                        ];

                        return $recoveryStatement;
                    }

                    if (str_starts_with(
                        $normalizedSql,
                        'SELECT id FROM queued_jobs'
                    )) {
                        $calls[] = [
                            'type' => 'claim',
                            'params' => $params,
                        ];

                        return $claimStatement;
                    }

                    throw new RuntimeException(
                        'Unexpected SQL in processNext test: ' . $normalizedSql
                    );
                }
            );

        $service = new QueueService($connection);
        $result = $service->processNext('synthetic', 5);

        self::assertSame(0, $result);
        self::assertCount(2, $calls);
        self::assertSame('recovery', $calls[0]['type']);
        self::assertSame('claim', $calls[1]['type']);
        self::assertSame(
            ['queue' => 'synthetic'],
            $calls[0]['params']
        );
        self::assertSame(
            ['queue' => 'synthetic'],
            $calls[1]['params']
        );
    }

    private function invokePrivateQueueMethod(
        string $methodName,
        array $job,
        array $options = []
    ): array {
        $calls = [];
        $transactionCount = 0;

        $jobStatement = $this->createMock(StatementInterface::class);
        $jobStatement->method('fetch')->willReturn(
            $options['locked_job'] ?? ['id' => 15]
        );

        $attemptStatement = $this->createMock(StatementInterface::class);
        $attemptStatement->method('fetch')->willReturn(
            array_key_exists('attempt', $options)
                ? $options['attempt']
                : ['outcome' => 'started']
        );

        $rowCounts = $options['row_counts'] ?? [1, 1];
        $updateIndex = 0;

        $genericStatement = $this->createMock(StatementInterface::class);
        $genericStatement->method('rowCount')->willReturnCallback(
            static function () use (&$rowCounts, &$updateIndex): int {
                return $rowCounts[$updateIndex++] ?? 1;
            }
        );

        $recoveryStatement = $this->createMock(StatementInterface::class);
        $recoveryStatement->method('fetch')->willReturn(
            ['recovered' => $options['recovered'] ?? 2]
        );

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use (
                    $connection,
                    &$transactionCount
                ) {
                    $transactionCount++;

                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$calls,
                    $jobStatement,
                    $attemptStatement,
                    $genericStatement,
                    $recoveryStatement
                ): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    $normalizedSql = preg_replace(
                        '/\s+/',
                        ' ',
                        trim($sql)
                    );

                    if (str_starts_with($normalizedSql, 'WITH expired AS')) {
                        return $recoveryStatement;
                    }

                    if (str_starts_with(
                        $normalizedSql,
                        'SELECT id FROM queued_jobs'
                    )) {
                        return $jobStatement;
                    }

                    if (str_starts_with(
                        $normalizedSql,
                        'SELECT outcome FROM queued_job_attempts'
                    )) {
                        return $attemptStatement;
                    }

                    if (str_starts_with($normalizedSql, 'UPDATE ')) {
                        return $genericStatement;
                    }

                    throw new RuntimeException(
                        'Unexpected SQL in invokePrivateQueueMethod: '
                        . $normalizedSql
                    );
                }
            );

        $service = new QueueService($connection);
        $exception = null;
        $returnValue = null;

        try {
            $method = new ReflectionMethod(
                QueueService::class,
                $methodName
            );

            if ($methodName === 'recoverExpiredJobs') {
                $returnValue = $method->invoke(
                    $service,
                    $options['queue'] ?? null
                );
            } else {
                $arguments = [$job];

                if ($methodName === 'markSuperseded') {
                    $arguments[] = $options['reason'] ?? 'synthetic supersede';
                } elseif ($methodName === 'recordFailure') {
                    $arguments[] = new RuntimeException(
                        $options['error'] ?? 'synthetic failure'
                    );
                }

                $method->invokeArgs($service, $arguments);
            }
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        return [
            'calls' => $calls,
            'transaction_count' => $transactionCount,
            'exception' => $exception,
            'return_value' => $returnValue,
        ];
    }
 
    private function invokeReconciliation(
        string $decision,
        array $options = []
    ): array {
        $calls = [];
        $transactionCount = 0;

        $jobStatement = $this->createMock(StatementInterface::class);
        $jobStatement->method('fetch')->willReturn(
            $options['job'] ?? [
                'id' => 15,
                'status' => 'delivery_unknown',
                'job_type' => 'email_verification',
                'active_attempt_id' => 7,
                'available_at' => '2026-12-07 09:00:00',
                'dedupe_key' => null,
                'attempts' => 1,
                'max_attempts' => 3,
            ]
        );

        $attemptStatement = $this->createMock(StatementInterface::class);
        $attemptStatement->method('fetch')->willReturn(
            $options['attempt'] ?? ['outcome' => 'unknown']
        );

        $genericStatement = $this->createMock(StatementInterface::class);
        $genericStatement->method('rowCount')->willReturn(
            $options['row_count'] ?? 1
        );

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use (
                    $connection,
                    &$transactionCount
                ) {
                    $transactionCount++;

                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$calls,
                    $jobStatement,
                    $attemptStatement,
                    $genericStatement
                ): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    if (str_contains($sql, 'SELECT * FROM queued_jobs')) {
                        return $jobStatement;
                    }

                    if (str_contains(
                        $sql,
                        'SELECT outcome FROM queued_job_attempts'
                    )) {
                        return $attemptStatement;
                    }

                    return $genericStatement;
                }
            );

        ConnectionManager::setConfig(
            self::CONNECTION_NAME,
            $connection
        );

        ConnectionManager::alias(
            self::CONNECTION_NAME,
            'default'
        );

        $service = new QueueService($connection);
        $exception = null;

        try {
            $service->reconcileDeliveryUnknown(
                $options['job_id'] ?? 15,
                $decision,
                $options['reason'] ?? 'Synthetic reconciliation test',
                $options['reviewed_by'] ?? 'unit-test-reviewer',
                $options['authorize_duplicate_risk'] ?? ($decision === 'retry')
            );
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }
        $jobUpdate = null;

        foreach ($calls as $call) {
            if (str_contains($call['sql'], 'UPDATE queued_jobs')) {
                $jobUpdate = $call;
                break;
            }
        }
        return [
            'calls' => $calls,
            'transaction_count' => $transactionCount,
            'exception' => $exception,
            'params' => $jobUpdate['params'] ?? null,
            'sql' => $jobUpdate['sql'] ?? null,
        ];
    }

    public function testReconciliationRejectsInvalidDecisionBeforeTransaction(): void
    {
        $result = $this->invokeReconciliation('unknown');

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertSame(
            'Reconciliation decision must be sent or retry.',
            $result['exception']->getMessage()
        );
        self::assertSame(0, $result['transaction_count']);
        self::assertCount(0, $result['calls']);
    }

    public function testReconciliationRejectsBlankReasonBeforeTransaction(): void
    {
        $result = $this->invokeReconciliation('sent', [
            'reason' => '   ',
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertSame(
            'Reconciliation reason and reviewer are required.',
            $result['exception']->getMessage()
        );
        self::assertSame(0, $result['transaction_count']);
        self::assertCount(0, $result['calls']);
    }

    public function testReconciliationRejectsBlankReviewerBeforeTransaction(): void
    {
        $result = $this->invokeReconciliation('sent', [
            'reviewed_by' => ' ',
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertSame(0, $result['transaction_count']);
        self::assertCount(0, $result['calls']);
    }

    public function testReconciliationRejectsJobNotAwaitingReconciliation(): void
    {
        $result = $this->invokeReconciliation('sent', [
            'job' => [
                'id' => 15,
                'status' => 'running',
            ],
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'is not awaiting delivery reconciliation',
            $result['exception']->getMessage()
        );
        self::assertSame(1, $result['transaction_count']);
        self::assertCount(1, $result['calls']);
    }

    public function testReconciliationRejectsMissingAttemptHistory(): void
    {
        $result = $this->invokeReconciliation('sent', [
            'attempt' => false,
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'has no attempt history to reconcile',
            $result['exception']->getMessage()
        );
        self::assertCount(2, $result['calls']);
    }

    public function testReconciliationRetryRequiresDuplicateRiskAuthorization(): void
    {
        $result = $this->invokeReconciliation('retry', [
            'authorize_duplicate_risk' => false,
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'requires explicit duplicate-risk authorization',
            $result['exception']->getMessage()
        );
        self::assertCount(2, $result['calls']);
    }

    public function testReconciliationCannotRetryAcceptedAttempt(): void
    {
        $result = $this->invokeReconciliation('retry', [
            'attempt' => ['outcome' => 'accepted'],
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'SMTP acceptance is recorded',
            $result['exception']->getMessage()
        );
        self::assertCount(2, $result['calls']);
    }

    public function testReconciliationCannotRetryAfterMaximumAttempts(): void
    {
        $result = $this->invokeReconciliation('retry', [
            'job' => [
                'id' => 15,
                'status' => 'delivery_unknown',
                'job_type' => 'email_verification',
                'active_attempt_id' => 7,
                'available_at' => '2026-12-07 09:00:00',
                'dedupe_key' => null,
                'attempts' => 3,
                'max_attempts' => 3,
            ],
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'maximum attempts have been exhausted',
            $result['exception']->getMessage()
        );
        self::assertCount(2, $result['calls']);
    }

    public function testReconciliationThrowsWhenJobUpdateDoesNotAffectOneRow(): void
    {
        $result = $this->invokeReconciliation('sent', [
            'row_count' => 0,
        ]);

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Could not persist reconciliation decision for queue job 15',
            $result['exception']->getMessage()
        );
        self::assertCount(4, $result['calls']);

        $update = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertStringContainsString(
            "AND status = 'delivery_unknown'",
            $update['sql']
        );
    }

    private function invokeClaimNext(array $options = []): array
    {
        $calls = [];
        $transactionCount = 0;

        $selectStatement = $this->createMock(StatementInterface::class);
        $selectStatement->method('fetch')->willReturn(
            $options['locked_row'] ?? ['id' => 15]
        );

        $claimStatement = $this->createMock(StatementInterface::class);
        $claimStatement->method('fetch')->willReturn(
            array_key_exists('claimed_job', $options)
                ? $options['claimed_job']
                : [
                    'id' => 15,
                    'dedupe_key' => 'synthetic-event-15',
                    'attempts' => 1,
                ]
        );

        $attemptStatement = $this->createMock(StatementInterface::class);
        $attemptStatement->method('fetch')->willReturn(
            array_key_exists('attempt', $options)
                ? $options['attempt']
                : ['id' => 7]
        );

        $linkStatement = $this->createMock(StatementInterface::class);
        $linkStatement->method('rowCount')->willReturn(
            $options['link_row_count'] ?? 1
        );

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['transactional', 'execute'])
            ->getMock();

        $connection->method('transactional')
            ->willReturnCallback(
                static function (\Closure $callback) use (
                    $connection,
                    &$transactionCount
                ) {
                    $transactionCount++;

                    return $callback($connection);
                }
            );

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$calls,
                    $selectStatement,
                    $claimStatement,
                    $attemptStatement,
                    $linkStatement
                ): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    $normalizedSql = preg_replace(
                        '/\s+/',
                        ' ',
                        trim($sql)
                    );

                    if (str_starts_with(
                        $normalizedSql,
                        'SELECT id FROM queued_jobs'
                    )) {
                        return $selectStatement;
                    }

                    if (str_starts_with(
                        $normalizedSql,
                        "UPDATE queued_jobs SET status = 'running'"
                    )) {
                        return $claimStatement;
                    }

                    if (str_starts_with(
                        $normalizedSql,
                        'INSERT INTO queued_job_attempts'
                    )) {
                        return $attemptStatement;
                    }

                    if (str_starts_with(
                        $normalizedSql,
                        'UPDATE queued_jobs SET active_attempt_id'
                    )) {
                        return $linkStatement;
                    }

                    throw new RuntimeException(
                        'Unexpected SQL in invokeClaimNext: '
                        . $normalizedSql
                    );
                }
            );

        $service = new QueueService($connection);
        $exception = null;
        $returnValue = null;

        try {
            $method = new ReflectionMethod(
                QueueService::class,
                'claimNext'
            );

            $returnValue = $method->invoke(
                $service,
                $options['queue'] ?? 'synthetic'
            );
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        return [
            'calls' => $calls,
            'transaction_count' => $transactionCount,
            'exception' => $exception,
            'return_value' => $returnValue,
        ];
    }

    private function assertClaimLeaseConfiguration(
        int $timeoutSeconds,
        int $configuredLeaseSeconds,
        int $expectedLeaseSeconds
    ): void {
        $previousTimeout = Configure::read('Queue.defaultTimeoutSeconds');
        $previousLease = Configure::read('Queue.defaultLeaseSeconds');

        try {
            Configure::write(
                'Queue.defaultTimeoutSeconds',
                $timeoutSeconds
            );
            Configure::write(
                'Queue.defaultLeaseSeconds',
                $configuredLeaseSeconds
            );

            $result = $this->invokeClaimNext();

            self::assertNull($result['exception']);

            $claim = $this->findCall(
                $result['calls'],
                "SET status = 'running'"
            );

            self::assertSame(
                $expectedLeaseSeconds,
                $claim['params']['lease_seconds']
            );
        } finally {
            if ($previousTimeout === null) {
                Configure::delete('Queue.defaultTimeoutSeconds');
            } else {
                Configure::write(
                    'Queue.defaultTimeoutSeconds',
                    $previousTimeout
                );
            }

            if ($previousLease === null) {
                Configure::delete('Queue.defaultLeaseSeconds');
            } else {
                Configure::write(
                    'Queue.defaultLeaseSeconds',
                    $previousLease
                );
            }
        }
    }

    private function invokeMarkAttemptSending(int $rowCount): array
    {
        $calls = [];

        $statement = $this->createMock(StatementInterface::class);
        $statement->method('rowCount')->willReturn($rowCount);

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['execute'])
            ->getMock();

        $connection->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (&$calls, $statement): StatementInterface {
                    $calls[] = [
                        'sql' => $sql,
                        'params' => $params,
                        'types' => $types,
                    ];

                    return $statement;
                }
            );

        $service = new QueueService($connection);

        $method = new ReflectionMethod(
            QueueService::class,
            'markAttemptSending'
        );

        $result = $method->invoke($service, [
            'id' => 15,
            'lock_token' => 'synthetic-lock',
            'active_attempt_id' => 7,
        ]);

        return [
            'result' => $result,
            'calls' => $calls,
        ];
    }

    public function testMarkSupersededFencesJobAndAttemptUpdates(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'markSuperseded',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
            ]
        );

        self::assertNull($result['exception']);
        self::assertSame(1, $result['transaction_count']);

        $jobUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        $attemptUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        $jobSql = preg_replace('/\s+/', ' ', trim($jobUpdate['sql']));
        $attemptSql = preg_replace('/\s+/', ' ', trim($attemptUpdate['sql']));

        foreach ([
            'WHERE id = :id',
            "AND status = 'running'",
            'AND lock_token = :lock_token',
            'AND active_attempt_id = :attempt_id',
            'AND lease_until > NOW()',
        ] as $condition) {
            self::assertStringContainsString($condition, $jobSql);
        }

        self::assertSame(15, $jobUpdate['params']['id']);
        self::assertSame('synthetic-lock', $jobUpdate['params']['lock_token']);
        self::assertSame(7, $jobUpdate['params']['attempt_id']);

        self::assertStringContainsString('WHERE id = :id', $attemptSql);
        self::assertStringContainsString('AND job_id = :job_id', $attemptSql);
        self::assertStringContainsString(
            "AND outcome IN ('started', 'sending')",
            $attemptSql
        );

        self::assertSame(7, $attemptUpdate['params']['id']);
        self::assertSame(15, $attemptUpdate['params']['job_id']);
    }

    public function testMarkSupersededStopsWhenJobLeaseIsLost(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'markSuperseded',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
            ],
            ['row_counts' => [0]]
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Could not supersede queue job 15',
            $result['exception']->getMessage()
        );

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    public function testRecordFailureFencesAttemptAndJobUpdates(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recordFailure',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
                'job_type' => 'sms_notification',
                'attempts' => 0,
                'max_attempts' => 5,
            ]
        );

        self::assertNull($result['exception']);
        self::assertSame(1, $result['transaction_count']);

        $ownership = $this->findCall(
            $result['calls'],
            'SELECT id FROM queued_jobs'
        );

        $attemptLookup = $this->findCall(
            $result['calls'],
            'SELECT outcome'
        );

        $attemptUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        $jobUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        $ownershipSql = preg_replace('/\s+/', ' ', trim($ownership['sql']));
        $attemptSql = preg_replace('/\s+/', ' ', trim($attemptUpdate['sql']));
        $jobSql = preg_replace('/\s+/', ' ', trim($jobUpdate['sql']));

        foreach ([
            "AND status = 'running'",
            'AND lock_token = :lock_token',
            'AND lease_until > NOW()',
            'AND active_attempt_id = :attempt_id',
        ] as $condition) {
            self::assertStringContainsString($condition, $ownershipSql);
        }

        self::assertStringContainsString('AND job_id = :job_id', $attemptLookup['sql']);

        self::assertStringContainsString('WHERE id = :id', $attemptSql);
        self::assertStringContainsString('AND job_id = :job_id', $attemptSql);
        self::assertStringContainsString(
            "AND outcome IN ('started', 'sending')",
            $attemptSql
        );

        self::assertSame(7, $attemptUpdate['params']['id']);
        self::assertSame(15, $attemptUpdate['params']['job_id']);

        foreach ([
            "AND status = 'running'",
            'AND lock_token = :lock_token',
            'AND lease_until > NOW()',
            'AND active_attempt_id = :attempt_id',
        ] as $condition) {
            self::assertStringContainsString($condition, $jobSql);
        }

        self::assertSame(15, $jobUpdate['params']['id']);
        self::assertSame('synthetic-lock', $jobUpdate['params']['lock_token']);
        self::assertSame(7, $jobUpdate['params']['attempt_id']);
    }

    public function testRecordFailureThrowsWhenAttemptUpdateFails(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recordFailure',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
                'job_type' => 'sms_notification',
                'attempts' => 0,
                'max_attempts' => 5,
            ],
            ['row_counts' => [0]]
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Could not record failed outcome for attempt 7',
            $result['exception']->getMessage()
        );

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_jobs')
        );
    }

    public function testRecordFailureThrowsWhenJobUpdateFails(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recordFailure',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
                'job_type' => 'sms_notification',
                'attempts' => 0,
                'max_attempts' => 5,
            ],
            ['row_counts' => [1, 0]]
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Could not persist failure state for queue job 15',
            $result['exception']->getMessage()
        );

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_jobs')
        );
    }

    public function testRecordFailureDoesNotRewriteUncertainEmailAttempt(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recordFailure',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
                'job_type' => 'email_verification',
                'attempts' => 0,
                'max_attempts' => 5,
            ],
            ['attempt' => ['outcome' => 'accepted']]
        );

        self::assertNull($result['exception']);

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );

        $jobUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertSame(1, $jobUpdate['params']['uncertain']);
    }

    public function testRecoverExpiredJobsFencesAttemptHistoryByJobAndAttempt(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recoverExpiredJobs',
            [],
            ['queue' => 'synthetic', 'recovered' => 2]
        );

        self::assertNull($result['exception']);
        self::assertSame(2, $result['return_value']);
        self::assertCount(1, $result['calls']);

        $sql = preg_replace(
            '/\s+/',
            ' ',
            trim($result['calls'][0]['sql'])
        );

        self::assertStringContainsString(
            'attempt.id = updated.active_attempt_id',
            $sql
        );
        self::assertStringContainsString(
            'attempt.job_id = updated.id',
            $sql
        );
        self::assertStringContainsString(
            "attempt.outcome IN ('started', 'sending', 'accepted')",
            $sql
        );
        foreach ([
            "WHERE status = 'running'",
            'lease_until IS NOT NULL',
            'lease_until <= NOW()',
            'FOR UPDATE SKIP LOCKED',
            "left(expired.job_type, 6) = 'email_' THEN 'delivery_unknown'",
            'expired.attempts >= expired.max_attempts THEN \'failed\'',
            "ELSE 'retry_wait'",
            'locked_at = NULL',
            'lease_until = NULL',
            'lock_token = NULL',
        ] as $fragment) {
            self::assertStringContainsString($fragment, $sql);
        }
        self::assertSame(
            ['queue' => 'synthetic'],
            $result['calls'][0]['params']
        );
    }

    public function testMarkSupersededThrowsWhenAttemptUpdateFails(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'markSuperseded',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
            ],
            ['row_counts' => [1, 0]]
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'Could not supersede attempt 7 for queue job 15',
            $result['exception']->getMessage()
        );

        self::assertTrue(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    public function testRecordFailureStopsWhenJobLeaseIsLost(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recordFailure',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
                'job_type' => 'email_verification',
            ],
            ['locked_job' => false]
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'lease is no longer owned',
            $result['exception']->getMessage()
        );

        self::assertFalse(
            $this->hasCall($result['calls'], 'SELECT outcome')
        );

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );
    }

    public function testRecordFailureStopsWhenAttemptRecordIsMissing(): void
    {
        $result = $this->invokePrivateQueueMethod(
            'recordFailure',
            [
                'id' => 15,
                'lock_token' => 'synthetic-lock',
                'active_attempt_id' => 7,
                'job_type' => 'sms_notification',
                'attempts' => 0,
                'max_attempts' => 5,
            ],
            ['attempt' => false]
        );

        self::assertInstanceOf(RuntimeException::class, $result['exception']);
        self::assertStringContainsString(
            'attempt record is missing',
            $result['exception']->getMessage()
        );

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_job_attempts')
        );

        self::assertFalse(
            $this->hasCall($result['calls'], 'UPDATE queued_jobs')
        );
    }

    public function testVerificationInvalidEmailDoesNotStartSendingOrCallSmtp(): void
    {
        $result = $this->invokeProcessClaimedJob(
            [
                'outcome' => 'accepted',
                'smtp_response' => [],
                'message_id' => null,
                'provider_message_id' => null,
                'error' => null,
            ],
            [
                'email' => '',
                'token' => 'synthetic-token',
            ]
        );

        self::assertFalse($result['smtp_called']);

        self::assertFalse(
            $this->hasCall(
                $result['calls'],
                "SET outcome = 'sending'"
            )
        );
        $attemptFailure = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        $jobFailure = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertSame(
            'rejected',
            $attemptFailure['params']['outcome']
        );

        self::assertSame(
            0,
            $jobFailure['params']['uncertain']
        );
    }

    public function testVerificationInvalidTokenDoesNotStartSendingOrCallSmtp(): void
    {
        $result = $this->invokeProcessClaimedJob(
            [
                'outcome' => 'accepted',
                'smtp_response' => [],
                'message_id' => null,
                'provider_message_id' => null,
                'error' => null,
            ],
            [
                'email' => 'synthetic@example.test',
                'token' => '',
            ]
        );

        self::assertFalse($result['smtp_called']);

        self::assertFalse(
            $this->hasCall(
                $result['calls'],
                "SET outcome = 'sending'"
            )
        );
        $attemptFailure = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        $jobFailure = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        self::assertSame(
            'rejected',
            $attemptFailure['params']['outcome']
        );

        self::assertSame(
            0,
            $jobFailure['params']['uncertain']
        );
    }

    public function testVerificationDoesNotCallSmtpWhenSendingTransitionFails(): void
    {
        $result = $this->invokeProcessClaimedJob(
            [
                'outcome' => 'accepted',
                'smtp_response' => [],
                'message_id' => null,
                'provider_message_id' => null,
                'error' => null,
            ],
            null,
            0
        );

        self::assertFalse($result['smtp_called']);

        self::assertTrue(
            $this->hasCall(
                $result['calls'],
                "SET outcome = 'sending'"
            )
        );
        
        self::assertFalse(
            $this->hasCall($result['calls'], 'SET outcome = :outcome')
        );

        self::assertFalse(
            $this->hasCall(
                $result['calls'],
                'UPDATE queued_jobs'
            )
        );
    }

    public function testVerificationInvalidHashIsSupersededWithoutCallingSmtp(): void
    {
        $result = $this->invokeProcessClaimedJob(
            ['outcome' => 'accepted'],
            null,
            1,
            [
                'id' => 1,
                'email_verified_at' => null,
                'token_id' => 10,
                'token_hash' => str_repeat('a', 64),
                'attempts' => 0,
            ]
        );

        $this->assertFalse($result['smtp_called']);

        $jobUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_jobs'
        );

        $this->assertNotNull($jobUpdate);
        $this->assertStringContainsString("'superseded'", $jobUpdate['sql']);
        $this->assertStringContainsString(
            "THEN payload - 'token'",
            $jobUpdate['sql']
        );

        $attemptUpdate = $this->findCall(
            $result['calls'],
            'UPDATE queued_job_attempts'
        );

        $this->assertNotNull($attemptUpdate);
        $this->assertStringContainsString(
            "outcome = 'superseded'",
            $attemptUpdate['sql']
        );

        $this->assertFalse(
            $this->hasCall($result['calls'], "SET outcome = 'sending'")
        );
    }

    public function testVerificationInactiveAccountDoesNotCallSmtp(): void
    {
        $verificationRecord = [
            'id' => 1,
            'email_verified_at' => null,
            'token_id' => 10,
            'token_hash' => hash_hmac(
                'sha256',
                'synthetic-verification-token',
                'synthetic-queue-test-secret'
            ),
            'attempts' => 0,
            'is_active' => false,
        ];

        $result = $this->invokeProcessClaimedJob(
            ['outcome' => 'accepted'],
            null,
            1,
            $verificationRecord
        );

        $verificationQuery = $this->findCall(
            $result['calls'],
            'FROM users u'
        );

        self::assertStringContainsString(
            'u.is_active = TRUE',
            $verificationQuery['sql']
        );

        self::assertFalse($result['smtp_called']);

        $sendingCalls = array_filter(
            $result['calls'],
            static fn(array $call): bool =>
                str_contains($call['sql'], "outcome = 'sending'")
        );

        self::assertSame([], array_values($sendingCalls));
    }
}
