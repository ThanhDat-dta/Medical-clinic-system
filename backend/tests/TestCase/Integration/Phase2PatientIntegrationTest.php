<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class Phase2PatientIntegrationTest extends TestCase
{
    private string $baseUrl;
    private ?PDO $database = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = rtrim((string)getenv('PHASE2_API_BASE_URL'), '/');
        if ($this->baseUrl === '') {
            $this->markTestSkipped('Set PHASE2_API_BASE_URL to an isolated synthetic API to run Phase 2 integration tests.');
        }
        $host = getenv('DB_HOST');
        $database = getenv('DB_DATABASE');
        $username = getenv('DB_USERNAME');
        $password = getenv('DB_PASSWORD');
        if ($host !== false && $database !== false && $username !== false && $password !== false) {
            $port = (string)(getenv('DB_PORT') ?: '5432');
            $this->database = new PDO(
                sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database),
                $username,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        }
    }

    public function testPatientCanMaintainOnlyUnverifiedSelfReportedHistoryAndAllergies(): void
    {
        $patientToken = $this->login('patient1@example.com');
        $otherPatientToken = $this->login('patient2@example.com');
        $profile = $this->request('GET', '/patients/me', null, $patientToken);
        self::assertSame(200, $profile['status']);
        self::assertMatchesRegularExpression('/^PT-[0-9]{8}$/', $profile['json']['patient']['patient_code']);
        self::assertArrayNotHasKey('password_hash', $profile['json']['patient']['user']);
        self::assertArrayNotHasKey('role', $profile['json']['patient']['user']);
        $patientId = (int)$profile['json']['patient']['id'];

        $marker = bin2hex(random_bytes(6));
        $created = $this->request('POST', '/patients/me/medical-history', [
            'condition_name' => 'Synthetic patient history ' . $marker,
            'history_type' => 'condition',
            'notes' => 'Synthetic unverified entry.',
            'patient_id' => $patientId + 1,
            'source' => 'clinician_recorded',
            'verification_status' => 'verified',
            'verified_by' => 1,
        ], $patientToken);
        self::assertSame(201, $created['status']);
        self::assertSame($patientId, (int)$created['json']['medical_history']['patient_id']);
        self::assertSame('patient_reported', $created['json']['medical_history']['source']);
        self::assertSame('unverified', $created['json']['medical_history']['verification_status']);
        $historyId = (int)$created['json']['medical_history']['id'];
        $ownHistory = $this->request('GET', '/patients/me/medical-history', null, $patientToken);
        self::assertContains($historyId, array_column($ownHistory['json']['medical_history'], 'id'));

        self::assertSame(409, $this->request('POST', '/patients/me/medical-history', [
            'condition_name' => 'synthetic patient history ' . $marker,
            'history_type' => 'condition',
        ], $patientToken)['status']);
        self::assertSame(422, $this->request('POST', '/patients/me/medical-history', [
            'condition_name' => '',
            'history_type' => 'invalid',
        ], $patientToken)['status']);
        self::assertSame(404, $this->request('PATCH', '/patients/me/medical-history/' . $historyId, [
            'notes' => 'Cross-patient attempt.',
        ], $otherPatientToken)['status']);
        $sessionCheck = $this->request('GET', '/patients/me', null, $patientToken);
        self::assertSame(200, $sessionCheck['status'], json_encode($sessionCheck['json'], JSON_THROW_ON_ERROR));

        $updated = $this->request('PATCH', '/patients/me/medical-history/' . $historyId, [
            'notes' => 'Updated synthetic patient report.',
            'source' => 'clinician_recorded',
            'verification_status' => 'verified',
        ], $patientToken);
        self::assertSame(200, $updated['status'], json_encode($updated['json'], JSON_THROW_ON_ERROR));
        self::assertSame('patient_reported', $updated['json']['medical_history']['source']);
        self::assertSame('unverified', $updated['json']['medical_history']['verification_status']);

        $allergen = 'Synthetic allergen ' . $marker;
        $allergy = $this->request('POST', '/patients/me/allergies', [
            'allergen' => $allergen,
            'reaction' => 'Synthetic test reaction',
        ], $patientToken);
        self::assertSame(201, $allergy['status']);
        self::assertSame('patient_reported', $allergy['json']['allergy']['source']);
        self::assertSame('unverified', $allergy['json']['allergy']['verification_status']);
        $allergyId = (int)$allergy['json']['allergy']['id'];
        self::assertSame(409, $this->request('POST', '/patients/me/allergies', [
            'allergen' => mb_strtoupper($allergen),
        ], $patientToken)['status']);
        self::assertSame(404, $this->request('PATCH', '/patients/me/allergies/' . $allergyId, [
            'reaction' => 'Cross-patient attempt.',
        ], $otherPatientToken)['status']);

        $otherHistory = $this->request('GET', '/patients/me/medical-history', null, $otherPatientToken);
        self::assertSame(200, $otherHistory['status']);
        self::assertNotContains($historyId, array_column($otherHistory['json']['medical_history'], 'id'));
        self::assertSame(403, $this->request('GET', '/patients/me/medical-history', null, $this->login('admin@clinic.local'))['status']);
    }

    public function testPatientDirectoryIsPagedAndLimitedToAdministrativeFields(): void
    {
        $adminToken = $this->login('admin@clinic.local');
        $receptionistToken = $this->login('receptionist@clinic.local');
        $patientToken = $this->login('patient1@example.com');

        $directory = $this->request('GET', '/admin/patients?page=1&page_size=2', null, $adminToken);
        self::assertSame(200, $directory['status']);
        self::assertLessThanOrEqual(2, count($directory['json']['patients']));
        self::assertGreaterThanOrEqual(3, $directory['json']['pagination']['total']);
        self::assertArrayHasKey('patient_code', $directory['json']['patients'][0]);
        self::assertArrayNotHasKey('patient_medical_history', $directory['json']['patients'][0]);
        self::assertArrayNotHasKey('patient_allergies', $directory['json']['patients'][0]);

        $searched = $this->request('POST', '/admin/patients/search', [
            'query' => 'patient1@example.com',
        ], $receptionistToken);
        self::assertSame(200, $searched['status']);
        self::assertSame('patient1@example.com', $searched['json']['patients'][0]['user']['email']);
        self::assertSame(403, $this->request('GET', '/admin/patients?search=patient1%40example.com', null, $receptionistToken)['status']);
        self::assertSame(403, $this->request('GET', '/admin/patients', null, $patientToken)['status']);
        self::assertSame(422, $this->request('GET', '/admin/patients?page=0', null, $adminToken)['status']);
    }

    public function testDoctorPatientAccessRequiresAnActiveScopedAppointment(): void
    {
        $patientToken = $this->login('patient1@example.com');
        $doctorToken = $this->login('bs.tranvanb@clinic.local');
        $otherDoctorToken = $this->login('bs.nguyenthic@clinic.local');
        $profile = $this->request('GET', '/patients/me', null, $patientToken);
        self::assertSame(200, $profile['status']);
        $patientId = (int)$profile['json']['patient']['id'];
        $date = (new DateTimeImmutable('next monday', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
        $availability = $this->request('GET', '/doctors/1/available-slots?date=' . rawurlencode($date));
        self::assertSame(200, $availability['status']);
        $slot = $availability['json']['slots'][0] ?? null;
        self::assertNotNull($slot, 'Synthetic fixture must have an available future appointment slot.');

        $appointment = null;
        try {
            $created = $this->request('POST', '/appointments', [
                'doctor_id' => 1,
                'specialty_id' => 1,
                'appointment_type' => 'regular',
                'scheduled_at' => $slot['start'],
                'phone' => '0911111111',
                'patient_note' => 'Synthetic Phase 2 patient-scope test.',
            ], $patientToken, 'phase2-patient-scope-' . bin2hex(random_bytes(8)));
            self::assertSame(201, $created['status']);
            $appointment = (int)$created['json']['appointment']['id'];

            $doctorPatients = $this->request('GET', '/doctor/patients?search=' . rawurlencode((string)$profile['json']['patient']['patient_code']), null, $doctorToken);
            self::assertSame(200, $doctorPatients['status']);
            self::assertContains($patientId, array_map(
                static fn(array $patient): int => (int)$patient['id'],
                $doctorPatients['json']['patients']
            ));

            self::assertSame(200, $this->request('GET', '/doctor/patients/' . $patientId, null, $doctorToken)['status']);
            self::assertSame(404, $this->request('GET', '/doctor/patients/' . $patientId, null, $otherDoctorToken)['status']);
            $doctorEntry = $this->request('POST', '/doctor/patients/' . $patientId . '/medical-history', [
                'condition_name' => 'Synthetic clinician-recorded entry',
                'history_type' => 'condition',
                'notes' => 'Entered by the scoped treating doctor.',
            ], $doctorToken);
            self::assertSame(201, $doctorEntry['status']);
            self::assertSame('clinician_recorded', $doctorEntry['json']['medical_history']['source']);
            self::assertSame('verified', $doctorEntry['json']['medical_history']['verification_status']);

            $allergy = $this->request('POST', '/patients/me/allergies', [
                'allergen' => 'Synthetic allergy for doctor verification ' . bin2hex(random_bytes(5)),
            ], $patientToken);
            self::assertSame(201, $allergy['status']);
            $allergyId = (int)$allergy['json']['allergy']['id'];
            $verifiedAllergy = $this->request('PATCH', '/doctor/patients/' . $patientId . '/allergies/' . $allergyId . '/verify', [], $doctorToken);
            self::assertSame(200, $verifiedAllergy['status']);
            self::assertSame('verified', $verifiedAllergy['json']['allergy']['verification_status']);

            $doctorHistory = $this->request('POST', '/doctor/patients/' . $patientId . '/medical-history', [
                'condition_name' => 'Out-of-scope synthetic entry',
                'history_type' => 'condition',
            ], $otherDoctorToken);
            self::assertSame(404, $doctorHistory['status']);

            $patientHistory = $this->request('POST', '/patients/me/medical-history', [
                'condition_name' => 'Synthetic clinician verification ' . bin2hex(random_bytes(6)),
                'history_type' => 'medical_note',
            ], $patientToken);
            self::assertSame(201, $patientHistory['status']);
            $historyId = (int)$patientHistory['json']['medical_history']['id'];
            $verified = $this->request('PATCH', '/doctor/patients/' . $patientId . '/medical-history/' . $historyId . '/verify', [], $doctorToken);
            self::assertSame(200, $verified['status']);
            self::assertSame('patient_reported', $verified['json']['medical_history']['source']);
            self::assertSame('verified', $verified['json']['medical_history']['verification_status']);
            self::assertSame(403, $this->request('PATCH', '/patients/me/medical-history/' . $historyId, [
                'notes' => 'Patient cannot overwrite a verified entry.',
            ], $patientToken)['status']);
        } finally {
            if ($appointment !== null) {
                $this->request('PATCH', '/appointments/' . $appointment . '/cancel', [
                    'reason' => 'Synthetic Phase 2 test cleanup.',
                ], $patientToken);
            }
        }
    }

    public function testPatientEncountersExposeOnlyTheirCompletedVisitsAndPublishedResults(): void
    {
        $patientOne = $this->login('patient1@example.com');
        $patientTwo = $this->login('patient2@example.com');
        [$publicDiagnosis, $privateDiagnosis] = $this->seedLegacyEncounterFixtures();
        $one = $this->request('GET', '/patients/me/encounters', null, $patientOne);
        $two = $this->request('GET', '/patients/me/encounters', null, $patientTwo);
        self::assertSame(200, $one['status']);
        self::assertSame(200, $two['status']);

        $patientOneDiagnoses = array_column(array_filter(array_column($one['json']['encounters'], 'medical_record')), 'diagnosis');
        $patientTwoDiagnoses = array_column(array_filter(array_column($two['json']['encounters'], 'medical_record')), 'diagnosis');
        self::assertContains($publicDiagnosis, $patientOneDiagnoses, json_encode($one['json']['encounters'], JSON_THROW_ON_ERROR));
        self::assertNotContains($privateDiagnosis, $patientOneDiagnoses);
        self::assertNotContains($publicDiagnosis, $patientTwoDiagnoses);
    }

    private function login(string $email): string
    {
        $response = $this->request('POST', '/auth/login', [
            'email' => $email,
            'password' => 'Password@123',
        ]);
        self::assertSame(200, $response['status']);
        self::assertNotEmpty($response['json']['token']);

        return $response['json']['token'];
    }

    private function seedLegacyEncounterFixtures(): array
    {
        if ($this->database === null) {
            return ['PHASE2_SYNTHETIC_PUBLISHED_RESULT', 'PHASE2_SYNTHETIC_UNPUBLISHED_RESULT'];
        }

        $patients = $this->database->prepare(
            'SELECT p.id FROM patients p
             JOIN users u ON u.id = p.user_id
             WHERE u.email = :email'
        );
        $patients->execute(['email' => 'patient1@example.com']);
        $patientId = (int)$patients->fetchColumn();
        $doctor = $this->database->prepare(
            'SELECT d.id, d.primary_specialty_id, u.id AS user_id
             FROM doctors d
             JOIN users u ON u.id = d.user_id
             WHERE u.email = :email'
        );
        $doctor->execute(['email' => 'bs.tranvanb@clinic.local']);
        $doctorData = $doctor->fetch(PDO::FETCH_ASSOC);
        if ($patientId < 1 || !$doctorData) {
            throw new RuntimeException('Synthetic Phase 2 patient or doctor fixture is missing.');
        }

        $date = null;
        $dayCapacity = $this->database->prepare(
            "SELECT count(*) FROM appointments
             WHERE status NOT IN ('cancelled', 'no_show')
               AND scheduled_at >= CAST(:day_start AS DATE)
               AND scheduled_at < CAST(:day_end AS DATE) + INTERVAL '1 day'"
        );
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $candidate = (new DateTimeImmutable('2000-01-01', new DateTimeZone('UTC')))
                ->modify('+' . random_int(0, 9000) . ' days')
                ->format('Y-m-d');
            $dayCapacity->execute(['day_start' => $candidate, 'day_end' => $candidate]);
            if ((int)$dayCapacity->fetchColumn() === 0) {
                $date = $candidate;
                break;
            }
        }
        if ($date === null) {
            throw new RuntimeException('Could not allocate a free synthetic historical appointment date.');
        }

        $marker = bin2hex(random_bytes(6));
        $publicDiagnosis = 'PHASE2_SYNTHETIC_PUBLISHED_RESULT_' . $marker;
        $privateDiagnosis = 'PHASE2_SYNTHETIC_UNPUBLISHED_RESULT_' . $marker;
        $appointment = $this->database->prepare(
            "INSERT INTO appointments (
                patient_id, doctor_id, specialty_id, scheduled_at, duration_minutes,
                status, completed_at, patient_note
             ) VALUES (
                :patient_id, :doctor_id, :specialty_id, :scheduled_at, 20,
                'completed', :completed_at,
                'Synthetic legacy encounter history fixture.'
             )
             RETURNING id"
        );
        $record = $this->database->prepare(
            "INSERT INTO medical_records (
                appointment_id, doctor_id, diagnosis, is_published, published_at,
                record_status, confirmed_at, confirmed_by, legacy_imported
             ) VALUES (
                :appointment_id, :doctor_id, :diagnosis, :is_published, :published_at,
                :record_status, :confirmed_at, :confirmed_by, TRUE
             )"
        );
        foreach ([
            ['time' => '08:00:00', 'diagnosis' => $publicDiagnosis, 'published' => true],
            ['time' => '09:00:00', 'diagnosis' => $privateDiagnosis, 'published' => false],
        ] as $fixture) {
            $scheduledAt = $date . ' ' . $fixture['time'];
            $appointment->execute([
                'patient_id' => $patientId,
                'doctor_id' => (int)$doctorData['id'],
                'specialty_id' => $doctorData['primary_specialty_id'],
                'scheduled_at' => $scheduledAt,
                'completed_at' => (new DateTimeImmutable($scheduledAt, new DateTimeZone('UTC')))
                    ->modify('+20 minutes')
                    ->format('Y-m-d H:i:s'),
            ]);
            $appointmentId = (int)$appointment->fetchColumn();
            $record->execute([
                'appointment_id' => $appointmentId,
                'doctor_id' => (int)$doctorData['id'],
                'diagnosis' => $fixture['diagnosis'],
                'is_published' => $fixture['published'] ? 'true' : 'false',
                'published_at' => $fixture['published'] ? $scheduledAt : null,
                'record_status' => $fixture['published'] ? 'confirmed' : 'draft',
                'confirmed_at' => $fixture['published'] ? $scheduledAt : null,
                'confirmed_by' => $fixture['published'] ? (int)$doctorData['user_id'] : null,
            ]);
        }

        return [$publicDiagnosis, $privateDiagnosis];
    }

    private function request(
        string $method,
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?string $idempotencyKey = null
    ): array {
        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => 20,
            ],
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options['http']['header'] = implode("\r\n", $headers);
            $options['http']['content'] = json_encode($body, JSON_THROW_ON_ERROR);
        }

        $context = stream_context_create($options);
        $response = file_get_contents($this->baseUrl . $path, false, $context);
        if ($response === false) {
            $error = error_get_last();
            throw new RuntimeException('API request failed: ' . ($error['message'] ?? 'unknown error'));
        }
        $statusLine = $http_response_header[0] ?? '';
        if (!preg_match('/\s(\d{3})\s/', $statusLine, $matches)) {
            throw new RuntimeException('API response did not contain an HTTP status.');
        }

        return [
            'status' => (int)$matches[1],
            'json' => json_decode($response, true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
