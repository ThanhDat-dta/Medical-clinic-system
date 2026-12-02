<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PatientDuplicateDetectionIntegrationTest extends TestCase
{
    private string $baseUrl;
    private ?PDO $database = null;
    private string $marker;
    private string $secondReceptionistEmail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = rtrim((string)getenv('PHASE3B2_API_BASE_URL'), '/');
        if ($this->baseUrl === '') {
            $this->markTestSkipped('Set PHASE3B2_API_BASE_URL to an isolated synthetic 3B.2 API.');
        }

        $databaseName = (string)getenv('DB_DATABASE');
        if ($databaseName !== '' && stripos($databaseName, 'clinic_booking') !== false) {
            $this->fail('Refusing to run patient duplicate tests against clinic_booking.');
        }
        if ($databaseName === '' || !preg_match('/(^|[_-])(test|testing|verify|verification|synthetic)([_-]|$)/i', $databaseName)) {
            $this->markTestSkipped('DB_DATABASE must identify an isolated test/verification database.');
        }
        $username = (string)getenv('DB_USERNAME');
        $password = (string)getenv('DB_PASSWORD');
        if ($username === '' || $password === '') {
            $this->markTestSkipped('DB_USERNAME and DB_PASSWORD are required for isolated PostgreSQL tests.');
        }

        $this->database = new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                (string)(getenv('DB_HOST') ?: 'postgres'),
                (string)(getenv('DB_PORT') ?: '5432'),
                $databaseName
            ),
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->marker = 'cp3b2-' . bin2hex(random_bytes(6));
        $this->secondReceptionistEmail = $this->marker . '@example.invalid';
        $statement = $this->database->prepare(
            "INSERT INTO users (email, password_hash, role, email_verified_at, is_active)
             VALUES (:email, :password_hash, 'receptionist', NOW(), TRUE)"
        );
        $statement->execute([
            'email' => $this->secondReceptionistEmail,
            'password_hash' => password_hash('Password@123', PASSWORD_BCRYPT),
        ]);
    }

    public function testPostSearchMatchingAndRoleBoundaries(): void
    {
        $admin = $this->login('admin@clinic.local');
        $receptionist = $this->login('receptionist@clinic.local');
        $body = $this->patientBody('Literal %_ Vietnamese Nguyễn');
        $created = $this->request(
            'POST',
            '/admin/patients',
            $body,
            $admin,
            $this->marker . '-source'
        );
        self::assertSame(201, $created['status']);
        $patient = $created['json']['patient'];
        $patientId = (int)$patient['id'];
        $dob = (string)$patient['date_of_birth'];

        $before = $this->patientCount();
        $byCode = $this->search($receptionist, ['patient_code' => $patient['patient_code']]);
        self::assertSame(200, $byCode['status']);
        self::assertSame([$patientId], array_column($byCode['json']['patients'], 'id'));
        self::assertContains('patient_code', $byCode['json']['patients'][0]['match_reasons']);
        self::assertSame([], $this->search($receptionist, [
            'patient_code' => substr((string)$patient['patient_code'], 0, 7),
        ])['json']['patients']);

        $normalizedPhone = str_replace([' ', '-'], '', $body['contact_phone']);
        $byPhone = $this->search($receptionist, ['contact_phone' => $normalizedPhone]);
        self::assertSame([$patientId], array_column($byPhone['json']['patients'], 'id'));
        self::assertContains('contact_phone', $byPhone['json']['patients'][0]['match_reasons']);
        $byEmail = $this->search($receptionist, ['contact_email' => strtoupper($body['contact_email'])]);
        self::assertSame([$patientId], array_column($byEmail['json']['patients'], 'id'));
        self::assertContains('contact_email', $byEmail['json']['patients'][0]['match_reasons']);

        $decomposedName = "  SYNTHETIC LITERAL %_ VIETNAMESE NGUYE\u{0302}\u{0303}N  " . $this->marker;
        $byIdentity = $this->search($receptionist, [
            'full_name' => $decomposedName,
            'date_of_birth' => $dob,
            'gender' => 'male',
        ]);
        self::assertSame([$patientId], array_column($byIdentity['json']['patients'], 'id'));
        self::assertContains('name_dob', $byIdentity['json']['patients'][0]['match_reasons']);
        self::assertNotEmpty($byIdentity['json']['review_token']);
        self::assertSame(0, $this->search($receptionist, [
            'full_name' => $decomposedName,
            'date_of_birth' => '1990-04-13',
        ])['json']['pagination']['total']);
        self::assertSame(0, $this->search($receptionist, [
            'full_name' => $decomposedName,
            'date_of_birth' => $dob,
            'gender' => 'female',
        ])['json']['pagination']['total']);

        $literalWildcard = $this->search($receptionist, ['query' => '%_ Vietnamese Nguyễn ' . $this->marker]);
        self::assertSame([$patientId], array_column($literalWildcard['json']['patients'], 'id'));
        self::assertArrayNotHasKey('review_token', $byCode['json']);
        self::assertSame($before, $this->patientCount(), 'POST search must not mutate patients.');

        self::assertSame(403, $this->request('GET', '/admin/patients?search=' . rawurlencode($this->marker), null, $receptionist)['status']);
        self::assertSame(403, $this->request('POST', '/admin/patients/search', ['query' => $this->marker], $admin)['status']);
        self::assertSame(401, $this->request('POST', '/admin/patients/search', ['query' => $this->marker])['status']);
        self::assertSame(422, $this->search($receptionist, [])['status']);
        self::assertSame(422, $this->search($receptionist, ['query' => 'x', 'limit' => 101])['status']);
        self::assertSame(422, $this->search($receptionist, ['query' => $this->marker, 'unsupported' => true])['status']);

        $audit = $this->database->prepare(
            "SELECT metadata::text FROM audit_logs
             WHERE action = 'search_patient_directory' AND user_id = (
                 SELECT id FROM users WHERE email = 'receptionist@clinic.local'
             )
             ORDER BY id DESC LIMIT 1"
        );
        $audit->execute();
        $metadata = (string)$audit->fetchColumn();
        self::assertNotSame('', $metadata);
        foreach ([$this->marker, $body['full_name'], $body['contact_phone'], $body['contact_email'], $dob] as $privateValue) {
            self::assertStringNotContainsString((string)$privateValue, $metadata);
        }
    }

    public function testReviewTokenCompletenessCreateReplayAndSnapshot(): void
    {
        $admin = $this->login('admin@clinic.local');
        $receptionist = $this->login('receptionist@clinic.local');
        $body = $this->patientBody('Reviewed duplicate');
        $source = $this->request('POST', '/admin/patients', $body, $admin, $this->marker . '-source');
        self::assertSame(201, $source['status']);

        $reviewCriteria = $this->reviewCriteria($body);
        $review = $this->search($receptionist, $reviewCriteria);
        self::assertSame(200, $review['status']);
        self::assertCount(1, $review['json']['patients']);
        $candidateId = (int)$review['json']['patients'][0]['id'];
        $create = $this->receptionCreateBody($body, $reviewCriteria, $review['json']['review_token'], [$candidateId]);
        $key = $this->marker . '-reception-create';

        self::assertSame(409, $this->request('POST', '/admin/patients', $this->withReviewedIds($create, []), $receptionist, $key)['status']);
        self::assertSame(409, $this->request('POST', '/admin/patients', $this->withReviewedIds($create, [$candidateId, $candidateId + 999999]), $receptionist, $key)['status']);
        self::assertSame(422, $this->request('POST', '/admin/patients', $this->withToken($create, $this->tamperToken($create['review_token'])), $receptionist, $key)['status']);

        $expired = $this->withToken($create, $this->expiredToken($create['review_token']));
        self::assertSame(422, $this->request('POST', '/admin/patients', $expired, $receptionist, $this->marker . '-expired-token')['status']);
        $secondReceptionist = $this->login($this->secondReceptionistEmail);
        self::assertSame(422, $this->request('POST', '/admin/patients', $create, $secondReceptionist, $this->marker . '-wrong-actor')['status']);

        $withoutAttestation = $create;
        unset($withoutAttestation['identity_verification']);
        self::assertSame(422, $this->request('POST', '/admin/patients', $withoutAttestation, $receptionist, $this->marker . '-no-attestation')['status']);

        $created = $this->request('POST', '/admin/patients', $create, $receptionist, $key);
        self::assertSame(201, $created['status'], json_encode($created['json'], JSON_THROW_ON_ERROR));
        self::assertSame([$candidateId], array_column($created['json']['possible_duplicates'], 'id'));
        self::assertTrue($created['json']['warning_snapshot_available']);
        self::assertSame(
            ['id', 'patient_code', 'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email', 'user'],
            array_keys($created['json']['patient'])
        );
        self::assertFalse($created['json']['patient']['user']['has_account']);
        foreach (['emergency_contacts', 'medical_history', 'allergies', 'diagnoses', 'clinical_notes', 'prescriptions', 'lab_results', 'password_hash'] as $forbidden) {
            self::assertArrayNotHasKey($forbidden, $created['json']['patient']);
        }

        $replay = $this->request('POST', '/admin/patients', $create, $receptionist, $key);
        self::assertSame(200, $replay['status']);
        self::assertSame($created['json']['patient']['id'], $replay['json']['patient']['id']);
        self::assertTrue($replay['json']['warning_snapshot_available']);
        self::assertEquals($created['json']['possible_duplicates'], $replay['json']['possible_duplicates']);
        self::assertSame(1, $this->patientCreateAuditCount((int)$created['json']['patient']['id']));
        self::assertSame(2, $this->patientCountByName($body['full_name']));

        $changed = $create;
        $changed['address'] .= ' changed';
        self::assertSame(409, $this->request('POST', '/admin/patients', $changed, $receptionist, $key)['status']);

        $row = $this->database->prepare(
            "SELECT result_snapshot::text FROM clinic_operation_idempotency
             WHERE actor_user_id = (SELECT id FROM users WHERE email = 'receptionist@clinic.local')
               AND operation = 'create_patient' AND idempotency_key = :key"
        );
        $row->execute(['key' => $key]);
        self::assertEquals(
            $created['json']['possible_duplicates'],
            json_decode((string)$row->fetchColumn(), true, flags: JSON_THROW_ON_ERROR)
        );
    }

    public function testCandidateSnapshotChangeRejectsCreateWithoutPartialInsert(): void
    {
        $admin = $this->login('admin@clinic.local');
        $receptionist = $this->login('receptionist@clinic.local');
        $source = $this->patientBody('Candidate before mutation');
        $sourceCreated = $this->request('POST', '/admin/patients', $source, $admin, $this->marker . '-candidate');
        self::assertSame(201, $sourceCreated['status']);

        $newPatient = $this->patientBody('Candidate after mutation');
        $newPatient['contact_phone'] = $source['contact_phone'];
        $newPatient['contact_email'] = $this->marker . '-new@example.invalid';
        $criteria = $this->reviewCriteria($newPatient);
        $review = $this->search($receptionist, $criteria);
        self::assertSame([(int)$sourceCreated['json']['patient']['id']], array_column($review['json']['patients'], 'id'));
        $create = $this->receptionCreateBody($newPatient, $criteria, $review['json']['review_token'], [
            (int)$sourceCreated['json']['patient']['id'],
        ]);

        $statement = $this->database->prepare('UPDATE patients SET contact_phone = :phone WHERE id = :id');
        $statement->execute([
            'phone' => '+84 900 ' . random_int(100, 999) . ' ' . random_int(1000, 9999),
            'id' => $sourceCreated['json']['patient']['id'],
        ]);
        $before = $this->patientCountByName($newPatient['full_name']);
        $response = $this->request('POST', '/admin/patients', $create, $receptionist, $this->marker . '-stale');
        self::assertSame(409, $response['status']);
        self::assertSame($before, $this->patientCountByName($newPatient['full_name']));
        self::assertSame(0, $this->idempotencyCount($this->marker . '-stale'));
    }

    public function testReviewModeDoesNotIssueTokenForTruncatedCandidateSetsAndRequiresRepresentativeAttestation(): void
    {
        $receptionist = $this->login('receptionist@clinic.local');
        $overLimitName = 'Synthetic over-limit ' . $this->marker;
        $insert = $this->database->prepare(
            "INSERT INTO patients (user_id, full_name, date_of_birth)
             SELECT NULL, :full_name, '1990-04-12'::date FROM generate_series(1, 101)"
        );
        $insert->execute(['full_name' => $overLimitName]);
        $overLimit = $this->search($receptionist, [
            'full_name' => $overLimitName,
            'date_of_birth' => '1990-04-12',
        ]);
        self::assertSame(422, $overLimit['status']);
        self::assertArrayNotHasKey('review_token', $overLimit['json']);

        $child = $this->patientBody('Representative verification');
        $child['date_of_birth'] = '2015-04-12';
        $criteria = $this->reviewCriteria($child);
        $review = $this->search($receptionist, $criteria);
        self::assertSame(0, $review['json']['pagination']['total']);
        $create = $this->receptionCreateBody($child, $criteria, $review['json']['review_token'], []);
        self::assertSame(422, $this->request(
            'POST',
            '/admin/patients',
            $create,
            $receptionist,
            $this->marker . '-minor-no-representative'
        )['status']);

        $create['identity_verification']['representative'] = [
            'identity_confirmed' => true,
            'relationship_confirmed' => true,
        ];
        $created = $this->request(
            'POST',
            '/admin/patients',
            $create,
            $receptionist,
            $this->marker . '-minor-with-representative'
        );
        self::assertSame(201, $created['status'], json_encode($created['json'], JSON_THROW_ON_ERROR));
    }

    public function testTwoReceptionistsCreatingSameIdentityAreSerializedOnPostgres(): void
    {
        $firstToken = $this->login('receptionist@clinic.local');
        $secondToken = $this->login($this->secondReceptionistEmail);
        $body = $this->patientBody('Concurrent identity');
        $criteria = $this->reviewCriteria($body);
        $firstReview = $this->search($firstToken, $criteria);
        $secondReview = $this->search($secondToken, $criteria);
        self::assertSame(0, $firstReview['json']['pagination']['total']);
        self::assertSame(0, $secondReview['json']['pagination']['total']);
        $firstCreate = $this->receptionCreateBody($body, $criteria, $firstReview['json']['review_token'], []);
        $secondCreate = $this->receptionCreateBody($body, $criteria, $secondReview['json']['review_token'], []);

        $responses = $this->concurrent([
            [
                'url' => $this->baseUrl . '/admin/patients',
                'token' => $firstToken,
                'key' => $this->marker . '-race-a',
                'body' => $firstCreate,
            ],
            [
                'url' => $this->baseUrl . '/admin/patients',
                'token' => $secondToken,
                'key' => $this->marker . '-race-b',
                'body' => $secondCreate,
            ],
        ]);
        self::assertSame([201, 409], array_column($responses, 'status'));
        self::assertSame(1, $this->patientCountByName($body['full_name']));

        $idempotentBody = $this->patientBody('Same key concurrency');
        $idempotentCriteria = $this->reviewCriteria($idempotentBody);
        $idempotentReview = $this->search($firstToken, $idempotentCriteria);
        $idempotentCreate = $this->receptionCreateBody(
            $idempotentBody,
            $idempotentCriteria,
            $idempotentReview['json']['review_token'],
            []
        );
        $idempotencyKey = $this->marker . '-same-key-race';
        $replays = $this->concurrent([
            [
                'url' => $this->baseUrl . '/admin/patients',
                'token' => $firstToken,
                'key' => $idempotencyKey,
                'body' => $idempotentCreate,
            ],
            [
                'url' => $this->baseUrl . '/admin/patients',
                'token' => $firstToken,
                'key' => $idempotencyKey,
                'body' => $idempotentCreate,
            ],
        ]);
        self::assertSame([200, 201], array_column($replays, 'status'));
        self::assertSame($replays[0]['json']['patient']['id'], $replays[1]['json']['patient']['id']);
        self::assertSame([true, true], array_column(array_column($replays, 'json'), 'warning_snapshot_available'));
        self::assertSame($replays[0]['json']['possible_duplicates'], $replays[1]['json']['possible_duplicates']);
        self::assertSame(1, $this->patientCountByName($idempotentBody['full_name']));
    }

    private function search(string $token, array $criteria): array
    {
        return $this->request('POST', '/admin/patients/search', $criteria, $token);
    }

    private function reviewCriteria(array $patient): array
    {
        return [
            'full_name' => $patient['full_name'],
            'date_of_birth' => $patient['date_of_birth'],
            'contact_phone' => $patient['contact_phone'],
            'contact_email' => $patient['contact_email'],
            'gender' => $patient['gender'],
        ];
    }

    private function receptionCreateBody(array $patient, array $criteria, string $token, array $reviewedIds): array
    {
        return [
            ...$patient,
            'review_criteria' => $criteria,
            'review_token' => $token,
            'reviewed_candidate_ids' => $reviewedIds,
            'identity_verification' => [
                'patient_identity_confirmed' => true,
            ],
        ];
    }

    private function withReviewedIds(array $body, array $ids): array
    {
        $body['reviewed_candidate_ids'] = $ids;

        return $body;
    }

    private function withToken(array $body, string $token): array
    {
        $body['review_token'] = $token;

        return $body;
    }

    private function patientBody(string $name): array
    {
        $phone = '+84 900 ' . random_int(100, 999) . ' ' . random_int(1000, 9999);

        return [
            'full_name' => 'Synthetic ' . $name . ' ' . $this->marker,
            'date_of_birth' => '1990-04-12',
            'gender' => 'male',
            'address' => 'Synthetic address',
            'contact_phone' => $phone,
            'contact_email' => $this->marker . '-' . substr(hash('sha256', $name), 0, 10) . '@example.invalid',
        ];
    }

    private function login(string $email): string
    {
        $response = $this->request('POST', '/auth/login', [
            'email' => $email,
            'password' => 'Password@123',
        ]);
        self::assertSame(200, $response['status'], json_encode($response['json'], JSON_THROW_ON_ERROR));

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
                'timeout' => 30,
            ],
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $options['http']['header'] = implode("\r\n", $headers);
            $options['http']['content'] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $response = file_get_contents($this->baseUrl . $path, false, stream_context_create($options));
        if ($response === false) {
            throw new RuntimeException('API request failed: ' . (error_get_last()['message'] ?? 'unknown error'));
        }
        $statusLine = $http_response_header[0] ?? '';
        if (!preg_match('/\s(\d{3})\s/', $statusLine, $matches)) {
            throw new RuntimeException('API response did not contain an HTTP status.');
        }

        try {
            $json = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException(
                'API returned non-JSON response (HTTP ' . $matches[1] . '): ' . substr($response, 0, 1000),
                previous: $exception
            );
        }

        return ['status' => (int)$matches[1], 'json' => $json];
    }

    private function concurrent(array $requests): array
    {
        $script = '$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);'
            . '$headers = ["Accept: application/json", "Content-Type: application/json", '
            . '"Authorization: Bearer " . $request["token"], "Idempotency-Key: " . $request["key"]];'
            . '$context = stream_context_create(["http" => ["method" => "POST", "header" => implode("\\r\\n", $headers), '
            . '"content" => json_encode($request["body"], JSON_THROW_ON_ERROR), "ignore_errors" => true, "timeout" => 30]]);'
            . '$body = file_get_contents($request["url"], false, $context);'
            . 'preg_match("/\\s(\\d{3})\\s/", $http_response_header[0] ?? "", $match);'
            . 'echo json_encode(["status" => (int)($match[1] ?? 0), "body" => json_decode((string)$body, true)]);';
        $processes = [];
        foreach ($requests as $request) {
            $process = proc_open(
                [PHP_BINARY, '-r', $script],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3)
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start concurrent API request process.');
            }
            fwrite($pipes[0], json_encode($request, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }

        $responses = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            if ($exitCode !== 0) {
                throw new RuntimeException('Concurrent API process failed: ' . trim((string)$stderr));
            }
            $decoded = json_decode((string)$stdout, true, flags: JSON_THROW_ON_ERROR);
            $responses[] = ['status' => $decoded['status'], 'json' => $decoded['body']];
        }
        usort($responses, static fn(array $left, array $right): int => $left['status'] <=> $right['status']);

        return $responses;
    }

    private function expiredToken(string $token): string
    {
        [$encoded] = explode('.', $token, 2);
        $payload = json_decode($this->base64UrlDecode($encoded), true, flags: JSON_THROW_ON_ERROR);
        $payload['issued_at'] = time() - 700;
        $payload['expires_at'] = time() - 100;
        $encoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signingKey = hash_hmac(
            'sha256',
            'clinic-patient-identity-review-v1',
            (string)getenv('JWT_SECRET'),
            true
        );

        return $encoded . '.' . $this->base64UrlEncode(hash_hmac('sha256', $encoded, $signingKey, true));
    }

    private function tamperToken(string $token): string
    {
        return substr($token, 0, -1) . ($token[-1] === 'A' ? 'B' : 'A');
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            throw new RuntimeException('Could not decode synthetic review token.');
        }

        return $decoded;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function patientCount(): int
    {
        return (int)$this->database->query('SELECT count(*) FROM patients')->fetchColumn();
    }

    private function patientCountByName(string $name): int
    {
        $statement = $this->database->prepare('SELECT count(*) FROM patients WHERE full_name = :name');
        $statement->execute(['name' => $name]);

        return (int)$statement->fetchColumn();
    }

    private function patientCreateAuditCount(int $patientId): int
    {
        $statement = $this->database->prepare(
            "SELECT count(*) FROM audit_logs
             WHERE entity_type = 'Patient' AND entity_id = :patient_id AND action = 'create_reception_patient'"
        );
        $statement->execute(['patient_id' => $patientId]);

        return (int)$statement->fetchColumn();
    }

    private function idempotencyCount(string $key): int
    {
        $statement = $this->database->prepare(
            "SELECT count(*) FROM clinic_operation_idempotency
             WHERE idempotency_key = :key AND operation = 'create_patient'"
        );
        $statement->execute(['key' => $key]);

        return (int)$statement->fetchColumn();
    }
}
