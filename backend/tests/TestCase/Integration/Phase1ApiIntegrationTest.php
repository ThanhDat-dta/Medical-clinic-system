<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class Phase1ApiIntegrationTest extends TestCase
{
    private string $baseUrl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseUrl = rtrim((string)getenv('PHASE1_API_BASE_URL'), '/');
        if ($this->baseUrl === '') {
            $this->markTestSkipped('Set PHASE1_API_BASE_URL to an isolated seeded API to run Phase 1 integration tests.');
        }
    }

    public function testRoleAuthorizationForScheduleManagement(): void
    {
        $adminToken = $this->login('admin@clinic.local');
        $patientToken = $this->login('patient1@example.com');

        self::assertSame(401, $this->request('GET', '/admin/schedules')['status']);
        self::assertSame(403, $this->request('GET', '/admin/schedules', null, $patientToken)['status']);
        self::assertSame(200, $this->request('GET', '/admin/schedules', null, $adminToken)['status']);
    }

    public function testDoctorExceptionApprovalFiltersAvailabilityAndEnforcesOwnership(): void
    {
        $adminToken = $this->login('admin@clinic.local');
        $doctorToken = $this->login('bs.tranvanb@clinic.local');
        $otherDoctorToken = $this->login('bs.nguyenthic@clinic.local');
        $date = (new DateTimeImmutable('next monday', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
        $startsAt = $date . ' 07:30:00';
        $endsAt = $date . ' 08:00:00';
        $exceptionId = null;

        try {
            $baseline = $this->request(
                'GET',
                '/doctors/1/available-slots?date=' . rawurlencode($date)
            );
            self::assertSame(200, $baseline['status']);
            self::assertNotEmpty($baseline['json']['slots']);

            $created = $this->request('POST', '/doctor/schedule-exceptions', [
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'exception_type' => 'leave',
                'reason' => 'synthetic Phase 1 integration test',
            ], $doctorToken);
            self::assertSame(201, $created['status']);
            $exceptionId = (int)$created['json']['exception']['id'];
            self::assertSame('pending', $created['json']['exception']['status']);

            self::assertSame(
                403,
                $this->request(
                    'DELETE',
                    '/doctor/schedule-exceptions/' . $exceptionId,
                    null,
                    $otherDoctorToken
                )['status']
            );
            self::assertSame(
                200,
                $this->request(
                    'PATCH',
                    '/admin/schedule-exceptions/' . $exceptionId . '/approve',
                    [],
                    $adminToken
                )['status']
            );

            $available = $this->request(
                'GET',
                '/doctors/1/available-slots?date=' . rawurlencode($date)
            );
            self::assertSame(200, $available['status']);
            $blockStart = new DateTimeImmutable($date . 'T07:30:00+07:00');
            $blockEnd = new DateTimeImmutable($date . 'T08:00:00+07:00');
            foreach ($available['json']['slots'] as $slot) {
                $slotStart = new DateTimeImmutable($slot['start']);
                $slotEnd = new DateTimeImmutable($slot['end']);
                self::assertFalse(
                    $slotStart < $blockEnd && $slotEnd > $blockStart,
                    'Approved leave must remove every overlapping slot.'
                );
            }
        } finally {
            if ($exceptionId !== null) {
                $deleted = $this->request(
                    'DELETE',
                    '/admin/schedule-exceptions/' . $exceptionId,
                    null,
                    $adminToken
                );
                self::assertSame(200, $deleted['status']);
            }
        }
    }

    public function testBookingIdempotencyOwnershipRescheduleAndCancellation(): void
    {
        $patientToken = $this->login('patient1@example.com');
        $otherPatientToken = $this->login('patient2@example.com');
        $date = (new DateTimeImmutable('next monday', new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
        $availability = $this->request(
            'GET',
            '/doctors/1/available-slots?date=' . rawurlencode($date)
        );
        self::assertSame(200, $availability['status']);
        $slot = $availability['json']['slots'][0] ?? null;
        self::assertNotNull($slot);

        $body = [
            'doctor_id' => 1,
            'specialty_id' => 1,
            'appointment_type' => 'regular',
            'scheduled_at' => $slot['start'],
            'phone' => '0911111111',
            'patient_note' => 'synthetic Phase 1 integration test',
        ];
        $idempotencyKey = 'phase1-test-' . bin2hex(random_bytes(12));
        $appointmentId = null;

        try {
            $created = $this->request('POST', '/appointments', $body, $patientToken, $idempotencyKey);
            self::assertSame(201, $created['status']);
            $appointmentId = (int)$created['json']['appointment']['id'];

            $replayed = $this->request('POST', '/appointments', $body, $patientToken, $idempotencyKey);
            self::assertSame(201, $replayed['status']);
            self::assertSame($appointmentId, (int)$replayed['json']['appointment']['id']);

            self::assertSame(
                403,
                $this->request('GET', '/appointments/' . $appointmentId, null, $otherPatientToken)['status']
            );

            $target = null;
            $bookedStart = new DateTimeImmutable($slot['start']);
            $minimumStart = $bookedStart->modify('+60 minutes');
            foreach ($availability['json']['slots'] as $candidate) {
                if (new DateTimeImmutable($candidate['start']) >= $minimumStart) {
                    $target = $candidate;
                    break;
                }
            }
            self::assertNotNull($target, 'The fixture schedule must contain a second non-overlapping slot.');

            $moved = $this->request(
                'PATCH',
                '/appointments/' . $appointmentId . '/reschedule',
                ['scheduled_at' => $target['start']],
                $patientToken
            );
            self::assertSame(200, $moved['status']);
            self::assertSame($target['start'], $moved['json']['appointment']['scheduled_at']);

            self::assertSame(
                200,
                $this->request(
                    'PATCH',
                    '/appointments/' . $appointmentId . '/cancel',
                    ['reason' => 'synthetic Phase 1 integration cancellation'],
                    $patientToken
                )['status']
            );
            $view = $this->request('GET', '/appointments/' . $appointmentId, null, $patientToken);
            self::assertSame(200, $view['status']);
            self::assertSame('cancelled', $view['json']['appointment']['status']);
        } finally {
            if ($appointmentId !== null) {
                $view = $this->request('GET', '/appointments/' . $appointmentId, null, $patientToken);
                if ($view['status'] === 200 && $view['json']['appointment']['status'] !== 'cancelled') {
                    $this->request(
                        'PATCH',
                        '/appointments/' . $appointmentId . '/cancel',
                        ['reason' => 'integration test cleanup'],
                        $patientToken
                    );
                }
            }
        }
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
                'timeout' => 15,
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
