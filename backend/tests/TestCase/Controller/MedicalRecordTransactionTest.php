<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\MedicalRecordsController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Cake\ORM\ResultSet;

final class MedicalRecordTransactionTest extends TestCase
{
    private array $tables = [];

    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
    }

    public static function closedEncounterStatuses(): array
    {
        return [['abandoned'], ['completed']];
    }

    #[DataProvider('closedEncounterStatuses')]
    public function testCreateRechecksLockedEncounterBeforeAnyRecordWrite(string $status): void
    {
        [$controller, $records, $connection] = $this->createController($rolledBack);
        $records->expects(self::never())->method('saveOrFail');
        $connection->expects(self::once())->method('execute')
            ->with(self::stringContains('FOR UPDATE OF e'), ['id' => 14])
            ->willReturn($this->encounterStatement($status));

        $controller->add();

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertTrue($rolledBack);
    }

    public function testAuditFailureDuringCreatePropagatesAndRollsBack(): void
    {
        [$controller, $records, $connection] = $this->createController($rolledBack);
        $encounterStatement = $this->encounterStatement('in_progress');
        $advisoryLock = $this->createStub(StatementInterface::class);
        $executeCall = 0;

        $connection->expects(self::exactly(2))
            ->method('execute')
            ->willReturnCallback(function ($sql, $params) use (
                &$executeCall,
                $encounterStatement,
                $advisoryLock
            ): StatementInterface {
                ++$executeCall;

                if ($executeCall === 1) {
                    self::assertStringContainsString('FOR UPDATE OF e', $sql);
                    self::assertSame(['id' => 14], $params);

                    return $encounterStatement;
                }

                self::assertStringContainsString(
                    'pg_advisory_xact_lock(6, CAST(:encounter_id AS INTEGER))',
                    $sql
                );
                self::assertSame(['encounter_id' => 14], $params);

                return $advisoryLock;
            });
        $record = new Entity(['id' => 31]);
        $records->method('exists')->willReturn(false);
        $records->method('newEntity')->willReturn($record);
        $records->expects(self::once())->method('saveOrFail')->willReturn($record);
        $records->method('find')->willReturn($this->queryReturning($record));
        $this->configureFailingAudit($connection, 'create_medical_record');

        try {
            $controller->add();
            self::fail('Audit failure must not return success.');
        } catch (RuntimeException $exception) {
            self::assertSame('SYNTHETIC_AUDIT_FAILURE', $exception->getMessage());
        }
        self::assertTrue($rolledBack);
    }

    public function testAuditFailureDuringPublishPropagatesAndRollsBack(): void
    {
        $rolledBack = false;
        $connection = $this->connection($rolledBack);
        $record = new Entity([
            'id' => 31, 'doctor_id' => 8, 'encounter_id' => 14,
            'appointment_id' => null, 'record_status' => 'confirmed', 'is_published' => false,
        ]);
        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14, 'doctor_id' => 8, 'status' => 'completed', 'appointment_id' => null,
        ]);
        $lockedRecord = $this->createStub(StatementInterface::class);
        $lockedRecord->method('fetch')->willReturn([
            'id' => 31, 'doctor_id' => 8, 'encounter_id' => 14,
            'appointment_id' => null, 'record_status' => 'confirmed',
        ]);
        $connection->expects(self::exactly(2))->method('execute')
            ->willReturnOnConsecutiveCalls($lockedEncounter, $lockedRecord);
        $records = $this->createMock(Table::class);
        $records->method('find')->willReturn($this->queryReturning($record));
        $records->method('getConnection')->willReturn($connection);
        $records->method('get')->with(31)->willReturn($record);
        $records->expects(self::once())->method('saveOrFail')->with(
            self::callback(static fn(Entity $entity): bool => $entity === $record
                && $entity->is_published === true && $entity->published_at !== null),
            ['atomic' => false]
        )->willReturn($record);
        $doctors = $this->tableReturning(new Entity(['id' => 8]));
        $locator = $this->locator([
            'Doctors' => $doctors,
            'MedicalRecords' => $records,
        ]);
        $this->configureFailingAudit($connection, 'publish_medical_record');
        $controller = $this->controller('publish', [], $locator);

        try {
            $controller->publish(31);
            self::fail('Audit failure must not return success.');
        } catch (RuntimeException $exception) {
            self::assertSame('SYNTHETIC_AUDIT_FAILURE', $exception->getMessage());
        }
        self::assertTrue($rolledBack);
    }

    public function testEditRechecksLockedEncounterBeforeAnyRecordWrite(): void
    {
        [$controller, $records, $connection, $rolledBack] =
            $this->createEditController($rolledBack);

        $records->expects(self::never())->method('saveOrFail');

        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14,
            'doctor_id' => 8,
            'patient_id' => 3,
            'status' => 'completed',
        ]);

        $connection->expects(self::once())->method('execute')
            ->with(
                self::stringContains('FOR UPDATE'),
                ['id' => 14]
            )
            ->willReturn($lockedEncounter);

        $controller->edit(31);

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertTrue($rolledBack);
    }

    public function testEditRejectsPublishedRecordBeforeAnyRecordWrite(): void
    {
        [$controller, $records, $connection, $rolledBack] =
            $this->createEditController($rolledBack);

        $records->expects(self::never())->method('saveOrFail');

        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14,
            'doctor_id' => 8,
            'patient_id' => 3,
            'status' => 'in_progress',
        ]);

        $advisoryLock = $this->createStub(StatementInterface::class);

        $prescriptions = $this->createStub(StatementInterface::class);
        $prescriptions->method('fetchAll')->willReturn([]);

        // Published record không thỏa điều kiện is_published = FALSE.
        $lockedRecord = $this->createStub(StatementInterface::class);
        $lockedRecord->method('fetch')->willReturn(null);

        $executeCall = 0;

        $connection->expects(self::exactly(4))
            ->method('execute')
            ->willReturnCallback(function ($sql, $params) use (
                &$executeCall,
                $lockedEncounter,
                $advisoryLock,
                $prescriptions,
                $lockedRecord
            ): StatementInterface {
                ++$executeCall;

                if ($executeCall === 1) {
                    return $lockedEncounter;
                }

                if ($executeCall === 2) {
                    self::assertStringContainsString(
                        'pg_advisory_xact_lock(6, CAST(:encounter_id AS INTEGER))',
                        $sql
                    );
                    self::assertSame(['encounter_id' => 14], $params);

                    return $advisoryLock;
                }

                if ($executeCall === 3) {
                    return $prescriptions;
                }

                return $lockedRecord;
            });

        $controller->edit(31);

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertTrue($rolledBack);
    }

    #[DataProvider('nonEditablePrescriptionStatuses')]
    public function testEditRejectsNonEditablePrescriptionStatus(string $status): void
    {
        $rolledBack = false;

        [$controller, $records, $connection] =
            $this->createEditController($rolledBack);

        $records->expects(self::never())->method('saveOrFail');

        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14,
            'doctor_id' => 8,
            'patient_id' => 3,
            'status' => 'in_progress',
        ]);

        $advisoryLock = $this->createStub(StatementInterface::class);

        $lockedPrescriptions = $this->createStub(StatementInterface::class);
        $lockedPrescriptions->method('fetchAll')->with('assoc')->willReturn([
            [
                'id' => 700,
                'dispensing_status' => $status,
            ],
        ]);

        $connection->expects(self::exactly(3))->method('execute')
            ->willReturnOnConsecutiveCalls(
                $lockedEncounter,
                $advisoryLock,
                $lockedPrescriptions
            );

        $controller->edit(31);

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertTrue($rolledBack);
    }

    public function testEditRejectsPrescriptionItemNotOwnedByExistingPrescription(): void
    {
        $rolledBack = false;
        $connection = $this->connection($rolledBack);

        $reference = new Entity([
            'id' => 31,
            'encounter_id' => 14,
        ]);

        $record = new Entity([
            'id' => 31,
            'doctor_id' => 8,
            'encounter_id' => 14,
            'record_status' => 'draft',
            'is_published' => false,
            'diagnosis' => 'Original diagnosis',
        ]);

        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $records->method('find')->willReturn($this->queryReturning($reference));
        $records->expects(self::once())->method('get')
            ->with(31)
            ->willReturn($record);
        $records->expects(self::once())->method('saveOrFail')
            ->willReturn($record);

        $prescriptions = $this->createStub(Table::class);
        $prescriptions->method('getConnection')->willReturn($connection);

        $existingItem = new Entity([
            'id' => 100,
            'prescription_id' => 700,
            'medication_id' => 1,
        ]);

        $itemsResult = $this->createStub(ResultSet::class);
        $itemsResult->method('toArray')->willReturn([$existingItem]);

        $itemsQuery = $this->createStub(SelectQuery::class);
        $itemsQuery->method('select')->willReturnSelf();
        $itemsQuery->method('where')->willReturnSelf();
        $itemsQuery->method('contain')->willReturnSelf();
        $itemsQuery->method('all')->willReturn($itemsResult);

        $items = $this->createMock(Table::class);
        $items->method('getConnection')->willReturn($connection);
        $items->method('find')->willReturn($itemsQuery);
        $items->expects(self::never())->method('saveOrFail');
        $items->expects(self::never())->method('delete');

        $medication = new Entity([
            'id' => 1,
            'name' => 'Synthetic medication',
            'is_active' => true,
            'stock_quantity' => 100,
            'dispensing_unit' => 'tablet',
        ]);

        $medications = $this->tableReturning($medication);

        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'MedicalRecords' => $records,
            'Prescriptions' => $prescriptions,
            'PrescriptionItems' => $items,
            'Medications' => $medications,
        ]);

        $controller = $this->controller(
            'edit',
            [
                'diagnosis' => 'Updated diagnosis',
                'prescription_items' => [
                    [
                        'id' => 999,
                        'medication_id' => 1,
                        'quantity_mode' => 'scheduled',
                        'frequency_per_day' => 1,
                        'duration_days' => 1,
                        'units_per_dose' => 1,
                        'dosage' => '1 unit',
                    ],
                ],
            ],
            $locator
        );

        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14,
            'doctor_id' => 8,
            'patient_id' => 3,
            'status' => 'in_progress',
        ]);

        $advisoryLock = $this->createStub(StatementInterface::class);

        $lockedPrescriptions = $this->createStub(StatementInterface::class);
        $lockedPrescriptions->method('fetchAll')->with('assoc')->willReturn([
            [
                'id' => 700,
                'dispensing_status' => 'prescribed',
            ],
        ]);

        $lockedRecord = $this->createStub(StatementInterface::class);
        $lockedRecord->method('fetch')->willReturn([
            'id' => 31,
            'doctor_id' => 8,
            'encounter_id' => 14,
            'record_status' => 'draft',
            'is_published' => false,
        ]);

        $connection->expects(self::exactly(4))->method('execute')
            ->willReturnOnConsecutiveCalls(
                $lockedEncounter,
                $advisoryLock,
                $lockedPrescriptions,
                $lockedRecord
            );

        $controller->edit(31);

        self::assertSame(422, $controller->getResponse()->getStatusCode());
        self::assertTrue($rolledBack);
    }

    public function testEditRejectsNonStringPrescriptionInstructionsBeforeTransaction(): void
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'begin',
                'commit',
                'rollback',
                'getWriteDriver',
                'execute',
            ])
            ->getMock();

        // Validation phải xảy ra trước khi transaction hoặc SQL bắt đầu.
        $connection->expects(self::never())->method('begin');
        $connection->expects(self::never())->method('execute');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::never())->method('rollback');

        $reference = new Entity([
            'id' => 31,
            'encounter_id' => 14,
        ]);

        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $records->method('find')->willReturn($this->queryReturning($reference));
        $records->expects(self::never())->method('saveOrFail');

        $prescriptions = $this->createStub(Table::class);
        $prescriptions->method('getConnection')->willReturn($connection);

        $items = $this->createStub(Table::class);
        $items->method('getConnection')->willReturn($connection);

        $medication = new Entity([
            'id' => 1,
            'name' => 'Synthetic medication',
            'is_active' => true,
        ]);

        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'MedicalRecords' => $records,
            'Prescriptions' => $prescriptions,
            'PrescriptionItems' => $items,
            'Medications' => $this->tableReturning($medication),
        ]);

        $controller = $this->controller(
            'edit',
            [
                'diagnosis' => 'Updated diagnosis',
                'prescription_items' => [
                    [
                        'medication_id' => 1,
                        'quantity_mode' => 'scheduled',
                        'frequency_per_day' => 1,
                        'duration_days' => 1,
                        'units_per_dose' => 1,
                        'instructions' => ['invalid'],
                    ],
                ],
            ],
            $locator
        );

        $controller->edit(31);

        self::assertSame(422, $controller->getResponse()->getStatusCode());
    }

    public function testEditUpdatesAddsAndRemovesItemsWithoutReplacingParent(): void
    {
        $committed = false;
        $rolledBack = false;

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin', 'commit', 'rollback', 'getWriteDriver', 'execute'])
            ->getMock();

        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);

        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::once())->method('commit')
            ->willReturnCallback(static function () use (&$committed): bool {
                $committed = true;
                return true;
            });
        $connection->expects(self::never())->method('rollback');

        $reference = new Entity([
            'id' => 31,
            'encounter_id' => 14,
        ]);

        $record = new Entity([
            'id' => 31,
            'doctor_id' => 8,
            'encounter_id' => 14,
            'record_status' => 'draft',
            'is_published' => false,
            'diagnosis' => 'Original diagnosis',
        ]);

        $recordsQuery = $this->queryReturning($reference);
        $recordsQuery->method('firstOrFail')->willReturn($record);

        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $records->method('find')->willReturn($recordsQuery);
        $records->expects(self::once())->method('get')
            ->with(31)
            ->willReturn($record);
        $records->expects(self::once())->method('saveOrFail')
            ->with($record, ['atomic' => false])
            ->willReturn($record);

        // Parent prescription phải được giữ nguyên.
        $prescriptions = $this->createMock(Table::class);
        $prescriptions->method('getConnection')->willReturn($connection);
        $prescriptions->expects(self::never())->method('newEntity');
        $prescriptions->expects(self::never())->method('saveOrFail');
        $prescriptions->expects(self::never())->method('delete');

        $retainedItem = new Entity([
            'id' => 100,
            'prescription_id' => 700,
            'medication_id' => 1,
            'dosage' => 'Old dosage',
        ]);

        $omittedItem = new Entity([
            'id' => 101,
            'prescription_id' => 700,
            'medication_id' => 2,
            'dosage' => 'Dosage to remove',
        ]);

        $itemsResult = $this->createStub(ResultSet::class);
        $itemsResult->method('toArray')->willReturn([
            $retainedItem,
            $omittedItem,
        ]);

        $itemsQuery = $this->createStub(SelectQuery::class);
        $itemsQuery->method('select')->willReturnSelf();
        $itemsQuery->method('where')->willReturnSelf();
        $itemsQuery->method('contain')->willReturnSelf();
        $itemsQuery->method('all')->willReturn($itemsResult);

        $items = $this->createMock(Table::class);
        $items->method('getConnection')->willReturn($connection);
        $items->method('find')->willReturn($itemsQuery);

        $newItem = new Entity([
            'id' => 102,
            'prescription_id' => 700,
            'medication_id' => 1,
            'dosage' => 'New dosage',
        ]);

        $items->expects(self::once())->method('patchEntity')
            ->with(
                $retainedItem,
                self::callback(static fn(array $data): bool =>
                    $data['dosage'] === 'Updated dosage'
                    && $data['medication_id'] === 1
                    && $data['instructions'] === 'Take after meals'
                )
            )
            ->willReturn($retainedItem);

        $items->expects(self::once())->method('newEntity')
            ->with(self::callback(static fn(array $data): bool =>
                $data['prescription_id'] === 700
                && $data['medication_id'] === 1
                && $data['medication_name'] === 'Synthetic medication'
                && $data['dosage'] === 'New dosage'
                && $data['frequency_per_day'] === 2
                && $data['duration_days'] === 3
                && $data['quantity_mode'] === 'scheduled'
                && $data['units_per_dose'] === 1.0
                && array_key_exists('instructions', $data)
                && $data['instructions'] === null
            ))
            ->willReturn($newItem);

        $items->expects(self::exactly(2))->method('saveOrFail')
            ->with(
                self::callback(static fn(Entity $entity): bool =>
                    $entity === $retainedItem || $entity === $newItem
                ),
                ['atomic' => false]
            )
            ->willReturnCallback(static fn(Entity $entity): Entity => $entity);

        $items->expects(self::once())->method('delete')
            ->with($omittedItem, ['atomic' => false])
            ->willReturn(true);

        $medication = new Entity([
            'id' => 1,
            'name' => 'Synthetic medication',
            'is_active' => true,
            'stock_quantity' => 100,
            'dispensing_unit' => 'tablet',
        ]);

        $medications = $this->tableReturning($medication);

        // Nếu code edit truy cập StockMovements thì locator vẫn có alias,
        // nhưng test không cho phép ghi hoặc xóa stock movement.
        $stockMovements = $this->createMock(Table::class);
        $stockMovements->expects(self::never())->method('save');
        $stockMovements->expects(self::never())->method('saveOrFail');
        $stockMovements->expects(self::never())->method('delete');

        $audit = $this->createMock(Table::class);
        $audit->method('getConnection')->willReturn($connection);

        $auditEntity = new Entity();

        $audit->expects(self::once())->method('newEntity')
            ->with(self::callback(
                static fn(array $data): bool =>
                    $data['user_id'] === 7
                    && $data['action'] === 'update_medical_record'
                    && $data['entity_type'] === 'MedicalRecord'
                    && $data['entity_id'] === 31
                    && $data['metadata']['result'] === 'allowed'
            ))
            ->willReturn($auditEntity);

        $audit->expects(self::once())->method('saveOrFail')
            ->with($auditEntity, ['atomic' => false])
            ->willReturn($auditEntity);

        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'MedicalRecords' => $records,
            'Prescriptions' => $prescriptions,
            'PrescriptionItems' => $items,
            'Medications' => $medications,
            'StockMovements' => $stockMovements,
            'AuditLogs' => $audit,
        ]);

        $controller = $this->controller(
            'edit',
            [
                'diagnosis' => 'Updated diagnosis',
                'prescription_items' => [
                    [
                        'id' => 100,
                        'medication_id' => 1,
                        'quantity_mode' => 'scheduled',
                        'frequency_per_day' => 1,
                        'duration_days' => 1,
                        'units_per_dose' => 1,
                        'dosage' => 'Updated dosage',
                        'instructions' => 'Take after meals',
                    ],
                    [
                        'medication_id' => 1,
                        'quantity_mode' => 'scheduled',
                        'frequency_per_day' => 2,
                        'duration_days' => 3,
                        'units_per_dose' => 1,
                        'dosage' => 'New dosage',
                        'instructions' => null,
                    ],
                ],
            ],
            $locator
        );

        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14,
            'doctor_id' => 8,
            'patient_id' => 3,
            'status' => 'in_progress',
        ]);

        $advisoryLock = $this->createStub(StatementInterface::class);

        $lockedPrescriptions = $this->createStub(StatementInterface::class);
        $lockedPrescriptions->method('fetchAll')->with('assoc')->willReturn([
            [
                'id' => 700,
                'dispensing_status' => 'prescribed',
            ],
        ]);

        $lockedRecord = $this->createStub(StatementInterface::class);
        $lockedRecord->method('fetch')->willReturn([
            'id' => 31,
            'doctor_id' => 8,
            'encounter_id' => 14,
            'record_status' => 'draft',
            'is_published' => false,
        ]);

        $connection->expects(self::exactly(4))->method('execute')
            ->willReturnOnConsecutiveCalls(
                $lockedEncounter,
                $advisoryLock,
                $lockedPrescriptions,
                $lockedRecord
            );

        $controller->edit(31);

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertTrue($committed);
        self::assertFalse($rolledBack);
    }

    public function testEditPreservesPrescriptionItemsWhenFieldIsOmitted(): void
    {
        [$status, $committed, $rolledBack] = $this->performSuccessfulEdit([
            'diagnosis' => 'Updated diagnosis',
        ], [], false);

        self::assertSame(200, $status);
        self::assertTrue($committed);
        self::assertFalse($rolledBack);
    }

    public function testEditRollsBackWhenPrescriptionItemDeleteFails(): void
    {
        $item = new Entity([
            'id' => 100,
            'prescription_id' => 700,
            'medication_id' => 1,
        ]);

        [$status, $committed, $rolledBack, $exceptionMessage] =
            $this->performSuccessfulEdit(
                [
                    'diagnosis' => 'Updated diagnosis',
                    'prescription_items' => [],
                ],
                [$item],
                true,
                false
            );

        self::assertNull($status);
        self::assertFalse($committed);
        self::assertTrue($rolledBack);
        self::assertSame(
            'PRESCRIPTION_ITEM_DELETE_FAILED',
            $exceptionMessage
        );
    }

    public function testEditRemovesAllPrescriptionItemsWhenEmptyListIsSubmitted(): void
    {
        $firstItem = new Entity([
            'id' => 100,
            'prescription_id' => 700,
            'medication_id' => 1,
        ]);

        $secondItem = new Entity([
            'id' => 101,
            'prescription_id' => 700,
            'medication_id' => 2,
        ]);

        [$status, $committed, $rolledBack] = $this->performSuccessfulEdit([
            'diagnosis' => 'Updated diagnosis',
            'prescription_items' => [],
        ], [$firstItem, $secondItem], true);

        self::assertSame(200, $status);
        self::assertTrue($committed);
        self::assertFalse($rolledBack);
    }

    /**
     * Chạy edit thành công với hoặc không có prescription_items.
     *
     * Đây là mock test; không kết nối PostgreSQL.
     */
    private function performSuccessfulEdit(
        array $data,
        array $existingItems,
        bool $processPrescriptionItems,
        bool $deleteSucceeds = true
    ): array {
        $committed = false;
        $rolledBack = false;

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'begin',
                'commit',
                'rollback',
                'getWriteDriver',
                'execute',
            ])
            ->getMock();

        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);

        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->expects(self::once())->method('begin');

        if ($deleteSucceeds) {
            $connection->expects(self::once())->method('commit')
                ->willReturnCallback(static function () use (&$committed): bool {
                    $committed = true;
                    return true;
                });

            $connection->expects(self::never())->method('rollback');
        } else {
            $connection->expects(self::never())->method('commit');

            $connection->expects(self::once())->method('rollback')
                ->with(false)
                ->willReturnCallback(static function () use (&$rolledBack): bool {
                    $rolledBack = true;
                    return true;
                });
        }

        $reference = new Entity([
            'id' => 31,
            'encounter_id' => 14,
        ]);

        $record = new Entity([
            'id' => 31,
            'doctor_id' => 8,
            'encounter_id' => 14,
            'record_status' => 'draft',
            'is_published' => false,
            'diagnosis' => 'Original diagnosis',
        ]);

        $recordsQuery = $this->queryReturning($reference);
        $recordsQuery->method('firstOrFail')->willReturn($record);

        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $records->method('find')->willReturn($recordsQuery);

        $records->expects(self::once())->method('get')
            ->with(31)
            ->willReturn($record);

        $records->expects(self::once())->method('saveOrFail')
            ->with($record, ['atomic' => false])
            ->willReturn($record);

        // Không tạo, lưu hoặc xóa prescription parent.
        $prescriptions = $this->createMock(Table::class);
        $prescriptions->method('getConnection')->willReturn($connection);
        $prescriptions->expects(self::never())->method('newEntity');
        $prescriptions->expects(self::never())->method('saveOrFail');
        $prescriptions->expects(self::never())->method('delete');

        $items = $this->createMock(Table::class);
        $items->method('getConnection')->willReturn($connection);

        if (!$processPrescriptionItems) {
            // Không gửi field: tuyệt đối không truy cập danh sách item.
            $items->expects(self::never())->method('find');
            $items->expects(self::never())->method('newEntity');
            $items->expects(self::never())->method('patchEntity');
            $items->expects(self::never())->method('saveOrFail');
            $items->expects(self::never())->method('delete');
        } else {
            $itemsResult = $this->createStub(ResultSet::class);
            $itemsResult->method('toArray')->willReturn($existingItems);

            $itemsQuery = $this->createStub(SelectQuery::class);
            $itemsQuery->method('where')->willReturnSelf();
            $itemsQuery->method('all')->willReturn($itemsResult);

            $items->expects(self::once())->method('find')
                ->willReturn($itemsQuery);

            $items->expects(self::never())->method('newEntity');
            $items->expects(self::never())->method('patchEntity');
            $items->expects(self::never())->method('saveOrFail');

            $items->expects(self::exactly(count($existingItems)))
                ->method('delete')
                ->willReturnCallback(
                    static function (Entity $item, array $options) use ($deleteSucceeds): bool {
                        self::assertSame(
                            ['atomic' => false],
                            $options
                        );

                        return $deleteSucceeds;
                    }
                );
        }

        $audit = $this->createMock(Table::class);
        $audit->method('getConnection')->willReturn($connection);

        if ($deleteSucceeds) {
            $auditEntity = new Entity();

            $audit->expects(self::once())->method('newEntity')
                ->with(self::callback(
                    static fn(array $auditData): bool =>
                        $auditData['user_id'] === 7
                        && $auditData['action'] === 'update_medical_record'
                        && $auditData['entity_type'] === 'MedicalRecord'
                        && $auditData['entity_id'] === 31
                        && $auditData['metadata']['result'] === 'allowed'
                ))
                ->willReturn($auditEntity);

            $audit->expects(self::once())->method('saveOrFail')
                ->with($auditEntity, ['atomic' => false])
                ->willReturn($auditEntity);
        } else {
            $audit->expects(self::never())->method('newEntity');
            $audit->expects(self::never())->method('saveOrFail');
        }

        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'MedicalRecords' => $records,
            'Prescriptions' => $prescriptions,
            'PrescriptionItems' => $items,
            'Medications' => $this->tableReturning(
                new Entity(['id' => 1, 'is_active' => true])
            ),
            'AuditLogs' => $audit,
        ]);

        $controller = $this->controller('edit', $data, $locator);

        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14,
            'doctor_id' => 8,
            'patient_id' => 3,
            'status' => 'in_progress',
        ]);

        $advisoryLock = $this->createStub(StatementInterface::class);

        $lockedPrescriptions = $this->createStub(StatementInterface::class);
        $lockedPrescriptions->method('fetchAll')->with('assoc')->willReturn([
            [
                'id' => 700,
                'dispensing_status' => 'prescribed',
            ],
        ]);

        $lockedRecord = $this->createStub(StatementInterface::class);
        $lockedRecord->method('fetch')->willReturn([
            'id' => 31,
            'doctor_id' => 8,
            'encounter_id' => 14,
            'record_status' => 'draft',
            'is_published' => false,
        ]);

        $connection->expects(self::exactly(4))->method('execute')
            ->willReturnOnConsecutiveCalls(
                $lockedEncounter,
                $advisoryLock,
                $lockedPrescriptions,
                $lockedRecord
            );

        $exceptionMessage = null;

        try {
            $controller->edit(31);
        } catch (RuntimeException $exception) {
            $exceptionMessage = $exception->getMessage();
        }

        return [
            $exceptionMessage === null
                ? $controller->getResponse()->getStatusCode()
                : null,
            $committed,
            $rolledBack,
            $exceptionMessage,
        ];
    }

    private function createEditController(?bool &$rolledBack): array
    {
        $rolledBack = false;
        $connection = $this->connection($rolledBack);

        $reference = new Entity([
            'id' => 31,
            'encounter_id' => 14,
        ]);

        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $records->method('find')->willReturn($this->queryReturning($reference));

        $prescriptions = $this->createStub(Table::class);
        $prescriptions->method('getConnection')->willReturn($connection);

        $items = $this->createStub(Table::class);
        $items->method('getConnection')->willReturn($connection);

        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'MedicalRecords' => $records,
            'Prescriptions' => $prescriptions,
            'PrescriptionItems' => $items,
        ]);

        $controller = $this->controller(
            'edit',
            ['diagnosis' => 'Synthetic updated diagnosis'],
            $locator
        );

        return [$controller, $records, $connection, $rolledBack];
    }

    private function createController(?bool &$rolledBack): array
    {
        $rolledBack = false;
        $connection = $this->connection($rolledBack);
        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $encounter = new Entity(['patient_id' => 3, 'check_in' => new Entity(['appointment_id' => null])]);
        $patient = new Entity(['id' => 3, 'patient_allergies' => []]);
        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'Appointments' => $this->createMock(Table::class),
            'Encounters' => $this->tableReturning($encounter),
            'Patients' => $this->tableReturning($patient),
            'MedicalRecords' => $records,
        ]);
        $controller = $this->controller('add', ['encounter_id' => 14, 'diagnosis' => 'Synthetic'], $locator);

        return [$controller, $records, $connection, $locator];
    }

    private function connection(bool &$rolledBack): Connection
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin', 'commit', 'rollback', 'getWriteDriver', 'execute'])
            ->getMock();
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollback')->with(false)->willReturnCallback(
            static function () use (&$rolledBack): bool {
                $rolledBack = true;
                return true;
            }
        );
        return $connection;
    }

    private function encounterStatement(string $status): StatementInterface
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('fetch')->willReturn([
            'doctor_id' => 8, 'patient_id' => 3, 'appointment_id' => null, 'status' => $status,
        ]);
        return $statement;
    }

    private function configureFailingAudit(Connection $connection, string $action): void
    {
        $audit = $this->createMock(Table::class);
        $audit->method('getConnection')->willReturn($connection);
        $entity = new Entity();
        $audit->expects(self::once())->method('newEntity')->with(self::callback(
            static fn(array $data): bool => $data['action'] === $action
                && $data['user_id'] === 7 && $data['entity_type'] === 'MedicalRecord'
                && $data['entity_id'] === 31 && $data['metadata']['result'] === 'allowed'
        ))->willReturn($entity);
        $audit->expects(self::once())->method('saveOrFail')->with($entity, ['atomic' => false])
            ->willThrowException(new RuntimeException('SYNTHETIC_AUDIT_FAILURE'));
        $this->tables['AuditLogs'] = $audit;
    }

    private function tableReturning(Entity $entity): Table
    {
        $table = $this->createStub(Table::class);
        $table->method('find')->willReturn($this->queryReturning($entity));
        $table->method('get')->willReturn($entity);

        return $table;
    }

    private function queryReturning(Entity $entity): SelectQuery
    {
        $query = $this->createStub(SelectQuery::class);
        $query->method('select')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('contain')->willReturnSelf();
        $query->method('first')->willReturn($entity);
        $query->method('firstOrFail')->willReturn($entity);
        return $query;
    }

    private function locator(array $tables): LocatorInterface
    {
        $this->tables = $tables;
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(fn(string $alias) => $this->tables[$alias]);
        return $locator;
    }

    private function controller(string $action, array $data, LocatorInterface $locator): MedicalRecordsController
    {
        $request = (new ServerRequest(['params' => ['action' => $action]]))->withParsedBody($data);
        $controller = new class($request) extends MedicalRecordsController {
            public function authenticate(): void
            {
                $this->currentUser = ['sub' => 7, 'role' => 'doctor'];
            }
        };
        $controller->setTableLocator($locator);
        $controller->authenticate();
        return $controller;
    }

    public static function nonEditablePrescriptionStatuses(): array
    {
        return [
            ['dispensed'],
            ['cancelled'],
        ];
    }
}
