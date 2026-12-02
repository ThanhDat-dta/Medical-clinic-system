<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReceptionPatientManagementIntegrationTest extends TestCase
{
    private string $baseUrl;
    private ?PDO $database = null;
    private string $marker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = rtrim((string)getenv('PHASE3B1_API_BASE_URL'), '/');
        if ($this->baseUrl === '') {
            $this->markTestSkipped('Set PHASE3B1_API_BASE_URL to an isolated synthetic 3B.1 API.');
        }

        $databaseName = (string)getenv('DB_DATABASE');
        if ($databaseName !== '' && stripos($databaseName, 'clinic_booking') !== false) {
            $this->fail('Refusing to run patient API integration tests against clinic_booking.');
        }
        if ($databaseName === '' || !preg_match('/(^|[_-])(test|testing|verify|verification|synthetic)([_-]|$)/i', $databaseName)) {
            $this->markTestSkipped('DB_DATABASE must identify an isolated test/verification database before 3B.1 API tests run.');
        }

        $host = (string)(getenv('DB_HOST') ?: 'postgres');
        $port = (string)(getenv('DB_PORT') ?: '5432');
        $username = (string)getenv('DB_USERNAME');
        $password = (string)getenv('DB_PASSWORD');
        if ($username === '' || $password === '') {
            $this->markTestSkipped('DB_USERNAME and DB_PASSWORD are required for the isolated synthetic test database.');
        }
        $this->database = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $databaseName),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->marker = 'cp3b1-' . bin2hex(random_bytes(6));
    }

    public function testReceptionistUsesAllowlistedDtosAndCanEditOnlyPatientAdministrativeFields(): void
    {
        $admin = $this->login('admin@clinic.local');
        $receptionist = $this->login('receptionist@clinic.local');
        $patientToken = $this->login('patient1@example.com');
        $linkedProfile = $this->request('GET', '/patients/me', null, $patientToken);
        self::assertSame(200, $linkedProfile['status']);
        $linkedId = (int)$linkedProfile['json']['patient']['id'];

        $accountless = $this->createPatient($admin, 'Accountless');
        $accountlessId = (int)$accountless['json']['patient']['id'];
        $accountlessDetail = $this->request('GET', '/admin/patients/' . $accountlessId, null, $receptionist);
        self::assertSame(200, $accountlessDetail['status']);
        self::assertSame(
            ['id', 'patient_code', 'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email', 'user'],
            array_keys($accountlessDetail['json']['patient'])
        );
        self::assertSame([
            'phone' => null,
            'email' => null,
            'has_account' => false,
        ], $accountlessDetail['json']['patient']['user']);
        self::assertArrayNotHasKey('emergency_contacts', $accountlessDetail['json']['patient']);
        self::assertArrayNotHasKey('avatar', $accountlessDetail['json']['patient']);
        self::assertArrayNotHasKey('status', $accountlessDetail['json']['patient']);
        foreach ([
            'medical_history', 'allergies', 'diagnoses', 'clinical_notes', 'prescriptions',
            'lab_orders', 'lab_results', 'medical_images', 'encounter_notes',
            'password_hash', 'access_token', 'refresh_token',
        ] as $forbiddenField) {
            self::assertArrayNotHasKey($forbiddenField, $accountlessDetail['json']['patient']);
        }
        $adminDetail = $this->request('GET', '/admin/patients/' . $accountlessId, null, $admin);
        self::assertSame(200, $adminDetail['status']);
        self::assertArrayHasKey('emergency_contacts', $adminDetail['json']['patient']);

        $linkedDetail = $this->request('GET', '/admin/patients/' . $linkedId, null, $receptionist);
        self::assertSame(200, $linkedDetail['status']);
        self::assertSame(
            ['id', 'patient_code', 'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email', 'user'],
            array_keys($linkedDetail['json']['patient'])
        );
        self::assertTrue($linkedDetail['json']['patient']['user']['has_account']);
        self::assertArrayHasKey('phone', $linkedDetail['json']['patient']['user']);
        self::assertArrayHasKey('email', $linkedDetail['json']['patient']['user']);

        $list = $this->request('POST', '/admin/patients/search', ['query' => $this->marker], $receptionist);
        self::assertSame(200, $list['status']);
        self::assertNotEmpty($list['json']['patients']);
        foreach ($list['json']['patients'] as $patient) {
            self::assertSame(
                ['id', 'patient_code', 'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email', 'user', 'match_reasons'],
                array_keys($patient)
            );
        }
        self::assertSame(403, $this->request('GET', '/admin/patients?status=active', null, $receptionist)['status']);

        $newPhone = '+84 900 ' . random_int(100, 999) . ' ' . random_int(1000, 9999);
        $newEmail = $this->marker . '-contact@example.invalid';
        $changed = $this->request('PATCH', '/admin/patients/' . $accountlessId, [
            'contact_phone' => $newPhone,
            'contact_email' => $newEmail,
            'address' => 'Synthetic updated address',
            'full_name' => 'Synthetic updated ' . $this->marker,
            'date_of_birth' => '1992-05-13',
            'gender' => 'female',
        ], $receptionist);
        self::assertSame(200, $changed['status'], json_encode($changed['json'], JSON_THROW_ON_ERROR));
        self::assertSame($newPhone, $changed['json']['patient']['contact_phone']);
        self::assertSame($newEmail, $changed['json']['patient']['contact_email']);
        self::assertSame('Synthetic updated address', $changed['json']['patient']['address']);
        self::assertSame('Synthetic updated ' . $this->marker, $changed['json']['patient']['full_name']);
        self::assertSame('1992-05-13', $changed['json']['patient']['date_of_birth']);
        self::assertSame('female', $changed['json']['patient']['gender']);

        $accountlessRefreshed = $this->request('GET', '/admin/patients/' . $accountlessId, null, $receptionist);
        self::assertSame($newPhone, $accountlessRefreshed['json']['patient']['contact_phone']);
        self::assertSame($newEmail, $accountlessRefreshed['json']['patient']['contact_email']);

        $originalLinked = $linkedDetail['json']['patient'];
        $newLinkedPhone = '+84 901 ' . random_int(100, 999) . ' ' . random_int(1000, 9999);
        $newLinkedEmail = $this->marker . '-linked@example.invalid';
        try {
            $linkedUpdate = $this->request('PATCH', '/admin/patients/' . $linkedId, [
                'contact_phone' => $newLinkedPhone,
                'contact_email' => $newLinkedEmail,
            ], $receptionist);
            self::assertSame(200, $linkedUpdate['status'], json_encode($linkedUpdate['json'], JSON_THROW_ON_ERROR));
            self::assertSame($newLinkedPhone, $linkedUpdate['json']['patient']['contact_phone']);
            self::assertSame($newLinkedEmail, $linkedUpdate['json']['patient']['contact_email']);
            self::assertSame($originalLinked['user'], $linkedUpdate['json']['patient']['user']);
            self::assertSame($originalLinked['full_name'], $linkedUpdate['json']['patient']['full_name']);

            foreach ([
                ['phone' => '+84 900 000 001'],
                ['email' => 'account@example.invalid'],
                ['user' => ['phone' => '+84 900 000 001']],
                ['user_id' => null],
                ['password' => 'synthetic-secret'],
                ['emergency_contacts' => []],
                ['medical_history' => []],
                ['diagnosis' => 'synthetic diagnosis'],
                ['is_active' => false],
                ['status' => 'inactive'],
                ['role' => 'admin'],
            ] as $forbiddenPatch) {
                $before = $this->request('GET', '/admin/patients/' . $linkedId, null, $receptionist);
                $rejected = $this->request('PATCH', '/admin/patients/' . $linkedId, $forbiddenPatch, $receptionist);
                self::assertSame(422, $rejected['status']);
                $after = $this->request('GET', '/admin/patients/' . $linkedId, null, $receptionist);
                self::assertSame($before['json']['patient'], $after['json']['patient']);
            }

            self::assertSame(422, $this->request('PATCH', '/admin/patients/' . $linkedId, [], $receptionist)['status']);
            self::assertSame(422, $this->request('PATCH', '/admin/patients/' . $linkedId, [
                'contact_phone' => 'invalid-phone',
            ], $receptionist)['status']);
            self::assertSame(422, $this->request('PATCH', '/admin/patients/' . $linkedId, [
                'contact_email' => 'not-an-email',
            ], $receptionist)['status']);
            self::assertSame(422, $this->request('PATCH', '/admin/patients/' . $linkedId, [
                'full_name' => null,
            ], $receptionist)['status']);

            $adminPhoneUpdate = $this->request('PATCH', '/admin/patients/' . $linkedId, [
                'phone' => $originalLinked['user']['phone'],
            ], $admin);
            self::assertSame(200, $adminPhoneUpdate['status']);
        } finally {
            $this->request('PATCH', '/admin/patients/' . $linkedId, [
                'contact_phone' => $originalLinked['contact_phone'],
                'contact_email' => $originalLinked['contact_email'],
            ], $receptionist);
        }
    }

    public function testReceptionistCreateIsDeniedAndAdminLegacyCreateIsIdempotent(): void
    {
        $admin = $this->login('admin@clinic.local');
        $receptionist = $this->login('receptionist@clinic.local');
        $body = $this->patientBody('Admin legacy create');
        $key = $this->marker . '-admin-create';

        self::assertSame(422, $this->request('POST', '/admin/patients', $body, $receptionist, $key)['status']);

        $created = $this->request('POST', '/admin/patients', $body, $admin, $key);
        self::assertSame(201, $created['status'], json_encode($created['json'], JSON_THROW_ON_ERROR));
        self::assertArrayHasKey('id', $created['json']['patient']);
        self::assertTrue($created['json']['warning_snapshot_available']);
        $replay = $this->request('POST', '/admin/patients', $body, $admin, $key);
        self::assertSame(200, $replay['status']);
        self::assertSame($created['json']['patient']['id'], $replay['json']['patient']['id']);
        self::assertTrue($replay['json']['warning_snapshot_available']);

        $changedBody = $body;
        $changedBody['address'] = 'Changed payload';
        self::assertSame(409, $this->request('POST', '/admin/patients', $changedBody, $admin, $key)['status']);
    }

    public function testAdminLegacyCreateReplayEvidenceForDeferredDuplicateWarningSnapshot(): void
    {
        $admin = $this->login('admin@clinic.local');
        $firstBody = $this->patientBody('Duplicate source');
        $first = $this->request(
            'POST',
            '/admin/patients',
            $firstBody,
            $admin,
            $this->marker . '-duplicate-source'
        );
        self::assertSame(201, $first['status']);

        $duplicateBody = $this->patientBody('Duplicate candidate');
        $duplicateBody['contact_phone'] = $firstBody['contact_phone'];
        $duplicateBody['contact_email'] = $firstBody['contact_email'];
        $key = $this->marker . '-duplicate-candidate';
        $created = $this->request('POST', '/admin/patients', $duplicateBody, $admin, $key);
        self::assertSame(201, $created['status']);
        self::assertContains(
            (int)$first['json']['patient']['id'],
            array_column($created['json']['possible_duplicates'], 'id')
        );
        self::assertTrue($created['json']['warning_snapshot_available']);

        $replay = $this->request('POST', '/admin/patients', $duplicateBody, $admin, $key);
        self::assertSame(200, $replay['status']);
        self::assertSame($created['json']['patient']['id'], $replay['json']['patient']['id']);
        self::assertTrue($replay['json']['warning_snapshot_available']);
        self::assertEquals($created['json']['possible_duplicates'], $replay['json']['possible_duplicates']);

        $clearSnapshot = $this->database->prepare(
            "UPDATE clinic_operation_idempotency SET result_snapshot = NULL
             WHERE actor_user_id = (SELECT id FROM users WHERE email = 'admin@clinic.local')
               AND operation = 'create_patient' AND idempotency_key = :key"
        );
        $clearSnapshot->execute(['key' => $key]);
        $legacyReplay = $this->request('POST', '/admin/patients', $duplicateBody, $admin, $key);
        self::assertSame(200, $legacyReplay['status']);
        self::assertSame($created['json']['patient']['id'], $legacyReplay['json']['patient']['id']);
        self::assertFalse($legacyReplay['json']['warning_snapshot_available']);
        self::assertSame([], $legacyReplay['json']['possible_duplicates']);

        $auditCount = $this->database->prepare(
            "SELECT count(*) FROM audit_logs
             WHERE action = 'create_reception_patient' AND entity_type = 'Patient' AND entity_id = :patient_id"
        );
        $auditCount->execute(['patient_id' => $created['json']['patient']['id']]);
        self::assertSame(1, (int)$auditCount->fetchColumn());
        $patientCount = $this->database->prepare(
            'SELECT count(*) FROM patients WHERE id = :patient_id'
        );
        $patientCount->execute(['patient_id' => $created['json']['patient']['id']]);
        self::assertSame(1, (int)$patientCount->fetchColumn());
    }

    public function testPatientAndDoctorCannotAccessAdminPatientEndpointsAndMissingTokenIsUnauthorized(): void
    {
        $patient = $this->login('patient1@example.com');
        $doctor = $this->login('bs.tranvanb@clinic.local');
        $profile = $this->request('GET', '/patients/me', null, $patient);
        self::assertSame(200, $profile['status']);
        $patientId = (int)$profile['json']['patient']['id'];

        self::assertSame(401, $this->request('GET', '/admin/patients/' . $patientId)['status']);
        self::assertSame(403, $this->request('GET', '/admin/patients/' . $patientId, null, $patient)['status']);
        self::assertSame(403, $this->request('GET', '/admin/patients/' . $patientId, null, $doctor)['status']);
        self::assertSame(403, $this->request('PATCH', '/admin/patients/' . $patientId, [
            'address' => 'Synthetic forbidden update',
        ], $patient)['status']);
    }

    public function testAuditMetadataContainsOnlyIdentifiersAndChangedFieldNames(): void
    {
        if ($this->database === null) {
            $this->markTestSkipped('An isolated PostgreSQL connection is required to verify patient audit metadata.');
        }

        $admin = $this->login('admin@clinic.local');
        $receptionist = $this->login('receptionist@clinic.local');
        $body = $this->patientBody('Audit privacy');
        $created = $this->request(
            'POST',
            '/admin/patients',
            $body,
            $admin,
            $this->marker . '-audit-create'
        );
        self::assertSame(201, $created['status']);
        $patientId = (int)$created['json']['patient']['id'];
        $syntheticValues = [
            $body['full_name'],
            $body['contact_phone'],
            $body['contact_email'],
            $body['date_of_birth'],
        ];

        $detail = $this->request('GET', '/admin/patients/' . $patientId, null, $receptionist);
        self::assertSame(200, $detail['status']);
        $this->request('PATCH', '/admin/patients/' . $patientId, [
            'contact_phone' => '+84 902 ' . random_int(100, 999) . ' ' . random_int(1000, 9999),
            'contact_email' => $this->marker . '-audit-updated@example.invalid',
        ], $receptionist);

        $statement = $this->database->prepare(
            "SELECT action, metadata::text AS metadata
             FROM audit_logs
             WHERE entity_type = 'Patient' AND entity_id = :patient_id
               AND action IN ('create_reception_patient', 'view_patient_profile', 'update_patient_profile')
             ORDER BY id DESC LIMIT 10"
        );
        $statement->execute(['patient_id' => $patientId]);
        $entries = $statement->fetchAll(PDO::FETCH_ASSOC);
        self::assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $metadata = json_decode((string)$entry['metadata'], true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('request_id', $metadata);
            self::assertNotEmpty($metadata['request_id']);
            $serialized = json_encode($metadata, JSON_THROW_ON_ERROR);
            foreach ($syntheticValues as $value) {
                if ($value !== null && $value !== '') {
                    self::assertStringNotContainsString((string)$value, $serialized);
                }
            }
            self::assertArrayNotHasKey('old_values', $metadata);
            self::assertArrayNotHasKey('new_values', $metadata);
            if ($entry['action'] === 'update_patient_profile') {
                self::assertSame(['contact_phone', 'contact_email'], $metadata['changed_fields']);
                self::assertSame('success', $metadata['outcome']);
            } elseif ($entry['action'] === 'create_reception_patient') {
                self::assertSame('created', $metadata['outcome']);
                self::assertSame('reception', $metadata['source']);
            }
        }
    }

    private function createPatient(string $token, string $suffix): array
    {
        return $this->request(
            'POST',
            '/admin/patients',
            $this->patientBody($suffix),
            $token,
            $this->marker . '-' . bin2hex(random_bytes(6))
        );
    }

    private function patientBody(string $suffix): array
    {
        return [
            'full_name' => 'Synthetic ' . $suffix . ' ' . $this->marker,
            'date_of_birth' => '1991-04-12',
            'gender' => 'other',
            'address' => 'Synthetic test address',
            'contact_phone' => '+84 900 ' . random_int(100, 999) . ' ' . random_int(1000, 9999),
            'contact_email' => $this->marker . '-' . bin2hex(random_bytes(4)) . '@example.invalid',
        ];
    }

    private function login(string $email): string
    {
        $response = $this->request('POST', '/auth/login', [
            'email' => $email,
            'password' => 'Password@123',
        ]);
        self::assertSame(200, $response['status'], json_encode($response['json'], JSON_THROW_ON_ERROR));
        self::assertNotEmpty($response['json']['token']);

        return (string)$response['json']['token'];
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
