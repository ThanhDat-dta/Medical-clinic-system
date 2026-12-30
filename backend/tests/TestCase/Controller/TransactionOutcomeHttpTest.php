<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\AppController;
use App\Controller\Api\Admin\ClinicOperationsController as AdminClinicOperationsController;
use App\Controller\Api\Admin\AppointmentsController as AdminAppointmentsController;
use App\Controller\Api\Admin\PatientsController;
use App\Controller\Api\AppointmentsController;
use App\Controller\Api\Doctor\ClinicOperationsController as DoctorClinicOperationsController;
use App\Error\Renderer\ApiExceptionRenderer;
use App\Service\ClinicOperationsGateway;
use App\Service\ClinicTransactionOutcomeException as Outcome;
use Cake\Controller\Controller;
use Cake\Core\Configure;
use Cake\Datasource\FactoryLocator;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class TransactionOutcomeHttpTest extends TestCase
{
    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
    }

    public static function uncertainOutcomes(): array
    {
        return [
            'begin failed' => [Outcome::BEGIN_FAILED],
            'commit unknown' => [Outcome::COMMIT_UNKNOWN],
            'rollback unknown' => [Outcome::ROLLBACK_UNKNOWN],
        ];
    }

    #[DataProvider('uncertainOutcomes')]
    public function testBaseControllerReturnsSanitized503ForUncertainOutcomes(string $outcome): void
    {
        $controller = new class($this->request('test')) extends AppController {
            public function respondForTest(Outcome $exception): void
            {
                $this->respondTransactionOutcome($exception);
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->respondForTest($this->outcomeException($outcome));

        $this->assertUncertainOutcomeResponse($controller, $outcome);
    }

    public function testAdminClinicOperationsActionReturnsBeginFailureWithoutRepeatingCheckIn(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('checkInAppointment')
            ->with(74, 12, 'synthetic-idempotency-key', self::anything(), null, null)
            ->willThrowException($this->outcomeException(Outcome::BEGIN_FAILED));
        $service->expects(self::never())->method('queueEntry');

        $controller = new AdminClinicOperationsController($this->request('checkIn', [
            'appointment_id' => 74,
        ]));
        $this->authenticate($controller, 'admin');
        $this->setPrivateProperty($controller, AdminClinicOperationsController::class, 'operations', $service);
        $controller->checkIn();

        $this->assertUncertainOutcomeResponse($controller, Outcome::BEGIN_FAILED);
    }

    public function testAdminCheckInMapsActiveIntakeConflictTo409(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);

        $service->expects(self::once())
            ->method('checkInAppointment')
            ->with(74, 12, 'synthetic-idempotency-key', self::anything(), null, null)
            ->willThrowException(new Outcome(
                Outcome::ROLLED_BACK,
                'PATIENT_HAS_ACTIVE_INTAKE',
                new RuntimeException('PATIENT_HAS_ACTIVE_INTAKE')
            ));

        $service->expects(self::never())->method('queueEntry');

        $controller = new AdminClinicOperationsController($this->request('checkIn', [
            'appointment_id' => 74,
        ]));

        $this->authenticate($controller, 'admin');

        $this->setPrivateProperty(
            $controller,
            AdminClinicOperationsController::class,
            'operations',
            $service
        );

        $controller->checkIn();

        $body = $this->renderBody($controller, $status);

        self::assertSame(409, $status);
        self::assertSame([
            'error' => 'Bệnh nhân đã có lượt tiếp nhận khác đang hoạt động.',
        ], $body);
    }

    public function testAdminWalkInMapsActiveIntakeConflictTo409(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);

        $service->expects(self::once())
            ->method('createWalkIn')
            ->with(
                [
                    'patient_id' => 30,
                    'doctor_id' => 6,
                    'doctor_schedule_id' => null,
                ],
                12,
                'synthetic-idempotency-key',
                self::anything()
            )
            ->willThrowException(new Outcome(
                Outcome::ROLLED_BACK,
                'PATIENT_HAS_ACTIVE_INTAKE',
                new RuntimeException('PATIENT_HAS_ACTIVE_INTAKE')
            ));

        $service->expects(self::never())->method('queueEntry');

        $controller = new AdminClinicOperationsController(
            $this->request('walkIn', [
                'patient_id' => 30,
                'doctor_id' => 6,
                'doctor_schedule_id' => null,
            ])
        );

        $this->authenticate($controller, 'admin');

        $this->setPrivateProperty(
            $controller,
            AdminClinicOperationsController::class,
            'operations',
            $service
        );

        $controller->walkIn();

        $body = $this->renderBody($controller, $status);

        self::assertSame(409, $status);
        self::assertSame([
            'error' => 'Bệnh nhân đã có lượt tiếp nhận khác đang hoạt động.',
        ], $body);
    }

    public function testAdminCheckInReturnsTheSameDeferredDecisionOnReplay(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::exactly(2))
            ->method('checkInAppointment')
            ->with(74, 12, 'synthetic-idempotency-key', self::anything(), 'defer_to_end_of_day', 'Synthetic reason')
            ->willReturnOnConsecutiveCalls(
                [
                    'id' => 74,
                    'status' => 'deferred_to_end_of_day',
                    'resource_type' => 'LateArrivalDisposition',
                    'replayed' => false,
                ],
                [
                    'id' => 74,
                    'status' => 'deferred_to_end_of_day',
                    'resource_type' => 'LateArrivalDisposition',
                    'replayed' => true,
                ]
            );
        $service->expects(self::never())->method('queueEntry');
        $data = [
            'appointment_id' => 74,
            'late_arrival_disposition' => 'defer_to_end_of_day',
            'late_arrival_reason' => 'Synthetic reason',
        ];
        $responses = [];
        for ($i = 0; $i < 2; $i++) {
            $controller = new AdminClinicOperationsController($this->request('checkIn', $data));
            $this->authenticate($controller, 'admin');
            $this->setPrivateProperty($controller, AdminClinicOperationsController::class, 'operations', $service);
            $controller->checkIn();
            $responses[] = $this->renderBody($controller, $status);
            self::assertSame(202, $status);
        }

        self::assertSame([
            'appointment_id' => 74,
            'disposition' => 'defer_to_end_of_day',
            'status' => 'deferred_recorded',
            'appointment_status_unchanged' => true,
            'check_in_created' => false,
            'queue_entry_created' => false,
        ], $responses[0]);
        self::assertSame($responses[0], $responses[1]);
    }

    public function testDoctorClinicOperationsMapsRollbackUnknownTo503(): void
    {
        $controller = new DoctorClinicOperationsController($this->request('complete'));
        $exception = $this->outcomeException(Outcome::ROLLBACK_UNKNOWN);
        $handler = new ReflectionMethod(DoctorClinicOperationsController::class, 'operationError');
        $handler->invoke($controller, $exception);

        $this->assertUncertainOutcomeResponse($controller, Outcome::ROLLBACK_UNKNOWN);
    }

    public static function clinicControllers(): array
    {
        return [
            'admin' => [AdminClinicOperationsController::class],
            'doctor' => [DoctorClinicOperationsController::class],
        ];
    }

    #[DataProvider('clinicControllers')]
    public function testRolledBackBeginFailureReturnsSanitized503(string $controllerClass): void
    {
        $controller = new $controllerClass($this->request('test'));
        $exception = new Outcome(
            Outcome::ROLLED_BACK,
            Outcome::BEGIN_FAILED,
            new RuntimeException('synthetic SQLSTATE password=not-real connection=not-real')
        );
        (new ReflectionMethod($controllerClass, 'operationError'))->invoke($controller, $exception);

        $body = $this->assertUncertainOutcomeResponse($controller, Outcome::ROLLED_BACK);
        self::assertSame('Giao dịch đã được hủy.', $body['error']);
    }

    public static function clinicUncertainOutcomes(): array
    {
        return [
            'admin commit' => [AdminClinicOperationsController::class, Outcome::COMMIT_UNKNOWN],
            'admin rollback' => [AdminClinicOperationsController::class, Outcome::ROLLBACK_UNKNOWN],
            'doctor commit' => [DoctorClinicOperationsController::class, Outcome::COMMIT_UNKNOWN],
            'doctor rollback' => [DoctorClinicOperationsController::class, Outcome::ROLLBACK_UNKNOWN],
        ];
    }

    #[DataProvider('clinicUncertainOutcomes')]
    public function testClinicOperationsKeepsUncertainOutcomeMetadata(string $controllerClass, string $outcome): void
    {
        $controller = new $controllerClass($this->request('test'));
        (new ReflectionMethod($controllerClass, 'operationError'))->invoke($controller, $this->outcomeException($outcome));

        $this->assertUncertainOutcomeResponse($controller, $outcome);
    }

    #[DataProvider('clinicControllers')]
    public function testClinicOperationsRejectsUnverifiableLegacyKey(string $controllerClass): void
    {
        $controller = new $controllerClass($this->request('test'));
        (new ReflectionMethod($controllerClass, 'operationError'))->invoke(
            $controller,
            new Outcome(Outcome::ROLLED_BACK, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE')
        );

        $body = $this->renderBody($controller, $status);
        self::assertSame(409, $status);
        self::assertSame(['error' => 'Không thể xác minh an toàn yêu cầu cũ.'], $body);
    }

    #[DataProvider('clinicControllers')]
    public function testClinicOperationsKeepsConfirmedBusinessConflict(string $controllerClass): void
    {
        $controller = new $controllerClass($this->request('test'));
        (new ReflectionMethod($controllerClass, 'operationError'))->invoke(
            $controller,
            new Outcome(Outcome::ROLLED_BACK, 'OPERATION_CONFLICT')
        );

        $body = $this->renderBody($controller, $status);
        self::assertSame(409, $status);
        self::assertSame([
            'error' => 'Yêu cầu xung đột với một thao tác đang xử lý hoặc trạng thái đã tồn tại.',
        ], $body);
    }

    public static function internalIdempotencyErrors(): array
    {
        return [
            'admin missing result' => [AdminClinicOperationsController::class, 'IDEMPOTENCY_RESOURCE_MISSING'],
            'admin update failed' => [AdminClinicOperationsController::class, 'IDEMPOTENCY_RESULT_UPDATE_FAILED'],
            'doctor missing result' => [DoctorClinicOperationsController::class, 'IDEMPOTENCY_RESOURCE_MISSING'],
            'doctor update failed' => [DoctorClinicOperationsController::class, 'IDEMPOTENCY_RESULT_UPDATE_FAILED'],
        ];
    }

    #[DataProvider('internalIdempotencyErrors')]
    public function testInternalIdempotencyErrorsReachSanitizedGlobalRenderer(
        string $controllerClass,
        string $error
    ): void {
        $request = $this->request('test');
        $controller = new $controllerClass($request);
        $exception = new Outcome(
            Outcome::ROLLED_BACK,
            $error,
            new RuntimeException('synthetic SQLSTATE password=not-real connection=not-real')
        );
        try {
            (new ReflectionMethod($controllerClass, 'operationError'))->invoke($controller, $exception);
            self::fail('An internal idempotency error must reach the global exception handler.');
        } catch (Outcome $caught) {
            self::assertSame($exception, $caught);
        }

        $renderer = new class($exception, $request) extends ApiExceptionRenderer {
            protected function _getController(): Controller
            {
                return new Controller($this->request);
            }
        };
        $response = $renderer->render();
        self::assertSame(500, $response->getStatusCode());
        self::assertSame([
            'error' => 'An internal server error occurred.',
            'request_id' => 'synthetic-request-id',
        ], json_decode((string)$response->getBody(), true));
    }

    public function testAppointmentsCheckInReturnsCommitUnknownWithoutRepeatingMutation(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('checkInAppointment')
            ->with(74, 12, 'synthetic-idempotency-key', self::anything(), null, null)
            ->willThrowException($this->outcomeException(Outcome::COMMIT_UNKNOWN));
        $service->expects(self::never())->method('queueEntry');

        $controller = new class($this->request('checkIn'), $service) extends AppointmentsController {
            public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
            {
                parent::__construct($request);
            }

            protected function createClinicOperationsService(): ClinicOperationsGateway
            {
                return $this->service;
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->checkIn(74);

        $this->assertUncertainOutcomeResponse($controller, Outcome::COMMIT_UNKNOWN);
    }

    public static function transferUncertainOutcomes(): array
    {
        $cases = [];
        foreach ([AppointmentsController::class, AdminAppointmentsController::class] as $controller) {
            foreach ([Outcome::BEGIN_FAILED, Outcome::COMMITTED, Outcome::COMMIT_UNKNOWN, Outcome::ROLLBACK_UNKNOWN] as $outcome) {
                $cases["$controller $outcome"] = [$controller, $outcome];
            }
        }

        return $cases;
    }

    #[DataProvider('transferUncertainOutcomes')]
    public function testTransferDoesNotReportAnUncertainOrCommittedTransactionAsAnUnchangedAppointment(
        string $controllerClass,
        string $outcome
    ): void {
        $controller = new $controllerClass($this->request('transferDoctor'));
        (new ReflectionMethod($controllerClass, 'respondDoctorTransferError'))
            ->invoke($controller, $this->outcomeException($outcome));

        $body = $this->assertUncertainOutcomeResponse($controller, $outcome);
        self::assertStringNotContainsString('Lịch cũ vẫn được giữ nguyên', $body['error']);
        if ($outcome === Outcome::COMMITTED) {
            self::assertStringContainsString('đã được ghi nhận', $body['error']);
        }
    }

    public function testConfirmedTransferConflictKeepsItsExistingResponse(): void
    {
        foreach ([AppointmentsController::class, AdminAppointmentsController::class] as $controllerClass) {
            $controller = new $controllerClass($this->request('transferDoctor'));
            (new ReflectionMethod($controllerClass, 'respondDoctorTransferError'))
                ->invoke($controller, new Outcome(Outcome::ROLLED_BACK, 'SAME_DOCTOR'));

            $body = $this->renderBody($controller, $status);
            self::assertSame(422, $status);
            self::assertSame('Vui lòng chọn bác sĩ khác.', $body['error']);
            self::assertArrayNotHasKey('transaction_outcome', $body);
        }
    }

    public function testPatientCreationReturnsRollbackUnknownWithoutRepeatingMutation(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('createPatient')
            ->with([], 12, 'synthetic-idempotency-key', self::anything(), 'synthetic-request-id')
            ->willThrowException($this->outcomeException(Outcome::ROLLBACK_UNKNOWN));

        $controller = new class($this->request('add'), $service) extends PatientsController {
            public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
            {
                parent::__construct($request);
            }

            protected function createClinicOperationsService(): ClinicOperationsGateway
            {
                return $this->service;
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->add();

        $this->assertUncertainOutcomeResponse($controller, Outcome::ROLLBACK_UNKNOWN);
    }

    public function testAdminWalkInReturnsCommitUnknownWithoutRepeatingMutation(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('createWalkIn')
            ->with([], 12, 'synthetic-idempotency-key', self::anything())
            ->willThrowException($this->outcomeException(Outcome::COMMIT_UNKNOWN));

        $controller = new class($this->request('walkIn'), $service) extends AdminAppointmentsController {
            public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
            {
                parent::__construct($request);
            }

            protected function createClinicOperationsService(): ClinicOperationsGateway
            {
                return $this->service;
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->walkIn();

        $this->assertUncertainOutcomeResponse($controller, Outcome::COMMIT_UNKNOWN);
    }

    public function testAdminClinicOperationsKeepsBusinessConflictStatus(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('checkInAppointment')
            ->willThrowException(new RuntimeException('APPOINTMENT_NOT_CHECKINABLE'));
        $service->expects(self::never())->method('queueEntry');
        $controller = new AdminClinicOperationsController($this->request('checkIn', [
            'appointment_id' => 74,
        ]));
        $this->authenticate($controller, 'admin');
        $this->setPrivateProperty($controller, AdminClinicOperationsController::class, 'operations', $service);
        $controller->checkIn();

        $body = $this->renderBody($controller, $status);
        self::assertSame(409, $status);
        self::assertSame('Lịch hẹn không ở trạng thái có thể check-in.', $body['error']);
        self::assertArrayNotHasKey('transaction_outcome', $body);
        self::assertArrayNotHasKey('automatic_retry', $body);
    }

    public function testPatientCreationKeepsIdempotencyConflictStatusForConfirmedRollback(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('createPatient')
            ->willThrowException(new Outcome(Outcome::ROLLED_BACK, 'IDEMPOTENCY_KEY_REUSED'));
        $controller = new class($this->request('add'), $service) extends PatientsController {
            public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
            {
                parent::__construct($request);
            }

            protected function createClinicOperationsService(): ClinicOperationsGateway
            {
                return $this->service;
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->add();

        $body = $this->renderBody($controller, $status);
        self::assertSame(409, $status);
        self::assertSame('Khóa Idempotency-Key đã được dùng cho yêu cầu khác.', $body['error']);
        self::assertArrayNotHasKey('transaction_outcome', $body);
        self::assertArrayNotHasKey('automatic_retry', $body);
    }

    public function testAppointmentsCheckInKeepsBusinessConflictStatus(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('checkInAppointment')
            ->willThrowException(new RuntimeException('APPOINTMENT_NOT_CHECKINABLE'));
        $service->expects(self::never())->method('queueEntry');
        $controller = new class($this->request('checkIn'), $service) extends AppointmentsController {
            public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
            {
                parent::__construct($request);
            }

            protected function createClinicOperationsService(): ClinicOperationsGateway
            {
                return $this->service;
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->checkIn(74);

        $body = $this->renderBody($controller, $status);
        self::assertSame(409, $status);
        self::assertSame('Chỉ có thể check-in lịch đã xác nhận hoặc đang trễ.', $body['error']);
        self::assertArrayNotHasKey('transaction_outcome', $body);
        self::assertArrayNotHasKey('automatic_retry', $body);
    }

    public function testDoctorClinicOperationsKeepsAuthorizationFailureStatus(): void
    {
        $controller = new DoctorClinicOperationsController($this->request('accept'));
        $handler = new ReflectionMethod(DoctorClinicOperationsController::class, 'operationError');
        $handler->invoke($controller, new RuntimeException('DOCTOR_NOT_ASSIGNED'));

        $body = $this->renderBody($controller, $status);
        self::assertSame(403, $status);
        self::assertSame('Lượt hàng đợi không thuộc bác sĩ đang đăng nhập.', $body['error']);
        self::assertArrayNotHasKey('transaction_outcome', $body);
        self::assertArrayNotHasKey('automatic_retry', $body);
    }

    public function testAdminWalkInKeepsNotFoundBusinessStatus(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())
            ->method('createWalkIn')
            ->willThrowException(new RuntimeException('PATIENT_OR_DOCTOR_NOT_FOUND'));
        $controller = new class($this->request('walkIn'), $service) extends AdminAppointmentsController {
            public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
            {
                parent::__construct($request);
            }

            protected function createClinicOperationsService(): ClinicOperationsGateway
            {
                return $this->service;
            }
        };
        $this->authenticate($controller, 'admin');
        $controller->walkIn();

        $body = $this->renderBody($controller, $status);
        self::assertSame(404, $status);
        self::assertSame('Bệnh nhân hoặc bác sĩ không tồn tại/không hoạt động.', $body['error']);
        self::assertArrayNotHasKey('transaction_outcome', $body);
        self::assertArrayNotHasKey('automatic_retry', $body);
    }

    public function testLegacyWalkInReturnsSameCheckInOnCreationAndReplay(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::exactly(2))
            ->method('createWalkIn')
            ->with(['patient_id' => 3, 'doctor_id' => 4], 12, 'synthetic-idempotency-key', self::anything())
            ->willReturnOnConsecutiveCalls(
                ['id' => 81, 'check_in_id' => 42, 'resource_type' => 'QueueEntry', 'replayed' => false],
                ['id' => 81, 'resource_type' => 'QueueEntry', 'replayed' => true]
            );
        $entry = ['id' => 81, 'check_in_id' => 42, 'source' => 'walk_in', 'check_in_status' => 'active'];
        $service->expects(self::exactly(2))->method('queueEntry')->with(81)->willReturn($entry);

        foreach ([201, 200] as $expectedStatus) {
            $controller = $this->legacyController('walkIn', $service, ['patient_id' => 3, 'doctor_id' => 4]);
            $controller->walkIn();
            $body = $this->renderBody($controller, $status);
            self::assertSame($expectedStatus, $status);
            self::assertSame([
                'check_in' => ['id' => 42, 'source' => 'walk_in', 'status' => 'active'],
                'queue_entry' => $entry,
            ], $body);
        }
    }

    public function testLegacyWalkInDoesNotFabricateMissingQueueEntry(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())->method('createWalkIn')->willReturn([
            'id' => 81, 'resource_type' => 'QueueEntry', 'replayed' => true,
        ]);
        $service->expects(self::once())->method('queueEntry')->with(81)->willReturn(null);
        $controller = $this->legacyController('walkIn', $service);
        try {
            $controller->walkIn();
            self::fail('A missing queue entry must not produce a successful response.');
        } catch (RuntimeException $exception) {
            self::assertSame('QUEUE_ENTRY_NOT_FOUND', $exception->getMessage());
        }
        $renderer = new class($exception, $this->request('walkIn')) extends ApiExceptionRenderer {
            protected function _getController(): Controller
            {
                return new Controller($this->request);
            }
        };
        $response = $renderer->render();
        self::assertSame(500, $response->getStatusCode());
        self::assertSame([
            'error' => 'An internal server error occurred.',
            'request_id' => 'synthetic-request-id',
        ], json_decode((string)$response->getBody(), true));
    }

    public function testLegacyWalkInReplayReturnsCurrentCheckInStatus(): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $service->expects(self::once())->method('createWalkIn')->willReturn([
            'id' => 81, 'resource_type' => 'QueueEntry', 'replayed' => true,
        ]);
        $entry = ['id' => 81, 'check_in_id' => 42, 'source' => 'walk_in', 'check_in_status' => 'closed'];
        $service->expects(self::once())->method('queueEntry')->with(81)->willReturn($entry);
        $controller = $this->legacyController('walkIn', $service);
        $controller->walkIn();

        $body = $this->renderBody($controller, $status);
        self::assertSame(200, $status);
        self::assertSame([
            'check_in' => ['id' => 42, 'source' => 'walk_in', 'status' => 'closed'],
            'queue_entry' => $entry,
        ], $body);
    }

    public static function legacyGatewayErrors(): array
    {
        $cases = [];
        foreach (['walkIn', 'checkIn', 'patient', 'receptionPatient'] as $action) {
            foreach ([Outcome::BEGIN_FAILED, Outcome::COMMIT_UNKNOWN, Outcome::ROLLBACK_UNKNOWN,
                'rolled_back_begin', 'legacy_key', 'key_reused'] as $scenario) {
                $cases["$action $scenario"] = [$action, $scenario];
            }
        }
        return $cases;
    }

    #[DataProvider('legacyGatewayErrors')]
    public function testLegacyGatewayActionsMapTransactionAndLegacyErrors(string $action, string $scenario): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $method = match ($action) {
            'walkIn' => 'createWalkIn',
            'checkIn' => 'checkInAppointment',
            'patient' => 'createPatient',
            'receptionPatient' => 'createReceptionPatient',
        };
        $service->expects(self::once())->method($method)->willThrowException($this->legacyException($scenario));
        $service->expects(self::never())->method('queueEntry');
        $controller = $this->legacyController($action, $service);
        match ($action) {
            'walkIn' => $controller->walkIn(),
            'checkIn' => $controller->checkIn(74),
            default => $controller->add(),
        };
        $this->assertLegacyErrorResponse($controller, $scenario);
    }

    public static function legacyDoctorErrors(): array
    {
        $cases = [];
        foreach (['dispatchNext', 'complete'] as $action) {
            foreach ([Outcome::BEGIN_FAILED, Outcome::COMMIT_UNKNOWN, Outcome::ROLLBACK_UNKNOWN,
                'rolled_back_begin'] as $scenario) {
                $cases["$action $scenario"] = [$action, $scenario];
            }
        }
        $cases['dispatch legacy key'] = ['dispatchNext', 'legacy_key'];
        $cases['dispatch reused key'] = ['dispatchNext', 'key_reused'];
        return $cases;
    }

    #[DataProvider('legacyDoctorErrors')]
    public function testLegacyDoctorActionsMapTransactionAndLegacyErrors(string $action, string $scenario): void
    {
        $controller = new AppointmentsController($this->request($action, ['date' => '2025-01-15']));
        $this->authenticate($controller, 'doctor');
        $tables = [];
        foreach (['Doctors', 'Appointments', 'Encounters', 'CheckIns'] as $alias) {
            $query = $this->createMock(SelectQuery::class);
            $query->method('where')->willReturnSelf();
            $query->method('select')->willReturnSelf();
            $query->method('firstOrFail')->willReturn(new Entity(['id' => 4]));
            $query->method('first')->willReturn(new Entity(['id' => 5]));
            $table = $this->createMock(Table::class);
            $table->method('find')->willReturn($query);
            $tables[] = [$alias, [], $table];
        }
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap($tables);
        $controller->setTableLocator($locator);

        $serviceLocator = $this->createMock(LocatorInterface::class);
        $serviceLocator->expects(self::once())->method('get')
            ->with($action === 'dispatchNext' ? 'QueueEntries' : 'Encounters')
            ->willThrowException(in_array($scenario, ['legacy_key', 'key_reused'], true)
                ? new RuntimeException($scenario === 'legacy_key' ? 'LEGACY_IDEMPOTENCY_UNVERIFIABLE' : 'IDEMPOTENCY_KEY_REUSED')
                : $this->legacyException($scenario));
        try {
            $previous = FactoryLocator::get('Table');
        } catch (\InvalidArgumentException) {
            $previous = null;
        }
        FactoryLocator::add('Table', $serviceLocator);
        try {
            if ($action === 'dispatchNext') {
                $controller->dispatchNext();
            } else {
                $controller->complete(74);
            }
        } finally {
            if ($previous === null) {
                FactoryLocator::drop('Table');
            } else {
                FactoryLocator::add('Table', $previous);
            }
        }
        $this->assertLegacyErrorResponse($controller, $scenario);
    }

    public static function legacyInternalErrors(): array
    {
        $cases = [];
        foreach (['walkIn', 'checkIn', 'patient', 'receptionPatient'] as $action) {
            foreach (['IDEMPOTENCY_RESOURCE_MISSING', 'IDEMPOTENCY_RESULT_UPDATE_FAILED'] as $error) {
                $cases["$action $error"] = [$action, $error];
            }
        }
        return $cases;
    }

    #[DataProvider('legacyInternalErrors')]
    public function testLegacyGatewayActionsKeepInternalErrorsSanitized(string $action, string $error): void
    {
        $service = $this->createMock(ClinicOperationsGateway::class);
        $method = match ($action) {
            'walkIn' => 'createWalkIn',
            'checkIn' => 'checkInAppointment',
            'patient' => 'createPatient',
            'receptionPatient' => 'createReceptionPatient',
        };
        $exception = new Outcome(
            Outcome::ROLLED_BACK,
            $error,
            new RuntimeException('synthetic SQLSTATE password=not-real connection=not-real')
        );
        $service->expects(self::once())->method($method)->willThrowException($exception);
        $service->expects(self::never())->method('queueEntry');
        $controller = $this->legacyController($action, $service);
        try {
            match ($action) {
                'walkIn' => $controller->walkIn(),
                'checkIn' => $controller->checkIn(74),
                default => $controller->add(),
            };
            self::fail('An internal idempotency error must reach the global exception handler.');
        } catch (Outcome $caught) {
            self::assertSame($exception, $caught);
        }
        $renderer = new class($exception, $this->request($action)) extends ApiExceptionRenderer {
            protected function _getController(): Controller
            {
                return new Controller($this->request);
            }
        };
        $response = $renderer->render();
        self::assertSame(500, $response->getStatusCode());
        self::assertSame([
            'error' => 'An internal server error occurred.',
            'request_id' => 'synthetic-request-id',
        ], json_decode((string)$response->getBody(), true));
    }

    private function legacyController(string $action, ClinicOperationsGateway $service, array $data = []): AppController
    {
        $request = $this->request($action, $data);
        if ($action === 'walkIn') {
            $controller = new class($request, $service) extends AdminAppointmentsController {
                public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
                {
                    parent::__construct($request);
                }
                protected function createClinicOperationsService(): ClinicOperationsGateway
                {
                    return $this->service;
                }
            };
        } elseif ($action === 'checkIn') {
            $controller = new class($request, $service) extends AppointmentsController {
                public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
                {
                    parent::__construct($request);
                }
                protected function createClinicOperationsService(): ClinicOperationsGateway
                {
                    return $this->service;
                }
            };
        } else {
            $controller = new class($request, $service) extends PatientsController {
                public function __construct(ServerRequest $request, private ClinicOperationsGateway $service)
                {
                    parent::__construct($request);
                }
                protected function createClinicOperationsService(): ClinicOperationsGateway
                {
                    return $this->service;
                }
            };
        }
        $this->authenticate($controller, $action === 'receptionPatient' ? 'receptionist' : 'admin');
        return $controller;
    }

    private function legacyException(string $scenario): Outcome
    {
        if ($scenario === 'legacy_key') {
            return new Outcome(Outcome::ROLLED_BACK, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE');
        }
        if ($scenario === 'key_reused') {
            return new Outcome(Outcome::ROLLED_BACK, 'IDEMPOTENCY_KEY_REUSED');
        }
        if ($scenario === 'rolled_back_begin') {
            return new Outcome(
                Outcome::ROLLED_BACK,
                Outcome::BEGIN_FAILED,
                new RuntimeException('synthetic SQLSTATE password=not-real connection=not-real')
            );
        }
        return $this->outcomeException($scenario);
    }

    private function assertLegacyErrorResponse(AppController $controller, string $scenario): void
    {
        if (in_array($scenario, ['legacy_key', 'key_reused'], true)) {
            $body = $this->renderBody($controller, $status);
            self::assertSame(409, $status);
            self::assertSame([
                'error' => $scenario === 'legacy_key'
                    ? 'Không thể xác minh an toàn yêu cầu cũ.'
                    : 'Khóa Idempotency-Key đã được dùng cho yêu cầu khác.',
            ], $body);
            return;
        }
        $expectedOutcome = $scenario === 'rolled_back_begin' ? Outcome::ROLLED_BACK : $scenario;
        $body = $this->assertUncertainOutcomeResponse($controller, $expectedOutcome);
        if ($scenario === 'rolled_back_begin') {
            self::assertSame('Giao dịch đã được hủy.', $body['error']);
        }
    }

    private function request(string $action, array $data = []): ServerRequest
    {
        return (new ServerRequest([
            'url' => '/',
            'environment' => [],
            'method' => 'POST',
            'params' => ['controller' => 'Test', 'action' => $action],
            'post' => $data,
        ]))->withHeader('Idempotency-Key', 'synthetic-idempotency-key')
            ->withAttribute('request_id', 'synthetic-request-id');
    }

    private function authenticate(AppController $controller, string $role): void
    {
        (new ReflectionProperty(AppController::class, 'currentUser'))
            ->setValue($controller, ['sub' => 12, 'role' => $role]);
    }

    private function setPrivateProperty(
        object $controller,
        string $class,
        string $property,
        mixed $value
    ): void {
        (new ReflectionProperty($class, $property))->setValue($controller, $value);
    }

    private function outcomeException(string $outcome): Outcome
    {
        return new Outcome(
            $outcome,
            'synthetic SQLSTATE password=not-real connection=not-real'
        );
    }

    private function assertUncertainOutcomeResponse(AppController $controller, string $outcome): array
    {
        $body = $this->renderBody($controller, $status);

        self::assertSame(503, $status);
        self::assertSame(['error', 'transaction_outcome', 'automatic_retry'], array_keys($body));
        self::assertSame($outcome, $body['transaction_outcome']);
        self::assertFalse($body['automatic_retry']);
        self::assertIsString($body['error']);
        self::assertStringNotContainsString('synthetic SQLSTATE', json_encode($body));
        self::assertStringNotContainsString('password=', json_encode($body));
        self::assertStringNotContainsString('connection=', json_encode($body));

        return $body;
    }

    private function renderBody(AppController $controller, ?int &$status): array
    {
        $response = $controller->render();
        $status = $response->getStatusCode();
        $body = json_decode((string)$response->getBody(), true);
        self::assertIsArray($body);

        return $body;
    }
}
