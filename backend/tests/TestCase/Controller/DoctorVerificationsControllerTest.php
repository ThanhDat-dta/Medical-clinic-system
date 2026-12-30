<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\DoctorVerificationsController;
use App\Controller\AppController;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Datasource\ConnectionManager;
use Cake\Datasource\FactoryLocator;
use Cake\Http\ServerRequest;
use Cake\I18n\FrozenTime;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class DoctorVerificationsControllerTest extends TestCase
{
    private ?LocatorInterface $previousLocator = null;
    private ?string $previousDefaultAlias = null;

    private const CONNECTION_NAME = 'doctor_verifications_unit_mock';

    protected function setUp(): void
    {
        try {
            $this->previousLocator = FactoryLocator::get('Table');
        } catch (\InvalidArgumentException) {
            $this->previousLocator = null;
        }

        $this->previousDefaultAlias =
            ConnectionManager::aliases()['default'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->previousLocator === null) {
            FactoryLocator::drop('Table');
        } else {
            FactoryLocator::add('Table', $this->previousLocator);
        }

        ConnectionManager::dropAlias('default');

        if ($this->previousDefaultAlias !== null) {
            ConnectionManager::alias($this->previousDefaultAlias, 'default');
        }

        ConnectionManager::drop(self::CONNECTION_NAME);
    }

    public function testApproveCommitsQualificationReviewAndAuditTogether(): void
    {
        [$controller, $state] = $this->fixture();

        $controller->approve(41);

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);

        self::assertSame('verified', $state->stored['verified_status']);

        self::assertCount(1, $state->reviews);
        self::assertSame(41, $state->reviews[0]['qualification_id']);
        self::assertSame(12, $state->reviews[0]['reviewer_id']);
        self::assertSame('verified', $state->reviews[0]['decision']);
        self::assertNull($state->reviews[0]['reason']);
        self::assertInstanceOf(FrozenTime::class, $state->reviews[0]['reviewed_at']);

        self::assertCount(1, $state->audits);
        self::assertSame('approve_doctor_qualification', $state->audits[0]['action']);
        self::assertSame('DoctorQualification', $state->audits[0]['entity_type']);
        self::assertSame(41, $state->audits[0]['entity_id']);
        self::assertSame(12, $state->audits[0]['user_id']);
        self::assertSame(
            ['decision' => 'verified', 'review_id' => 701],
            $state->audits[0]['metadata']
        );
    }

    public function testRejectStoresTrimmedReasonAndAuditInSameTransaction(): void
    {
        [$controller, $state] = $this->fixture(
            reason: '  Missing original certificate  '
        );

        $controller->reject(41);

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);

        self::assertSame('rejected', $state->stored['verified_status']);

        self::assertCount(1, $state->reviews);
        self::assertSame('rejected', $state->reviews[0]['decision']);
        self::assertSame(
            'Missing original certificate',
            $state->reviews[0]['reason']
        );

        self::assertCount(1, $state->audits);
        self::assertSame(
            'reject_doctor_qualification',
            $state->audits[0]['action']
        );
        self::assertSame(
            ['decision' => 'rejected', 'review_id' => 701],
            $state->audits[0]['metadata']
        );
    }

    public function testRejectWithoutReasonReturns422WithoutStartingTransaction(): void
    {
        [$controller, $state] = $this->fixture(reason: " \t ");

        $controller->reject(41);

        self::assertSame(422, $controller->getResponse()->getStatusCode());
        self::assertSame(0, $state->transactions);
        self::assertSame(0, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertSame('pending', $state->stored['verified_status']);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    public function testApproveWithoutCertificateReturns422WithoutWrites(): void
    {
        [$controller, $state] = $this->fixture(certificateFile: null);

        $controller->approve(41);

        self::assertSame(422, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->transactions);
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertSame('pending', $state->stored['verified_status']);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    public function testAlreadyReviewedQualificationReturns409WithoutWrites(): void
    {
        [$controller, $state] = $this->fixture(status: 'verified');

        $controller->approve(41);

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->transactions);
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertSame('verified', $state->stored['verified_status']);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    public function testMissingQualificationReturns404WithoutWrites(): void
    {
        [$controller, $state] = $this->fixture(qualificationExists: false);

        $controller->approve(41);

        self::assertSame(404, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->transactions);
        self::assertSame(1, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    public function testInvalidIdReturns400WithoutStartingTransaction(): void
    {
        [$controller, $state] = $this->fixture();

        $controller->approve('not-an-id');

        self::assertSame(400, $controller->getResponse()->getStatusCode());
        self::assertSame(0, $state->transactions);
        self::assertSame(0, $state->commits);
        self::assertSame(0, $state->rollbacks);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    public function testAuditFailureRollsBackQualificationAndReview(): void
    {
        [$controller, $state] = $this->fixture(failure: 'audit');

        $controller->approve(41);

        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->transactions);
        self::assertSame(0, $state->commits);
        self::assertSame(1, $state->rollbacks);

        self::assertSame('pending', $state->stored['verified_status']);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    public function testUnconfirmedCommitReturns503WithoutClaimingRollback(): void
    {
        [$controller, $state] = $this->fixture(failure: 'commit_unknown');

        $controller->approve(41);

        self::assertSame(503, $controller->getResponse()->getStatusCode());
        self::assertSame(1, $state->transactions);
        self::assertSame(0, $state->commits);
        self::assertSame(0, $state->rollbacks);

        // The transaction outcome is uncertain. Staged data is deliberately
        // not represented as committed or rolled back by this fixture.
        self::assertSame('pending', $state->stored['verified_status']);
        self::assertCount(0, $state->reviews);
        self::assertCount(0, $state->audits);
    }

    private function fixture(
        ?string $failure = null,
        string $status = 'pending',
        ?string $certificateFile = 'private/qualifications/certificate-41.pdf',
        bool $qualificationExists = true,
        string $reason = 'Synthetic rejection reason'
    ): array {
        $qualification = [
            'id' => 41,
            'doctor_id' => 9,
            'verified_status' => $status,
            'certificate_file' => $certificateFile,
        ];

        $state = (object)[
            'active' => false,
            'transactions' => 0,
            'commits' => 0,
            'rollbacks' => 0,
            'stored' => $qualification,
            'pendingQualification' => null,
            'reviews' => [],
            'pendingReview' => null,
            'audits' => [],
            'pendingAudit' => null,
            'qualificationExists' => $qualificationExists,
        ];

        $driver = $this->createMock(Driver::class);
        $driver->method('inTransaction')
            ->willReturnCallback(fn(): bool => $state->active);

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getWriteDriver',
                'inTransaction',
                'begin',
                'commit',
                'rollback',
                'execute',
            ])
            ->getMock();

        $connection->method('getWriteDriver')->willReturn($driver);

        $connection->method('inTransaction')
            ->willReturnCallback(fn(): bool => $state->active);

        $connection->method('begin')
            ->willReturnCallback(function () use ($state): bool {
                self::assertFalse($state->active);
                $state->transactions++;
                $state->active = true;

                return true;
            });

        $connection->method('commit')
            ->willReturnCallback(function () use ($state, $failure): bool {
                if ($failure === 'commit_unknown') {
                    throw new RuntimeException('synthetic commit uncertainty');
                }

                $state->stored = $state->pendingQualification
                    ?? $state->stored;

                if ($state->pendingReview !== null) {
                    $state->reviews[] = $state->pendingReview;
                }

                if ($state->pendingAudit !== null) {
                    $state->audits[] = $state->pendingAudit;
                }

                $state->commits++;
                $state->active = false;

                return true;
            });

        $connection->method('rollback')
            ->willReturnCallback(function () use ($state): bool {
                $state->rollbacks++;
                $state->pendingQualification = null;
                $state->pendingReview = null;
                $state->pendingAudit = null;
                $state->active = false;

                return true;
            });

        $connection->method('execute')
            ->willReturnCallback(
                function (string $sql, array $params = []) use (
                    $state
                ): StatementInterface {
                    self::assertStringContainsString(
                        'FOR UPDATE',
                        $sql
                    );
                    self::assertSame(['id' => 41], $params);

                    $row = $state->qualificationExists
                        ? ['id' => 41]
                        : false;

                    $statement = $this->createMock(StatementInterface::class);
                    $statement->method('fetch')->willReturn($row);

                    return $statement;
                }
            );

        $qualifications = $this->createMock(Table::class);
        $qualifications->method('getConnection')->willReturn($connection);

        $qualifications->method('get')
            ->willReturnCallback(
                fn() => new Entity(
                    $state->stored
                )
            );

        $qualifications->method('saveOrFail')
            ->willReturnCallback(
                function ($entity, array $options) use (
                    $state,
                    $connection,
                    $qualifications
                ) {
                    self::assertTrue($state->active);
                    self::assertSame($connection, $qualifications->getConnection());
                    self::assertSame(['atomic' => false], $options);

                    $state->pendingQualification = $entity->toArray();

                    return $entity;
                }
            );

        $reviews = $this->createMock(Table::class);
        $reviews->method('getConnection')->willReturn($connection);

        $reviews->method('newEntity')
            ->willReturnCallback(
                fn(array $data) => new Entity($data + ['id' => 701])
            );

        $reviews->method('saveOrFail')
            ->willReturnCallback(
                function ($entity, array $options) use (
                    $state,
                    $connection,
                    $reviews
                ) {
                    self::assertTrue($state->active);
                    self::assertSame($connection, $reviews->getConnection());
                    self::assertSame(['atomic' => false], $options);
                    self::assertNotNull($state->pendingQualification);

                    $state->pendingReview = $entity->toArray();

                    return $entity;
                }
            );

        $audits = $this->createMock(Table::class);
        $audits->method('getConnection')->willReturn($connection);

        $audits->method('newEntity')
            ->willReturnCallback(fn(array $data) => new Entity($data));

        $audits->method('saveOrFail')
            ->willReturnCallback(
                function ($entity, array $options) use (
                    $state,
                    $failure,
                    $connection,
                    $audits
                ) {
                    self::assertTrue($state->active);
                    self::assertSame($connection, $audits->getConnection());
                    self::assertSame(['atomic' => false], $options);
                    self::assertNotNull($state->pendingQualification);
                    self::assertNotNull($state->pendingReview);

                    if ($failure === 'audit') {
                        throw new RuntimeException('synthetic audit failure');
                    }

                    $state->pendingAudit = $entity->toArray();

                    return $entity;
                }
            );

        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['DoctorQualifications', [], $qualifications],
            ['DoctorQualificationReviews', [], $reviews],
            ['AuditLogs', [], $audits],
        ]);

        FactoryLocator::add('Table', $locator);
        ConnectionManager::setConfig(self::CONNECTION_NAME, $connection);
        ConnectionManager::alias(self::CONNECTION_NAME, 'default');

        $request = new ServerRequest([
            'url' => '/',
            'method' => 'PATCH',
            'post' => ['reason' => $reason],
            'environment' => ['REMOTE_ADDR' => '127.0.0.1'],
        ]);

        $controller = new DoctorVerificationsController($request);
        $controller->setTableLocator($locator);

        (new ReflectionProperty(
            AppController::class,
            'currentUser'
        ))->setValue(
            $controller,
            ['sub' => 12, 'role' => 'admin']
        );

        return [$controller, $state];
    }
}