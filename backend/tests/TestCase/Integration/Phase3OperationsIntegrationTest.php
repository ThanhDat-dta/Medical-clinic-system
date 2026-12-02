<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Phase3OperationsIntegrationTest extends TestCase
{
    private string $baseUrl;
    private Client $client;
    private PDO $database;
    private string $marker;
    /** @var array<string, array{id: int, email: string}> */
    private array $syntheticStaff = [];
    /** @var array<int, string> */
    private array $scheduleEndRestorations = [];
    /** @var array<int, string> */
    private array $doctorStatusRestorations = [];
    /** @var array<int, array> */
    private array $pendingHttpRequests = [];
    /** @var array<int, array{doctor_id: int, token: string}> */
    private array $raceEncounterCleanups = [];
    private static bool $environmentContaminated = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$environmentContaminated) {
            throw new RuntimeException('Synthetic HTTP environment is contaminated; operator reconciliation is required.');
        }
        throw new RuntimeException(
            'API-DB binding is NOT READY; independent PostgreSQL system_identifier, database OID and v28 schema-stamp verification is required.'
        );
        if (getenv('PHASE3_ISOLATED_RUNNER') !== '1') {
            throw new RuntimeException('Run Phase 3 integration tests through composer test:phase3-isolated.');
        }
        $this->baseUrl = rtrim($this->requiredEnvironmentValue('PHASE3_API_BASE_URL'), '/');
        $this->client = new Client(['base_uri' => $this->baseUrl, 'http_errors' => false, 'timeout' => 15]);
        $database = $this->requiredEnvironmentValue('DB_DATABASE');
        if (stripos($database, 'clinic_booking') !== false
            || !preg_match(
                '/^(?:mcs_phase3_test_[a-z0-9_]+|mcs_doctor_transfer_test_20261113|mcs_txn_test_v28_20261126)$/i',
                $database
            )
        ) {
            throw new RuntimeException('Phase 3 tests require an explicitly named isolated test database.');
        }
        $sharedConnection = $GLOBALS['PHASE3_ISOLATED_TEST_DATABASE'] ?? null;
        if (!$sharedConnection instanceof PDO) {
            throw new RuntimeException('The isolated database connection was not verified by the PHPUnit bootstrap.');
        }
        $this->database = $sharedConnection;
        $this->marker = 'cp2-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        try {
            $cleanupFailure = null;
            $cleanupFailures = [];
            if (isset($this->database)) {
                try {
                    if ($this->database->inTransaction()
                        && (!$this->database->rollBack() || $this->database->inTransaction())) {
                        throw new RuntimeException('Could not confirm rollback of the test transaction.');
                    }
                } catch (\Throwable $exception) {
                    self::$environmentContaminated = true;
                    $cleanupFailure ??= $exception;
                    $cleanupFailures[] = 'Rollback: ' . $exception->getMessage();
                }
            }
            foreach ($this->pendingHttpRequests as $workerId => $request) {
                try {
                    $this->awaitHttpRequest($request);
                } catch (\Throwable $exception) {
                    self::$environmentContaminated = true;
                    $cleanupFailure ??= $exception;
                    $cleanupFailures[] = sprintf('HTTP worker %d: %s', $workerId, $exception->getMessage());
                }
            }
            if (isset($this->database) && !self::$environmentContaminated) {
                foreach ($this->doctorStatusRestorations as $doctorId => $status) {
                    try {
                        $this->assertSyntheticDoctorOwnership($doctorId);
                        $statement = $this->database->prepare(
                            'UPDATE doctors SET employment_status = :status WHERE id = :id'
                        );
                        $statement->execute(['status' => $status, 'id' => $doctorId]);
                        if ($statement->rowCount() !== 1) {
                            throw new RuntimeException('Failed to restore a synthetic doctor.');
                        }
                    } catch (\Throwable $exception) {
                        self::$environmentContaminated = true;
                        $cleanupFailure ??= $exception;
                        $cleanupFailures[] = sprintf('Doctor %d: %s', $doctorId, $exception->getMessage());
                        break;
                    }
                }
                foreach (self::$environmentContaminated ? [] : $this->scheduleEndRestorations as $scheduleId => $end) {
                    try {
                        $this->assertSyntheticScheduleOwnership($scheduleId);
                        $statement = $this->database->prepare(
                            'UPDATE doctor_schedules SET end_time = :end WHERE id = :id'
                        );
                        $statement->execute(['end' => $end, 'id' => $scheduleId]);
                        if ($statement->rowCount() !== 1) {
                            throw new RuntimeException('Failed to restore a synthetic schedule.');
                        }
                    } catch (\Throwable $exception) {
                        self::$environmentContaminated = true;
                        $cleanupFailure ??= $exception;
                        $cleanupFailures[] = sprintf('Schedule %d: %s', $scheduleId, $exception->getMessage());
                        break;
                    }
                }
                foreach (self::$environmentContaminated ? [] : $this->raceEncounterCleanups as $entryId => $cleanup) {
                    try {
                        $this->cleanupRaceEncounter($entryId, $cleanup['doctor_id'], $cleanup['token']);
                    } catch (\Throwable $exception) {
                        self::$environmentContaminated = true;
                        $cleanupFailure ??= $exception;
                        $cleanupFailures[] = sprintf('Race queue entry %d: %s', $entryId, $exception->getMessage());
                        break;
                    }
                }
            }
            if (self::$environmentContaminated && $cleanupFailure === null) {
                $cleanupFailure = new RuntimeException('An HTTP request outcome is unknown.');
                $cleanupFailures[] = 'Synthetic environment contaminated; do not retry or clean fixtures until operator reconciliation.';
            }
            if ($cleanupFailure !== null) {
                fwrite(
                    STDERR,
                    'Synthetic HTTP environment contaminated; operator reconciliation required. Fixture marker: '
                        . (isset($this->marker) ? $this->marker : 'unavailable') . PHP_EOL
                );
                throw new RuntimeException(
                    'Failed to finish synthetic test cleanup: ' . implode('; ', $cleanupFailures),
                    0,
                    $cleanupFailure
                );
            }
        } finally {
            parent::tearDown();
        }
    }

    private function requiredEnvironmentValue(string $name): string
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            throw new RuntimeException(sprintf('%s is required for isolated Phase 3 tests.', $name));
        }

        return $value;
    }

    public function testReceptionPatientWalkInQueueTransitionsAndAuthorization(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $admin = $this->loginSyntheticStaff('admin');
        $patientToken = $this->createLinkedSyntheticPatient()['token'];
        $walkInDoctor = $this->createSyntheticDoctor('walkin-primary');
        $changedPayloadDoctor = $this->createSyntheticDoctor('walkin-conflict');
        $doctorToken = $this->login($walkInDoctor['email']);

        self::assertSame(403, $this->request('GET', '/admin/operations/queue', null, $patientToken)['status']);
        self::assertSame(403, $this->request('GET', '/admin/operations/queue', null, $doctorToken)['status']);
        self::assertSame(403, $this->request('GET', '/doctor/queue', null, $receptionist)['status']);
        // A 403 for a practically unassignable ID proves the role check runs before any record lookup (a lookup would give 404).
        self::assertSame(403, $this->request('GET', '/medical-records/9223372036854775807', null, $receptionist)['status']);
        self::assertSame(422, $this->request(
            'POST',
            '/admin/operations/walk-ins',
            ['patient_id' => 0, 'doctor_id' => 0],
            $receptionist
        )['status']);

        $patientData = [
            'full_name' => 'Synthetic Walk-in Patient ' . $this->marker,
            'date_of_birth' => '1992-06-03',
            'gender' => 'other',
            'contact_phone' => '+1 555 ' . random_int(1000000, 9999999),
            'contact_email' => $this->marker . '-walkin@example.invalid',
        ];
        $unreviewedCreate = $this->request(
            'POST',
            '/admin/patients',
            $patientData,
            $receptionist,
            $this->marker . '-patient-create-without-review'
        );
        self::assertSame(422, $unreviewedCreate['status']);
        self::assertSame(
            'Cần tìm kiếm và rà soát hồ sơ trước khi tạo.',
            $unreviewedCreate['json']['error']
        );
        $reviewCriteria = [
            'full_name' => $patientData['full_name'],
            'date_of_birth' => $patientData['date_of_birth'],
            'gender' => $patientData['gender'],
            'contact_phone' => $patientData['contact_phone'],
            'contact_email' => $patientData['contact_email'],
        ];
        $review = $this->request(
            'POST',
            '/admin/patients/search',
            $reviewCriteria,
            $receptionist
        );
        self::assertSame(200, $review['status'], json_encode($review['json'], JSON_THROW_ON_ERROR));
        self::assertSame([], $review['json']['patients']);
        $created = $this->request(
            'POST',
            '/admin/patients',
            [
                ...$patientData,
                'review_criteria' => $reviewCriteria,
                'review_token' => $review['json']['review_token'],
                'reviewed_candidate_ids' => [],
                'identity_verification' => ['patient_identity_confirmed' => true],
            ],
            $receptionist,
            $this->marker . '-patient-create'
        );
        self::assertSame(201, $created['status'], json_encode($created['json'], JSON_THROW_ON_ERROR));
        self::assertNull($created['json']['patient']['user']['phone']);
        self::assertArrayNotHasKey('patient_medical_history', $created['json']['patient']);
        $patientId = (int)$created['json']['patient']['id'];
        $patientCode = (string)$created['json']['patient']['patient_code'];

        $searched = $this->request('POST', '/admin/patients/search', ['patient_code' => $patientCode], $receptionist);
        self::assertSame(200, $searched['status']);
        self::assertSame($patientId, (int)$searched['json']['patients'][0]['id']);
        $byBirthDate = $this->request(
            'POST',
            '/admin/patients/search',
            ['date_of_birth' => '1992-06-03'],
            $receptionist
        );
        self::assertSame(200, $byBirthDate['status']);
        self::assertNotEmpty($byBirthDate['json']['patients']);

        $key = $this->marker . '-walkin';
        $body = ['patient_id' => $patientId, 'doctor_id' => (int)$walkInDoctor['id']];
        self::assertSame(403, $this->request(
            'POST',
            '/admin/operations/walk-ins',
            $body,
            $patientToken
        )['status']);

        self::assertSame(403, $this->request(
            'POST',
            '/admin/operations/walk-ins',
            $body,
            $doctorToken
        )['status']);
        $walkIn = $this->request('POST', '/admin/operations/walk-ins', $body, $receptionist, $key);
        self::assertSame(201, $walkIn['status'], json_encode($walkIn['json'], JSON_THROW_ON_ERROR));
        self::assertSame('walk_in', $walkIn['json']['check_in']['source']);
        self::assertNull($walkIn['json']['queue_entry']['appointment_id']);
        self::assertNotSame('', $walkIn['json']['queue_entry']['room_snapshot']);
        $entryId = (int)$walkIn['json']['queue_entry']['id'];
        $firstNumber = (int)$walkIn['json']['queue_entry']['queue_number'];
        $checkInId = (int)$walkIn['json']['queue_entry']['check_in_id'];
        $walkInActorId = $this->syntheticStaffUserId('receptionist');
        $walkInCounts = function () use ($patientId, $checkInId, $entryId, $walkInActorId, $key): array {
            return [
                'check_ins' => (int)$this->scalar(
                    'SELECT count(*) FROM check_ins WHERE patient_id = :id',
                    ['id' => $patientId]
                ),
                'queue_entries' => (int)$this->scalar(
                    'SELECT count(*) FROM queue_entries WHERE check_in_id = :id',
                    ['id' => $checkInId]
                ),
                'queue_sequence' => (int)$this->scalar(
                    'SELECT last_number
                    FROM queue_daily_sequences
                    WHERE service_date = (
                        SELECT service_date
                        FROM queue_entries
                        WHERE check_in_id = :id
                    )',
                    ['id' => $checkInId]
                ),
                'queue_entry_events' => (int)$this->scalar(
                    'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
                    ['id' => $entryId]
                ),
                'audit_logs' => (int)$this->scalar(
                    "SELECT count(*) FROM audit_logs
                     WHERE entity_type = 'CheckIn' AND entity_id = :id
                       AND action = 'create_walk_in_check_in' AND user_id = :actor",
                    ['id' => $checkInId, 'actor' => $walkInActorId]
                ),
                'idempotency' => (int)$this->scalar(
                    "SELECT count(*) FROM clinic_operation_idempotency
                     WHERE actor_user_id = :actor AND operation = 'create_walk_in' AND idempotency_key = :key",
                    ['actor' => $walkInActorId, 'key' => $key]
                ),
            ];
        };
        $beforeReplay = $walkInCounts();
        foreach ([
            'check_ins' => 1,
            'queue_entries' => 1,
            'queue_entry_events' => 1,
            'audit_logs' => 1,
            'idempotency' => 1,
        ] as $name => $count) {
            self::assertArrayHasKey($name, $beforeReplay);
            self::assertSame($count, $beforeReplay[$name]);
        }
        self::assertGreaterThanOrEqual($firstNumber, $beforeReplay['queue_sequence']);

        $replay = $this->request('POST', '/admin/operations/walk-ins', $body, $receptionist, $key);
        self::assertSame(200, $replay['status']);
        self::assertSame($entryId, (int)$replay['json']['queue_entry']['id']);
        $afterReplay = $walkInCounts();
        foreach ($beforeReplay as $name => $count) {
            self::assertArrayHasKey($name, $afterReplay);
            self::assertSame($count, $afterReplay[$name], "Replay changed $name.");
        }
        self::assertSame(409, $this->request(
            'POST',
            '/admin/operations/walk-ins',
            ['patient_id' => $patientId, 'doctor_id' => (int)$changedPayloadDoctor['id']],
            $receptionist,
            $key
        )['status']);

        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);
        $skipKey = $this->marker . '-skip';
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/skip',
            ['reason' => 'Synthetic patient was not present when called.'],
            $receptionist,
            $skipKey
        )['status']);
        $replayedSkip = $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/skip',
            ['reason' => 'Synthetic patient was not present when called.'],
            $receptionist,
            $skipKey
        );
        self::assertSame(200, $replayedSkip['status']);
        self::assertSame('skipped', $replayedSkip['json']['queue_entry']['status']);

        $requeued = $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/requeue',
            ['reason' => 'Synthetic patient returned to reception.'],
            $receptionist,
            $this->marker . '-requeue'
        );
        self::assertSame(409, $requeued['status']);
        $readmitted = $this->request(
            'POST',
            '/admin/operations/check-ins/' . (int)$walkIn['json']['queue_entry']['check_in_id'] . '/readmission',
            ['doctor_id' => (int)$walkInDoctor['id'], 'reason' => 'Synthetic patient returned to reception.'],
            $receptionist,
            $this->marker . '-readmit-after-skip'
        );
        self::assertSame(201, $readmitted['status']);
        $newEntryId = (int)$readmitted['json']['queue_entry']['id'];
        self::assertNotSame($entryId, $newEntryId);
        self::assertGreaterThan($firstNumber, (int)$readmitted['json']['queue_entry']['queue_number']);

        $withdrawPath = '/admin/operations/queue-entries/' . $newEntryId . '/withdraw';
        $withdrawBody = ['reason' => 'Synthetic patient withdrew the visit.'];
        $withdrawKey = $this->marker . '-withdraw';
        $withdrawn = $this->request('PATCH', $withdrawPath, $withdrawBody, $receptionist, $withdrawKey);
        self::assertSame(200, $withdrawn['status']);
        self::assertSame($newEntryId, (int)$withdrawn['json']['queue_entry']['id']);
        self::assertSame('withdrawn', $withdrawn['json']['queue_entry']['status']);

        $actorId = $this->syntheticStaffUserId('receptionist');
        $withdrawEventCount = (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
            ['id' => $newEntryId]
        );
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id AND event_type = 'withdrawn'",
            ['id' => $newEntryId]
        ));
        $withdrawAuditCount = (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'QueueEntry' AND entity_id = :id
             AND action = 'withdraw_queue_entry' AND user_id = :actor",
            ['id' => $newEntryId, 'actor' => $actorId]
        );
        self::assertSame(1, $withdrawAuditCount);

        $withdrawReplay = $this->request('PATCH', $withdrawPath, $withdrawBody, $receptionist, $withdrawKey);
        self::assertSame(200, $withdrawReplay['status']);
        self::assertSame($newEntryId, (int)$withdrawReplay['json']['queue_entry']['id']);
        self::assertSame('withdrawn', $withdrawReplay['json']['queue_entry']['status']);
        self::assertSame($withdrawEventCount, (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
            ['id' => $newEntryId]
        ));
        self::assertSame($withdrawAuditCount, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'QueueEntry' AND entity_id = :id
             AND action = 'withdraw_queue_entry' AND user_id = :actor",
            ['id' => $newEntryId, 'actor' => $actorId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM clinic_operation_idempotency
             WHERE actor_user_id = :actor AND operation = 'withdraw_queue' AND idempotency_key = :key",
            ['actor' => $actorId, 'key' => $withdrawKey]
        ));

        $events = $this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id",
            ['id' => $entryId]
        );
        self::assertSame(3, (int)$events);
        self::assertGreaterThan(0, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'QueueEntry' AND entity_id = :id",
            ['id' => $entryId]
        ));
        self::assertSame(200, $this->request('GET', '/admin/operations/queue?date=' . $this->today(), null, $admin)['status']);
    }

    public function testConcurrentWalkInsReceiveUniqueClinicWideNumbers(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $firstDoctor = $this->createSyntheticDoctor('concurrent-walkin-a');
        $secondDoctor = $this->createSyntheticDoctor('concurrent-walkin-b');
        $patientOneId = $this->insertSyntheticWalkInPatient('Concurrent One');
        $patientTwoId = $this->insertSyntheticWalkInPatient('Concurrent Two');
        $before = (int)$this->scalar(
            'SELECT COALESCE(last_number, 0) FROM queue_daily_sequences WHERE service_date = :date',
            ['date' => $this->today()]
        );

        $responses = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/admin/operations/walk-ins',
                'headers' => ['Authorization' => 'Bearer ' . $receptionist, 'Idempotency-Key' => $this->marker . '-concurrent-a'],
                'json' => ['patient_id' => $patientOneId, 'doctor_id' => (int)$firstDoctor['id']],
            ],
            [
                'method' => 'POST',
                'uri' => '/admin/operations/walk-ins',
                'headers' => ['Authorization' => 'Bearer ' . $receptionist, 'Idempotency-Key' => $this->marker . '-concurrent-b'],
                'json' => ['patient_id' => $patientTwoId, 'doctor_id' => (int)$secondDoctor['id']],
            ],
        ]);
        self::assertCount(2, $responses);
        self::assertSame([201, 201], array_column($responses, 'status'));
        $numbers = array_map(
            static fn(array $response): int => (int)$response['json']['queue_entry']['queue_number'],
            $responses
        );
        self::assertCount(2, array_unique($numbers));
        self::assertSame($before + 2, (int)$this->scalar(
            'SELECT last_number FROM queue_daily_sequences WHERE service_date = :date',
            ['date' => $this->today()]
        ));
        self::assertSame(0, (int)$this->scalar(
            'SELECT count(*) FROM (SELECT service_date, queue_number FROM queue_entries
             GROUP BY service_date, queue_number HAVING count(*) > 1) duplicate_numbers'
        ));
    }

    public function testAppointmentCheckInRaceAndEndOfShiftNoShow(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $admin = $this->loginSyntheticStaff('admin');
        $patientId = $this->insertSyntheticWalkInPatient('Appointment Check-in');
        $appointmentDoctor = $this->createSyntheticDoctor('checkin-race');
        $appointmentDoctorId = (int)$appointmentDoctor['id'];
        $scheduleId = $this->ensureSchedule($appointmentDoctorId, new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')), '00:01:00', '23:59:00');
        $appointmentId = $this->insertConfirmedAppointment($patientId, $appointmentDoctorId, $scheduleId);

        $responses = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/admin/operations/check-ins',
                'headers' => ['Authorization' => 'Bearer ' . $receptionist, 'Idempotency-Key' => $this->marker . '-checkin-reception'],
                'json' => [
                    'appointment_id' => $appointmentId,
                    'late_arrival_disposition' => 'move_to_queue_tail',
                    'late_arrival_reason' => 'Synthetic concurrent check-in decision.',
                ],
            ],
            [
                'method' => 'POST',
                'uri' => '/admin/operations/check-ins',
                'headers' => ['Authorization' => 'Bearer ' . $admin, 'Idempotency-Key' => $this->marker . '-checkin-admin'],
                'json' => [
                    'appointment_id' => $appointmentId,
                    'late_arrival_disposition' => 'move_to_queue_tail',
                    'late_arrival_reason' => 'Synthetic concurrent check-in decision.',
                ],
            ],
        ]);
        self::assertSame([201, 409], array_column($responses, 'status'));
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM check_ins WHERE appointment_id = :id AND status = \'active\'',
            ['id' => $appointmentId]
        ));

                self::assertSame(
            'checked_in',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id AND qe.status = 'waiting'",
                ['id' => $appointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM check_ins
                 WHERE appointment_id = :id",
                ['id' => $appointmentId]
            )
        );

        $receptionistAppointment = $this->request(
            'GET',
            '/appointments/' . $appointmentId,
            null,
            $receptionist
        );
        self::assertSame(200, $receptionistAppointment['status']);
        self::assertNull($receptionistAppointment['json']['appointment']['patient_note']);
        self::assertArrayNotHasKey('medical_records', $receptionistAppointment['json']['appointment']);
        self::assertArrayNotHasKey('medical_record', $receptionistAppointment['json']['appointment']);

        $noShowPatientId = $this->insertSyntheticWalkInPatient('End of shift no-show');
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $noShowDoctor = $this->createSyntheticDoctor('no-show');
        $noShowDoctorId = (int)$noShowDoctor['id'];
        $noShowScheduleId = $this->ensureSchedule($noShowDoctorId, $today, '00:01:00', '23:59:00');
        $noShowAppointmentId = $this->insertConfirmedAppointment(
            $noShowPatientId,
            $noShowDoctorId,
            $noShowScheduleId
        );
        $checkedIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $noShowAppointmentId,
                'late_arrival_disposition' => 'move_to_queue_tail',
                'late_arrival_reason' => 'Synthetic no-show flow check-in decision.',
            ],
            $receptionist,
            $this->marker . '-no-show-checkin'
        );
        self::assertSame(201, $checkedIn['status'], json_encode($checkedIn['json'], JSON_THROW_ON_ERROR));
        $entryId = (int)$checkedIn['json']['queue_entry']['id'];
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/skip',
            ['reason' => 'Synthetic patient not present.'],
            $receptionist,
            $this->marker . '-no-show-skip'
        )['status']);
        self::assertSame(409, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/no-show',
            ['reason' => 'Synthetic no-show before shift end.'],
            $receptionist,
            $this->marker . '-no-show'
        )['status']);

        $endedAt = $today->modify('-2 minutes')->format('H:i:s');
        $this->setScheduleEnd($noShowScheduleId, $endedAt);
        $activeIntakeDoctor = $this->createSyntheticDoctor('no-show-active-intake');
        $otherActiveIntake = $this->insertLegacyActiveIntakeForPatient(
            $noShowPatientId,
            (int)$activeIntakeDoctor['id']
        );
        try {
            self::assertSame(409, $this->request(
                'PATCH',
                '/admin/operations/queue-entries/' . $entryId . '/no-show',
                ['reason' => 'Synthetic no-show blocked by another active intake.'],
                $receptionist,
                $this->marker . '-no-show-active-intake'
            )['status']);
        } finally {
            $this->closeSyntheticCheckIn($otherActiveIntake['check_in_id']);
        }

        $activeEncounterFixture = $this->insertLegacyActiveEncounterForPatient($noShowPatientId);
        try {
            self::assertSame(409, $this->request(
                'PATCH',
                '/admin/operations/queue-entries/' . $entryId . '/no-show',
                ['reason' => 'Synthetic no-show blocked by an active encounter.'],
                $receptionist,
                $this->marker . '-no-show-active-encounter'
            )['status']);
        } finally {
            $this->finishSyntheticLegacyEncounter($activeEncounterFixture['encounter_id']);
        }

        $noShowPath = '/admin/operations/queue-entries/' . $entryId . '/no-show';
        $noShowBody = ['reason' => 'Synthetic final end-of-shift no-show confirmation.'];
        $noShowKey = $this->marker . '-no-show';
        $confirmed = $this->request('PATCH', $noShowPath, $noShowBody, $receptionist, $noShowKey);
        self::assertSame(200, $confirmed['status'], json_encode($confirmed['json'], JSON_THROW_ON_ERROR));
        self::assertSame('no_show', $confirmed['json']['queue_entry']['status']);
        self::assertSame('no_show', $this->scalar('SELECT status FROM appointments WHERE id = :id', ['id' => $noShowAppointmentId]));

        $noShowReplay = $this->request('PATCH', $noShowPath, $noShowBody, $receptionist, $noShowKey);
        self::assertSame(200, $noShowReplay['status'], json_encode($noShowReplay['json'], JSON_THROW_ON_ERROR));
        self::assertSame($entryId, (int)$noShowReplay['json']['queue_entry']['id']);
        self::assertSame('no_show', $noShowReplay['json']['queue_entry']['status']);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id AND event_type = 'no_show_confirmed'",
            ['id' => $entryId]
        ));
        $actorId = $this->syntheticStaffUserId('receptionist');
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'QueueEntry' AND entity_id = :id
             AND action = 'confirm_queue_no_show' AND user_id = :actor",
            ['id' => $entryId, 'actor' => $actorId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM clinic_operation_idempotency
             WHERE actor_user_id = :actor AND operation = 'confirm_no_show' AND idempotency_key = :key",
            ['actor' => $actorId, 'key' => $noShowKey]
        ));
        self::assertSame('no_show', $this->scalar(
            'SELECT status FROM appointments WHERE id = :id',
            ['id' => $noShowAppointmentId]
        ));
        self::assertSame('closed', $this->scalar(
            'SELECT status FROM check_ins WHERE id = :id',
            ['id' => (int)$checkedIn['json']['queue_entry']['check_in_id']]
        ));

        self::assertSame(
            0,
            (int)$this->scalar(
                "SELECT count(*) FROM check_ins
                 WHERE appointment_id = :id AND status = 'active'",
                ['id' => $noShowAppointmentId]
            )
        );

        self::assertSame(
            0,
            (int)$this->scalar(
                "SELECT count(*) FROM queue_entries
                 WHERE id = :id AND status IN ('waiting', 'called', 'skipped')",
                ['id' => $entryId]
            )
        );

        self::assertSame(
            'no_show',
            $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            )
        );

        $this->setScheduleEnd($noShowScheduleId, '23:59:00');
        $readmissionBody = [
            'doctor_id' => $noShowDoctorId,
            'doctor_schedule_id' => $noShowScheduleId,
            'reason' => 'Synthetic patient returned for readmission.',
        ];
        $readmissionKey = $this->marker . '-readmission';
        $readmitted = $this->request(
            'POST',
            '/admin/operations/check-ins/' . (int)$checkedIn['json']['queue_entry']['check_in_id'] . '/readmission',
            $readmissionBody,
            $receptionist,
            $readmissionKey
        );
        self::assertSame(201, $readmitted['status'], json_encode($readmitted['json'], JSON_THROW_ON_ERROR));
        self::assertNull($readmitted['json']['queue_entry']['appointment_id']);
        $readmissionReplay = $this->request(
            'POST',
            '/admin/operations/check-ins/' . (int)$checkedIn['json']['queue_entry']['check_in_id'] . '/readmission',
            $readmissionBody,
            $receptionist,
            $readmissionKey
        );
        self::assertSame(200, $readmissionReplay['status']);
        self::assertSame(
            (int)$readmitted['json']['check_in']['id'],
            (int)$readmissionReplay['json']['check_in']['id']
        );
        self::assertSame(
            (int)$readmitted['json']['queue_entry']['id'],
            (int)$readmissionReplay['json']['queue_entry']['id']
        );
        self::assertGreaterThan(
            (int)$checkedIn['json']['queue_entry']['queue_number'],
            (int)$readmitted['json']['queue_entry']['queue_number']
        );

                self::assertSame(
            'no_show',
            $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => (int)$checkedIn['json']['queue_entry']['id']]
            )
        );

        self::assertSame(
            'no_show',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $noShowAppointmentId]
            )
        );

        self::assertSame(
            'closed',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => (int)$checkedIn['json']['queue_entry']['check_in_id']]
            )
        );
    }

    public function testSkippedReadmissionPreservesHistoryAndRejectsDuplicate(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $actorId = $this->syntheticStaffUserId('receptionist');
        $doctor = $this->createSyntheticDoctor('readmission-preserve');
        $patientId = $this->insertSyntheticWalkInPatient('Readmission Preserve');
        $walkIn = $this->request(
            'POST',
            '/admin/operations/walk-ins',
            ['patient_id' => $patientId, 'doctor_id' => (int)$doctor['id']],
            $receptionist,
            $this->marker . '-preserve-walkin'
        );
        self::assertSame(201, $walkIn['status']);
        $old = $walkIn['json']['queue_entry'];
        $oldId = (int)$old['id'];
        $oldCheckInId = (int)$old['check_in_id'];
        self::assertSame(200, $this->request(
            'PATCH', "/admin/operations/queue-entries/{$oldId}/call", [], $receptionist
        )['status']);
        self::assertSame(200, $this->request(
            'PATCH', "/admin/operations/queue-entries/{$oldId}/skip",
            ['reason' => 'Synthetic absent'], $receptionist, $this->marker . '-preserve-skip'
        )['status']);
        $oldEvents = $this->database->prepare(
            'SELECT id, event_type, from_status, to_status, queue_number_before, queue_number_after,
                    actor_user_id, reason, event_key, created_at
             FROM queue_entry_events WHERE queue_entry_id = :id ORDER BY id'
        );
        $oldEvents->execute(['id' => $oldId]);
        $oldEventSnapshot = $oldEvents->fetchAll(PDO::FETCH_ASSOC);
        $highestNumber = (int)$this->scalar(
            'SELECT max(queue_number) FROM queue_entries WHERE service_date = :date',
            ['date' => $old['service_date']]
        );
        $body = ['doctor_id' => (int)$doctor['id'], 'reason' => 'Synthetic returned'];
        $path = "/admin/operations/check-ins/{$oldCheckInId}/readmission";
        $key = $this->marker . '-preserve-readmit';
        $readmitted = $this->request('POST', $path, $body, $receptionist, $key);
        self::assertSame(201, $readmitted['status']);
        $new = $readmitted['json']['queue_entry'];
        $newId = (int)$new['id'];
        self::assertNotSame($oldId, $newId);
        self::assertSame($oldCheckInId, $new['previous_check_in_id']);
        self::assertGreaterThan((int)$old['queue_number'], (int)$new['queue_number']);
        self::assertSame($old['service_date'], $new['service_date']);
        self::assertGreaterThan($highestNumber, (int)$new['queue_number']);
        self::assertSame('skipped', $this->scalar('SELECT status FROM queue_entries WHERE id = :id', ['id' => $oldId]));
        self::assertSame('closed', $this->scalar('SELECT status FROM check_ins WHERE id = :id', ['id' => $oldCheckInId]));
        self::assertSame($oldCheckInId, (int)$this->scalar(
            'SELECT previous_check_in_id FROM check_ins WHERE id = :id', ['id' => $new['check_in_id']]
        ));
        self::assertSame(3, (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id', ['id' => $oldId]
        ));
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id AND event_type IN ('withdrawn', 'no_show')",
            ['id' => $oldId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id
             AND event_type = 'skipped' AND actor_user_id = :actor AND reason = :reason",
            ['id' => $oldId, 'actor' => $actorId, 'reason' => 'Synthetic absent']
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id
             AND event_type = 'readmitted' AND actor_user_id = :actor AND reason = :reason",
            ['id' => $newId, 'actor' => $actorId, 'reason' => 'Synthetic returned']
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'CheckIn' AND entity_id = :id
             AND action = 'readmit_patient' AND user_id = :actor",
            ['id' => $new['check_in_id'], 'actor' => $actorId]
        ));
        $replay = $this->request('POST', $path, $body, $receptionist, $key);
        self::assertSame(200, $replay['status']);
        self::assertSame($newId, (int)$replay['json']['queue_entry']['id']);
        self::assertSame(409, $this->request(
            'POST',
            $path,
            ['doctor_id' => (int)$doctor['id'], 'reason' => 'Synthetic changed payload'],
            $receptionist,
            $key
        )['status']);
        self::assertSame(409, $this->request(
            'POST', $path, $body, $receptionist, $this->marker . '-preserve-other-key'
        )['status']);
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM check_ins WHERE previous_check_in_id = :id', ['id' => $oldCheckInId]
        ));
        $oldEvents->execute(['id' => $oldId]);
        self::assertSame($oldEventSnapshot, $oldEvents->fetchAll(PDO::FETCH_ASSOC));
        $staleRequeue = $this->request(
            'PATCH', "/admin/operations/queue-entries/{$oldId}/requeue",
            ['reason' => 'Synthetic stale action'], $receptionist, $this->marker . '-preserve-requeue'
        );
        self::assertSame(409, $staleRequeue['status']);
        self::assertSame(
            'Vui lòng tiếp nhận lại để cấp lượt mới thay vì sử dụng lại lượt cũ.',
            $staleRequeue['json']['error']
        );
        $withdraw = $this->request(
            'PATCH', "/admin/operations/queue-entries/{$newId}/withdraw",
            ['reason' => 'Synthetic withdrawal'], $receptionist, $this->marker . '-preserve-withdraw'
        );
        self::assertSame(200, $withdraw['status']);
        self::assertSame('skipped', $this->scalar('SELECT status FROM queue_entries WHERE id = :id', ['id' => $oldId]));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events e JOIN queue_entries q ON q.id = e.queue_entry_id
             WHERE q.id = :id AND q.status = 'withdrawn' AND q.withdrawn_at IS NOT NULL
               AND e.event_type = 'withdrawn' AND e.actor_user_id = :actor AND e.reason = :reason",
            ['id' => $newId, 'actor' => $actorId, 'reason' => 'Synthetic withdrawal']
        ));
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM check_ins WHERE previous_check_in_id = :id', ['id' => $oldCheckInId]
        ));
        $oldEvents->execute(['id' => $oldId]);
        self::assertSame($oldEventSnapshot, $oldEvents->fetchAll(PDO::FETCH_ASSOC));
        $replayAfterWithdraw = $this->request('POST', $path, $body, $receptionist, $key);
        self::assertSame(200, $replayAfterWithdraw['status']);
        self::assertSame($newId, (int)$replayAfterWithdraw['json']['queue_entry']['id']);
        self::assertSame('withdrawn', $replayAfterWithdraw['json']['queue_entry']['status']);
        self::assertSame(409, $this->request(
            'POST', $path, $body, $receptionist, $this->marker . '-preserve-after-withdraw'
        )['status']);
    }

    public function testAbandoningAppointmentLinkedEncounterRestoresAppointmentToCheckedIn(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');

        $doctorFixture = $this->createSyntheticDoctor('abandon-linked-appointment');
        $doctorId = (int)$doctorFixture['id'];
        $doctor = $this->login($this->doctorEmail($doctorId));

        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $scheduleId = $this->ensureSchedule(
            $doctorId,
            $today,
            '00:01:00',
            '23:59:00'
        );

        $patientId = $this->insertSyntheticWalkInPatient('Abandon Linked Appointment');
        $appointmentId = $this->insertConfirmedAppointment(
            $patientId,
            $doctorId,
            $scheduleId
        );

        $checkedIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $appointmentId,
                'late_arrival_disposition' => 'move_to_queue_tail',
                'late_arrival_reason' => 'Synthetic appointment-linked abandon test.',
            ],
            $receptionist,
            $this->marker . '-abandon-linked-checkin'
        );

        self::assertSame(
            201,
            $checkedIn['status'],
            json_encode($checkedIn['json'], JSON_THROW_ON_ERROR)
        );

        $entryId = (int)$checkedIn['json']['queue_entry']['id'];

        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);

        $accepted = $this->request(
            'POST',
            '/doctor/queue-entries/' . $entryId . '/accept',
            [],
            $doctor,
            $this->marker . '-abandon-linked-accept'
        );

        self::assertSame(
            201,
            $accepted['status'],
            json_encode($accepted['json'], JSON_THROW_ON_ERROR)
        );

        $encounterId = (int)$accepted['json']['encounter']['id'];
        self::assertSame(
            'in_progress',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );
        $reason = 'Synthetic appointment-linked encounter abandonment.';

        $abandoned = $this->request(
            'PATCH',
            '/doctor/encounters/' . $encounterId . '/abandon',
            ['reason' => $reason],
            $doctor
        );

        self::assertSame(
            200,
            $abandoned['status'],
            json_encode($abandoned['json'], JSON_THROW_ON_ERROR)
        );

        $checkInId = (int)$this->scalar(
            'SELECT check_in_id FROM encounters WHERE id = :id',
            ['id' => $encounterId]
        );

        self::assertSame(
            'abandoned',
            $this->scalar(
                'SELECT status FROM encounters WHERE id = :id',
                ['id' => $encounterId]
            )
        );

        self::assertSame(
            'closed',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkInId]
            )
        );

        self::assertSame(
            $reason,
            $this->scalar(
                'SELECT close_reason FROM check_ins WHERE id = :id',
                ['id' => $checkInId]
            )
        );

        self::assertSame(
            'checked_in',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );
                self::assertSame(
            'accepted',
            $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            )
        );
    }

    public function testCompletingAppointmentLinkedEncounterClosesCheckInAndCompletesAppointment(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');

        $doctorFixture = $this->createSyntheticDoctor('complete-linked-appointment');
        $doctorId = (int)$doctorFixture['id'];
        $doctor = $this->login($this->doctorEmail($doctorId));

        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $scheduleId = $this->ensureSchedule(
            $doctorId,
            $today,
            '00:01:00',
            '23:59:00'
        );

        $patientId = $this->insertSyntheticWalkInPatient('Complete Linked Appointment');
        $appointmentId = $this->insertConfirmedAppointment(
            $patientId,
            $doctorId,
            $scheduleId
        );

        $checkedIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $appointmentId,
                'late_arrival_disposition' => 'move_to_queue_tail',
                'late_arrival_reason' => 'Synthetic appointment-linked completion test.',
            ],
            $receptionist,
            $this->marker . '-complete-linked-checkin'
        );

        self::assertSame(
            201,
            $checkedIn['status'],
            json_encode($checkedIn['json'], JSON_THROW_ON_ERROR)
        );

        $entryId = (int)$checkedIn['json']['queue_entry']['id'];

        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);

        $accepted = $this->request(
            'POST',
            '/doctor/queue-entries/' . $entryId . '/accept',
            [],
            $doctor,
            $this->marker . '-complete-linked-accept'
        );

        self::assertSame(
            201,
            $accepted['status'],
            json_encode($accepted['json'], JSON_THROW_ON_ERROR)
        );

        $encounterId = (int)$accepted['json']['encounter']['id'];

        self::assertSame(
            'in_progress',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );

        $record = $this->request(
            'POST',
            '/doctor/medical-records',
            [
                'encounter_id' => $encounterId,
                'diagnosis' => 'Synthetic diagnosis for appointment-linked completion.',
                'clinical_notes' => 'Synthetic clinical note.',
            ],
            $doctor
        );

        self::assertSame(
            201,
            $record['status'],
            json_encode($record['json'], JSON_THROW_ON_ERROR)
        );

        $recordId = (int)$record['json']['medical_record']['id'];

        $completion = $this->request(
            'PATCH',
            '/doctor/encounters/' . $encounterId . '/complete',
            [],
            $doctor
        );

        self::assertSame(
            200,
            $completion['status'],
            json_encode($completion['json'], JSON_THROW_ON_ERROR)
        );

        $checkInId = (int)$this->scalar(
            'SELECT check_in_id FROM encounters WHERE id = :id',
            ['id' => $encounterId]
        );

        self::assertSame(
            'completed',
            $this->scalar(
                'SELECT status FROM encounters WHERE id = :id',
                ['id' => $encounterId]
            )
        );

        self::assertSame(
            'confirmed',
            $this->scalar(
                'SELECT record_status FROM medical_records WHERE id = :id',
                ['id' => $recordId]
            )
        );

        self::assertSame(
            'closed',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkInId]
            )
        );

        self::assertSame(
            'encounter_completed',
            $this->scalar(
                'SELECT close_reason FROM check_ins WHERE id = :id',
                ['id' => $checkInId]
            )
        );

        self::assertSame(
            'completed',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $appointmentId]
            )
        );
                self::assertSame(
            'accepted',
            $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            )
        );
    }

    public function testConcurrentReadmissionsWithSameKeyReplayOneSuccessor(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $doctor = $this->createSyntheticDoctor('readmission-same-key');
        $patientId = $this->insertSyntheticWalkInPatient('Same Key Readmission');
        $walkIn = $this->request(
            'POST', '/admin/operations/walk-ins',
            ['patient_id' => $patientId, 'doctor_id' => (int)$doctor['id']],
            $receptionist, $this->marker . '-same-key-walkin'
        );
        self::assertSame(201, $walkIn['status']);
        $old = $walkIn['json']['queue_entry'];
        $oldId = (int)$old['id'];
        $checkInId = (int)$old['check_in_id'];
        self::assertSame(200, $this->request(
            'PATCH', "/admin/operations/queue-entries/{$oldId}/skip",
            ['reason' => 'Synthetic absent'], $receptionist, $this->marker . '-same-key-skip'
        )['status']);
        $request = [
            'method' => 'POST',
            'uri' => "/admin/operations/check-ins/{$checkInId}/readmission",
            'headers' => [
                'Authorization' => 'Bearer ' . $receptionist,
                'Idempotency-Key' => $this->marker . '-same-key-readmission',
            ],
            'json' => ['doctor_id' => (int)$doctor['id'], 'reason' => 'Synthetic returned'],
        ];
        $responses = $this->concurrent([$request, $request]);
        $statuses = array_column($responses, 'status');
        sort($statuses);
        self::assertSame([200, 201], $statuses);
        self::assertSame(
            (int)$responses[0]['json']['queue_entry']['id'],
            (int)$responses[1]['json']['queue_entry']['id']
        );
        $newQueueId = (int)$responses[0]['json']['queue_entry']['id'];
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM check_ins WHERE previous_check_in_id = :id', ['id' => $checkInId]
        ));
        $newCheckInId = (int)$this->scalar(
            'SELECT id FROM check_ins WHERE previous_check_in_id = :id',
            ['id' => $checkInId]
        );

        self::assertSame(
            'closed',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkInId]
            )
        );

        self::assertSame(
            'active',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $newCheckInId]
            )
        );

        self::assertSame(
            'waiting',
            $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $newQueueId]
            )
        );
        self::assertSame('skipped', $this->scalar('SELECT status FROM queue_entries WHERE id = :id', ['id' => $oldId]));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM check_ins WHERE patient_id = :id AND status = 'active'",
            ['id' => $patientId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entries WHERE check_in_id = :id AND id = :queue_id",
            ['id' => $newCheckInId, 'queue_id' => $newQueueId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'CheckIn'
             AND entity_id = :id AND action = 'readmit_patient'",
            ['id' => $newCheckInId]
        ));
    }

    public function testConcurrentReadmissionsWithDifferentKeysCreateOneSuccessor(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $doctor = $this->createSyntheticDoctor('readmission-concurrent');
        $patientId = $this->insertSyntheticWalkInPatient('Concurrent Readmission');
        $walkIn = $this->request(
            'POST', '/admin/operations/walk-ins',
            ['patient_id' => $patientId, 'doctor_id' => (int)$doctor['id']],
            $receptionist, $this->marker . '-concurrent-readmission-walkin'
        );
        self::assertSame(201, $walkIn['status']);
        $old = $walkIn['json']['queue_entry'];
        $oldId = (int)$old['id'];
        $checkInId = (int)$old['check_in_id'];
        self::assertSame(200, $this->request(
            'PATCH', "/admin/operations/queue-entries/{$oldId}/skip",
            ['reason' => 'Synthetic absent'], $receptionist, $this->marker . '-concurrent-readmission-skip'
        )['status']);
        $requests = [];
        foreach (['one', 'two'] as $suffix) {
            $requests[] = [
                'method' => 'POST',
                'uri' => "/admin/operations/check-ins/{$checkInId}/readmission",
                'headers' => [
                    'Authorization' => 'Bearer ' . $receptionist,
                    'Idempotency-Key' => $this->marker . '-concurrent-readmission-' . $suffix,
                ],
                'json' => ['doctor_id' => (int)$doctor['id'], 'reason' => 'Synthetic returned'],
            ];
        }
        $responses = $this->concurrent($requests);
        $statuses = array_column($responses, 'status');
        sort($statuses);
        self::assertSame([201, 409], $statuses);
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM check_ins WHERE previous_check_in_id = :id', ['id' => $checkInId]
        ));
        $newCheckInId = (int)$this->scalar(
            'SELECT id FROM check_ins WHERE previous_check_in_id = :id',
            ['id' => $checkInId]
        );

        self::assertSame(
            'closed',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $checkInId]
            )
        );

        self::assertSame(
            'active',
            $this->scalar(
                'SELECT status FROM check_ins WHERE id = :id',
                ['id' => $newCheckInId]
            )
        );

        self::assertSame(
            'waiting',
            $this->scalar(
                'SELECT status FROM queue_entries WHERE check_in_id = :id',
                ['id' => $newCheckInId]
            )
        );
        self::assertSame('skipped', $this->scalar('SELECT status FROM queue_entries WHERE id = :id', ['id' => $oldId]));
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id AND event_type = 'withdrawn'",
            ['id' => $oldId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM check_ins WHERE patient_id = :id AND status = 'active'",
            ['id' => $patientId]
        ));
        $newQueueId = (int)$responses[0]['json']['queue_entry']['id'];
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM queue_entries WHERE check_in_id = :id AND id = :queue_id',
            ['id' => $newCheckInId, 'queue_id' => $newQueueId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'CheckIn'
             AND entity_id = :id AND action = 'readmit_patient'",
            ['id' => $newCheckInId]
        ));
        $winningKey = $this->scalar(
            "SELECT idempotency_key FROM clinic_operation_idempotency
             WHERE operation = 'readmission' AND resource_id = :id",
            ['id' => $newQueueId]
        );
        self::assertContains($winningKey, [
            $this->marker . '-concurrent-readmission-one',
            $this->marker . '-concurrent-readmission-two',
        ]);
        $replay = $this->request(
            'POST',
            "/admin/operations/check-ins/{$checkInId}/readmission",
            ['doctor_id' => (int)$doctor['id'], 'reason' => 'Synthetic returned'],
            $receptionist,
            $winningKey
        );
        self::assertSame(200, $replay['status']);
        self::assertSame($newQueueId, (int)$replay['json']['queue_entry']['id']);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'CheckIn'
             AND entity_id = :id AND action = 'readmit_patient'",
            ['id' => $newCheckInId]
        ));
    }

    public function testReadmissionRacingEndOfShiftNoShowLeavesOneActiveIntake(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $patientId = $this->insertSyntheticWalkInPatient('No-show Readmission Race');
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $appointmentDoctor = $this->createSyntheticDoctor('readmission-appointment');
        $readmissionDoctor = $this->createSyntheticDoctor('readmission-return');
        $appointmentDoctorId = (int)$appointmentDoctor['id'];
        $readmissionDoctorId = (int)$readmissionDoctor['id'];
        $appointmentScheduleId = $this->ensureSchedule($appointmentDoctorId, $today, '00:01:00', '23:59:00');
        $readmissionScheduleId = $this->ensureSchedule($readmissionDoctorId, $today, '00:01:00', '23:59:00');
        $appointmentId = $this->insertConfirmedAppointment(
            $patientId,
            $appointmentDoctorId,
            $appointmentScheduleId
        );
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $checkedIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $appointmentId,
                'late_arrival_disposition' => 'move_to_queue_tail',
                'late_arrival_reason' => 'Synthetic race test arrival decision.',
            ],
            $receptionist,
            $this->marker . '-race-checkin'
        );
        self::assertSame(201, $checkedIn['status'], json_encode($checkedIn['json'], JSON_THROW_ON_ERROR));
        $entryId = (int)$checkedIn['json']['queue_entry']['id'];
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/skip',
            ['reason' => 'Synthetic patient was absent at the first call.'],
            $receptionist,
            $this->marker . '-race-skip'
        )['status']);
        $this->setScheduleEnd($appointmentScheduleId, $today->modify('-2 minutes')->format('H:i:s'));
        $checkInId = (int)$checkedIn['json']['queue_entry']['check_in_id'];
        $responses = $this->concurrent([
            [
                'method' => 'PATCH',
                'uri' => '/admin/operations/queue-entries/' . $entryId . '/no-show',
                'headers' => [
                    'Authorization' => 'Bearer ' . $receptionist,
                    'Idempotency-Key' => $this->marker . '-race-no-show',
                ],
                'json' => ['reason' => 'Synthetic no-show and readmission race.'],
            ],
            [
                'method' => 'POST',
                'uri' => '/admin/operations/check-ins/' . $checkInId . '/readmission',
                'headers' => [
                    'Authorization' => 'Bearer ' . $receptionist,
                    'Idempotency-Key' => $this->marker . '-race-readmission',
                ],
                'json' => [
                    'doctor_id' => $readmissionDoctorId,
                    'doctor_schedule_id' => $readmissionScheduleId,
                    'reason' => 'Synthetic patient returned during end-of-shift processing.',
                ],
            ],
        ]);
        $raceStatuses = array_column($responses, 'status');
        self::assertContains($raceStatuses, [[200, 201], [201, 409]]);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM check_ins
             WHERE patient_id = :patient_id AND status = 'active' AND NOT legacy_imported",
            ['patient_id' => $patientId]
        ));

        $oldQueueStatus = $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $entryId]
        );

        self::assertContains($oldQueueStatus, ['no_show', 'skipped']);

        $successorCount = (int)$this->scalar(
            'SELECT count(*) FROM check_ins WHERE previous_check_in_id = :id',
            ['id' => $checkInId]
        );

        self::assertSame(1, $successorCount);
        $successorId = (int)$this->scalar(
            'SELECT id FROM check_ins WHERE previous_check_in_id = :id',
            ['id' => $checkInId]
        );
        self::assertSame('closed', $this->scalar(
            'SELECT status FROM check_ins WHERE id = :id', ['id' => $checkInId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM check_ins WHERE id = :id AND patient_id = :patient_id
             AND status = 'active' AND source = 'walk_in' AND appointment_id IS NULL",
            ['id' => $successorId, 'patient_id' => $patientId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entries WHERE check_in_id = :id AND status = 'waiting'",
            ['id' => $successorId]
        ));
        self::assertSame($oldQueueStatus === 'no_show' ? [200, 201] : [201, 409], $raceStatuses);
        self::assertSame($oldQueueStatus === 'no_show' ? 'no_show' : 'checked_in', $this->scalar(
            'SELECT status FROM appointments WHERE id = :id', ['id' => $appointmentId]
        ));
        self::assertSame($oldQueueStatus === 'no_show' ? 1 : 0, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'QueueEntry'
             AND entity_id = :id AND action = 'confirm_queue_no_show'",
            ['id' => $entryId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'CheckIn'
             AND entity_id = :id AND action = 'readmit_patient'",
            ['id' => $successorId]
        ));
        $readmissionResponse = $raceStatuses === [200, 201] ? $responses[1] : $responses[0];
        $newQueueId = (int)$readmissionResponse['json']['queue_entry']['id'];
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM queue_entries WHERE id = :queue_id AND check_in_id = :check_in_id',
            ['queue_id' => $newQueueId, 'check_in_id' => $successorId]
        ));
        $replay = $this->request(
            'POST',
            '/admin/operations/check-ins/' . $checkInId . '/readmission',
            [
                'doctor_id' => $readmissionDoctorId,
                'doctor_schedule_id' => $readmissionScheduleId,
                'reason' => 'Synthetic patient returned during end-of-shift processing.',
            ],
            $receptionist,
            $this->marker . '-race-readmission'
        );
        self::assertSame(200, $replay['status']);
        self::assertSame($newQueueId, (int)$replay['json']['queue_entry']['id']);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE entity_type = 'CheckIn'
             AND entity_id = :id AND action = 'readmit_patient'",
            ['id' => $successorId]
        ));
        if ($oldQueueStatus === 'no_show') {
            $noShowReplay = $this->request(
                'PATCH',
                '/admin/operations/queue-entries/' . $entryId . '/no-show',
                ['reason' => 'Synthetic no-show and readmission race.'],
                $receptionist,
                $this->marker . '-race-no-show'
            );
            self::assertSame(200, $noShowReplay['status']);
            self::assertSame('no_show', $noShowReplay['json']['queue_entry']['status']);
            self::assertSame(1, (int)$this->scalar(
                "SELECT count(*) FROM audit_logs WHERE entity_type = 'QueueEntry'
                 AND entity_id = :id AND action = 'confirm_queue_no_show'",
                ['id' => $entryId]
            ));
        }
    }

    public function testLateArrivalAssessmentAndExplicitDispositions(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $doctorOne = $this->login($this->createSyntheticDoctor('late-wrong-doctor')['email']);

        $firstPatientId = $this->insertSyntheticWalkInPatient('Late Arrival First Band');
        $firstDoctor = $this->createSyntheticDoctor('first-late');
        $firstDoctorId = (int)$firstDoctor['id'];
        $firstScheduleId = $this->ensureSchedule(
            $firstDoctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $firstAppointmentId = $this->insertLateAppointment(
            $firstPatientId,
            $firstDoctorId,
            $firstScheduleId,
            14
        );
        $firstAssessment = $this->request(
            'GET',
            '/admin/operations/appointments/' . $firstAppointmentId . '/late-arrival',
            null,
            $receptionist
        );
        self::assertSame(200, $firstAssessment['status']);
        self::assertSame(
            'within_first_threshold',
            $firstAssessment['json']['late_arrival_assessment']['band']
        );
        self::assertSame(
            ['first' => 15, 'second' => 20],
            $firstAssessment['json']['late_arrival_assessment']['thresholds_minutes']
        );
        self::assertSame(409, $this->request(
            'POST',
            '/admin/operations/check-ins',
            ['appointment_id' => $firstAppointmentId],
            $receptionist,
            $this->marker . '-late-first-missing'
        )['status']);
        self::assertSame(422, $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $firstAppointmentId,
                'late_arrival_disposition' => 'defer_to_end_of_day',
                'late_arrival_reason' => 'This disposition is outside the first threshold policy.',
            ],
            $receptionist,
            $this->marker . '-late-first-invalid'
        )['status']);
                self::assertSame(
            'confirmed',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $firstAppointmentId]
            )
        );

        self::assertSame(
            0,
            (int)$this->scalar(
                'SELECT count(*) FROM check_ins WHERE appointment_id = :id',
                ['id' => $firstAppointmentId]
            )
        );

        self::assertSame(
            0,
            (int)$this->scalar(
                'SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id',
                ['id' => $firstAppointmentId]
            )
        );
        $firstCheckIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $firstAppointmentId,
                'late_arrival_disposition' => 'accept_now',
                'late_arrival_reason' => 'Synthetic patient can be seen within current capacity.',
            ],
            $receptionist,
            $this->marker . '-late-first-accept'
        );
        self::assertSame(201, $firstCheckIn['status'], json_encode($firstCheckIn['json'], JSON_THROW_ON_ERROR));

                self::assertSame(
            'checked_in',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $firstAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM check_ins
                 WHERE appointment_id = :id AND status = 'active'",
                ['id' => $firstAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id AND qe.status = 'waiting'",
                ['id' => $firstAppointmentId]
            )
        );

        $middlePatientId = $this->insertSyntheticWalkInPatient('Late Arrival Doctor Approval');
        $middleDoctor = $this->createSyntheticDoctor('middle-late');
        $middleScheduleId = $this->ensureSchedule(
            (int)$middleDoctor['id'],
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $middleAppointmentId = $this->insertLateAppointment(
            $middlePatientId,
            (int)$middleDoctor['id'],
            $middleScheduleId,
            18
        );
        $middleAssessment = $this->request(
            'GET',
            '/admin/operations/appointments/' . $middleAppointmentId . '/late-arrival',
            null,
            $receptionist
        );
        self::assertSame(
            'between_thresholds',
            $middleAssessment['json']['late_arrival_assessment']['band']
        );
        self::assertSame(404, $this->request(
            'POST',
            '/doctor/appointments/' . $middleAppointmentId . '/late-arrival-confirmation',
            ['reason' => 'Synthetic wrong doctor confirmation attempt.'],
            $doctorOne
        )['status']);
        self::assertSame(409, $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $middleAppointmentId,
                'late_arrival_disposition' => 'doctor_confirmed',
                'late_arrival_reason' => 'Synthetic check-in before doctor confirmation.',
            ],
            $receptionist,
            $this->marker . '-late-middle-unconfirmed'
        )['status']);
        $confirmation = $this->request(
            'POST',
            '/doctor/appointments/' . $middleAppointmentId . '/late-arrival-confirmation',
            ['reason' => 'Synthetic capacity confirmed by assigned doctor.'],
            $this->login((string)$middleDoctor['email'])
        );
        self::assertSame(201, $confirmation['status'], json_encode($confirmation['json'], JSON_THROW_ON_ERROR));
        $middleCheckIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $middleAppointmentId,
                'late_arrival_disposition' => 'doctor_confirmed',
                'late_arrival_reason' => 'Synthetic doctor-confirmed reception.',
            ],
            $receptionist,
            $this->marker . '-late-middle-checkin'
        );
        self::assertSame(201, $middleCheckIn['status'], json_encode($middleCheckIn['json'], JSON_THROW_ON_ERROR));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM appointment_late_arrival_confirmations
             WHERE appointment_id = :id AND confirmed_by = (
                 SELECT id FROM users WHERE email = :email
             )",
            ['id' => $middleAppointmentId, 'email' => $middleDoctor['email']]
        ));

                self::assertSame(
            'checked_in',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $middleAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM check_ins
                 WHERE appointment_id = :id AND status = 'active'",
                ['id' => $middleAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id AND qe.status = 'waiting'",
                ['id' => $middleAppointmentId]
            )
        );

        $deferredPatientId = $this->insertSyntheticWalkInPatient('Late Arrival End Of Day Deferral');
        $deferredDoctor = $this->createSyntheticDoctor('deferred-late');
        $deferredScheduleId = $this->ensureSchedule(
            (int)$deferredDoctor['id'],
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $deferredAppointmentId = $this->insertLateAppointment(
            $deferredPatientId,
            (int)$deferredDoctor['id'],
            $deferredScheduleId,
            18
        );

        $deferredBody = [
            'appointment_id' => $deferredAppointmentId,
            'late_arrival_disposition' => 'defer_to_end_of_day',
            'late_arrival_reason' => 'Synthetic patient deferred for end-of-day capacity review.',
        ];
        $deferredKey = $this->marker . '-late-middle-defer';
        $deferredResponse = $this->request(
            'POST', '/admin/operations/check-ins', $deferredBody, $receptionist, $deferredKey
        );

        self::assertSame(
            202,
            $deferredResponse['status'],
            json_encode($deferredResponse['json'], JSON_THROW_ON_ERROR)
        );
        self::assertSame('deferred_recorded', $deferredResponse['json']['status']);
        self::assertSame('defer_to_end_of_day', $deferredResponse['json']['disposition']);
        self::assertTrue($deferredResponse['json']['appointment_status_unchanged']);
        self::assertFalse($deferredResponse['json']['check_in_created']);
        self::assertFalse($deferredResponse['json']['queue_entry_created']);

        $deferredReplay = $this->request(
            'POST', '/admin/operations/check-ins', $deferredBody, $receptionist, $deferredKey
        );
        self::assertSame(202, $deferredReplay['status'], json_encode($deferredReplay['json'], JSON_THROW_ON_ERROR));
        self::assertSame($deferredResponse['json'], $deferredReplay['json']);

        self::assertSame(
            'confirmed',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $deferredAppointmentId]
            )
        );
        self::assertSame(
            0,
            (int)$this->scalar(
                'SELECT count(*) FROM check_ins WHERE appointment_id = :id',
                ['id' => $deferredAppointmentId]
            )
        );
        self::assertSame(
            0,
            (int)$this->scalar(
                'SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id',
                ['id' => $deferredAppointmentId]
            )
        );
        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM audit_logs
                 WHERE action = 'late_arrival_deferred_to_end_of_day'
                   AND entity_id = :id
                   AND metadata->>'reason' = :reason",
                [
                    'id' => $deferredAppointmentId,
                    'reason' => 'Synthetic patient deferred for end-of-day capacity review.',
                ]
            )
        );
        $lastPatientId = $this->insertSyntheticWalkInPatient('Late Arrival Reschedule');
        $lastDoctor = $this->createSyntheticDoctor('last-late');
        $lastScheduleId = $this->ensureSchedule(
            (int)$lastDoctor['id'],
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $lastAppointmentId = $this->insertLateAppointment(
            $lastPatientId,
            (int)$lastDoctor['id'],
            $lastScheduleId,
            24
        );
        $lastAssessment = $this->request(
            'GET',
            '/admin/operations/appointments/' . $lastAppointmentId . '/late-arrival',
            null,
            $receptionist
        );
        self::assertSame(
            'above_second_threshold',
            $lastAssessment['json']['late_arrival_assessment']['band']
        );
        $aboveThresholdDeferral = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $lastAppointmentId,
                'late_arrival_disposition' => 'defer_to_end_of_day',
                'late_arrival_reason' => 'Synthetic patient deferred for end-of-day capacity review beyond 20 minutes.',
            ],
            $receptionist,
            $this->marker . '-late-above-defer'
        );
        self::assertSame(202, $aboveThresholdDeferral['status'], json_encode($aboveThresholdDeferral['json'], JSON_THROW_ON_ERROR));
        self::assertSame('deferred_recorded', $aboveThresholdDeferral['json']['status']);
        self::assertSame('defer_to_end_of_day', $aboveThresholdDeferral['json']['disposition']);
        self::assertTrue($aboveThresholdDeferral['json']['appointment_status_unchanged']);
        self::assertFalse($aboveThresholdDeferral['json']['check_in_created']);
        self::assertFalse($aboveThresholdDeferral['json']['queue_entry_created']);
        self::assertSame(
            'confirmed',
            $this->scalar('SELECT status FROM appointments WHERE id = :id', ['id' => $lastAppointmentId])
        );
        self::assertSame(
            0,
            (int)$this->scalar('SELECT count(*) FROM check_ins WHERE appointment_id = :id', ['id' => $lastAppointmentId])
        );
        self::assertSame(
            0,
            (int)$this->scalar('SELECT count(*) FROM queue_entries qe INNER JOIN check_ins ci ON ci.id = qe.check_in_id WHERE ci.appointment_id = :id', ['id' => $lastAppointmentId])
        );
        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM audit_logs WHERE action = 'late_arrival_deferred_to_end_of_day' AND entity_id = :id AND metadata->>'reason' = :reason",
                [
                    'id' => $lastAppointmentId,
                    'reason' => 'Synthetic patient deferred for end-of-day capacity review beyond 20 minutes.',
                ]
            )
        );
        $recommendation = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $lastAppointmentId,
                'late_arrival_disposition' => 'reschedule',
                'late_arrival_reason' => 'Synthetic patient arrived beyond the final threshold.',
            ],
            $receptionist,
            $this->marker . '-late-reschedule'
        );
        self::assertSame(202, $recommendation['status'], json_encode($recommendation['json'], JSON_THROW_ON_ERROR));
                self::assertSame(
            'confirmed',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $lastAppointmentId]
            )
        );

        self::assertSame(
            0,
            (int)$this->scalar(
                'SELECT count(*) FROM check_ins WHERE appointment_id = :id',
                ['id' => $lastAppointmentId]
            )
        );

        self::assertSame(
            0,
            (int)$this->scalar(
                'SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id',
                ['id' => $lastAppointmentId]
            )
        );
        $movedToQueueTail = $this->request(
            'POST',
            '/admin/operations/check-ins',
            [
                'appointment_id' => $lastAppointmentId,
                'late_arrival_disposition' => 'move_to_queue_tail',
                'late_arrival_reason' => 'Synthetic patient accepted at the end of the queue.',
            ],
            $receptionist,
            $this->marker . '-late-queue-tail'
        );
        self::assertSame(201, $movedToQueueTail['status'], json_encode($movedToQueueTail['json'], JSON_THROW_ON_ERROR));
        self::assertSame('waiting', $movedToQueueTail['json']['queue_entry']['status']);
                self::assertSame(
            'checked_in',
            $this->scalar(
                'SELECT status FROM appointments WHERE id = :id',
                ['id' => $lastAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM check_ins
                 WHERE appointment_id = :id AND status = 'active'",
                ['id' => $lastAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM queue_entries qe
                 INNER JOIN check_ins ci ON ci.id = qe.check_in_id
                 WHERE ci.appointment_id = :id AND qe.status = 'waiting'",
                ['id' => $lastAppointmentId]
            )
        );

        self::assertSame(
            1,
            (int)$this->scalar(
                "SELECT count(*) FROM audit_logs
                 WHERE action = 'late_arrival_disposition'
                   AND entity_id = :id
                   AND metadata->>'disposition' = :disposition
                   AND metadata->>'reason' = :reason",
                [
                    'id' => $lastAppointmentId,
                    'disposition' => 'move_to_queue_tail',
                    'reason' => 'Synthetic patient accepted at the end of the queue.',
                ]
            )
        );
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'late_arrival_reschedule_recommended'
               AND entity_id = :id AND metadata->>'reason' = :reason",
            [
                'id' => $lastAppointmentId,
                'reason' => 'Synthetic patient arrived beyond the final threshold.',
            ]
        ));
    }

    public function testLateArrivalHttpBoundariesUseGuardedTestClock(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $timezone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $now = new DateTimeImmutable('today 12:00:00', $timezone);
        $thresholds = $this->database->query(
            'SELECT late_arrival_first_threshold_minutes, late_arrival_second_threshold_minutes
             FROM clinic_settings ORDER BY id LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($thresholds);
        $firstThresholdSeconds = (int)$thresholds['late_arrival_first_threshold_minutes'] * 60;
        $secondThresholdSeconds = (int)$thresholds['late_arrival_second_threshold_minutes'] * 60;
        self::assertSame(900, $firstThresholdSeconds, 'The isolated database must use the 15-minute default.');
        self::assertSame(1200, $secondThresholdSeconds, 'The isolated database must use the 20-minute default.');
        $cases = [
            [$firstThresholdSeconds - 1, 'within_first_threshold'],
            [$firstThresholdSeconds, 'within_first_threshold'],
            [$firstThresholdSeconds + 1, 'between_thresholds'],
            [$secondThresholdSeconds - 1, 'between_thresholds'],
            [$secondThresholdSeconds, 'between_thresholds'],
            [$secondThresholdSeconds + 1, 'above_second_threshold'],
        ];

        foreach ($cases as [$latenessSeconds, $expectedBand]) {
            $doctor = $this->createSyntheticDoctor('late-boundary-' . $latenessSeconds);
            $doctorId = (int)$doctor['id'];
            $scheduleId = $this->ensureSchedule($doctorId, $now, '00:01:00', '23:59:00');
            $patientId = $this->insertSyntheticWalkInPatient('Late Boundary ' . $latenessSeconds);
            $scheduledAt = $now->modify('-' . $latenessSeconds . ' seconds')->format('Y-m-d H:i:s');
            $appointmentId = $this->insertAppointmentAt(
                $patientId,
                $doctorId,
                $scheduleId,
                $scheduledAt
            );

            $assessment = $this->request(
                'GET',
                '/admin/operations/appointments/' . $appointmentId . '/late-arrival',
                null,
                $receptionist,
                null,
                ['X-Clinic-Test-Now' => $now->format(DateTimeInterface::ATOM)]
            );

            self::assertSame(200, $assessment['status'], json_encode($assessment['json'], JSON_THROW_ON_ERROR));
            self::assertSame(
                $now->format(DateTimeInterface::ATOM),
                $assessment['json']['late_arrival_assessment']['assessed_at'],
                'The guarded test clock was not applied.'
            );
            self::assertSame(
                $latenessSeconds,
                $assessment['json']['late_arrival_assessment']['lateness_seconds'],
                'Scheduled timestamp or timezone conversion changed the expected interval.'
            );
            self::assertSame(
                $expectedBand,
                $assessment['json']['late_arrival_assessment']['band'],
                'Unexpected late-arrival band at ' . $latenessSeconds . ' seconds: '
                    . json_encode($assessment['json']['late_arrival_assessment'], JSON_THROW_ON_ERROR)
            );
        }
    }

    public function testConfirmedAppointmentRoomSnapshotSurvivesScheduleRoomChange(): void
    {
        $admin = $this->loginSyntheticStaff('admin');
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $roomDoctor = $this->createSyntheticDoctor('room-snapshot');
        $roomDoctorId = (int)$roomDoctor['id'];
        $scheduleId = $this->ensureSchedule($roomDoctorId, $today, '07:00:00', '12:00:00');
        $patientId = $this->insertSyntheticWalkInPatient('Room Snapshot');
        $appointmentId = $this->insertAppointmentInWindow(
            $patientId,
            $roomDoctorId,
            $scheduleId,
            '07:00:00',
            '11:40:00'
        );

        $updatedSchedule = $this->request(
            'PATCH',
            '/admin/schedules/' . $scheduleId,
            [
                'shift' => 'morning',
                'start_time' => '07:00',
                'end_time' => '12:00',
                'slot_duration_minutes' => 20,
                'max_capacity_percent' => 90,
                'room' => 'Synthetic Changed Room',
            ],
            $admin
        );
        self::assertSame(200, $updatedSchedule['status'], json_encode($updatedSchedule['json'], JSON_THROW_ON_ERROR));
        self::assertSame(
            'Synthetic Test Room',
            $this->scalar('SELECT room_snapshot FROM appointments WHERE id = :id', ['id' => $appointmentId])
        );

        $assessment = $this->request(
            'GET',
            '/admin/operations/appointments/' . $appointmentId . '/late-arrival',
            null,
            $receptionist
        )['json']['late_arrival_assessment'];
        $disposition = match ($assessment['band']) {
            'on_time' => null,
            'within_first_threshold' => 'accept_now',
            'between_thresholds' => 'doctor_confirmed',
            default => 'move_to_queue_tail',
        };
        if ($disposition === 'doctor_confirmed') {
            $doctor = $this->login((string)$roomDoctor['email']);
            $confirmation = $this->request(
                'POST',
                '/doctor/appointments/' . $appointmentId . '/late-arrival-confirmation',
                ['reason' => 'Synthetic room snapshot test capacity confirmation.'],
                $doctor
            );
            self::assertSame(201, $confirmation['status'], json_encode($confirmation['json'], JSON_THROW_ON_ERROR));
        }
        $body = ['appointment_id' => $appointmentId];
        if ($disposition !== null) {
            $body['late_arrival_disposition'] = $disposition;
            $body['late_arrival_reason'] = 'Synthetic room snapshot check-in decision.';
        }
        $checkedIn = $this->request(
            'POST',
            '/admin/operations/check-ins',
            $body,
            $receptionist,
            $this->marker . '-room-checkin'
        );
        self::assertSame(201, $checkedIn['status'], json_encode($checkedIn['json'], JSON_THROW_ON_ERROR));
        self::assertSame('Synthetic Test Room', $checkedIn['json']['queue_entry']['room_snapshot']);
        self::assertSame(
            'Synthetic Changed Room',
            $this->scalar('SELECT room FROM doctor_schedules WHERE id = :id', ['id' => $scheduleId])
        );
    }

    public function testLegacyAppointmentRoutesAndMedicalRecordPublication(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $this->createSyntheticDoctor('legacy-appointment');
        $doctorId = $this->availableDoctorIdWithoutActiveEncounter();
        $doctor = $this->login($this->doctorEmail($doctorId));
        $linkedPatient = $this->createLinkedSyntheticPatient();
        $patientToken = $linkedPatient['token'];
        $otherPatient = $this->createLinkedSyntheticPatient();
        $otherPatientToken = $otherPatient['token'];
        $otherPatientProfile = $this->request('GET', '/patients/me', null, $otherPatientToken);
        self::assertSame(200, $otherPatientProfile['status']);
        $otherPatientId = (int)$otherPatientProfile['json']['patient']['id'];
        $patient = $this->request('GET', '/patients/me', null, $patientToken);
        self::assertSame(200, $patient['status']);
        $patientId = (int)$patient['json']['patient']['id'];
        $scheduleId = $this->ensureSchedule(
            $doctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $appointmentId = $this->insertFutureAppointment($patientId, $doctorId, $scheduleId);
        self::assertSame(403, $this->request(
            'PATCH',
            '/appointments/' . $appointmentId . '/check-in',
            [],
            $patientToken
        )['status']);

        $legacyCheckInKey = $this->marker . '-legacy-checkin';
        $checkIn = $this->request(
            'PATCH',
            '/appointments/' . $appointmentId . '/check-in',
            [],
            $receptionist,
            $legacyCheckInKey
        );
        self::assertSame(201, $checkIn['status'], json_encode($checkIn['json'], JSON_THROW_ON_ERROR));
        $replay = $this->request(
            'PATCH',
            '/appointments/' . $appointmentId . '/check-in',
            [],
            $receptionist,
            $legacyCheckInKey
        );
        self::assertSame(200, $replay['status']);
        self::assertSame(
            (int)$checkIn['json']['queue_entry']['id'],
            (int)$replay['json']['queue_entry']['id']
        );
        self::assertSame(409, $this->request(
            'PATCH',
            '/appointments/' . $appointmentId . '/check-in',
            [],
            $receptionist,
            $this->marker . '-legacy-checkin-conflict'
        )['status']);

        $entryId = (int)$checkIn['json']['queue_entry']['id'];
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);
        $queueStateBeforeRead = [
            'entry_status' => $this->scalar('SELECT status FROM queue_entries WHERE id = :id', ['id' => $entryId]),
            'check_in_status' => $this->scalar(
                'SELECT status FROM check_ins WHERE id = (SELECT check_in_id FROM queue_entries WHERE id = :id)',
                ['id' => $entryId]
            ),
            'event_count' => (int)$this->scalar(
                'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
                ['id' => $entryId]
            ),
        ];
        $doctorQueue = $this->request(
            'GET',
            '/doctor/queue?date=' . rawurlencode((string)$this->scalar(
                'SELECT service_date FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            )),
            null,
            $doctor
        );
        self::assertSame(200, $doctorQueue['status']);
        self::assertSame(['date', 'queue', 'active_encounter'], array_keys($doctorQueue['json']));
        $appointmentQueueEntry = array_values(array_filter(
            $doctorQueue['json']['queue'],
            static fn(array $entry): bool => (int)$entry['id'] === $entryId
        ))[0] ?? null;
        self::assertNotNull($appointmentQueueEntry);
        self::assertSame('appointment', $appointmentQueueEntry['source']);
        self::assertSame($appointmentId, (int)$appointmentQueueEntry['appointment_id']);
        self::assertArrayHasKey('date_of_birth', $appointmentQueueEntry);
        self::assertArrayNotHasKey('contact_phone', $appointmentQueueEntry);
        self::assertArrayNotHasKey('contact_email', $appointmentQueueEntry);
        self::assertSame($queueStateBeforeRead, [
            'entry_status' => $this->scalar('SELECT status FROM queue_entries WHERE id = :id', ['id' => $entryId]),
            'check_in_status' => $this->scalar(
                'SELECT status FROM check_ins WHERE id = (SELECT check_in_id FROM queue_entries WHERE id = :id)',
                ['id' => $entryId]
            ),
            'event_count' => (int)$this->scalar(
                'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
                ['id' => $entryId]
            ),
        ]);
        $accepted = $this->request(
            'POST',
            '/doctor/queue-entries/' . $entryId . '/accept',
            [],
            $doctor,
            $this->marker . '-legacy-accept'
        );
        self::assertSame(201, $accepted['status'], json_encode($accepted['json'], JSON_THROW_ON_ERROR));
        $queueAfterAccept = $this->request(
            'GET',
            '/doctor/queue?date=' . rawurlencode((string)$this->scalar(
                'SELECT service_date FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            )),
            null,
            $doctor
        );
        self::assertSame(200, $queueAfterAccept['status']);
        self::assertSame((int)$accepted['json']['encounter']['id'], $queueAfterAccept['json']['active_encounter']['id']);
        $record = $this->request(
            'POST',
            '/doctor/medical-records',
            [
                'appointment_id' => $appointmentId,
                'diagnosis' => 'Synthetic legacy appointment diagnosis.',
                'clinical_notes' => 'Synthetic legacy appointment note.',
            ],
            $doctor
        );
        self::assertSame(201, $record['status'], json_encode($record['json'], JSON_THROW_ON_ERROR));
        $recordId = (int)$record['json']['medical_record']['id'];

        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM medical_records WHERE id = :id AND appointment_id = :appointment_id',
            ['id' => $recordId, 'appointment_id' => $appointmentId]
        ));
        $draftUpdate = $this->database->prepare(
            'UPDATE medical_records SET clinical_notes = :clinical_notes WHERE id = :id'
        );
        $draftUpdate->execute([
            'clinical_notes' => 'Updated synthetic draft note.',
            'id' => $recordId,
        ]);
        self::assertSame(
            'Updated synthetic draft note.',
            $this->scalar('SELECT clinical_notes FROM medical_records WHERE id = :id', ['id' => $recordId])
        );
        $this->assertMedicalRecordMutationRejected(
            'UPDATE medical_records SET published_at = NOW() WHERE id = :id',
            ['id' => $recordId]
        );
        self::assertSame(422, $this->request(
            'PATCH',
            '/doctor/medical-records/' . $recordId . '/publish',
            [],
            $doctor
        )['status']);
        $receptionistRecordAppointment = $this->request(
            'GET',
            '/appointments/' . $appointmentId,
            null,
            $receptionist
        );
        self::assertSame(200, $receptionistRecordAppointment['status']);
        self::assertArrayNotHasKey('medical_record', $receptionistRecordAppointment['json']['appointment']);

        $foreignEncounter = $this->insertLegacyActiveEncounterForPatient($otherPatientId);
        $restoreRecord = false;

        try {
            $this->assertSyntheticMedicalRecordOwnership($recordId, $appointmentId, $patientId, $doctorId);
            $this->assertSyntheticEncounterOwnership((int)$foreignEncounter['encounter_id']);
            $originalRecord = $this->database->prepare(
                'SELECT encounter_id, CASE WHEN legacy_imported THEN 1 ELSE 0 END AS legacy_imported
                 FROM medical_records WHERE id = :id'
            );
            $originalRecord->execute(['id' => $recordId]);
            $originalRecord = $originalRecord->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($originalRecord);
            self::assertSame((int)$accepted['json']['encounter']['id'], (int)$originalRecord['encounter_id']);
            self::assertSame(0, (int)$originalRecord['legacy_imported']);

            $restoreRecord = true;
            $changeRecord = $this->database->prepare(
                'UPDATE medical_records
                 SET encounter_id = :encounter_id, legacy_imported = TRUE
                 WHERE id = :record_id'
            );
            $changeRecord->execute([
                'encounter_id' => $foreignEncounter['encounter_id'],
                'record_id' => $recordId,
            ]);
            self::assertSame(1, $changeRecord->rowCount());

            $wrongCompletion = $this->request(
                'PATCH',
                '/appointments/' . $appointmentId . '/complete',
                [],
                $doctor
            );
            self::assertSame(
                422,
                $wrongCompletion['status'],
                json_encode($wrongCompletion['json'], JSON_THROW_ON_ERROR)
            );
            self::assertSame(
                'draft',
                $this->scalar(
                    'SELECT record_status FROM medical_records WHERE id = :id',
                    ['id' => $recordId]
                )
            );
            self::assertSame(
                (int)$foreignEncounter['encounter_id'],
                (int)$this->scalar(
                    'SELECT encounter_id FROM medical_records WHERE id = :id',
                    ['id' => $recordId]
                )
            );

        } finally {
            try {
                if ($restoreRecord) {
                    $this->assertSyntheticMedicalRecordOwnership($recordId, $appointmentId, $patientId, $doctorId);
                    $restore = $this->database->prepare(
                        'UPDATE medical_records SET encounter_id = :encounter_id, legacy_imported = FALSE
                         WHERE id = :id'
                    );
                    $restore->execute(['encounter_id' => $originalRecord['encounter_id'], 'id' => $recordId]);
                    if ($restore->rowCount() !== 1) {
                        throw new RuntimeException('Failed to restore the synthetic medical record.');
                    }
                }
            } finally {
                $this->finishSyntheticLegacyEncounter((int)$foreignEncounter['encounter_id']);
            }
        }
        $completion = $this->request(
            'PATCH',
            '/appointments/' . $appointmentId . '/complete',
            [],
            $doctor
        );
        self::assertSame(
            200,
            $completion['status'],
            json_encode($completion['json'], JSON_THROW_ON_ERROR)
        );
        self::assertSame((int)$originalRecord['encounter_id'], (int)$this->scalar(
            'SELECT encounter_id FROM medical_records WHERE id = :id',
            ['id' => $recordId]
        ));
        self::assertSame(
            'confirmed',
            $this->scalar('SELECT record_status FROM medical_records WHERE id = :id', ['id' => $recordId])
        );
        self::assertFalse((bool)$this->scalar(
            'SELECT is_published FROM medical_records WHERE id = :id',
            ['id' => $recordId]
        ));
        $this->database->beginTransaction();
        try {
            $this->database->exec(
                'CREATE TEMP TABLE v23_publication_fixture (LIKE medical_records INCLUDING DEFAULTS) ON COMMIT DROP'
            );
            $fixture = $this->database->prepare(
                "INSERT INTO v23_publication_fixture
                    (id, appointment_id, doctor_id, record_status, is_published, published_at, legacy_imported)
                 VALUES (:id, :appointment_id, :doctor_id, :record_status, FALSE, '2001-01-01 10:00:00', TRUE)
                 RETURNING id"
            );
            $fixtureIds = [];
            foreach (['confirmed' => -1, 'draft' => -2] as $status => $fixtureId) {
                $fixture->execute([
                    'id' => $fixtureId,
                    'appointment_id' => $appointmentId,
                    'doctor_id' => $doctorId,
                    'record_status' => $status,
                ]);
                $fixtureIds[$status] = (int)$fixture->fetchColumn();
            }
            $this->database->exec(
                'CREATE TRIGGER v23_publication_guard BEFORE INSERT OR UPDATE OR DELETE
                 ON v23_publication_fixture FOR EACH ROW
                 EXECUTE FUNCTION prevent_confirmed_medical_record_overwrite()'
            );
            foreach ($fixtureIds as $status => $fixtureId) {
                foreach ([
                    'UPDATE v23_publication_fixture SET is_published = TRUE WHERE id = :id',
                    'UPDATE v23_publication_fixture SET is_published = TRUE, published_at = NOW() WHERE id = :id',
                ] as $invalidPublish) {
                    $this->database->exec('SAVEPOINT before_invalid_publication');
                    $this->assertMedicalRecordMutationRejected($invalidPublish, ['id' => $fixtureId]);
                    $this->database->exec('ROLLBACK TO SAVEPOINT before_invalid_publication');
                    self::assertSame(
                        '2001-01-01 10:00:00',
                        $this->scalar('SELECT published_at FROM v23_publication_fixture WHERE id = :id', ['id' => $fixtureId])
                    );
                    self::assertFalse((bool)$this->scalar(
                        'SELECT is_published FROM v23_publication_fixture WHERE id = :id',
                        ['id' => $fixtureId]
                    ));
                    self::assertSame(
                        $status,
                        $this->scalar('SELECT record_status FROM v23_publication_fixture WHERE id = :id', ['id' => $fixtureId])
                    );
                }
            }
        } finally {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
        }
        $this->assertMedicalRecordMutationRejected(
            'UPDATE medical_records SET updated_at = updated_at + INTERVAL \'1 second\' WHERE id = :id',
            ['id' => $recordId]
        );
        $this->database->beginTransaction();
        try {
            $fkAppointmentId = $this->insertFutureAppointment($patientId, $doctorId, $scheduleId);
            $confirmedByUser = $this->database->prepare(
                "INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
                 VALUES (:email, :password_hash, 'patient', NOW(), TRUE)
                 RETURNING id"
            );
            $confirmedByUser->execute([
                'email' => $this->marker . '-confirmed-by-restrict@example.test',
                'password_hash' => password_hash('synthetic-fixture', PASSWORD_DEFAULT),
            ]);
            $confirmedByUserId = (int)$confirmedByUser->fetchColumn();
            $referencedRecord = $this->database->prepare(
                "INSERT INTO medical_records (
                    appointment_id, doctor_id, diagnosis, record_status,
                    confirmed_at, confirmed_by, legacy_imported
                 ) VALUES (
                    :appointment_id, :doctor_id, 'Synthetic FK restriction record.',
                    'confirmed', NOW(), :confirmed_by, FALSE
                 )
                 RETURNING id"
            );
            $referencedRecord->execute([
                'appointment_id' => $fkAppointmentId,
                'doctor_id' => $doctorId,
                'confirmed_by' => $confirmedByUserId,
            ]);
            $referencedRecordId = (int)$referencedRecord->fetchColumn();

            $this->database->exec('SAVEPOINT before_confirmed_by_delete');
            $deleteConfirmedBy = $this->database->prepare('DELETE FROM users WHERE id = :id');
            try {
                $deleteConfirmedBy->execute(['id' => $confirmedByUserId]);
                self::fail('A user referenced by a confirmed medical record must not be deleted.');
            } catch (\PDOException $exception) {
                self::assertSame('23503', (string)($exception->errorInfo[0] ?? $exception->getCode()));
                self::assertStringContainsString(
                    'fk_medical_records_confirmed_by',
                    $exception->getMessage()
                );
            }
            $this->database->exec('ROLLBACK TO SAVEPOINT before_confirmed_by_delete');
            self::assertSame(
                $confirmedByUserId,
                (int)$this->scalar(
                    'SELECT confirmed_by FROM medical_records WHERE id = :id',
                    ['id' => $referencedRecordId]
                )
            );
            self::assertSame(
                1,
                (int)$this->scalar('SELECT count(*) FROM users WHERE id = :id', ['id' => $confirmedByUserId])
            );
        } finally {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
        }
        $this->assertMedicalRecordMutationRejected(
            "INSERT INTO medical_records (
                encounter_id, doctor_id, diagnosis, record_status, is_published, legacy_imported
             ) VALUES (
                :encounter_id, :doctor_id, 'Unconfirmed publication attempt.', 'draft', TRUE, FALSE
             )",
            [
                'encounter_id' => (int)$originalRecord['encounter_id'],
                'doctor_id' => $doctorId,
            ]
        );
        $this->assertMedicalRecordMutationRejected(
            "INSERT INTO medical_records (
                encounter_id, doctor_id, diagnosis, record_status,
                is_published, published_at, legacy_imported
             ) VALUES (
                :encounter_id, :doctor_id, 'Draft with invalid publication timestamp.',
                'draft', FALSE, NOW(), FALSE
             )",
            [
                'encounter_id' => (int)$originalRecord['encounter_id'],
                'doctor_id' => $doctorId,
            ]
        );
        $this->assertMedicalRecordMutationRejected(
            'UPDATE medical_records SET published_at = NOW() WHERE id = :id',
            ['id' => $recordId]
        );
        self::assertSame(403, $this->request(
            'GET',
            '/medical-records/' . $recordId,
            null,
            $patientToken
        )['status']);
        $firstPublish = $this->request(
            'PATCH',
            '/doctor/medical-records/' . $recordId . '/publish',
            [],
            $doctor
        );
        self::assertSame(200, $firstPublish['status']);
        $publishedAt = $this->scalar(
            'SELECT published_at FROM medical_records WHERE id = :id',
            ['id' => $recordId]
        );
        self::assertNotNull($publishedAt);
        $firstPublishAuditCount = (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'publish_medical_record' AND entity_id = :id",
            ['id' => $recordId]
        );
        self::assertGreaterThan(0, $firstPublishAuditCount);
        $repeatPublish = $this->request(
            'PATCH',
            '/doctor/medical-records/' . $recordId . '/publish',
            [],
            $doctor
        );
        self::assertSame(
            200,
            $repeatPublish['status'],
            json_encode($repeatPublish['json'], JSON_THROW_ON_ERROR)
        );
        self::assertSame(
            $publishedAt,
            $this->scalar('SELECT published_at FROM medical_records WHERE id = :id', ['id' => $recordId])
        );
        self::assertSame($firstPublishAuditCount + 1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'publish_medical_record' AND entity_id = :id",
            ['id' => $recordId]
        ));
        foreach ([
            'UPDATE medical_records SET id = id + 1 WHERE id = :id',
            "UPDATE medical_records SET clinical_notes = 'Changed after confirmation.' WHERE id = :id",
            "UPDATE medical_records SET diagnosis = 'Changed after confirmation.' WHERE id = :id",
            "UPDATE medical_records SET treatment_plan = 'Changed after confirmation.' WHERE id = :id",
            "UPDATE medical_records SET blood_pressure = '120/80' WHERE id = :id",
            'UPDATE medical_records SET heart_rate = 100 WHERE id = :id',
            'UPDATE medical_records SET spo2 = 99 WHERE id = :id',
            'UPDATE medical_records SET weight_at_visit = 70 WHERE id = :id',
            "UPDATE medical_records SET advice_note = 'Changed after confirmation.' WHERE id = :id",
            "UPDATE medical_records SET follow_up_note = 'Changed after confirmation.' WHERE id = :id",
            'UPDATE medical_records SET appointment_id = NULL WHERE id = :id',
            'UPDATE medical_records SET encounter_id = NULL WHERE id = :id',
            'UPDATE medical_records SET doctor_id = doctor_id + 1 WHERE id = :id',
            "UPDATE medical_records SET record_status = 'draft' WHERE id = :id",
            'UPDATE medical_records SET confirmed_at = confirmed_at + INTERVAL \'1 second\' WHERE id = :id',
            'UPDATE medical_records SET confirmed_by = COALESCE(confirmed_by, 0) + 1 WHERE id = :id',
            'UPDATE medical_records SET legacy_imported = NOT legacy_imported WHERE id = :id',
            'UPDATE medical_records SET created_at = created_at + INTERVAL \'1 second\' WHERE id = :id',
            'UPDATE medical_records SET updated_at = updated_at + INTERVAL \'1 second\' WHERE id = :id',
            'UPDATE medical_records SET is_published = FALSE WHERE id = :id',
            'UPDATE medical_records SET published_at = published_at + INTERVAL \'1 second\' WHERE id = :id',
            'DELETE FROM medical_records WHERE id = :id',
        ] as $mutation) {
            $this->assertMedicalRecordMutationRejected($mutation, ['id' => $recordId]);
        }
        self::assertSame(200, $this->request(
            'GET',
            '/medical-records/' . $recordId,
            null,
            $patientToken
        )['status']);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queued_jobs
             WHERE job_type = 'email_result_ready'
               AND payload->'appointment'->>'id' = :appointment_id
               AND status = 'queued'",
            ['appointment_id' => (string)$appointmentId]
        ));
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM notifications WHERE dedupe_key = :dedupe_key',
            ['dedupe_key' => 'medical-record:result-ready:' . $recordId]
        ));
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM queued_jobs
             WHERE job_type = 'email_result_ready'
               AND jsonb_exists(payload->'appointment', 'diagnosis')
               AND payload->'appointment'->>'id' = :appointment_id",
            ['appointment_id' => (string)$appointmentId]
        ));
        self::assertSame(403, $this->request(
            'GET',
            '/medical-records/' . $recordId,
            null,
            $otherPatientToken
        )['status']);
    }

    public function testConfirmedByForeignKeyReplacementChecksStructureAndIsIdempotent(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 4) . '/database/migrations/schema_v23_reception_operations.sql'
        );
        self::assertIsString($source);
        self::assertSame(
            1,
            preg_match('/DO \$\$\s+DECLARE\s+confirmed_by_attnum SMALLINT;.*?END\s+\$\$;/s', $source, $matches)
        );
        $block = $matches[0];
        $cases = [
            'fresh' => [false, null, true],
            'old' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL', true],
            'already_restrict' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE RESTRICT', true],
            'wrong_target' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(other_id) ON DELETE SET NULL', false],
            'wrong_action' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE CASCADE', false],
            'composite' => [true, 'FOREIGN KEY (confirmed_by, extra) REFERENCES users(id, other_id) ON DELETE SET NULL', false],
            'composite_second' => [true, 'FOREIGN KEY (extra, confirmed_by) REFERENCES users(id, other_id) ON DELETE SET NULL', false],
            'unknown_name' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL', false],
            'wrong_new_target' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(other_id) ON DELETE RESTRICT', false],
            'duplicate' => [true, 'FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE SET NULL', false],
            'missing' => [true, null, false],
        ];
        foreach ($cases as $name => [$hasColumn, $definition, $succeeds]) {
            $this->database->beginTransaction();
            try {
                $this->database->exec(
                    'CREATE TEMP TABLE users (id BIGINT PRIMARY KEY, other_id BIGINT UNIQUE,
                     UNIQUE (id, other_id)) ON COMMIT DROP'
                );
                $column = $hasColumn ? 'confirmed_by BIGINT, ' : '';
                $this->database->exec(
                    'CREATE TEMP TABLE medical_records (' . $column . 'extra BIGINT) ON COMMIT DROP'
                );
                $this->database->exec('SET LOCAL search_path = pg_temp, pg_catalog');
                if ($definition !== null) {
                    $constraint = match ($name) {
                        'already_restrict', 'wrong_new_target' => 'fk_medical_records_confirmed_by',
                        'unknown_name' => 'unexpected_confirmed_by_fk',
                        default => 'medical_records_confirmed_by_fkey',
                    };
                    $this->database->exec(
                        'ALTER TABLE medical_records ADD CONSTRAINT ' . $constraint . ' ' . $definition
                    );
                    if ($name === 'duplicate') {
                        $this->database->exec(
                            'ALTER TABLE medical_records ADD CONSTRAINT fk_medical_records_confirmed_by
                             FOREIGN KEY (confirmed_by) REFERENCES users(id) ON DELETE RESTRICT'
                        );
                    }
                }

                $originalRestrictOid = $name === 'already_restrict'
                    ? (int)$this->scalar(
                        "SELECT oid FROM pg_constraint WHERE conrelid = 'medical_records'::regclass
                         AND conname = 'fk_medical_records_confirmed_by'"
                    )
                    : null;
                $this->database->exec('SAVEPOINT before_fk_replacement');
                try {
                    $this->database->exec($block);
                    if (!$succeeds) {
                        self::fail('Unexpected FK structure must be rejected: ' . $name);
                    }
                } catch (\PDOException $exception) {
                    if ($succeeds) {
                        throw $exception;
                    }
                    self::assertSame('P0001', (string)($exception->errorInfo[0] ?? $exception->getCode()), $name);
                    $this->database->exec('ROLLBACK TO SAVEPOINT before_fk_replacement');
                    self::assertSame(
                        $definition === null ? 0 : ($name === 'duplicate' ? 2 : 1),
                        (int)$this->scalar(
                            "SELECT count(*) FROM pg_constraint
                             WHERE conrelid = 'medical_records'::regclass AND contype = 'f'"
                        ),
                        $name
                    );
                    continue;
                }

                $restrictOid = (int)$this->scalar(
                    "SELECT oid FROM pg_constraint WHERE conrelid = 'medical_records'::regclass
                     AND conname = 'fk_medical_records_confirmed_by'"
                );
                self::assertGreaterThan(0, $restrictOid, $name);
                if ($originalRestrictOid !== null) {
                    self::assertSame($originalRestrictOid, $restrictOid, $name);
                }
                $this->database->exec($block);
                self::assertSame($restrictOid, (int)$this->scalar(
                    "SELECT oid FROM pg_constraint WHERE conrelid = 'medical_records'::regclass
                     AND conname = 'fk_medical_records_confirmed_by'"
                ), $name);
                self::assertSame(1, (int)$this->scalar(
                    "SELECT count(*) FROM pg_constraint c
                     WHERE c.conrelid = 'medical_records'::regclass AND c.contype = 'f'
                       AND c.conname = 'fk_medical_records_confirmed_by'
                       AND c.confrelid = 'users'::regclass AND c.confdeltype = 'r'
                       AND c.conkey = ARRAY[(SELECT attnum FROM pg_attribute
                           WHERE attrelid = 'medical_records'::regclass AND attname = 'confirmed_by')]
                       AND c.confkey = ARRAY[(SELECT attnum FROM pg_attribute
                           WHERE attrelid = 'users'::regclass AND attname = 'id')]"
                ), $name);
                self::assertSame(1, (int)$this->scalar(
                    "SELECT count(*) FROM pg_constraint
                     WHERE conrelid = 'medical_records'::regclass AND contype = 'f'"
                ), $name);
            } finally {
                if ($this->database->inTransaction()) {
                    $this->database->rollBack();
                }
            }
        }
    }

    private function assertMedicalRecordMutationRejected(string $sql, array $parameters): void
    {
        $statement = $this->database->prepare($sql);

        try {
            $statement->execute($parameters);
            self::fail('The medical-record mutation must be rejected with SQLSTATE 42501.');
        } catch (\PDOException $exception) {
            self::assertSame('42501', (string)($exception->errorInfo[0] ?? $exception->getCode()));
        }
    }

    public function testDoctorQueueOwnershipConcurrentAcceptAndEncounterCompletion(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $this->createSyntheticDoctor('queue-owner-assigned');
        $this->createSyntheticDoctor('queue-owner-other');
        $this->createSyntheticDoctor('queue-owner-dispatch');
        $assignedDoctorId = $this->availableDoctorIdWithoutActiveEncounter();
        $otherDoctorId = $this->anotherDoctorId($assignedDoctorId);
        $dispatchDoctorId = $this->availableDoctorIdWithoutCalledEntries($assignedDoctorId);
        $doctorThree = $this->login($this->doctorEmail($assignedDoctorId));
        $doctorOne = $this->login($this->doctorEmail($otherDoctorId));
        $linkedPatient = $this->createLinkedSyntheticPatient();
        $patientToken = $linkedPatient['token'];
        $patientProfile = $this->request('GET', '/patients/me', null, $patientToken);
        self::assertSame(200, $patientProfile['status']);
        $patientId = (int)$patientProfile['json']['patient']['id'];
        $walkIn = $this->request(
            'POST',
            '/admin/operations/walk-ins',
            ['patient_id' => $patientId, 'doctor_id' => $assignedDoctorId],
            $receptionist,
            $this->marker . '-encounter-walkin'
        );
        self::assertSame(201, $walkIn['status'], json_encode($walkIn['json'], JSON_THROW_ON_ERROR));
        $entryId = (int)$walkIn['json']['queue_entry']['id'];
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        )['status']);

        $notCalledPatientId = $this->insertSyntheticWalkInPatient('Not Called Encounter');
        $waiting = $this->request(
            'POST',
            '/admin/operations/walk-ins',
            ['patient_id' => $notCalledPatientId, 'doctor_id' => $dispatchDoctorId],
            $receptionist,
            $this->marker . '-not-called'
        );
        self::assertSame(201, $waiting['status']);
        self::assertSame(409, $this->request(
            'POST',
            '/doctor/queue-entries/' . (int)$waiting['json']['queue_entry']['id'] . '/accept',
            [],
            $this->login($this->doctorEmail($dispatchDoctorId)),
            $this->marker . '-not-called-accept'
        )['status']);
        $doctorFour = $this->login($this->doctorEmail($dispatchDoctorId));
        $waitingEntryId = (int)$waiting['json']['queue_entry']['id'];
        self::assertSame(409, $this->request(
            'POST',
            '/doctor/queue/dispatch',
            ['date' => $this->today()],
            $doctorFour,
            $this->marker . '-dispatch-waiting-only'
        )['status']);
        self::assertSame('waiting', $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $waitingEntryId]
        ));
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $waitingEntryId . '/call',
            [],
            $receptionist
        )['status']);
        $dispatchWithoutKey = $this->request(
            'POST',
            '/doctor/queue/dispatch',
            ['date' => $this->today()],
            $doctorFour
        );
        self::assertSame(422, $dispatchWithoutKey['status'], json_encode($dispatchWithoutKey['json'], JSON_THROW_ON_ERROR));
        $dispatchKey = $this->marker . '-dispatch';
        $dispatchBody = ['date' => $this->today()];
        $dispatched = $this->request(
            'POST',
            '/doctor/queue/dispatch',
            $dispatchBody,
            $doctorFour,
            $dispatchKey
        );
        self::assertSame(200, $dispatched['status']);
        $dispatchEncounterId = (int)$dispatched['json']['encounter']['id'];
        $dispatchReplay = $this->request(
            'POST',
            '/doctor/queue/dispatch',
            $dispatchBody,
            $doctorFour,
            $dispatchKey
        );
        self::assertSame(200, $dispatchReplay['status']);
        self::assertSame($dispatchEncounterId, (int)$dispatchReplay['json']['encounter']['id']);
        self::assertSame(409, $this->request(
            'POST',
            '/doctor/queue/dispatch',
            ['date' => (new DateTimeImmutable('yesterday', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d')],
            $doctorFour,
            $dispatchKey
        )['status']);
        self::assertSame(200, $this->request(
            'PATCH',
            '/doctor/encounters/' . $dispatchEncounterId . '/abandon',
            ['reason' => 'Synthetic dispatch idempotency test cleanup.'],
            $doctorFour
        )['status']);


        $dispatchCheckInId = (int)$this->scalar(
            'SELECT check_in_id FROM encounters WHERE id = :id',
            ['id' => $dispatchEncounterId]
        );

        self::assertSame('abandoned', $this->scalar(
            'SELECT status FROM encounters WHERE id = :id',
            ['id' => $dispatchEncounterId]
        ));

        self::assertSame('closed', $this->scalar(
            'SELECT status FROM check_ins WHERE id = :id',
            ['id' => $dispatchCheckInId]
        ));

        self::assertSame(
            'Synthetic dispatch idempotency test cleanup.',
            $this->scalar(
                'SELECT close_reason FROM check_ins WHERE id = :id',
                ['id' => $dispatchCheckInId]
            )
        );

        $this->registerRaceEncounterCleanup($entryId, $assignedDoctorId, $doctorThree);
        $responses = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $entryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorThree, 'Idempotency-Key' => $this->marker . '-accept-a'],
                'json' => [],
            ],
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $entryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorThree, 'Idempotency-Key' => $this->marker . '-accept-b'],
                'json' => [],
            ],
        ]);
        self::assertSame([201, 409], array_column($responses, 'status'));
        $success = array_values(array_filter($responses, static fn(array $response): bool => $response['status'] === 201))[0];
        $encounterId = (int)$success['json']['encounter']['id'];
        self::assertSame($entryId, (int)$success['json']['encounter']['queue_entry_id']);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM encounters WHERE doctor_id = :doctor_id AND status = 'in_progress'",
            ['doctor_id' => $assignedDoctorId]
        ));
        self::assertSame(404, $this->request('GET', '/doctor/encounters/' . $encounterId, null, $doctorOne)['status']);

        $this->rememberSyntheticDoctorStatus($assignedDoctorId);
        $this->assertSyntheticDoctorOwnership($assignedDoctorId);
        try {
            $this->database->prepare(
                "UPDATE doctors SET employment_status = 'inactive' WHERE id = :id"
            )->execute(['id' => $assignedDoctorId]);
            self::assertSame(404, $this->request(
                'POST',
                '/doctor/medical-records',
                ['encounter_id' => $encounterId, 'diagnosis' => 'Must not be created by inactive doctor.'],
                $doctorThree
            )['status']);
        } finally {
            $this->assertSyntheticDoctorOwnership($assignedDoctorId);
            $this->database->prepare(
                "UPDATE doctors SET employment_status = 'active' WHERE id = :id"
            )->execute(['id' => $assignedDoctorId]);
        }
        $record = $this->request(
            'POST',
            '/doctor/medical-records',
            ['encounter_id' => $encounterId, 'diagnosis' => 'Synthetic diagnosis for API test.', 'clinical_notes' => 'Synthetic note only.'],
            $doctorThree
        );
        self::assertSame(201, $record['status'], json_encode($record['json'], JSON_THROW_ON_ERROR));
        $recordId = (int)$record['json']['medical_record']['id'];
        self::assertSame(403, $this->request('GET', '/medical-records/' . $recordId, null, $receptionist)['status']);
        self::assertSame(404, $this->request(
            'PATCH',
            '/doctor/encounters/' . $encounterId . '/complete',
            [],
            $doctorOne
        )['status']);
        $completed = $this->request(
            'PATCH',
            '/doctor/encounters/' . $encounterId . '/complete',
            [],
            $doctorThree
        );
        self::assertSame(200, $completed['status'], json_encode($completed['json'], JSON_THROW_ON_ERROR));
        self::assertSame('completed', $this->scalar('SELECT status FROM encounters WHERE id = :id', ['id' => $encounterId]));
        self::assertSame('confirmed', $this->scalar('SELECT record_status FROM medical_records WHERE id = :id', ['id' => $recordId]));

        $encounterCheckInId = (int)$this->scalar(
            'SELECT check_in_id FROM encounters WHERE id = :id',
            ['id' => $encounterId]
        );

        self::assertSame('closed', $this->scalar(
            'SELECT status FROM check_ins WHERE id = :id',
            ['id' => $encounterCheckInId]
        ));

        self::assertSame('encounter_completed', $this->scalar(
            'SELECT close_reason FROM check_ins WHERE id = :id',
            ['id' => $encounterCheckInId]
        ));

        $this->assertSyntheticDoctorOwnership($assignedDoctorId);
        try {
            $this->database->prepare(
                "UPDATE doctors SET employment_status = 'inactive' WHERE id = :id"
            )->execute(['id' => $assignedDoctorId]);
            self::assertSame(404, $this->request(
                'PATCH',
                '/doctor/medical-records/' . $recordId . '/publish',
                [],
                $doctorThree
            )['status']);
            self::assertFalse((bool)$this->scalar(
                'SELECT is_published FROM medical_records WHERE id = :id',
                ['id' => $recordId]
            ));
        } finally {
            $this->assertSyntheticDoctorOwnership($assignedDoctorId);
            $this->database->prepare(
                "UPDATE doctors SET employment_status = 'active' WHERE id = :id"
            )->execute(['id' => $assignedDoctorId]);
        }
        $published = $this->request(
            'PATCH',
            '/doctor/medical-records/' . $recordId . '/publish',
            [],
            $doctorThree
        );
        self::assertSame(200, $published['status']);
        $ownHistory = $this->request('GET', '/patients/me/encounters', null, $patientToken);
        self::assertSame(200, $ownHistory['status']);
        self::assertContains(
            $encounterId,
            array_column($ownHistory['json']['encounters'], 'encounter_id')
        );
        self::assertContains(
            'Synthetic diagnosis for API test.',
            array_column(
                array_filter(array_column($ownHistory['json']['encounters'], 'medical_record')),
                'diagnosis'
            )
        );
        $otherPatientHistory = $this->request(
            'GET',
            '/patients/me/encounters',
            null,
            $this->createLinkedSyntheticPatient()['token']
        );
        self::assertNotContains(
            $encounterId,
            array_column($otherPatientHistory['json']['encounters'], 'encounter_id')
        );
        self::assertGreaterThan(0, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs WHERE action = 'complete_encounter' AND entity_id = :id",
            ['id' => $encounterId]
        ));

        $admin = $this->loginSyntheticStaff('admin');
        $adminUserId = $this->syntheticStaffUserId('admin');
        $this->assertSyntheticPatientOwnership($patientId);
        $this->database->prepare(
            'UPDATE admin_clinical_record_grants
             SET revoked_at = NOW()
             WHERE admin_user_id = :admin_user_id AND patient_id = :patient_id AND revoked_at IS NULL'
        )->execute(['admin_user_id' => $adminUserId, 'patient_id' => $patientId]);
        self::assertSame(403, $this->request(
            'GET',
            '/medical-records/' . $recordId,
            null,
            $admin
        )['status']);
        $grant = $this->database->prepare(
            "INSERT INTO admin_clinical_record_grants
                (admin_user_id, patient_id, granted_by, reason)
             SELECT admin_user.id, :patient_id, admin_user.id, 'Synthetic scoped clinical access test.'
             FROM users admin_user WHERE admin_user.id = :admin_user_id
             ON CONFLICT (admin_user_id, patient_id) WHERE revoked_at IS NULL
             DO UPDATE SET reason = EXCLUDED.reason
             RETURNING id"
        );
        $this->assertSyntheticPatientOwnership($patientId);
        $grant->execute(['patient_id' => $patientId, 'admin_user_id' => $adminUserId]);
        self::assertNotFalse($grant->fetchColumn());
        self::assertSame(200, $this->request(
            'GET',
            '/medical-records/' . $recordId,
            null,
            $admin
        )['status']);

        $outsidePatientId = $this->insertSyntheticWalkInPatient('Admin Grant Out Of Scope');
        $outsideDoctor = $this->createSyntheticDoctor('admin-grant-outside');
        $outsideDoctorId = (int)$outsideDoctor['id'];
        $outsideScheduleId = $this->ensureSchedule(
            $outsideDoctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $outsideAppointmentId = $this->insertConfirmedAppointment(
            $outsidePatientId,
            $outsideDoctorId,
            $outsideScheduleId
        );
        $outsideRecord = $this->database->prepare(
            "INSERT INTO medical_records (
                appointment_id, doctor_id, clinical_notes, diagnosis, record_status, legacy_imported
             ) VALUES (
                :appointment_id, :doctor_id, 'Synthetic out-of-scope note.', 'Synthetic out-of-scope diagnosis.',
                'draft', FALSE
             ) RETURNING id"
        );
        $outsideRecord->execute([
            'appointment_id' => $outsideAppointmentId,
            'doctor_id' => $outsideDoctorId,
        ]);
        $outsideRecordId = (int)$outsideRecord->fetchColumn();
        self::assertSame(403, $this->request(
            'GET',
            '/medical-records/' . $outsideRecordId,
            null,
            $admin
        )['status']);
        self::assertSame(403, $this->request(
            'GET',
            '/medical-records/' . $recordId,
            null,
            $receptionist
        )['status']);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'view_medical_record' AND entity_id = :id
               AND metadata->>'result' = 'denied'",
            ['id' => $outsideRecordId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'view_medical_record' AND entity_id = :id
               AND metadata->>'result' = 'allowed'",
            ['id' => $recordId]
        ));
    }

    public function testDoctorQueueAcceptConcurrencyLegacyDispatchAndInactiveAuthorization(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $this->createSyntheticDoctor('queue-concurrency-primary');
        $this->createSyntheticDoctor('queue-concurrency-other');
        $doctorId = $this->availableDoctorIdWithoutActiveEncounter();
        $otherDoctorId = $this->anotherDoctorId($doctorId);
        $doctorToken = $this->login($this->doctorEmail($doctorId));
        $otherDoctorToken = $this->login($this->doctorEmail($otherDoctorId));
        $this->ensureSchedule(
            $doctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );

        $createCalledWalkIn = function (string $suffix) use ($receptionist, $doctorId): int {
            $patientId = $this->insertSyntheticWalkInPatient($suffix);
            $walkIn = $this->request(
                'POST',
                '/admin/operations/walk-ins',
                ['patient_id' => $patientId, 'doctor_id' => $doctorId],
                $receptionist,
                $this->marker . '-' . $suffix . '-walkin'
            );
            self::assertSame(201, $walkIn['status'], json_encode($walkIn['json'], JSON_THROW_ON_ERROR));
            $entryId = (int)$walkIn['json']['queue_entry']['id'];
            self::assertSame(200, $this->request(
                'PATCH',
                '/admin/operations/queue-entries/' . $entryId . '/call',
                [],
                $receptionist
            )['status']);

            return $entryId;
        };

        $firstEntryId = $createCalledWalkIn('accept-concurrency-one');
        $secondEntryId = $createCalledWalkIn('accept-concurrency-two');
        $eventsBeforeQueueRead = (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id IN (:first_id, :second_id)',
            ['first_id' => $firstEntryId, 'second_id' => $secondEntryId]
        );
        $queueRead = $this->request('GET', '/doctor/queue?date=' . $this->today(), null, $doctorToken);
        self::assertSame(200, $queueRead['status']);
        self::assertSame(['date', 'queue', 'active_encounter'], array_keys($queueRead['json']));
        self::assertNull($queueRead['json']['active_encounter']);
        $firstDto = array_values(array_filter(
            $queueRead['json']['queue'],
            static fn(array $entry): bool => (int)$entry['id'] === $firstEntryId
        ))[0] ?? null;
        self::assertNotNull($firstDto);
        self::assertSame('walk_in', $firstDto['source']);
        self::assertNull($firstDto['appointment_id']);
        self::assertArrayHasKey('date_of_birth', $firstDto);
        self::assertArrayNotHasKey('contact_phone', $firstDto);
        self::assertArrayNotHasKey('contact_email', $firstDto);
        self::assertArrayNotHasKey('diagnosis', $firstDto);
        self::assertSame($eventsBeforeQueueRead, (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id IN (:first_id, :second_id)',
            ['first_id' => $firstEntryId, 'second_id' => $secondEntryId]
        ));

        $eventsBeforeWrongDoctor = (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
            ['id' => $firstEntryId]
        );
        $wrongDoctor = $this->request(
            'POST',
            '/doctor/queue-entries/' . $firstEntryId . '/accept',
            [],
            $otherDoctorToken,
            $this->marker . '-wrong-doctor-accept'
        );
        self::assertSame(403, $wrongDoctor['status']);
        self::assertSame(422, $this->request(
            'POST',
            '/doctor/queue-entries/' . $firstEntryId . '/accept',
            [],
            $doctorToken
        )['status']);
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM clinic_operation_idempotency
             WHERE operation = 'accept_encounter' AND idempotency_key = :key",
            ['key' => $this->marker . '-wrong-doctor-accept']
        ));
        self::assertSame('called', $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $firstEntryId]
        ));
        self::assertSame($eventsBeforeWrongDoctor, (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
            ['id' => $firstEntryId]
        ));

        $this->registerRaceEncounterCleanup($firstEntryId, $doctorId, $doctorToken);
        $this->registerRaceEncounterCleanup($secondEntryId, $doctorId, $doctorToken);
        $responses = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $firstEntryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $this->marker . '-same-doctor-a'],
                'json' => [],
            ],
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $secondEntryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $this->marker . '-same-doctor-b'],
                'json' => [],
            ],
        ]);
        self::assertSame([201, 409], array_column($responses, 'status'));
        $activeEncounter = $this->database->query(
            "SELECT id, queue_entry_id FROM encounters
             WHERE doctor_id = {$doctorId} AND status = 'in_progress'"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertNotFalse($activeEncounter);
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM encounters WHERE doctor_id = :doctor_id AND status = 'in_progress'",
            ['doctor_id' => $doctorId]
        ));
        $acceptedEntryId = (int)$activeEncounter['queue_entry_id'];
        $rejectedEntryId = $acceptedEntryId === $firstEntryId ? $secondEntryId : $firstEntryId;
        self::assertSame('accepted', $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $acceptedEntryId]
        ));
        self::assertSame('called', $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $rejectedEntryId]
        ));
        self::assertSame(2, (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
            ['id' => $rejectedEntryId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events
             WHERE queue_entry_id = :id AND event_type = 'accepted'",
            ['id' => $acceptedEntryId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'accept_queue_entry' AND entity_id = :id",
            ['id' => (int)$activeEncounter['id']]
        ));
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $rejectedEntryId . '/skip',
            ['reason' => 'Synthetic losing accept was returned to Front Desk.'],
            $receptionist,
            $this->marker . '-same-doctor-loser-skip'
        )['status']);

        $successfulKey = (string)$this->scalar(
            "SELECT idempotency_key FROM clinic_operation_idempotency
             WHERE actor_user_id = (SELECT user_id FROM doctors WHERE id = :doctor_id)
               AND operation = 'accept_encounter' AND resource_id = :encounter_id",
            ['doctor_id' => $doctorId, 'encounter_id' => (int)$activeEncounter['id']]
        );
        $replay = $this->request(
            'POST',
            '/doctor/queue-entries/' . $acceptedEntryId . '/accept',
            [],
            $doctorToken,
            $successfulKey
        );
        self::assertSame(200, $replay['status']);
        self::assertSame((int)$activeEncounter['id'], (int)$replay['json']['encounter']['id']);
        self::assertSame(409, $this->request(
            'POST',
            '/doctor/queue-entries/' . $rejectedEntryId . '/accept',
            [],
            $doctorToken,
            $successfulKey
        )['status']);
        $sameKeyReplays = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $acceptedEntryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $successfulKey],
                'json' => [],
            ],
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $acceptedEntryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $successfulKey],
                'json' => [],
            ],
        ]);
        self::assertSame([200, 200], array_column($sameKeyReplays, 'status'));
        self::assertSame(
            [(int)$activeEncounter['id'], (int)$activeEncounter['id']],
            array_map(
                static fn(array $response): int => (int)$response['json']['encounter']['id'],
                $sameKeyReplays
            )
        );
        $summary = $this->request('GET', '/doctor/queue?date=' . $this->today(), null, $doctorToken);
        self::assertSame((int)$activeEncounter['id'], $summary['json']['active_encounter']['id']);
        self::assertSame(
            ['id', 'queue_entry_id', 'status'],
            array_keys($summary['json']['active_encounter'])
        );

        self::assertSame(200, $this->request(
            'PATCH',
            '/doctor/encounters/' . (int)$activeEncounter['id'] . '/abandon',
            ['reason' => 'Synthetic concurrent accept cleanup.'],
            $doctorToken
        )['status']);

        $frontDeskRaceEntryId = $createCalledWalkIn('frontdesk-accept-race');
        $this->registerRaceEncounterCleanup($frontDeskRaceEntryId, $doctorId, $doctorToken);
        $frontDeskRace = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $frontDeskRaceEntryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $this->marker . '-frontdesk-accept'],
                'json' => [],
            ],
            [
                'method' => 'PATCH',
                'uri' => '/admin/operations/queue-entries/' . $frontDeskRaceEntryId . '/withdraw',
                'headers' => [
                    'Authorization' => 'Bearer ' . $receptionist,
                    'Idempotency-Key' => $this->marker . '-frontdesk-skip',
                ],
                'json' => ['reason' => 'Synthetic concurrent Front Desk withdrawal.'],
            ],
        ]);
        self::assertTrue(in_array(array_column($frontDeskRace, 'status'), [[200, 409], [201, 409]], true));
        $frontDeskFinalStatus = (string)$this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $frontDeskRaceEntryId]
        );
        self::assertContains($frontDeskFinalStatus, ['accepted', 'withdrawn']);
        self::assertSame(3, (int)$this->scalar(
            'SELECT count(*) FROM queue_entry_events WHERE queue_entry_id = :id',
            ['id' => $frontDeskRaceEntryId]
        ));
        if ($frontDeskFinalStatus === 'accepted') {
            $frontDeskEncounterId = (int)$this->scalar(
                'SELECT id FROM encounters WHERE queue_entry_id = :id',
                ['id' => $frontDeskRaceEntryId]
            );
            self::assertSame(200, $this->request(
                'PATCH',
                '/doctor/encounters/' . $frontDeskEncounterId . '/abandon',
                ['reason' => 'Synthetic Front Desk race cleanup.'],
                $doctorToken
            )['status']);
        }

        $dispatchDoctorId = $this->availableDoctorIdWithoutCalledEntries($doctorId);
        $dispatchDoctorToken = $this->login($this->doctorEmail($dispatchDoctorId));
        $this->ensureSchedule(
            $dispatchDoctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $dispatchPatientId = $this->insertSyntheticWalkInPatient('dispatch-explicit-race');
        $dispatchWalkIn = $this->request(
            'POST',
            '/admin/operations/walk-ins',
            [
                'patient_id' => $dispatchPatientId,
                'doctor_id' => $dispatchDoctorId,
            ],
            $receptionist,
            $this->marker . '-dispatch-explicit-race-walkin'
        );
        self::assertSame(201, $dispatchWalkIn['status']);
        $dispatchRaceEntryId = (int)$dispatchWalkIn['json']['queue_entry']['id'];
        self::assertSame(200, $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $dispatchRaceEntryId . '/call',
            [],
            $receptionist
        )['status']);
        self::assertSame($dispatchRaceEntryId, (int)$this->scalar(
            "SELECT id FROM queue_entries
             WHERE doctor_id = :doctor_id AND service_date = :service_date AND status = 'called'
             ORDER BY called_at ASC NULLS LAST, queue_number ASC, id ASC LIMIT 1",
            ['doctor_id' => $dispatchDoctorId, 'service_date' => $this->today()]
        ));
        $this->registerRaceEncounterCleanup($dispatchRaceEntryId, $dispatchDoctorId, $dispatchDoctorToken);
        $dispatchRace = $this->concurrent([
            [
                'method' => 'POST',
                'uri' => '/doctor/queue-entries/' . $dispatchRaceEntryId . '/accept',
                'headers' => ['Authorization' => 'Bearer ' . $dispatchDoctorToken, 'Idempotency-Key' => $this->marker . '-explicit-race'],
                'json' => [],
            ],
            [
                'method' => 'POST',
                'uri' => '/doctor/queue/dispatch',
                'headers' => ['Authorization' => 'Bearer ' . $dispatchDoctorToken, 'Idempotency-Key' => $this->marker . '-dispatch-race'],
                'json' => ['date' => $this->today()],
            ],
        ]);
        $dispatchRaceStatuses = array_column($dispatchRace, 'status');
        self::assertTrue(
            in_array($dispatchRaceStatuses, [[200, 409], [201, 409]], true),
            json_encode($dispatchRaceStatuses, JSON_THROW_ON_ERROR)
        );
        self::assertSame(1, (int)$this->scalar(
            'SELECT count(*) FROM encounters WHERE queue_entry_id = :id',
            ['id' => $dispatchRaceEntryId]
        ));
        $dispatchRaceEncounterId = (int)$this->scalar(
            'SELECT id FROM encounters WHERE queue_entry_id = :id',
            ['id' => $dispatchRaceEntryId]
        );
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events
             WHERE queue_entry_id = :id AND event_type = 'accepted'",
            ['id' => $dispatchRaceEntryId]
        ));
        self::assertSame(200, $this->request(
            'PATCH',
            '/doctor/encounters/' . $dispatchRaceEncounterId . '/abandon',
            ['reason' => 'Synthetic dispatch race cleanup.'],
            $dispatchDoctorToken
        )['status']);

        $legacyNullKey = $this->marker . '-legacy-null-resource';
        $actorId = (int)$this->scalar(
            'SELECT user_id FROM doctors WHERE id = :id',
            ['id' => $dispatchDoctorId]
        );
        $legacyHash = str_repeat('a', 64);
        $this->database->prepare(
            "INSERT INTO clinic_operation_idempotency
                (actor_user_id, operation, idempotency_key, request_hash)
             VALUES (:actor_id, 'accept_encounter', :key, :request_hash)"
        )->execute([
            'actor_id' => $actorId,
            'key' => $legacyNullKey,
            'request_hash' => $legacyHash,
        ]);
        self::assertSame(409, $this->request(
            'POST',
            '/doctor/queue/dispatch',
            ['date' => $this->today()],
            $dispatchDoctorToken,
            $legacyNullKey
        )['status']);
        self::assertSame($legacyHash, $this->scalar(
            'SELECT request_hash FROM clinic_operation_idempotency WHERE actor_user_id = :actor_id AND idempotency_key = :key',
            ['actor_id' => $actorId, 'key' => $legacyNullKey]
        ));
        self::assertNull($this->scalar(
            'SELECT resource_id FROM clinic_operation_idempotency WHERE actor_user_id = :actor_id AND idempotency_key = :key',
            ['actor_id' => $actorId, 'key' => $legacyNullKey]
        ));

        $inactiveEntryId = $createCalledWalkIn('inactive-accept');
        $this->rememberSyntheticDoctorStatus($doctorId);
        $this->assertSyntheticDoctorOwnership($doctorId);
        try {
            $this->database->prepare(
                "UPDATE doctors SET employment_status = 'inactive' WHERE id = :id"
            )->execute(['id' => $doctorId]);
            self::assertSame(403, $this->request(
                'GET',
                '/doctor/queue?date=' . $this->today(),
                null,
                $doctorToken
            )['status']);
            self::assertSame(403, $this->request(
                'GET',
                '/doctor/encounters/' . $dispatchRaceEncounterId,
                null,
                $doctorToken
            )['status']);
            self::assertSame(403, $this->request(
                'POST',
                '/doctor/queue-entries/' . $inactiveEntryId . '/accept',
                [],
                $doctorToken,
                $this->marker . '-inactive-accept'
            )['status']);
            self::assertSame('called', $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $inactiveEntryId]
            ));
        } finally {
            $this->assertSyntheticDoctorOwnership($doctorId);
            $this->database->prepare(
                "UPDATE doctors SET employment_status = 'active' WHERE id = :id"
            )->execute(['id' => $doctorId]);
        }

    }

    public function testDoctorDeactivationSerializesBeforeOrAfterAccept(): void
    {
        $adminToken = $this->loginSyntheticStaff('admin');
        $receptionist = $this->loginSyntheticStaff('receptionist');

        $deactivationFirstDoctor = $this->createSyntheticDoctor('deactivation-first');
        $deactivationFirstDoctorId = (int)$deactivationFirstDoctor['id'];
        $this->rememberSyntheticDoctorStatus($deactivationFirstDoctorId);
        $deactivationFirstToken = $this->login($deactivationFirstDoctor['email']);
        $deactivationFirstEntryId = $this->createCalledWalkIn(
            $receptionist,
            $deactivationFirstDoctorId,
            'deactivation-first'
        );
        $deactivationFirstKey = $this->marker . '-deactivation-first-accept';
        $this->registerRaceEncounterCleanup($deactivationFirstEntryId, $deactivationFirstDoctorId, $deactivationFirstToken);

        $this->database->beginTransaction();
        $this->assertSyntheticDoctorOwnership($deactivationFirstDoctorId);
        $this->database->prepare(
            'UPDATE doctors SET employment_status = employment_status WHERE id = :id'
        )->execute(['id' => $deactivationFirstDoctorId]);
        $this->assertDoctorRowLockHeld($deactivationFirstDoctorId);
        $deactivationWorker = $this->startHttpRequest(
            'DELETE',
            '/admin/doctors/' . $deactivationFirstDoctorId,
            $adminToken
        );
        $acceptWorker = null;
        try {
            $this->waitForPostgresLockWait('%UPDATE%doctors%');
            $acceptWorker = $this->startHttpRequest(
                'POST',
                '/doctor/queue-entries/' . $deactivationFirstEntryId . '/accept',
                $deactivationFirstToken,
                $deactivationFirstKey,
                []
            );
            $this->waitForPostgresLockWait('%FROM doctors%FOR UPDATE%');
            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            $this->awaitHttpRequest($deactivationWorker);
            if ($acceptWorker !== null) {
                $this->awaitHttpRequest($acceptWorker);
            }
            throw $exception;
        }

        $deactivationFirstResponse = $this->awaitHttpRequest($deactivationWorker);
        $deactivationFirstAccept = $this->awaitHttpRequest($acceptWorker);
        self::assertSame(200, $deactivationFirstResponse['status']);
        self::assertSame(403, $deactivationFirstAccept['status']);
        self::assertSame('inactive', $this->scalar(
            'SELECT employment_status FROM doctors WHERE id = :id',
            ['id' => $deactivationFirstDoctorId]
        ));
        self::assertSame('called', $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $deactivationFirstEntryId]
        ));
        self::assertSame(0, (int)$this->scalar(
            'SELECT count(*) FROM encounters WHERE queue_entry_id = :id',
            ['id' => $deactivationFirstEntryId]
        ));
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM clinic_operation_idempotency
             WHERE operation = 'accept_encounter' AND idempotency_key = :key",
            ['key' => $deactivationFirstKey]
        ));
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events
             WHERE queue_entry_id = :id AND event_type = 'accepted'",
            ['id' => $deactivationFirstEntryId]
        ));
        self::assertSame(0, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'accept_queue_entry'
               AND metadata->>'queue_entry_id' = :entry_id",
            ['entry_id' => (string)$deactivationFirstEntryId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'deactivate_doctor' AND entity_id = :doctor_id",
            ['doctor_id' => $deactivationFirstDoctorId]
        ));

        $acceptFirstDoctor = $this->createSyntheticDoctor('accept-first');
        $acceptFirstDoctorId = (int)$acceptFirstDoctor['id'];
        $this->rememberSyntheticDoctorStatus($acceptFirstDoctorId);
        $acceptFirstToken = $this->login($acceptFirstDoctor['email']);
        $acceptFirstEntryId = $this->createCalledWalkIn(
            $receptionist,
            $acceptFirstDoctorId,
            'accept-first'
        );
        $acceptFirstPatientId = (int)$this->scalar(
            'SELECT patient_id FROM check_ins WHERE id = (
                SELECT check_in_id FROM queue_entries WHERE id = :entry_id
             )',
            ['entry_id' => $acceptFirstEntryId]
        );
        $acceptFirstKey = $this->marker . '-accept-first';
        $this->registerRaceEncounterCleanup($acceptFirstEntryId, $acceptFirstDoctorId, $acceptFirstToken);

        $this->database->beginTransaction();
        $this->assertSyntheticPatientOwnership($acceptFirstPatientId);
        $this->database->prepare(
            'UPDATE patients SET full_name = full_name WHERE id = :id'
        )->execute(['id' => $acceptFirstPatientId]);
        $this->assertPatientRowLockHeld($acceptFirstPatientId);
        $acceptWorker = $this->startHttpRequest(
            'POST',
            '/doctor/queue-entries/' . $acceptFirstEntryId . '/accept',
            $acceptFirstToken,
            $acceptFirstKey,
            []
        );
        $deactivationWorker = null;
        try {
            $this->waitForPostgresLockWait('%FROM patients%FOR UPDATE%');
            $deactivationWorker = $this->startHttpRequest(
                'DELETE',
                '/admin/doctors/' . $acceptFirstDoctorId,
                $adminToken
            );
            $this->waitForPostgresLockWait('%UPDATE%doctors%');
            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            $this->awaitHttpRequest($acceptWorker);
            if ($deactivationWorker !== null) {
                $this->awaitHttpRequest($deactivationWorker);
            }
            throw $exception;
        }

        $acceptFirstResponse = $this->awaitHttpRequest($acceptWorker);
        $deactivationResponse = $this->awaitHttpRequest($deactivationWorker);
        self::assertSame(201, $acceptFirstResponse['status']);
        self::assertSame(200, $deactivationResponse['status']);
        self::assertSame('inactive', $this->scalar(
            'SELECT employment_status FROM doctors WHERE id = :id',
            ['id' => $acceptFirstDoctorId]
        ));
        self::assertSame('accepted', $this->scalar(
            'SELECT status FROM queue_entries WHERE id = :id',
            ['id' => $acceptFirstEntryId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM encounters
             WHERE queue_entry_id = :id AND status = 'in_progress'",
            ['id' => $acceptFirstEntryId]
        ));
        $acceptedEncounterId = (int)$this->scalar(
            'SELECT id FROM encounters WHERE queue_entry_id = :id',
            ['id' => $acceptFirstEntryId]
        );
        self::assertSame((string)$acceptedEncounterId, (string)$this->scalar(
            "SELECT resource_id FROM clinic_operation_idempotency
             WHERE operation = 'accept_encounter' AND idempotency_key = :key",
            ['key' => $acceptFirstKey]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM queue_entry_events
             WHERE queue_entry_id = :id AND event_type = 'accepted'",
            ['id' => $acceptFirstEntryId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'accept_queue_entry' AND entity_id = :encounter_id",
            ['encounter_id' => $acceptedEncounterId]
        ));
        self::assertSame(1, (int)$this->scalar(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'deactivate_doctor' AND entity_id = :doctor_id",
            ['doctor_id' => $acceptFirstDoctorId]
        ));

        $this->assertSyntheticDoctorOwnership($acceptFirstDoctorId);
        $this->database->prepare(
            "UPDATE doctors SET employment_status = 'active' WHERE id = :id"
        )->execute(['id' => $acceptFirstDoctorId]);
        self::assertSame(200, $this->request(
            'PATCH',
            '/doctor/encounters/' . $acceptedEncounterId . '/abandon',
            ['reason' => 'Synthetic accept-before-deactivation cleanup.'],
            $acceptFirstToken
        )['status']);
    }

    public function testRepeatedAcceptDispatchAndFrontDeskRacesRollbackCleanly(): void
    {
        $receptionist = $this->loginSyntheticStaff('receptionist');
        $this->createSyntheticDoctor('queue-repeated-races');
        $doctorId = $this->availableDoctorIdWithoutActiveEncounter();
        $doctorToken = $this->login($this->doctorEmail($doctorId));
        $deadlocksBefore = (int)$this->scalar(
            'SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()'
        );
        $doctorIdempotencyActor = (int)$this->scalar(
            'SELECT user_id FROM doctors WHERE id = :id',
            ['id' => $doctorId]
        );

        for ($round = 0; $round < 5; $round++) {
            $firstEntryId = $this->createCalledWalkIn($receptionist, $doctorId, 'repeat-accept-a-' . $round);
            $secondEntryId = $this->createCalledWalkIn($receptionist, $doctorId, 'repeat-accept-b-' . $round);
            $firstKey = $this->marker . '-repeat-accept-a-' . $round;
            $secondKey = $this->marker . '-repeat-accept-b-' . $round;
            $this->registerRaceEncounterCleanup($firstEntryId, $doctorId, $doctorToken);
            $this->registerRaceEncounterCleanup($secondEntryId, $doctorId, $doctorToken);
            $responses = $this->concurrent([
                [
                    'method' => 'POST',
                    'uri' => '/doctor/queue-entries/' . $firstEntryId . '/accept',
                    'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $firstKey],
                    'json' => [],
                ],
                [
                    'method' => 'POST',
                    'uri' => '/doctor/queue-entries/' . $secondEntryId . '/accept',
                    'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $secondKey],
                    'json' => [],
                ],
            ]);
            self::assertSame([201, 409], array_column($responses, 'status'), 'Accept pair round ' . $round);
            $winnerEntryId = $this->entryWithStatus([$firstEntryId, $secondEntryId], 'accepted');
            $loserEntryId = $winnerEntryId === $firstEntryId ? $secondEntryId : $firstEntryId;
            $winnerKey = $winnerEntryId === $firstEntryId ? $firstKey : $secondKey;
            $loserKey = $winnerEntryId === $firstEntryId ? $secondKey : $firstKey;
            $encounterId = (int)$this->scalar(
                "SELECT id FROM encounters WHERE queue_entry_id = :id AND status = 'in_progress'",
                ['id' => $winnerEntryId]
            );
            self::assertGreaterThan(0, $encounterId);
            self::assertSame('called', $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $loserEntryId]
            ));
            self::assertSame(0, (int)$this->scalar(
                "SELECT count(*) FROM encounters WHERE queue_entry_id = :id",
                ['id' => $loserEntryId]
            ));
            self::assertSame(1, (int)$this->scalar(
                "SELECT count(*) FROM clinic_operation_idempotency
                 WHERE actor_user_id = :actor_id AND operation = 'accept_encounter'
                   AND idempotency_key = :key AND resource_id = :encounter_id",
                ['actor_id' => $doctorIdempotencyActor, 'key' => $winnerKey, 'encounter_id' => $encounterId]
            ));
            self::assertSame(0, (int)$this->scalar(
                "SELECT count(*) FROM clinic_operation_idempotency
                 WHERE actor_user_id = :actor_id AND operation = 'accept_encounter' AND idempotency_key = :key",
                ['actor_id' => $doctorIdempotencyActor, 'key' => $loserKey]
            ));
            self::assertSame(1, (int)$this->scalar(
                "SELECT count(*) FROM queue_entry_events
                 WHERE queue_entry_id = :id AND event_type = 'accepted'",
                ['id' => $winnerEntryId]
            ));
            self::assertSame(0, (int)$this->scalar(
                "SELECT count(*) FROM queue_entry_events
                 WHERE queue_entry_id = :id AND event_type = 'accepted'",
                ['id' => $loserEntryId]
            ));
            self::assertSame(1, (int)$this->scalar(
                "SELECT count(*) FROM audit_logs
                 WHERE action = 'accept_queue_entry' AND entity_id = :encounter_id",
                ['encounter_id' => $encounterId]
            ));
            self::assertSame(200, $this->request(
                'PATCH',
                '/doctor/encounters/' . $encounterId . '/abandon',
                ['reason' => 'Synthetic repeated accept cleanup.'],
                $doctorToken
            )['status']);
            $withdrawnLoser = $this->request(
                'PATCH',
                '/admin/operations/queue-entries/' . $loserEntryId . '/withdraw',
                ['reason' => 'Synthetic cleanup after competing accept.'],
                $receptionist,
                $this->marker . '-repeat-accept-loser-withdraw-' . $round
            );
            self::assertSame(200, $withdrawnLoser['status'], json_encode($withdrawnLoser['json'], JSON_THROW_ON_ERROR));
            self::assertSame('withdrawn', $withdrawnLoser['json']['queue_entry']['status']);
        }

        for ($round = 0; $round < 3; $round++) {
            $entryId = $this->createCalledWalkIn($receptionist, $doctorId, 'repeat-dispatch-' . $round);
            $explicitKey = $this->marker . '-repeat-explicit-' . $round;
            $dispatchKey = $this->marker . '-repeat-dispatch-key-' . $round;
            $this->registerRaceEncounterCleanup($entryId, $doctorId, $doctorToken);
            $responses = $this->concurrent([
                [
                    'method' => 'POST',
                    'uri' => '/doctor/queue-entries/' . $entryId . '/accept',
                    'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $explicitKey],
                    'json' => [],
                ],
                [
                    'method' => 'POST',
                    'uri' => '/doctor/queue/dispatch',
                    'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $dispatchKey],
                    'json' => ['date' => $this->today()],
                ],
            ]);
            self::assertContains(array_column($responses, 'status'), [[201, 409], [200, 409]]);
            self::assertSame('accepted', $this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            ));
            self::assertSame(1, (int)$this->scalar(
                'SELECT count(*) FROM encounters WHERE queue_entry_id = :id',
                ['id' => $entryId]
            ));
            self::assertSame(1, (int)$this->scalar(
                "SELECT count(*) FROM queue_entry_events
                 WHERE queue_entry_id = :id AND event_type = 'accepted'",
                ['id' => $entryId]
            ));
            $encounterId = (int)$this->scalar(
                'SELECT id FROM encounters WHERE queue_entry_id = :id',
                ['id' => $entryId]
            );
            self::assertSame(1, (int)$this->scalar(
                "SELECT count(*) FROM audit_logs
                 WHERE action = 'accept_queue_entry' AND entity_id = :id",
                ['id' => $encounterId]
            ));
            self::assertSame(200, $this->request(
                'PATCH',
                '/doctor/encounters/' . $encounterId . '/abandon',
                ['reason' => 'Synthetic repeated dispatch cleanup.'],
                $doctorToken
            )['status']);
        }

        for ($round = 0; $round < 3; $round++) {
            $entryId = $this->createCalledWalkIn($receptionist, $doctorId, 'repeat-frontdesk-' . $round);
            $acceptKey = $this->marker . '-repeat-frontdesk-accept-' . $round;
            $withdrawKey = $this->marker . '-repeat-frontdesk-withdraw-' . $round;
            $this->registerRaceEncounterCleanup($entryId, $doctorId, $doctorToken);
            $responses = $this->concurrent([
                [
                    'method' => 'POST',
                    'uri' => '/doctor/queue-entries/' . $entryId . '/accept',
                    'headers' => ['Authorization' => 'Bearer ' . $doctorToken, 'Idempotency-Key' => $acceptKey],
                    'json' => [],
                ],
                [
                    'method' => 'PATCH',
                    'uri' => '/admin/operations/queue-entries/' . $entryId . '/withdraw',
                    'headers' => ['Authorization' => 'Bearer ' . $receptionist, 'Idempotency-Key' => $withdrawKey],
                    'json' => ['reason' => 'Synthetic repeated Front Desk race.'],
                ],
            ]);
            self::assertContains(array_column($responses, 'status'), [[200, 409], [201, 409]]);
            $entryStatus = (string)$this->scalar(
                'SELECT status FROM queue_entries WHERE id = :id',
                ['id' => $entryId]
            );
            self::assertContains($entryStatus, ['accepted', 'withdrawn']);
            $encounterId = (int)$this->scalar(
                'SELECT id FROM encounters WHERE queue_entry_id = :id',
                ['id' => $entryId]
            );
            if ($entryStatus === 'accepted') {
                self::assertGreaterThan(0, $encounterId);
                self::assertSame(1, (int)$this->scalar(
                    "SELECT count(*) FROM queue_entry_events
                     WHERE queue_entry_id = :id AND event_type = 'accepted'",
                    ['id' => $entryId]
                ));
                self::assertSame(0, (int)$this->scalar(
                    "SELECT count(*) FROM queue_entry_events
                     WHERE queue_entry_id = :id AND event_type = 'withdrawn'",
                    ['id' => $entryId]
                ));
                self::assertSame(1, (int)$this->scalar(
                    "SELECT count(*) FROM clinic_operation_idempotency
                     WHERE operation = 'accept_encounter' AND idempotency_key = :key",
                    ['key' => $acceptKey]
                ));
                self::assertSame(200, $this->request(
                    'PATCH',
                    '/doctor/encounters/' . $encounterId . '/abandon',
                    ['reason' => 'Synthetic repeated Front Desk winner cleanup.'],
                    $doctorToken
                )['status']);
            } else {
                self::assertSame(0, $encounterId);
                self::assertSame(0, (int)$this->scalar(
                    "SELECT count(*) FROM queue_entry_events
                     WHERE queue_entry_id = :id AND event_type = 'accepted'",
                    ['id' => $entryId]
                ));
                self::assertSame(1, (int)$this->scalar(
                    "SELECT count(*) FROM queue_entry_events
                     WHERE queue_entry_id = :id AND event_type = 'withdrawn'",
                    ['id' => $entryId]
                ));
                self::assertSame(0, (int)$this->scalar(
                    "SELECT count(*) FROM clinic_operation_idempotency
                     WHERE operation = 'accept_encounter' AND idempotency_key = :key",
                    ['key' => $acceptKey]
                ));
            }
        }

        self::assertSame($deadlocksBefore, (int)$this->scalar(
            'SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()',
            [],
        ), 'PostgreSQL reported a deadlock during the repeated race tests.');
    }

    private function createCalledWalkIn(string $receptionist, int $doctorId, string $suffix): int
    {
        $this->ensureSchedule(
            $doctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $patientId = $this->insertSyntheticWalkInPatient($suffix);
        $walkIn = $this->request(
            'POST',
            '/admin/operations/walk-ins',
            ['patient_id' => $patientId, 'doctor_id' => $doctorId],
            $receptionist,
            $this->marker . '-' . $suffix . '-walkin'
        );
        self::assertSame(201, $walkIn['status'], json_encode($walkIn['json'], JSON_THROW_ON_ERROR));
        $entryId = (int)$walkIn['json']['queue_entry']['id'];
        $called = $this->request(
            'PATCH',
            '/admin/operations/queue-entries/' . $entryId . '/call',
            [],
            $receptionist
        );
        self::assertSame(200, $called['status'], json_encode($called['json'], JSON_THROW_ON_ERROR));

        return $entryId;
    }

    private function entryWithStatus(array $entryIds, string $status): int
    {
        $statement = $this->database->prepare(
            'SELECT id FROM queue_entries WHERE id IN (:first_id, :second_id) AND status = :status'
        );
        $statement->execute([
            'first_id' => $entryIds[0],
            'second_id' => $entryIds[1],
            'status' => $status,
        ]);
        $entryId = $statement->fetchColumn();
        self::assertNotFalse($entryId, 'No Queue Entry found with status ' . $status . '.');

        return (int)$entryId;
    }

    private function startHttpRequest(
        string $method,
        string $path,
        string $token,
        ?string $idempotencyKey = null,
        ?array $body = null
    ): array {
        self::assertEnvironmentUsable();
        $script = '$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);'
            . '$headers = ["Accept: application/json", "Authorization: Bearer " . $request["token"]];'
            . 'if ($request["key"] !== null) { $headers[] = "Idempotency-Key: " . $request["key"]; }'
            . '$options = ["method" => $request["method"], "header" => implode("\\r\\n", $headers), '
            . '"ignore_errors" => true, "timeout" => 30];'
            . 'if ($request["body"] !== null) { $headers[] = "Content-Type: application/json"; '
            . '$options["header"] = implode("\\r\\n", $headers); '
            . '$options["content"] = json_encode($request["body"], JSON_THROW_ON_ERROR); }'
            . '$body = file_get_contents($request["url"], false, stream_context_create(["http" => $options]));'
            . 'if ($body === false) { fwrite(STDERR, error_get_last()["message"] ?? "HTTP request failed"); exit(2); }'
            . 'preg_match("/\\s(\\d{3})\\s/", $http_response_header[0] ?? "", $match);'
            . 'echo json_encode(["status" => (int)($match[1] ?? 0), "body" => json_decode($body, true)]);';
        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3)
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start background HTTP request.');
        }
        $this->pendingHttpRequests[(int)$process] = [$process, $pipes];
        $input = json_encode([
            'method' => $method,
            'url' => $this->baseUrl . $this->apiPath($path),
            'token' => $token,
            'key' => $idempotencyKey,
            'body' => $body,
        ], JSON_THROW_ON_ERROR);
        $written = fwrite($pipes[0], $input);
        fclose($pipes[0]);
        if ($written !== strlen($input)) {
            self::$environmentContaminated = true;
            throw new RuntimeException('Could not send the complete background HTTP request.');
        }

        return [$process, $pipes];
    }

    private function awaitHttpRequest(array $request): array
    {
        [$process, $pipes] = $request;
        if (is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $processId = (int)$process;
        $exitCode = proc_close($process);
        unset($this->pendingHttpRequests[$processId]);
        if ($exitCode !== 0) {
            self::$environmentContaminated = true;
            throw new RuntimeException('Background HTTP result is unknown; synthetic environment is contaminated.');
        }

        try {
            $result = json_decode((string)$stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            self::$environmentContaminated = true;
            throw new RuntimeException('Background HTTP result is invalid; synthetic environment is contaminated.', 0, $exception);
        }
        if (!is_array($result) || !is_int($result['status'] ?? null)
            || $result['status'] < 100 || $result['status'] >= 500
        ) {
            self::$environmentContaminated = true;
            throw new RuntimeException('Background HTTP outcome is unknown; synthetic environment is contaminated.');
        }

        return $result;
    }

    private function registerRaceEncounterCleanup(int $entryId, int $doctorId, string $token): void
    {
        $this->raceEncounterCleanups[$entryId] = ['doctor_id' => $doctorId, 'token' => $token];
    }

    private static function assertEnvironmentUsable(): void
    {
        if (self::$environmentContaminated) {
            throw new RuntimeException('Synthetic HTTP environment is contaminated; operator reconciliation is required.');
        }
    }

    private function cleanupRaceEncounter(int $entryId, int $doctorId, string $token): void
    {
        $this->assertSyntheticDoctorOwnership($doctorId);
        $statement = $this->database->prepare(
            "SELECT id FROM encounters
             WHERE queue_entry_id = :entry_id AND doctor_id = :doctor_id AND status = 'in_progress'"
        );
        $statement->execute(['entry_id' => $entryId, 'doctor_id' => $doctorId]);
        $encounters = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (count($encounters) > 1) {
            throw new RuntimeException('Ambiguous active encounters require operator reconciliation.');
        }
        foreach ($encounters as $encounter) {
            $encounterId = (int)$encounter;
            $this->assertSyntheticEncounterOwnership($encounterId);
            $response = $this->request(
                'PATCH',
                '/doctor/encounters/' . $encounterId . '/abandon',
                ['reason' => 'Synthetic race cleanup.'],
                $token
            );
            if ($response['status'] !== 200) {
                throw new RuntimeException('Synthetic encounter cleanup was not confirmed.');
            }
        }
    }

    private function waitForPostgresLockWait(string $queryPattern): void
    {
        $deadline = microtime(true) + 10;
        $activityDatabase = $this->newDatabaseConnection();
        $statement = $activityDatabase->prepare(
            "SELECT query FROM pg_stat_activity
             WHERE datname = current_database() AND pid <> pg_backend_pid()
               AND wait_event_type = 'Lock' AND query ILIKE :pattern
             LIMIT 1"
        );
        $waits = $activityDatabase->prepare(
            "SELECT pid, wait_event, query FROM pg_stat_activity
             WHERE datname = current_database() AND pid <> pg_backend_pid()
               AND wait_event_type = 'Lock'"
        );
        $observed = [];
        do {
            $statement->execute(['pattern' => $queryPattern]);
            $query = $statement->fetchColumn();
            if ($query !== false) {
                return;
            }
            $waits->execute();
            $observed = $waits->fetchAll(PDO::FETCH_ASSOC);
            usleep(10000);
        } while (microtime(true) < $deadline);

        self::fail(
            'No PostgreSQL lock wait observed for query pattern ' . $queryPattern
                . '; other lock waits: ' . json_encode($observed, JSON_THROW_ON_ERROR)
        );
    }

    private function assertDoctorRowLockHeld(int $doctorId): void
    {
        $this->assertSyntheticDoctorOwnership($doctorId);
        $probe = $this->newDatabaseConnection();
        try {
            $statement = $probe->prepare(
                'SELECT id FROM doctors WHERE id = :id FOR UPDATE NOWAIT'
            );
            $statement->execute(['id' => $doctorId]);
            self::fail('The synthetic Doctor row lock was not held by the test transaction.');
        } catch (\PDOException $exception) {
            self::assertSame('55P03', (string)($exception->errorInfo[0] ?? $exception->getCode()));
        }
    }

    private function assertPatientRowLockHeld(int $patientId): void
    {
        $this->assertSyntheticPatientOwnership($patientId);
        $probe = $this->newDatabaseConnection();
        try {
            $statement = $probe->prepare(
                'SELECT id FROM patients WHERE id = :id FOR UPDATE NOWAIT'
            );
            $statement->execute(['id' => $patientId]);
            self::fail('The synthetic Patient row lock was not held by the test transaction.');
        } catch (\PDOException $exception) {
            self::assertSame('55P03', (string)($exception->errorInfo[0] ?? $exception->getCode()));
        }
    }

    private function newDatabaseConnection(): PDO
    {
        return connectVerifiedPhase3TestDatabase([
            'database_host' => $this->requiredEnvironmentValue('DB_HOST'),
            'database_port' => $this->requiredEnvironmentValue('DB_PORT'),
            'database_name' => $this->requiredEnvironmentValue('DB_DATABASE'),
            'database_username' => $this->requiredEnvironmentValue('DB_USERNAME'),
            'database_password' => $this->requiredEnvironmentValue('DB_PASSWORD'),
            'database_system_identifier' => $this->requiredEnvironmentValue('PHASE3_EXPECTED_DB_SYSTEM_IDENTIFIER'),
            'database_oid' => $this->requiredEnvironmentValue('PHASE3_EXPECTED_DB_OID'),
        ]);
    }

    private function insertSyntheticWalkInPatient(string $suffix): int
    {
        $statement = $this->database->prepare(
            "INSERT INTO patients (
                user_id, full_name, date_of_birth, gender, contact_phone, contact_email
             ) VALUES (
                NULL, :full_name, '1992-06-03', 'other', '+1 555 1234567', :contact_email
             ) RETURNING id"
        );
        $statement->execute([
            'full_name' => 'Synthetic Queue ' . $suffix . ' ' . $this->marker,
            'contact_email' => $this->marker . '-' . $suffix . '@example.invalid',
        ]);

        return (int)$statement->fetchColumn();
    }

    private function login(string $email): string
    {
        $response = $this->request('POST', '/auth/login', ['email' => $email, 'password' => 'Password@123']);
        self::assertSame(200, $response['status'], json_encode($response['json'], JSON_THROW_ON_ERROR));
        return (string)$response['json']['token'];
    }

    private function request(
        string $method,
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?string $idempotencyKey = null,
        array $additionalHeaders = []
    ): array {
        self::assertEnvironmentUsable();
        $headers = ['Accept' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $headers = array_merge($headers, $additionalHeaders);
        $options = ['headers' => $headers];
        if ($body !== null) {
            $options['json'] = $body;
        }
        try {
            $response = $this->client->request($method, $this->apiPath($path), $options);
            $json = json_decode((string)$response->getBody(), true);
        } catch (\Throwable $exception) {
            self::$environmentContaminated = true;
            throw $exception;
        }
        if ($response->getStatusCode() >= 500) {
            self::$environmentContaminated = true;
            throw new RuntimeException('HTTP server error; synthetic environment is contaminated.');
        }
        return ['status' => $response->getStatusCode(), 'json' => is_array($json) ? $json : []];
    }

    private function concurrent(array $requests): array
    {
        self::assertEnvironmentUsable();
        $promises = [];
        try {
            foreach ($requests as $request) {
                $promises[] = $this->client->requestAsync($request['method'], $this->apiPath($request['uri']), [
                    'headers' => $request['headers'],
                    'json' => $request['json'],
                ]);
            }
        } catch (\Throwable $exception) {
            self::$environmentContaminated = true;
            throw $exception;
        } finally {
            try {
                $settled = Utils::settle($promises)->wait();
            } catch (\Throwable $exception) {
                self::$environmentContaminated = true;
                throw $exception;
            }
        }
        $responses = [];
        foreach ($settled as $result) {
            if ($result['state'] !== 'fulfilled') {
                self::$environmentContaminated = true;
                throw new RuntimeException('Concurrent HTTP outcome is unknown; synthetic environment is contaminated.');
            }
            $response = $result['value'];
            if ($response->getStatusCode() >= 500) {
                self::$environmentContaminated = true;
                throw new RuntimeException('Concurrent HTTP server error; synthetic environment is contaminated.');
            }
            $json = json_decode((string)$response->getBody(), true);
            $responses[] = [
                'status' => $response->getStatusCode(),
                'json' => is_array($json) ? $json : [],
            ];
        }
        usort($responses, static fn(array $left, array $right): int => $left['status'] <=> $right['status']);
        return $responses;
    }

    private function apiPath(string $path): string
    {
        return '/api/' . ltrim($path, '/');
    }

    private function ensureSchedule(int $doctorId, DateTimeImmutable $today, string $start, string $end): int
    {
        $this->assertSyntheticDoctorOwnership($doctorId);
        $statement = $this->database->prepare(
            "INSERT INTO doctor_schedules (
                doctor_id, day_of_week, shift, start_time, end_time, slot_duration_minutes,
                max_capacity_percent, is_active, status, room
             ) VALUES (:doctor_id, :day, 'morning', :start, :end, 20, 90, TRUE, 'approved', 'Synthetic Test Room')
             ON CONFLICT (doctor_id, day_of_week, shift) DO UPDATE
                SET start_time = EXCLUDED.start_time, end_time = EXCLUDED.end_time,
                    is_active = TRUE, status = 'approved', room = EXCLUDED.room
             RETURNING id"
        );
        $statement->execute([
            'doctor_id' => $doctorId,
            'day' => (int)$today->format('w'),
            'start' => $start,
            'end' => $end,
        ]);
        return (int)$statement->fetchColumn();
    }

    private function syntheticStaff(string $role): array
    {
        if (!in_array($role, ['admin', 'receptionist'], true)) {
            throw new \InvalidArgumentException('Unsupported synthetic staff role.');
        }
        if (isset($this->syntheticStaff[$role])) {
            return $this->syntheticStaff[$role];
        }

        $email = $this->marker . '-' . $role . '@example.test';
        $statement = $this->database->prepare(
            "INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
             VALUES (:email, :password_hash, :role, NOW(), TRUE)
             RETURNING id"
        );
        $statement->execute([
            'email' => $email,
            'password_hash' => password_hash('Password@123', PASSWORD_DEFAULT),
            'role' => $role,
        ]);
        $userId = (int)$statement->fetchColumn();
        if ($userId < 1) {
            throw new \RuntimeException('Cannot create synthetic ' . $role . ': user insert returned no ID.');
        }

        return $this->syntheticStaff[$role] = ['id' => $userId, 'email' => $email];
    }

    private function loginSyntheticStaff(string $role): string
    {
        return $this->login($this->syntheticStaff($role)['email']);
    }

    private function syntheticStaffUserId(string $role): int
    {
        return $this->syntheticStaff($role)['id'];
    }

    private function createSyntheticDoctor(string $suffix): array
    {
        $email = $this->marker . '-' . $suffix . '@example.test';
        $specialtyId = $this->scalar(
            'SELECT id FROM specialties WHERE is_active = TRUE ORDER BY id LIMIT 1'
        );
        if ($specialtyId === false || $specialtyId === null) {
            throw new \RuntimeException('Cannot create synthetic doctor: no active specialty exists.');
        }

        $this->database->beginTransaction();
        try {
            $user = $this->database->prepare(
                "INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
                 VALUES (:email, :password_hash, 'doctor', NOW(), TRUE)
                 RETURNING id"
            );
            $user->execute([
                'email' => $email,
                'password_hash' => password_hash('Password@123', PASSWORD_DEFAULT),
            ]);
            $userId = (int)$user->fetchColumn();
            if ($userId < 1) {
                throw new \RuntimeException('Cannot create synthetic doctor: user insert returned no ID.');
            }

            $doctor = $this->database->prepare(
                'INSERT INTO doctors (user_id, license_number, primary_specialty_id)
                 VALUES (:user_id, :license_number, :specialty_id)
                 RETURNING id'
            );
            $doctor->execute([
                'user_id' => $userId,
                'license_number' => $this->marker . '-' . $suffix . '-license',
                'specialty_id' => $specialtyId,
            ]);
            $doctorId = (int)$doctor->fetchColumn();
            if ($doctorId < 1) {
                throw new \RuntimeException('Cannot create synthetic doctor: doctor insert returned no ID.');
            }
            $this->ensureSchedule(
                $doctorId,
                new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
                '00:00:00',
                '23:59:59'
            );
            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }

        return [
            'id' => $doctorId,
            'email' => $email,
        ];
    }

    private function assertSyntheticDoctorOwnership(int $doctorId): void
    {
        $owner = $this->scalar(
            "SELECT doctors.id
             FROM doctors
             JOIN users ON users.id = doctors.user_id
             WHERE doctors.id = :doctor_id
               AND users.role = 'doctor'
               AND users.email LIKE :marker_prefix",
            [
                'doctor_id' => $doctorId,
                'marker_prefix' => $this->marker . '-%',
            ]
        );
        if ($owner === false || $owner === null) {
            throw new \RuntimeException(
                sprintf('Refusing to use doctor %d: it is not owned by this test marker.', $doctorId)
            );
        }
    }

    private function rememberSyntheticDoctorStatus(int $doctorId): void
    {
        $this->assertSyntheticDoctorOwnership($doctorId);
        if (!array_key_exists($doctorId, $this->doctorStatusRestorations)) {
            $status = $this->scalar(
                'SELECT employment_status FROM doctors WHERE id = :id',
                ['id' => $doctorId]
            );
            if ($status === false || $status === null) {
                throw new RuntimeException('Cannot capture the synthetic doctor status.');
            }
            $this->doctorStatusRestorations[$doctorId] = (string)$status;
        }
    }

    private function assertSyntheticScheduleOwnership(int $scheduleId, ?int $doctorId = null): void
    {
        $sql = "SELECT doctor_schedules.id
                FROM doctor_schedules
                JOIN doctors ON doctors.id = doctor_schedules.doctor_id
                JOIN users ON users.id = doctors.user_id
                WHERE doctor_schedules.id = :schedule_id
                  AND users.role = 'doctor'
                  AND users.email LIKE :marker_prefix";
        $parameters = [
            'schedule_id' => $scheduleId,
            'marker_prefix' => $this->marker . '-%',
        ];
        if ($doctorId !== null) {
            $sql .= ' AND doctor_schedules.doctor_id = :doctor_id';
            $parameters['doctor_id'] = $doctorId;
        }

        $schedule = $this->scalar($sql, $parameters);
        if ($schedule === false || $schedule === null) {
            throw new \RuntimeException(
                sprintf('Refusing to use schedule %d: it is not owned by this test marker.', $scheduleId)
            );
        }
    }

    private function assertSyntheticPatientOwnership(int $patientId): void
    {
        $patient = $this->scalar(
            "SELECT patients.id
             FROM patients
             LEFT JOIN users ON users.id = patients.user_id
             WHERE patients.id = :patient_id
               AND (
                   patients.contact_email LIKE :patient_marker_prefix
                   OR users.email LIKE :user_marker_prefix
               )",
            [
                'patient_id' => $patientId,
                'patient_marker_prefix' => $this->marker . '-%',
                'user_marker_prefix' => $this->marker . '-%',
            ]
        );
        if ($patient === false || $patient === null) {
            throw new \RuntimeException(
                sprintf('Refusing to use patient %d: it is not owned by this test marker.', $patientId)
            );
        }
    }

    private function assertSyntheticEncounterOwnership(int $encounterId): void
    {
        $encounter = $this->scalar(
            "SELECT encounters.id
             FROM encounters
             JOIN patients ON patients.id = encounters.patient_id
             LEFT JOIN users patient_user ON patient_user.id = patients.user_id
             JOIN doctors ON doctors.id = encounters.doctor_id
             JOIN users doctor_user ON doctor_user.id = doctors.user_id
             WHERE encounters.id = :encounter_id
               AND (
                  patients.contact_email LIKE :patient_marker_prefix
                  OR patient_user.email LIKE :patient_user_marker_prefix
               )
               AND doctor_user.email LIKE :doctor_marker_prefix",
            [
                'encounter_id' => $encounterId,
                'patient_marker_prefix' => $this->marker . '-%',
                'patient_user_marker_prefix' => $this->marker . '-%',
                'doctor_marker_prefix' => $this->marker . '-%',
            ]
        );
        if ($encounter === false || $encounter === null) {
            throw new \RuntimeException(
                sprintf('Refusing to update encounter %d: it is not a synthetic fixture.', $encounterId)
            );
        }
    }

    private function assertSyntheticMedicalRecordOwnership(
        int $recordId,
        int $appointmentId,
        int $patientId,
        int $doctorId
    ): void {
        $this->assertSyntheticPatientOwnership($patientId);
        $this->assertSyntheticDoctorOwnership($doctorId);
        $record = $this->scalar(
            'SELECT medical_records.id FROM medical_records
             JOIN appointments ON appointments.id = medical_records.appointment_id
             WHERE medical_records.id = :record_id AND appointments.id = :appointment_id
               AND appointments.patient_id = :patient_id AND appointments.doctor_id = :appointment_doctor_id
               AND medical_records.doctor_id = :record_doctor_id',
            [
                'record_id' => $recordId,
                'appointment_id' => $appointmentId,
                'patient_id' => $patientId,
                'appointment_doctor_id' => $doctorId,
                'record_doctor_id' => $doctorId,
            ]
        );
        if ($record === false || $record === null) {
            throw new RuntimeException('Refusing to update a medical record outside the synthetic fixture.');
        }
    }

    private function finishSyntheticLegacyEncounter(int $encounterId): void
    {
        $this->assertSyntheticEncounterOwnership($encounterId);
        $statement = $this->database->prepare(
            "UPDATE encounters SET status = 'completed', completed_at = NOW(),
                completed_by = (SELECT user_id FROM doctors WHERE doctors.id = encounters.doctor_id)
             WHERE id = :id AND legacy_imported = TRUE AND status = 'in_progress'"
        );
        $statement->execute(['id' => $encounterId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Failed to finish the synthetic legacy encounter.');
        }
    }

    private function insertLegacyActiveIntakeForPatient(int $patientId, int $doctorId): array
    {
        $this->assertSyntheticPatientOwnership($patientId);
        $this->assertSyntheticDoctorOwnership($doctorId);
        $scheduleId = $this->ensureSchedule(
            $doctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $insert = $this->database->prepare(
            "INSERT INTO check_ins (
                patient_id, doctor_id, source, status, arrived_at, recorded_by, legacy_imported
             )
             SELECT :patient_id, :doctor_id, 'walk_in', 'active', NOW(), users.id, TRUE
             FROM users WHERE users.id = :recorded_by
             RETURNING id"
        );
        $insert->execute([
            'patient_id' => $patientId,
            'doctor_id' => $doctorId,
            'recorded_by' => $this->syntheticStaffUserId('receptionist'),
        ]);
        $checkInId = (int)$insert->fetchColumn();
        return ['check_in_id' => $checkInId, 'schedule_id' => $scheduleId];
    }

    private function closeSyntheticCheckIn(int $checkInId): void
    {
        $checkIn = $this->scalar(
            "SELECT check_ins.id
             FROM check_ins
             JOIN patients ON patients.id = check_ins.patient_id
             LEFT JOIN users patient_user ON patient_user.id = patients.user_id
             JOIN doctors ON doctors.id = check_ins.doctor_id
             JOIN users doctor_user ON doctor_user.id = doctors.user_id
             WHERE check_ins.id = :id
               AND check_ins.legacy_imported = TRUE
               AND (
                  patients.contact_email LIKE :patient_marker_prefix
                  OR patient_user.email LIKE :patient_user_marker_prefix
               )
               AND doctor_user.role = 'doctor'
               AND doctor_user.email LIKE :doctor_marker_prefix",
            [
                'id' => $checkInId,
                'patient_marker_prefix' => $this->marker . '-%',
                'patient_user_marker_prefix' => $this->marker . '-%',
                'doctor_marker_prefix' => $this->marker . '-%',
            ]
        );
        if ($checkIn === false || $checkIn === null) {
            throw new \RuntimeException(
                sprintf(
                    'Refusing to close check-in %d: it must be a legacy-imported fixture with a marker-owned patient and a marker-owned doctor account.',
                    $checkInId
                )
            );
        }
        $this->database->prepare(
            "UPDATE check_ins SET status = 'closed', closed_at = NOW(), close_reason = 'Synthetic guard test cleanup.'
             WHERE id = :id AND legacy_imported"
        )->execute(['id' => $checkInId]);
    }

    private function insertLegacyActiveEncounterForPatient(int $patientId): array
    {
        $this->assertSyntheticPatientOwnership($patientId);
        $this->createSyntheticDoctor('active-encounter-guard');
        $doctorId = (int)$this->scalar(
            "SELECT doctors.id
             FROM doctors
             JOIN users ON users.id = doctors.user_id
             WHERE doctors.employment_status = 'active'
               AND users.role = 'doctor'
               AND users.email LIKE :marker_prefix
               AND NOT EXISTS (
                   SELECT 1 FROM encounters
                   WHERE encounters.doctor_id = doctors.id AND encounters.status = 'in_progress'
               )
             ORDER BY doctors.id LIMIT 1",
            ['marker_prefix' => $this->marker . '-%']
        );
        if ($doctorId < 1) {
            throw new \RuntimeException('No synthetic doctor is available for the active-encounter guard test.');
        }
        $scheduleId = $this->ensureSchedule(
            $doctorId,
            new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')),
            '00:01:00',
            '23:59:00'
        );
        $this->assertSyntheticDoctorOwnership($doctorId);
        $this->assertSyntheticScheduleOwnership($scheduleId, $doctorId);
        $serviceDate = $this->today();
        $this->database->beginTransaction();
        try {
            $checkIn = $this->database->prepare(
                "INSERT INTO check_ins (
                    patient_id, doctor_id, source, status, arrived_at, closed_at, closed_by,
                    close_reason, recorded_by, legacy_imported
                 )
                 SELECT :patient_id, :doctor_id, 'walk_in', 'closed', NOW(), NOW(), users.id,
                        'Synthetic active encounter guard fixture.', users.id, TRUE
                 FROM users WHERE users.id = :recorded_by
                 RETURNING id"
            );
            $checkIn->execute([
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'recorded_by' => $this->syntheticStaffUserId('receptionist'),
            ]);
            $checkInId = (int)$checkIn->fetchColumn();

            $queueNumber = $this->allocateFixtureQueueNumber($serviceDate);
            $queue = $this->database->prepare(
                "INSERT INTO queue_entries (
                    check_in_id, doctor_id, doctor_schedule_id, service_date, queue_number,
                    room_snapshot, status, called_at, accepted_at, legacy_imported
                 ) VALUES (
                    :check_in_id, :doctor_id, :schedule_id, :service_date, :queue_number,
                    'Synthetic Guard Room', 'accepted', NOW(), NOW(), TRUE
                 )
                 RETURNING id"
            );
            $queue->execute([
                'check_in_id' => $checkInId,
                'doctor_id' => $doctorId,
                'schedule_id' => $scheduleId,
                'service_date' => $serviceDate,
                'queue_number' => $queueNumber,
            ]);
            $queueEntryId = (int)$queue->fetchColumn();
            $encounter = $this->database->prepare(
                "INSERT INTO encounters (
                    queue_entry_id, check_in_id, doctor_id, patient_id, status, legacy_imported
                 ) VALUES (:queue_entry_id, :check_in_id, :doctor_id, :patient_id, 'in_progress', TRUE)
                 RETURNING id"
            );
            $encounter->execute([
                'queue_entry_id' => $queueEntryId,
                'check_in_id' => $checkInId,
                'doctor_id' => $doctorId,
                'patient_id' => $patientId,
            ]);
            $encounterId = (int)$encounter->fetchColumn();
            $this->database->commit();
        } catch (\Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }

        return [
            'check_in_id' => $checkInId,
            'queue_entry_id' => $queueEntryId,
            'encounter_id' => $encounterId,
            'doctor_id' => $doctorId,
        ];
    }

    private function allocateFixtureQueueNumber(string $serviceDate): int
    {
        $statement = $this->database->prepare(
            'INSERT INTO queue_daily_sequences (service_date, last_number)
             VALUES (:service_date, 1)
             ON CONFLICT (service_date) DO UPDATE
                SET last_number = queue_daily_sequences.last_number + 1, updated_at = NOW()
             RETURNING last_number'
        );
        $statement->execute(['service_date' => $serviceDate]);

        return (int)$statement->fetchColumn();
    }

    private function insertLateAppointment(
        int $patientId,
        int $doctorId,
        int $scheduleId,
        int $targetMinutes
    ): int {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $scheduledAt = $now->modify('-' . $targetMinutes . ' minutes')->format('Y-m-d H:i:s');
        return $this->insertAppointmentAt($patientId, $doctorId, $scheduleId, $scheduledAt);
    }

    private function insertAppointmentInWindow(
        int $patientId,
        int $doctorId,
        int $scheduleId,
        string $start,
        string $lastStart
    ): int {
        $date = $this->today();
        $candidate = new DateTimeImmutable($date . ' ' . $start, new DateTimeZone('Asia/Ho_Chi_Minh'));
        $end = new DateTimeImmutable($date . ' ' . $lastStart, new DateTimeZone('Asia/Ho_Chi_Minh'));
        while ($candidate <= $end) {
            $scheduledAt = $candidate->format('Y-m-d H:i:s');
            if ($this->appointmentSlotIsFree($patientId, $doctorId, $scheduledAt)) {
                return $this->insertAppointmentAt($patientId, $doctorId, $scheduleId, $scheduledAt);
            }
            $candidate = $candidate->modify('+20 minutes');
        }

        throw new \RuntimeException('No free synthetic appointment slot remains in the selected schedule.');
    }

    private function insertFutureAppointment(int $patientId, int $doctorId, int $scheduleId): int
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
        for ($offsetMinutes = 30; $offsetMinutes <= 360; $offsetMinutes += 10) {
            $scheduledAt = $now->modify('+' . $offsetMinutes . ' minutes')->format('Y-m-d H:i:s');
            if ($this->appointmentSlotIsFree($patientId, $doctorId, $scheduledAt)) {
                return $this->insertAppointmentAt($patientId, $doctorId, $scheduleId, $scheduledAt);
            }
        }

        throw new \RuntimeException('No free synthetic future appointment slot remains for the test doctor.');
    }

    private function appointmentSlotIsFree(int $patientId, int $doctorId, string $scheduledAt): bool
    {
        return (int)$this->scalar(
            "SELECT count(*) FROM appointments
             WHERE status NOT IN ('cancelled', 'no_show')
               AND (doctor_id = ? OR patient_id = ?)
               AND scheduled_at < CAST(? AS TIMESTAMP) + INTERVAL '20 minutes'
               AND scheduled_at + (duration_minutes * INTERVAL '1 minute') > CAST(? AS TIMESTAMP)",
            [$doctorId, $patientId, $scheduledAt, $scheduledAt]
        ) === 0;
    }

    private function doctorEmail(int $doctorId): string
    {
        $this->assertSyntheticDoctorOwnership($doctorId);

        $email = $this->scalar(
            "SELECT users.email
             FROM users
             JOIN doctors ON doctors.user_id = users.id
             WHERE doctors.id = :id AND users.email LIKE :marker_prefix",
            ['id' => $doctorId, 'marker_prefix' => $this->marker . '-%']
        );
        if ($email === false || $email === null) {
            throw new \RuntimeException('Synthetic doctor email could not be resolved.');
        }

        return (string)$email;
    }

    private function availableDoctorIdWithoutActiveEncounter(): int
    {
        $doctorId = (int)$this->scalar(
            "SELECT doctors.id
             FROM doctors
             JOIN users ON users.id = doctors.user_id
             WHERE doctors.employment_status = 'active'
               AND users.role = 'doctor'
               AND users.email LIKE :marker_prefix
               AND NOT EXISTS (
                   SELECT 1 FROM encounters
                   WHERE encounters.doctor_id = doctors.id AND encounters.status = 'in_progress'
               )
             ORDER BY doctors.id LIMIT 1",
            ['marker_prefix' => $this->marker . '-%']
        );
        if ($doctorId < 1) {
            throw new \RuntimeException('No synthetic doctor is available without an active encounter.');
        }

        return $doctorId;
    }

    private function availableDoctorIdWithoutCalledEntries(int $excludedDoctorId): int
    {
        $doctorId = (int)$this->scalar(
            "SELECT doctors.id
             FROM doctors
             JOIN users ON users.id = doctors.user_id
             WHERE doctors.id <> :excluded_doctor_id
               AND doctors.employment_status = 'active'
               AND users.role = 'doctor'
               AND users.email LIKE :marker_prefix
               AND NOT EXISTS (
                   SELECT 1 FROM encounters
                   WHERE encounters.doctor_id = doctors.id AND encounters.status = 'in_progress'
               )
               AND NOT EXISTS (
                   SELECT 1 FROM queue_entries
                   WHERE queue_entries.doctor_id = doctors.id
                     AND queue_entries.service_date = :service_date
                     AND queue_entries.status = 'called'
               )
             ORDER BY doctors.id LIMIT 1",
            [
                'excluded_doctor_id' => $excludedDoctorId,
                'service_date' => $this->today(),
                'marker_prefix' => $this->marker . '-%',
            ]
        );
        if ($doctorId < 1) {
            throw new \RuntimeException('No synthetic doctor is available without a called queue entry.');
        }

        return $doctorId;
    }

    private function anotherDoctorId(int $excludedDoctorId): int
    {
        $doctorId = (int)$this->scalar(
            "SELECT doctors.id
             FROM doctors
             JOIN users ON users.id = doctors.user_id
             WHERE doctors.id <> :excluded_doctor_id
               AND doctors.employment_status = 'active'
               AND users.role = 'doctor'
               AND users.email LIKE :marker_prefix
               AND NOT EXISTS (
                   SELECT 1 FROM encounters
                   WHERE encounters.doctor_id = doctors.id AND encounters.status = 'in_progress'
               )
             ORDER BY doctors.id LIMIT 1",
            [
                'excluded_doctor_id' => $excludedDoctorId,
                'marker_prefix' => $this->marker . '-%',
            ]
        );
        if ($doctorId < 1) {
            throw new \RuntimeException('No second synthetic doctor is available for authorization testing.');
        }

        return $doctorId;
    }

    private function createLinkedSyntheticPatient(): array
    {
        $email = $this->marker . '-' . bin2hex(random_bytes(5)) . '@example.invalid';
        $userInsert = $this->database->prepare(
            "INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
             VALUES (:email, :password_hash, 'patient', NOW(), TRUE)
             RETURNING id"
        );
        $userInsert->execute([
            'email' => $email,
            'password_hash' => password_hash('Password@123', PASSWORD_BCRYPT),
        ]);
        $userId = (int)$userInsert->fetchColumn();
        $patientInsert = $this->database->prepare(
            "INSERT INTO patients (
                user_id, full_name, date_of_birth, gender, contact_email
             ) VALUES (
                :user_id, :full_name, '1992-06-03', 'other', :email
             ) RETURNING id"
        );
        $patientInsert->execute([
            'user_id' => $userId,
            'full_name' => 'Synthetic Linked Patient ' . $this->marker,
            'email' => $email,
        ]);

        return [
            'id' => (int)$patientInsert->fetchColumn(),
            'email' => $email,
            'token' => $this->login($email),
        ];
    }

    private function insertAppointmentAt(
        int $patientId,
        int $doctorId,
        int $scheduleId,
        string $scheduledAt
    ): int {
        $this->assertSyntheticPatientOwnership($patientId);
        $this->assertSyntheticDoctorOwnership($doctorId);
        $this->assertSyntheticScheduleOwnership($scheduleId, $doctorId);
        $statement = $this->database->prepare(
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, booking_source, scheduled_at,
                duration_minutes, status, doctor_schedule_id, room_snapshot
             )
             SELECT :patient_id, d.id, d.primary_specialty_id, 'online', :scheduled_at,
                    20, 'confirmed', :schedule_id, 'Synthetic Test Room'
             FROM doctors d WHERE d.id = :doctor_id
             RETURNING id"
        );
        $statement->execute([
            'patient_id' => $patientId,
            'scheduled_at' => $scheduledAt,
            'schedule_id' => $scheduleId,
            'doctor_id' => $doctorId,
        ]);
        $appointmentId = (int)$statement->fetchColumn();
        if ($appointmentId < 1) {
            throw new \RuntimeException('Synthetic appointment insert returned no ID.');
        }

        return $appointmentId;
    }

    private function setScheduleEnd(int $scheduleId, string $end): void
    {
        $this->assertSyntheticScheduleOwnership($scheduleId);
        if (!array_key_exists($scheduleId, $this->scheduleEndRestorations)) {
            $original = $this->scalar('SELECT end_time FROM doctor_schedules WHERE id = :id', ['id' => $scheduleId]);
            if ($original === false || $original === null) {
                throw new RuntimeException('Cannot capture the synthetic schedule end time.');
            }
            $this->scheduleEndRestorations[$scheduleId] = (string)$original;
        }
        $statement = $this->database->prepare('UPDATE doctor_schedules SET end_time = :end WHERE id = :id');
        $statement->execute(['end' => $end, 'id' => $scheduleId]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Failed to update the synthetic schedule.');
        }
    }

    private function insertConfirmedAppointment(
        int $patientId,
        int $doctorId,
        int $scheduleId
    ): int {
        $base = new DateTimeImmutable('today 06:00', new DateTimeZone('Asia/Ho_Chi_Minh'));
        $scheduledAt = null;
        for ($slot = 0; $slot < 54; $slot++) {
            $candidate = $base->modify('+' . ($slot * 20) . ' minutes')->format('Y-m-d H:i:s');
            $overlaps = $this->scalar(
                "SELECT count(*) FROM appointments
                 WHERE doctor_id = :doctor_id AND status NOT IN ('cancelled', 'no_show')
                   AND scheduled_at < CAST(:scheduled_at AS TIMESTAMP) + INTERVAL '20 minutes'
                   AND scheduled_at + (duration_minutes * INTERVAL '1 minute') > CAST(:scheduled_at AS TIMESTAMP)",
                ['doctor_id' => $doctorId, 'scheduled_at' => $candidate]
            );
            if ((int)$overlaps === 0) {
                $scheduledAt = $candidate;
                break;
            }
        }
        if ($scheduledAt === null) {
            throw new \RuntimeException('No free synthetic appointment slot remains for the test doctor.');
        }

        return $this->insertAppointmentAt($patientId, $doctorId, $scheduleId, $scheduledAt);
    }

    private function scalar(string $sql, array $params = []): mixed
    {
        $statement = $this->database->prepare($sql);
        $statement->execute($params);
        return $statement->fetchColumn();
    }

    private function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
    }
}
