<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsService;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;

final class ClinicOperationsEncounterTest extends TestCase
{
    public function testEncounterReturnsDispensingStatusAndHydratesPrescriptionItems(): void
    {
        $encounterStatement = $this->createStub(StatementInterface::class);
        $encounterStatement->method('fetch')
            ->with('assoc')
            ->willReturn([
                'id' => '41',
                'queue_entry_id' => '51',
                'check_in_id' => '61',
                'doctor_id' => '7',
                'patient_id' => '81',
                'status' => 'in_progress',
                'started_at' => '2026-11-26 09:00:00',
                'completed_at' => null,
                'abandoned_at' => null,
                'queue_number' => '12',
                'service_date' => '2026-11-26',
                'room_snapshot' => 'Room 1',
                'source' => 'appointment',
                'appointment_id' => '91',
                'patient_code' => 'P00081',
                'full_name' => 'Synthetic Patient',
                'date_of_birth' => '1990-01-01',
                'gender' => 'other',
                'medical_record_id' => '101',
                'record_status' => 'draft',
                'diagnosis' => 'Synthetic diagnosis',
                'clinical_notes' => 'Synthetic notes',
                'treatment_plan' => 'Synthetic plan',
                'is_published' => false,
                'blood_pressure' => '120/80',
                'heart_rate' => 72,
                'spo2' => 98,
                'weight_at_visit' => '65.50',
                'advice_note' => 'Synthetic advice',
                'follow_up_note' => 'Synthetic follow-up',
            ]);

        $prescriptionStatement = $this->createStub(StatementInterface::class);
        $prescriptionStatement->method('fetchAll')
            ->with('assoc')
            ->willReturn([
                [
                    'id' => '201',
                    'medical_record_id' => '101',
                    'is_official' => true,
                    'dispensing_status' => 'prescribed',
                    'created_at' => '2026-11-26 09:05:00',
                ],
            ]);

        $itemsStatement = $this->createStub(StatementInterface::class);
        $itemsStatement->method('fetchAll')
            ->with('assoc')
            ->willReturn([
                [
                    'id' => '301',
                    'prescription_id' => '201',
                    'medication_id' => '401',
                    'medication_name' => 'Synthetic medication',
                    'dosage' => '1 tablet',
                    'frequency_per_day' => '2',
                    'duration_days' => '5',
                    'quantity_mode' => 'scheduled',
                    'units_per_dose' => '1',
                    'total_quantity' => '10',
                    'instructions' => 'After meals',
                    'medication_relation_id' => '401',
                    'medication_relation_name' => 'Synthetic medication',
                    'medication_relation_generic_name' => 'Synthetic generic',
                ],
            ]);

        $addendaStatement = $this->createStub(StatementInterface::class);
        $addendaStatement->method('fetchAll')
            ->with('assoc')
            ->willReturn([]);

        $queries = [];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(4))
            ->method('execute')
            ->willReturnCallback(
                static function (
                    string $sql,
                    array $params = [],
                    array $types = []
                ) use (
                    &$queries,
                    $encounterStatement,
                    $prescriptionStatement,
                    $itemsStatement,
                    $addendaStatement
                ): StatementInterface {
                    $queries[] = $sql;

                    if (str_contains($sql, 'FROM encounters e')) {
                        return $encounterStatement;
                    }

                    if (str_contains($sql, 'FROM prescriptions')) {
                        return $prescriptionStatement;
                    }

                    if (str_contains($sql, 'FROM prescription_items pi')) {
                        return $itemsStatement;
                    }

                    if (str_contains($sql, 'FROM medical_record_addenda')) {
                        return $addendaStatement;
                    }

                    throw new \RuntimeException('Unexpected query');
                }
            );

        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);

        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')
            ->with('Encounters')
            ->willReturn($table);

        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);

        $result = $service->encounter(41, 7);

        self::assertNotNull($result);
        self::assertSame(41, $result['id']);
        self::assertSame('in_progress', $result['status']);

        $record = $result['medical_record'];
        self::assertSame(101, $record['id']);
        self::assertSame('draft', $record['record_status']);
        self::assertFalse($record['is_published']);

        self::assertSame('120/80', $record['blood_pressure']);
        self::assertSame(72, $record['heart_rate']);
        self::assertSame(98, $record['spo2']);
        self::assertSame(65.5, $record['weight_at_visit']);
        self::assertSame('Synthetic advice', $record['advice_note']);
        self::assertSame('Synthetic follow-up', $record['follow_up_note']);

        self::assertCount(1, $record['prescriptions']);

        $prescription = $record['prescriptions'][0];
        self::assertSame(201, $prescription['id']);
        self::assertSame('prescribed', $prescription['dispensing_status']);

        self::assertCount(1, $prescription['prescription_items']);

        $item = $prescription['prescription_items'][0];
        self::assertSame(301, $item['id']);
        self::assertSame(401, $item['medication_id']);
        self::assertSame(2, $item['frequency_per_day']);
        self::assertSame(5, $item['duration_days']);
        self::assertSame('Synthetic medication', $item['medication']['name']);

        $prescriptionQuery = array_values(array_filter(
            $queries,
            static fn(string $sql): bool => str_contains($sql, 'FROM prescriptions')
        ));

        self::assertCount(1, $prescriptionQuery);
        self::assertStringContainsString(
            'dispensing_status',
            $prescriptionQuery[0]
        );
    }
}
