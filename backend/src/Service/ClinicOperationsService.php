<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Table;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class ClinicOperationsService implements ClinicOperationsGateway
{
    use LocatorAwareTrait;

    private const TIMEZONE = 'Asia/Ho_Chi_Minh';

    public function createPatient(
        array $data,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $requestId = null
    ): array
    {
        $fields = $this->validatePatientData($data);
        $patients = $this->getTableLocator()->get('Patients');

        return $this->runIdempotent(
            'create_patient',
            $actorId,
            $key,
            $fields,
            'Patient',
            function (Connection $connection, TransactionalAuditWriter $audit) use ($patients, $fields, $actorId, $ipAddress, $requestId): array {
                if ($patients->getConnection() !== $connection) {
                    throw new RuntimeException('DOMAIN_CONNECTION_MISMATCH');
                }
                $patient = $this->savePatientWithAuditGuard($patients, $connection, $audit, [
                    'user_id' => null,
                    ...$fields,
                ]);
                $duplicates = $this->findPossibleDuplicates($connection, $fields, (int)$patient->id);
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'create_reception_patient',
                    'Patient',
                    (int)$patient->id,
                    [
                        'source' => 'reception',
                        'possible_duplicate_count' => count($duplicates),
                        'request_id' => $requestId,
                        'outcome' => 'created',
                    ],
                    $ipAddress
                );

                return ['id' => (int)$patient->id, 'possible_duplicates' => $duplicates];
            }
        );
    }

    public function createReceptionPatient(
        array $data,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $requestId = null
    ): array {
        $allowed = [
            'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email',
            'review_criteria', 'review_token', 'reviewed_candidate_ids', 'identity_verification',
        ];
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw new RuntimeException('INVALID_RECEPTION_PATIENT_DATA');
        }
        if (!is_string($data['full_name'] ?? null)
            || !is_string($data['date_of_birth'] ?? null)
            || !is_array($data['review_criteria'] ?? null)
            || !is_string($data['review_token'] ?? null)
            || !is_array($data['reviewed_candidate_ids'] ?? null)
            || !is_array($data['identity_verification'] ?? null)
        ) {
            throw new RuntimeException('IDENTITY_REVIEW_REQUIRED');
        }
        foreach (['gender', 'address', 'contact_phone', 'contact_email'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && !is_string($data[$field])) {
                throw new RuntimeException('INVALID_RECEPTION_PATIENT_DATA');
            }
        }

        $fields = $this->validatePatientData(array_intersect_key($data, array_flip([
            'full_name', 'date_of_birth', 'gender', 'address', 'contact_phone', 'contact_email',
        ])));
        $searchService = new PatientSearchService();
        $criteria = $searchService->normalizeReviewCriteria($data['review_criteria']);
        $searchService->validateCreateAgainstCriteria($criteria, $fields);
        $identityVerification = $this->validateIdentityVerification(
            $data['identity_verification'],
            (string)$fields['date_of_birth']
        );
        $reviewToken = $data['review_token'];
        $reviewedCandidateIds = $data['reviewed_candidate_ids'];
        if (strlen($reviewToken) > 16384) {
            throw new RuntimeException('INVALID_REVIEW_TOKEN');
        }
        $sortedReviewedIds = $this->normalizeReviewedCandidateIds($reviewedCandidateIds);
        $patients = $this->getTableLocator()->get('Patients');

        return $this->runIdempotent(
            'create_patient',
            $actorId,
            $key,
            [
                'patient' => $fields,
                'review_criteria' => $criteria,
                'review_token' => $reviewToken,
                'reviewed_candidate_ids' => $sortedReviewedIds,
                'identity_verification' => $identityVerification,
            ],
            'Patient',
            function (Connection $connection, TransactionalAuditWriter $audit) use (
                $patients,
                $fields,
                $criteria,
                $reviewToken,
                $sortedReviewedIds,
                $identityVerification,
                $actorId,
                $ipAddress,
                $requestId,
                $searchService
            ): array {
                if ($patients->getConnection() !== $connection) {
                    throw new RuntimeException('DOMAIN_CONNECTION_MISMATCH');
                }
                $review = (new PatientIdentityReviewTokenService())->verify(
                    $reviewToken,
                    $actorId,
                    $searchService->criteriaHash($criteria),
                    $sortedReviewedIds
                );
                $searchService->acquireIdentityLocks($connection, $criteria);
                $candidates = $searchService->findReviewCandidates($connection, $criteria);
                $currentIds = array_column($candidates, 'id');
                sort($currentIds, SORT_NUMERIC);
                $currentFingerprints = [];
                foreach ($candidates as $candidate) {
                    $currentFingerprints[$candidate['id']] = $searchService->candidateFingerprint($candidate);
                }
                ksort($currentFingerprints, SORT_NUMERIC);
                if ($currentIds !== $review['candidate_ids']
                    || $currentFingerprints !== $review['candidate_fingerprints']
                ) {
                    throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
                }

                $patient = $this->savePatientWithAuditGuard($patients, $connection, $audit, [
                    'user_id' => null,
                    ...$fields,
                ]);
                $duplicates = $searchService->warningSnapshot($candidates);
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'create_reception_patient',
                    'Patient',
                    (int)$patient->id,
                    [
                        'source' => 'reception',
                        'possible_duplicate_count' => count($duplicates),
                        'identity_confirmed' => $identityVerification['patient_identity_confirmed'],
                        'representative_identity_confirmed' => $identityVerification['representative']['identity_confirmed'] ?? false,
                        'representative_relationship_confirmed' => $identityVerification['representative']['relationship_confirmed'] ?? false,
                        'request_id' => $requestId,
                        'outcome' => 'created',
                    ],
                    $ipAddress
                );

                return ['id' => (int)$patient->id, 'possible_duplicates' => $duplicates];
            }
        );
    }

    public function checkInAppointment(
        int $appointmentId,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $lateArrivalDisposition = null,
        ?string $lateArrivalReason = null
    ): array {
        $appointments = $this->getTableLocator()->get('Appointments');
        $connection = $appointments->getConnection();

        if ($lateArrivalDisposition === 'defer_to_end_of_day') {
            $reason = $this->requiredReason((string)$lateArrivalReason);
            return $this->recordLateArrivalDeferral(
                $appointmentId,
                $actorId,
                $key,
                $reason,
                $ipAddress
            );
        }
        if ($lateArrivalDisposition === 'reschedule') {
            $reason = $this->requiredReason((string)$lateArrivalReason);
            return $this->recordLateArrivalReschedule(
                $appointmentId,
                $actorId,
                $key,
                $reason,
                $ipAddress
            );
        }
        $doctorIdReference = null;
        return $this->runIdempotent(
            'check_in',
            $actorId,
            $key,
            [
                'appointment_id' => $appointmentId,
                'late_arrival_disposition' => $lateArrivalDisposition,
                'late_arrival_reason' => $lateArrivalReason,
            ],
            'QueueEntry',
            function (Connection $connection, TransactionalAuditWriter $audit) use (
                $appointments,
                $appointmentId,
                $actorId,
                $ipAddress,
                $lateArrivalDisposition,
                $lateArrivalReason,
                &$doctorIdReference
            ): array {
                $patientReference = $connection->execute(
                    'SELECT patient_id, doctor_id FROM appointments WHERE id = :id',
                    ['id' => $appointmentId]
                )->fetch('assoc');
                if (!$patientReference) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }
                if (
                    $doctorIdReference === null
                    || (int)$patientReference['doctor_id'] !== $doctorIdReference
                ) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }
                $connection->execute(
                    'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                    ['id' => $patientReference['patient_id']]
                );
                $this->assertNoActiveCheckIn(
                    $connection,
                    (int)$patientReference['patient_id']
                );
                $row = $connection->execute(
                    'SELECT * FROM appointments WHERE id = :id FOR UPDATE',
                    ['id' => $appointmentId]
                )->fetch('assoc');
                if (!$row) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }
                if (
                    (int)$row['patient_id'] !== (int)$patientReference['patient_id']
                    || (int)$row['doctor_id'] !== $doctorIdReference
                ) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }
                if (!empty($row['cancellation_requested_at'])) {
                    throw new RuntimeException('CANCELLATION_PENDING');
                }
                if (!in_array($row['status'], ['confirmed', 'late'], true)) {
                    throw new RuntimeException('APPOINTMENT_NOT_CHECKINABLE');
                }

                $scheduledAt = $this->localDateTime((string)$row['scheduled_at']);
                $now = $this->now();
                if ($scheduledAt->format('Y-m-d') !== $now->format('Y-m-d')) {
                    throw new RuntimeException('APPOINTMENT_NOT_TODAY');
                }
                $assessment = $this->buildLateArrivalAssessment($connection, $row, $now);
                $decision = $this->validateLateArrivalDisposition(
                    $assessment,
                    $lateArrivalDisposition,
                    $lateArrivalReason
                );
                if ($assessment['band'] === 'between_thresholds' && $decision === 'doctor_confirmed') {
                    $confirmation = $connection->execute(
                        'SELECT id FROM appointment_late_arrival_confirmations
                         WHERE appointment_id = :appointment_id AND doctor_id = :doctor_id',
                        ['appointment_id' => $appointmentId, 'doctor_id' => $row['doctor_id']]
                    )->fetch('assoc');
                    if (!$confirmation) {
                        throw new RuntimeException('DOCTOR_CONFIRMATION_REQUIRED');
                    }
                }
                $schedule = $this->resolveScheduleInTransaction(
                    $connection,
                    (int)$row['doctor_id'],
                    $scheduledAt,
                    $row['doctor_schedule_id'] !== null ? (int)$row['doctor_schedule_id'] : null
                );
                if (trim((string)($row['room_snapshot'] ?? '')) !== '') {
                    $schedule['room'] = trim((string)$row['room_snapshot']);
                }
                $entry = $this->createCheckInAndQueue(
                    $connection,
                    (int)$row['patient_id'],
                    (int)$row['doctor_id'],
                    (int)$row['id'],
                    'appointment',
                    $schedule,
                    $now,
                    $actorId,
                    null,
                    null,
                    'enqueued',
                    null
                );

                $connection->execute(
                    'UPDATE appointments
                     SET status = :status, checked_in_at = :checked_in_at, doctor_schedule_id = :schedule_id,
                         room_snapshot = :room, updated_at = NOW()
                     WHERE id = :id',
                    [
                        'status' => 'checked_in',
                        'checked_in_at' => $this->formatTimestamp($now),
                        'schedule_id' => $schedule['id'],
                        'room' => $schedule['room'],
                        'id' => $appointmentId,
                    ]
                );
                if ($assessment['band'] !== 'on_time') {
                    $this->audit(
                        $audit,
                        $connection,
                        $actorId,
                        'late_arrival_disposition',
                        'Appointment',
                        $appointmentId,
                        [
                            'lateness_seconds' => $assessment['lateness_seconds'],
                            'thresholds_minutes' => $assessment['thresholds_minutes'],
                            'disposition' => $decision,
                            'reason' => trim((string)$lateArrivalReason),
                            'queue_entry_id' => $entry['id'],
                        ],
                        $ipAddress
                    );
                }
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'appointment_check_in',
                    'Appointment',
                    $appointmentId,
                    ['from_status' => $row['status'], 'to_status' => 'checked_in', 'queue_entry_id' => $entry['id']],
                    $ipAddress
                );

                return $entry;
            },
            function (Connection $connection) use ($appointmentId, &$doctorIdReference): void {
                $reference = $connection->execute(
                    'SELECT doctor_id FROM appointments WHERE id = :id',
                    ['id' => $appointmentId]
                )->fetch('assoc');

                if (!$reference) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }

                $doctorIdReference = (int)$reference['doctor_id'];

                $doctor = $connection->execute(
                    'SELECT public.lock_doctor_for_clinic_operation(:id) AS employment_status',
                    ['id' => $doctorIdReference]
                )->fetch('assoc');

                if (!$doctor || $doctor['employment_status'] !== 'active') {
                    throw new RuntimeException('DOCTOR_INACTIVE');
                }
            }
        );
    }

    public function lateArrivalAssessment(int $appointmentId, ?DateTimeImmutable $now = null): array
    {
        $connection = $this->getTableLocator()->get('Appointments')->getConnection();
        $appointment = $connection->execute(
            'SELECT * FROM appointments WHERE id = :id',
            ['id' => $appointmentId]
        )->fetch('assoc');
        if (!$appointment) {
            throw new RuntimeException('APPOINTMENT_NOT_FOUND');
        }

        return $this->buildLateArrivalAssessment($connection, $appointment, $now ?? $this->now());
    }

    public function confirmLateArrivalByDoctor(
        int $appointmentId,
        int $doctorId,
        int $actorId,
        string $reason,
        ?string $ipAddress
    ): array {
        $reason = $this->requiredReason($reason);
        $connection = $this->getTableLocator()->get('Appointments')->getConnection();

        return $this->transactionalWithAudit($connection, function (Connection $connection, TransactionalAuditWriter $audit) use (
            $appointmentId,
            $doctorId,
            $actorId,
            $reason,
            $ipAddress
        ): array {
            $appointment = $connection->execute(
                'SELECT * FROM appointments WHERE id = :id FOR UPDATE',
                ['id' => $appointmentId]
            )->fetch('assoc');
            if (!$appointment) {
                throw new RuntimeException('APPOINTMENT_NOT_FOUND');
            }
            if ((int)$appointment['doctor_id'] !== $doctorId
                || !in_array($appointment['status'], ['confirmed', 'late'], true)) {
                throw new RuntimeException('APPOINTMENT_NOT_OWNED_OR_CONFIRMABLE');
            }
            $assessment = $this->buildLateArrivalAssessment($connection, $appointment, $this->now());
            if ($assessment['band'] !== 'between_thresholds') {
                throw new RuntimeException('DOCTOR_CONFIRMATION_NOT_REQUIRED');
            }

            $inserted = $connection->execute(
                'INSERT INTO appointment_late_arrival_confirmations
                    (appointment_id, doctor_id, confirmed_by, reason)
                 VALUES (:appointment_id, :doctor_id, :confirmed_by, :reason)
                 ON CONFLICT (appointment_id) DO NOTHING
                 RETURNING id',
                [
                    'appointment_id' => $appointmentId,
                    'doctor_id' => $doctorId,
                    'confirmed_by' => $actorId,
                    'reason' => $reason,
                ]
            )->fetch('assoc');
            if (!$inserted) {
                $existing = $connection->execute(
                    'SELECT id, doctor_id FROM appointment_late_arrival_confirmations
                     WHERE appointment_id = :appointment_id',
                    ['appointment_id' => $appointmentId]
                )->fetch('assoc');
                if (!$existing || (int)$existing['doctor_id'] !== $doctorId) {
                    throw new RuntimeException('DOCTOR_CONFIRMATION_CONFLICT');
                }
                return ['id' => (int)$existing['id'], 'replayed' => true];
            }

            $this->audit(
                $audit,
                $connection,
                $actorId,
                'confirm_late_arrival',
                'Appointment',
                $appointmentId,
                [
                    'doctor_id' => $doctorId,
                    'reason' => $reason,
                    'lateness_seconds' => $assessment['lateness_seconds'],
                ],
                $ipAddress
            );

            return ['id' => (int)$inserted['id'], 'replayed' => false];
        });
    }

    public function scheduleForAppointment(int $doctorId, string $scheduledAt, ?int $scheduleId = null): array
    {
        return $this->resolveSchedule(
            $doctorId,
            $this->localDateTime($scheduledAt),
            $scheduleId
        );
    }

    public function createWalkIn(array $data, int $actorId, string $key, ?string $ipAddress): array
    {
        $patientId = filter_var($data['patient_id'] ?? null, FILTER_VALIDATE_INT);
        $doctorId = filter_var($data['doctor_id'] ?? null, FILTER_VALIDATE_INT);
        $scheduleId = isset($data['doctor_schedule_id']) && $data['doctor_schedule_id'] !== ''
            ? filter_var($data['doctor_schedule_id'], FILTER_VALIDATE_INT)
            : null;
        if (!$patientId || !$doctorId || ($scheduleId !== null && !$scheduleId)) {
            throw new RuntimeException('INVALID_WALK_IN');
        }

        $payload = [
            'patient_id' => (int)$patientId,
            'doctor_id' => (int)$doctorId,
            'doctor_schedule_id' => $scheduleId !== null ? (int)$scheduleId : null,
        ];

        return $this->runIdempotent(
            'create_walk_in',
            $actorId,
            $key,
            $payload,
            'QueueEntry',
            function (Connection $connection, TransactionalAuditWriter $audit) use ($payload, $actorId, $ipAddress): array {
                $patientExists = $connection->execute(
                    'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                    ['id' => $payload['patient_id']]
                )->fetch('assoc');
                $doctor = $connection->execute(
                    "SELECT id, employment_status FROM doctors WHERE id = :id",
                    ['id' => $payload['doctor_id']]
                )->fetch('assoc');
                if (!$patientExists || !$doctor || $doctor['employment_status'] !== 'active') {
                    throw new RuntimeException('PATIENT_OR_DOCTOR_NOT_FOUND');
                }
                $this->assertNoActiveCheckIn(
                    $connection,
                    (int)$payload['patient_id']
                );

                $now = $this->now();
                $schedule = $this->resolveScheduleInTransaction(
                    $connection,
                    $payload['doctor_id'],
                    $now,
                    $payload['doctor_schedule_id']
                );
                $entry = $this->createCheckInAndQueue(
                    $connection,
                    $payload['patient_id'],
                    $payload['doctor_id'],
                    null,
                    'walk_in',
                    $schedule,
                    $now,
                    $actorId,
                    null,
                    null,
                    'enqueued',
                    null
                );
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'create_walk_in_check_in',
                    'CheckIn',
                    (int)$entry['check_in_id'],
                    [
                        'queue_entry_id' => $entry['id'],
                        'doctor_id' => $payload['doctor_id'],
                        'source' => 'walk_in',
                    ],
                    $ipAddress
                );

                return $entry;
            }
        );
    }

    public function readmission(
        int $previousCheckInId,
        string $reason,
        int $doctorId,
        ?int $scheduleId,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        $reason = $this->requiredReason($reason);
        if ($doctorId < 1 || ($scheduleId !== null && $scheduleId < 1)) {
            throw new RuntimeException('INVALID_READMISSION');
        }
        $payload = [
            'previous_check_in_id' => $previousCheckInId,
            'reason' => $reason,
            'doctor_id' => $doctorId,
            'doctor_schedule_id' => $scheduleId,
        ];

        return $this->runIdempotent(
            'readmission',
            $actorId,
            $key,
            $payload,
            'QueueEntry',
            function (Connection $connection, TransactionalAuditWriter $audit) use ($payload, $actorId, $ipAddress): array {

            $doctor = $connection->execute(
                'SELECT public.lock_doctor_for_clinic_operation(:id) AS employment_status',
                ['id' => $payload['doctor_id']]
            )->fetch('assoc');

            if (!$doctor || $doctor['employment_status'] !== 'active') {
                throw new RuntimeException('DOCTOR_INACTIVE');
            }

            $reference = $connection->execute(
                'SELECT patient_id, appointment_id FROM check_ins WHERE id = :id',
                ['id' => $payload['previous_check_in_id']]
            )->fetch('assoc');

            if (!$reference) {
                throw new RuntimeException('CHECK_IN_NOT_FOUND');
            }

            $patient = $connection->execute(
                'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                ['id' => $reference['patient_id']]
            )->fetch('assoc');

            if (!$patient) {
                throw new RuntimeException('PATIENT_NOT_FOUND');
            }

            if ($reference['appointment_id'] !== null) {
                $appointment = $connection->execute(
                    'SELECT id FROM appointments WHERE id = :id FOR UPDATE',
                    ['id' => $reference['appointment_id']]
                )->fetch('assoc');

                if (!$appointment) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }
            }

            $previous = $connection->execute(
                'SELECT * FROM check_ins WHERE id = :id FOR UPDATE',
                ['id' => $payload['previous_check_in_id']]
            )->fetch('assoc');

            if (!$previous) {
                throw new RuntimeException('CHECK_IN_NOT_FOUND');
            }

            if (
                (int)$previous['patient_id'] !== (int)$reference['patient_id']
                || (int)($previous['appointment_id'] ?? 0)
                    !== (int)($reference['appointment_id'] ?? 0)
            ) {
                throw new RuntimeException('OPERATION_CONFLICT');
            }

            if ($connection->execute(
                'SELECT id FROM check_ins WHERE previous_check_in_id = :id LIMIT 1',
                ['id' => $previous['id']]
            )->fetch('assoc')) {
                throw new RuntimeException('READMISSION_NOT_ALLOWED');
            }

                $oldQueue = $connection->execute(
                    'SELECT * FROM queue_entries WHERE check_in_id = :id FOR UPDATE',
                    ['id' => $previous['id']]
                )->fetch('assoc');
                if (!$oldQueue || in_array($oldQueue['status'], ['waiting', 'called'], true)) {
                    if ($oldQueue) {
                        $this->transitionQueue(
                            $connection,
                            $oldQueue,
                            'withdrawn',
                            'withdrawn',
                            $actorId,
                            $payload['reason']
                        );
                    }
                } elseif ($oldQueue['status'] === 'skipped') {
                    if ($previous['status'] !== 'active') {
                        throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
                    }
                } elseif ($oldQueue['status'] === 'accepted') {
                    $activeEncounter = $connection->execute(
                        "SELECT id FROM encounters
                         WHERE queue_entry_id = :queue_entry_id AND status = 'in_progress'",
                        ['queue_entry_id' => $oldQueue['id']]
                    )->fetch('assoc');
                    if ($activeEncounter) {
                        throw new RuntimeException('ENCOUNTER_IN_PROGRESS');
                    }
                } elseif (!in_array($oldQueue['status'], ['withdrawn', 'no_show'], true)) {
                    throw new RuntimeException('READMISSION_NOT_ALLOWED');
                }

                if ($previous['status'] === 'active') {
                    $this->closePreviousCheckIn($connection, (int)$previous['id'], $actorId, $payload['reason']);
                }

                $now = $this->now();
                $schedule = $this->resolveScheduleInTransaction(
                    $connection,
                    $payload['doctor_id'],
                    $now,
                    $payload['doctor_schedule_id']
                );
                $entry = $this->createCheckInAndQueue(
                    $connection,
                    (int)$previous['patient_id'],
                    $payload['doctor_id'],
                    null,
                    'walk_in',
                    $schedule,
                    $now,
                    $actorId,
                    (int)$previous['id'],
                    $payload['reason'],
                    'readmitted',
                    $payload['reason']
                );
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'readmit_patient',
                    'CheckIn',
                    (int)$entry['check_in_id'],
                    [
                        'previous_check_in_id' => (int)$previous['id'],
                        'queue_entry_id' => $entry['id'],
                        'from_status' => $oldQueue['status'] ?? null,
                        'to_status' => 'waiting',
                    ],
                    $ipAddress
                );

                return $entry;
            },
            function (Connection $connection) use ($payload): void {
                $doctor = $connection->execute(
                    'SELECT public.lock_doctor_for_clinic_operation(:id) AS employment_status',
                    ['id' => $payload['doctor_id']]
                )->fetch('assoc');

                if (!$doctor || $doctor['employment_status'] !== 'active') {
                    throw new RuntimeException('DOCTOR_INACTIVE');
                }
            }
        );
    }

    public function queue(string $date, ?int $doctorId, ?string $status): array
    {
        $conditions = ['q.service_date = :service_date'];
        $params = ['service_date' => $date];
        if ($doctorId !== null) {
            $conditions[] = 'q.doctor_id = :doctor_id';
            $params['doctor_id'] = $doctorId;
        }
        if ($status !== null) {
            $conditions[] = 'q.status = :status';
            $params['status'] = $status;
        }
        $connection = $this->getTableLocator()->get('QueueEntries')->getConnection();
        $rows = $connection->execute(
            'SELECT q.id, q.check_in_id, q.doctor_id, q.doctor_schedule_id, q.service_date,
                    q.queue_number, q.room_snapshot, q.status, q.called_at, q.accepted_at,
                    q.version, c.source, c.status AS check_in_status, c.appointment_id, c.arrived_at,
                    c.previous_check_in_id,
                    p.id AS patient_id,
                    p.patient_code, p.full_name, p.date_of_birth,
                    d.id AS encounter_id, d.status AS encounter_status
             FROM queue_entries q
             JOIN check_ins c ON c.id = q.check_in_id
             JOIN patients p ON p.id = c.patient_id
             LEFT JOIN encounters d ON d.queue_entry_id = q.id
             WHERE ' . implode(' AND ', $conditions) . '
             ORDER BY q.queue_number ASC, q.id ASC',
            $params
        )->fetchAll('assoc');

        return array_map(static function (array $row): array {
            foreach (['id', 'check_in_id', 'doctor_id', 'doctor_schedule_id', 'queue_number', 'version', 'patient_id', 'appointment_id', 'encounter_id', 'previous_check_in_id'] as $field) {
                if ($row[$field] !== null) {
                    $row[$field] = (int)$row[$field];
                }
            }
            return $row;
        }, $rows);
    }

    public function activeEncounterSummary(int $doctorId): ?array
    {
        $connection = $this->getTableLocator()->get('Encounters')->getConnection();
        $encounter = $connection->execute(
            "SELECT id, queue_entry_id, status
             FROM encounters
             WHERE doctor_id = :doctor_id AND status = 'in_progress'
             LIMIT 1",
            ['doctor_id' => $doctorId]
        )->fetch('assoc');
        if (!$encounter) {
            return null;
        }

        return [
            'id' => (int)$encounter['id'],
            'queue_entry_id' => (int)$encounter['queue_entry_id'],
            'status' => $encounter['status'],
        ];
    }

    public function queueEntry(int $entryId): ?array
    {
        $connection = $this->getTableLocator()->get('QueueEntries')->getConnection();
        $rows = $connection->execute(
            'SELECT q.id, q.check_in_id, q.doctor_id, q.doctor_schedule_id, q.service_date,
                    q.queue_number, q.room_snapshot, q.status, q.called_at, q.accepted_at,
                    q.version, c.source, c.status AS check_in_status, c.appointment_id, c.arrived_at,
                    c.previous_check_in_id,
                    p.id AS patient_id,
                    p.patient_code, p.full_name, p.date_of_birth,
                    e.id AS encounter_id, e.status AS encounter_status
             FROM queue_entries q
             JOIN check_ins c ON c.id = q.check_in_id
             JOIN patients p ON p.id = c.patient_id
             LEFT JOIN encounters e ON e.queue_entry_id = q.id
             WHERE q.id = :id',
            ['id' => $entryId]
        )->fetchAll('assoc');
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        foreach (['id', 'check_in_id', 'doctor_id', 'doctor_schedule_id', 'queue_number', 'version', 'patient_id', 'appointment_id', 'encounter_id', 'previous_check_in_id'] as $field) {
            if ($row[$field] !== null) {
                $row[$field] = (int)$row[$field];
            }
        }
        return $row;
    }

    public function callQueueEntry(int $entryId, int $actorId, ?string $ipAddress): array
    {
        return $this->transitionWithoutIdempotency(
            $entryId,
            ['waiting', 'called'],
            'called',
            'called',
            $actorId,
            null,
            $ipAddress
        );
    }

    public function skipQueueEntry(
        int $entryId,
        string $reason,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        return $this->idempotentQueueTransition(
            'skip_queue',
            $entryId,
            ['waiting', 'called'],
            'skipped',
            'skipped',
            $reason,
            $actorId,
            $key,
            $ipAddress
        );
    }

    public function requeue(
        int $entryId,
        string $reason,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        throw new RuntimeException('READMISSION_REQUIRED');
    }

    public function withdraw(
        int $entryId,
        string $reason,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        return $this->idempotentQueueTransition(
            'withdraw_queue',
            $entryId,
            ['waiting', 'called'],
            'withdrawn',
            'withdrawn',
            $reason,
            $actorId,
            $key,
            $ipAddress
        );
    }

    public function confirmNoShow(
        int $entryId,
        string $reason,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        $reason = $this->requiredReason($reason);
        return $this->runIdempotent(
            'confirm_no_show',
            $actorId,
            $key,
            ['queue_entry_id' => $entryId, 'reason' => $reason],
            'QueueEntry',
            function (Connection $connection, TransactionalAuditWriter $audit) use ($entryId, $reason, $actorId, $ipAddress): array {
                $entryReference = $connection->execute(
                    'SELECT check_in_id FROM queue_entries WHERE id = :id',
                    ['id' => $entryId]
                )->fetch('assoc');
                if (!$entryReference) {
                    throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
                }
                $checkInReference = $connection->execute(
                    'SELECT patient_id, appointment_id, source FROM check_ins WHERE id = :id',
                    ['id' => $entryReference['check_in_id']]
                )->fetch('assoc');
                if (!$checkInReference
                    || $checkInReference['source'] !== 'appointment'
                    || $checkInReference['appointment_id'] === null) {
                    throw new RuntimeException('NO_SHOW_REQUIRES_APPOINTMENT');
                }
                $patient = $connection->execute(
                    'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                    ['id' => $checkInReference['patient_id']]
                )->fetch('assoc');

                if (!$patient) {
                    throw new RuntimeException('PATIENT_NOT_FOUND');
                }
                $appointment = $connection->execute(
                    'SELECT id FROM appointments WHERE id = :id FOR UPDATE',
                    ['id' => $checkInReference['appointment_id']]
                )->fetch('assoc');
                if (!$appointment) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }
                $checkIn = $connection->execute(
                    'SELECT * FROM check_ins WHERE id = :id FOR UPDATE',
                    ['id' => $entryReference['check_in_id']]
                )->fetch('assoc');
                $entry = $this->lockQueueEntry($connection, $entryId);
                if (!$checkIn || $checkIn['status'] !== 'active') {
                    throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
                }

                if (
                    (int)$entry['check_in_id'] !== (int)$entryReference['check_in_id']
                    || $entry['status'] !== 'skipped'
                    || (int)$checkIn['patient_id'] !== (int)$checkInReference['patient_id']
                    || (int)($checkIn['appointment_id'] ?? 0)
                        !== (int)($checkInReference['appointment_id'] ?? 0)
                ) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }
                if ($connection->execute(
                    "SELECT id FROM check_ins
                     WHERE patient_id = :patient_id AND status = 'active' AND id <> :check_in_id
                     LIMIT 1",
                    [
                        'patient_id' => $checkIn['patient_id'],
                        'check_in_id' => $checkIn['id'],
                    ]
                )->fetch('assoc')) {
                    throw new RuntimeException('PATIENT_HAS_ACTIVE_INTAKE');
                }
                if ($connection->execute(
                    "SELECT id FROM encounters
                     WHERE patient_id = :patient_id AND status = 'in_progress'
                     LIMIT 1",
                    ['patient_id' => $checkIn['patient_id']]
                )->fetch('assoc')) {
                    throw new RuntimeException('PATIENT_HAS_ACTIVE_ENCOUNTER');
                }
                $this->assertShiftEnded($connection, $entry);
                $this->transitionQueue(
                    $connection,
                    $entry,
                    'no_show',
                    'no_show_confirmed',
                    $actorId,
                    $reason
                );
                $now = $this->formatTimestamp($this->now());
                $closedCheckIn = $connection->execute(
                    "UPDATE check_ins SET status = 'closed', closed_at = :closed_at,
                        closed_by = :actor_id, close_reason = :reason WHERE id = :id AND status = 'active'",
                    [
                        'closed_at' => $now,
                        'actor_id' => $actorId,
                        'reason' => $reason,
                        'id' => $checkIn['id'],
                    ]
                );
                if ($closedCheckIn->rowCount() !== 1) {
                    throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
                }
                $updatedAppointment = $connection->execute(
                    "UPDATE appointments SET status = 'no_show', updated_at = NOW()
                     WHERE id = :id AND status = 'checked_in'",
                    ['id' => $checkIn['appointment_id']]
                );
                if ($updatedAppointment->rowCount() !== 1) {
                    throw new RuntimeException('APPOINTMENT_NOT_CHECKINABLE');
                }
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'confirm_queue_no_show',
                    'QueueEntry',
                    $entryId,
                    ['from_status' => 'skipped', 'to_status' => 'no_show', 'reason_recorded' => true],
                    $ipAddress
                );

                return ['id' => $entryId, 'status' => 'no_show'];
            }
        );
    }

    public function acceptQueueEntry(
        int $entryId,
        int $doctorId,
        int $actorId,
        string $key,
        ?string $ipAddress,
        ?string $dispatchDate = null
    ): array {
        $request = ['queue_entry_id' => $entryId, 'doctor_id' => $doctorId];
        if ($dispatchDate !== null) {
            $request['dispatch_date'] = $dispatchDate;
        }

        return $this->runIdempotent(
            'accept_encounter',
            $actorId,
            $key,
            $request,
            'Encounter',
            function (Connection $connection, TransactionalAuditWriter $audit) use (
                $entryId,
                $doctorId,
                $actorId,
                $ipAddress,
            ): array {
                $references = $connection->execute(
                    'SELECT q.check_in_id, c.patient_id, c.appointment_id
                    FROM queue_entries q
                    LEFT JOIN check_ins c ON c.id = q.check_in_id
                    WHERE q.id = :entry_id',
                    ['entry_id' => $entryId]
                )->fetch('assoc');

                if (!$references) {
                    throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
                }
                if ($references['check_in_id'] === null || $references['patient_id'] === null) {
                    throw new RuntimeException('CHECK_IN_NOT_FOUND');
                }

                $patient = $connection->execute(
                    'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                    ['id' => $references['patient_id']]
                )->fetch('assoc');

                if (!$patient) {
                    throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
                }

                $appointment = null;
                if ($references['appointment_id'] !== null) {
                    $appointment = $connection->execute(
                        'SELECT id, status FROM appointments WHERE id = :id FOR UPDATE',
                        ['id' => $references['appointment_id']]
                    )->fetch('assoc');

                    if (!$appointment) {
                        throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                    }
                    if ($appointment['status'] !== 'checked_in') {
                        throw new RuntimeException('APPOINTMENT_NOT_CHECKINABLE');
                    }
                }

                $checkIn = $connection->execute(
                    'SELECT * FROM check_ins WHERE id = :id FOR UPDATE',
                    ['id' => $references['check_in_id']]
                )->fetch('assoc');

                if (!$checkIn || $checkIn['status'] !== 'active') {
                    throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
                }

                $entry = $this->lockQueueEntry($connection, $entryId);
                if ((int)$entry['check_in_id'] !== (int)$checkIn['id']
                    || (int)$checkIn['patient_id'] !== (int)$references['patient_id']
                    || (int)($checkIn['appointment_id'] ?? 0)
                        !== (int)($references['appointment_id'] ?? 0)) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }
                if ((int)$entry['doctor_id'] !== $doctorId) {
                    throw new RuntimeException('DOCTOR_NOT_ASSIGNED');
                }
                if ($entry['status'] !== 'called') {
                    throw new RuntimeException('QUEUE_ENTRY_NOT_CALLED');
                }
                if ($connection->execute(
                    "SELECT id FROM encounters WHERE doctor_id = :doctor_id AND status = 'in_progress'",
                    ['doctor_id' => $doctorId]
                )->fetch('assoc')) {
                    throw new RuntimeException('ENCOUNTER_IN_PROGRESS');
                }

                $now = $this->formatTimestamp($this->now());
                $updatedEntry = $connection->execute(
                    "UPDATE queue_entries
                    SET status = 'accepted', accepted_at = :accepted_at, version = version + 1,
                        updated_at = NOW()
                    WHERE id = :id AND status = 'called' AND version = :version",
                    [
                        'accepted_at' => $now,
                        'id' => $entryId,
                        'version' => $entry['version'],
                    ]
                );
                if ($updatedEntry->rowCount() !== 1) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }

                $encounter = $connection->execute(
                    "INSERT INTO encounters (
                        queue_entry_id, check_in_id, doctor_id, patient_id, status, started_at
                     ) VALUES (
                        :queue_entry_id, :check_in_id, :doctor_id, :patient_id, 'in_progress', :started_at
                     ) RETURNING id",
                    [
                        'queue_entry_id' => $entryId,
                        'check_in_id' => $checkIn['id'],
                        'doctor_id' => $doctorId,
                        'patient_id' => $checkIn['patient_id'],
                        'started_at' => $now,
                    ]
                )->fetch('assoc');
                $this->insertQueueEvent(
                    $connection,
                    $entryId,
                    'accepted',
                    'called',
                    'accepted',
                    (int)$entry['queue_number'],
                    (int)$entry['queue_number'],
                    $actorId,
                    null,
                    (int)$entry['version'] + 1
                );
                if ($checkIn['appointment_id'] !== null) {
                    $updatedAppointment = $connection->execute(
                        "UPDATE appointments SET status = 'in_progress', started_at = :started_at,
                            doctor_schedule_id = COALESCE(doctor_schedule_id, :schedule_id),
                            room_snapshot = COALESCE(room_snapshot, :room), updated_at = NOW()
                         WHERE id = :id AND status = 'checked_in'",
                        [
                            'started_at' => $now,
                            'schedule_id' => $entry['doctor_schedule_id'],
                            'room' => $entry['room_snapshot'],
                            'id' => $checkIn['appointment_id'],
                        ]
                    );
                    if ($updatedAppointment->rowCount() !== 1) {
                        throw new RuntimeException('APPOINTMENT_NOT_CHECKINABLE');
                    }
                }
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'accept_queue_entry',
                    'Encounter',
                    (int)$encounter['id'],
                    [
                        'queue_entry_id' => $entryId,
                        'from_status' => 'called',
                        'to_status' => 'accepted',
                        'doctor_id' => $doctorId,
                    ],
                    $ipAddress
                );

                return ['id' => (int)$encounter['id'], 'queue_entry_id' => $entryId];
            },
            function (Connection $connection) use ($doctorId): void {
                $doctor = $connection->execute(
                    'SELECT public.lock_doctor_for_clinic_operation(:id) AS employment_status',
                    ['id' => $doctorId]
                )->fetch('assoc');
                if (!$doctor || $doctor['employment_status'] !== 'active') {
                    throw new RuntimeException('DOCTOR_INACTIVE');
                }
            }
        );
    }

    public function acceptNextQueueEntry(
        int $doctorId,
        string $date,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        $connection = $this->getTableLocator()->get('QueueEntries')->getConnection();
        $previous = $connection->execute(
            "SELECT resource_type, resource_id
             FROM clinic_operation_idempotency
             WHERE actor_user_id = :actor_id AND operation = 'accept_encounter'
               AND idempotency_key = :key",
            ['actor_id' => $actorId, 'key' => $key]
        )->fetch('assoc');

        if ($previous) {
            if ($previous['resource_id'] === null) {
                throw new RuntimeException('LEGACY_IDEMPOTENCY_UNVERIFIABLE');
            }
            if ($previous['resource_type'] !== 'Encounter') {
                throw new RuntimeException('IDEMPOTENCY_KEY_REUSED');
            }
            $encounter = $connection->execute(
                'SELECT queue_entry_id FROM encounters
                 WHERE id = :id AND doctor_id = :doctor_id',
                ['id' => $previous['resource_id'], 'doctor_id' => $doctorId]
            )->fetch('assoc');
            if (!$encounter) {
                throw new RuntimeException('IDEMPOTENCY_KEY_REUSED');
            }
            $entryId = (int)$encounter['queue_entry_id'];
        } else {
            $candidate = $connection->execute(
                "SELECT id FROM queue_entries
                 WHERE doctor_id = :doctor_id AND service_date = :service_date
                   AND status = 'called'
                 ORDER BY called_at ASC NULLS LAST, queue_number ASC, id ASC
                 LIMIT 1",
                ['doctor_id' => $doctorId, 'service_date' => $date]
            )->fetch('assoc');
            if (!$candidate) {
                throw new RuntimeException('NO_PATIENT_READY');
            }
            $entryId = (int)$candidate['id'];
        }

        return $this->acceptQueueEntry(
            $entryId,
            $doctorId,
            $actorId,
            $key,
            $ipAddress,
            $date
        );
    }

    public function encounter(int $encounterId, int $doctorId): ?array
    {
        $connection = $this->getTableLocator()->get('Encounters')->getConnection();
        $row = $connection->execute(
            'SELECT e.id, e.queue_entry_id, e.check_in_id, e.doctor_id, e.patient_id,
                    e.status, e.started_at, e.completed_at, e.abandoned_at,
                    q.queue_number, q.service_date, q.room_snapshot, c.source, c.appointment_id,
                    p.patient_code, p.full_name, p.date_of_birth, p.gender,
                    mr.id AS medical_record_id, mr.record_status, mr.diagnosis,
                    mr.clinical_notes, mr.treatment_plan,
                    mr.blood_pressure, mr.heart_rate, mr.spo2,
                    mr.weight_at_visit, mr.advice_note, mr.follow_up_note,
                    mr.is_published
             FROM encounters e
             JOIN queue_entries q ON q.id = e.queue_entry_id
             JOIN check_ins c ON c.id = e.check_in_id
             JOIN patients p ON p.id = e.patient_id
             LEFT JOIN medical_records mr ON mr.encounter_id = e.id AND mr.doctor_id = e.doctor_id
             WHERE e.id = :encounter_id AND e.doctor_id = :doctor_id',
            ['encounter_id' => $encounterId, 'doctor_id' => $doctorId]
        )->fetch('assoc');
        if (!$row) {
            return null;
        }
        $row['medical_record'] = null;
        if ($row['medical_record_id'] !== null) {
            $row['medical_record'] = [
                'id' => (int)$row['medical_record_id'],
                'record_status' => $row['record_status'],
                'diagnosis' => $row['diagnosis'],
                'clinical_notes' => $row['clinical_notes'],
                'treatment_plan' => $row['treatment_plan'],
                'blood_pressure' => $row['blood_pressure'],
                'heart_rate' => $row['heart_rate'] !== null
                    ? (int)$row['heart_rate']
                    : null,
                'spo2' => $row['spo2'] !== null
                    ? (int)$row['spo2']
                    : null,
                'weight_at_visit' => $row['weight_at_visit'] !== null
                    ? (float)$row['weight_at_visit']
                    : null,
                'advice_note' => $row['advice_note'],
                'follow_up_note' => $row['follow_up_note'],
                'is_published' => (bool)$row['is_published'],
            ];
        }
        unset(
            $row['medical_record_id'],
            $row['record_status'],
            $row['diagnosis'],
            $row['clinical_notes'],
            $row['treatment_plan'],
            $row['blood_pressure'],
            $row['heart_rate'],
            $row['spo2'],
            $row['weight_at_visit'],
            $row['advice_note'],
            $row['follow_up_note'],
            $row['is_published']
        );

        // Load prescriptions belonging to this medical record.

        if ($row['medical_record'] !== null) {
            $row['medical_record']['prescriptions'] = [];

            $prescriptions = $connection->execute(
                'SELECT id, medical_record_id, is_official, dispensing_status, created_at
                 FROM prescriptions
                 WHERE medical_record_id = :record_id
                 ORDER BY created_at, id',
                ['record_id' => $row['medical_record']['id']]
            )->fetchAll('assoc');

            foreach ($prescriptions as &$prescription) {
                $prescription['id'] = (int)$prescription['id'];
                $prescription['medical_record_id'] = (int)$prescription['medical_record_id'];
                $prescription['is_official'] = (bool)$prescription['is_official'];
                $prescription['dispensing_status'] = (string)$prescription['dispensing_status'];

                $items = $connection->execute(
                    'SELECT
                        pi.id,
                        pi.prescription_id,
                        pi.medication_id,
                        pi.medication_name,
                        pi.dosage,
                        pi.frequency_per_day,
                        pi.duration_days,
                        pi.quantity_mode,
                        pi.units_per_dose,
                        pi.total_quantity,
                        pi.instructions,
                        m.id AS medication_relation_id,
                        m.name AS medication_relation_name,
                        m.generic_name AS medication_relation_generic_name
                     FROM prescription_items pi
                     LEFT JOIN medications m ON m.id = pi.medication_id
                     WHERE pi.prescription_id = :prescription_id
                     ORDER BY pi.id',
                    ['prescription_id' => $prescription['id']]
                )->fetchAll('assoc');

                foreach ($items as &$item) {
                    $item['id'] = (int)$item['id'];
                    $item['prescription_id'] = (int)$item['prescription_id'];

                    if ($item['medication_id'] !== null) {
                        $item['medication_id'] = (int)$item['medication_id'];
                    }

                    if ($item['frequency_per_day'] !== null) {
                        $item['frequency_per_day'] = (int)$item['frequency_per_day'];
                    }

                    if ($item['duration_days'] !== null) {
                        $item['duration_days'] = (int)$item['duration_days'];
                    }

                    $item['medication'] = $item['medication_relation_id'] !== null
                        ? [
                            'id' => (int)$item['medication_relation_id'],
                            'name' => $item['medication_relation_name'],
                            'generic_name' => $item['medication_relation_generic_name'],
                        ]
                        : null;

                    unset(
                        $item['medication_relation_id'],
                        $item['medication_relation_name'],
                        $item['medication_relation_generic_name']
                    );
                }
                unset($item);

                $prescription['prescription_items'] = $items;
            }
            unset($prescription);

            $row['medical_record']['prescriptions'] = $prescriptions;
        }

        foreach (['id', 'queue_entry_id', 'check_in_id', 'doctor_id', 'patient_id', 'appointment_id', 'queue_number'] as $field) {
            if ($row[$field] !== null) {
                $row[$field] = (int)$row[$field];
            }
        }
        $row['addenda'] = [];

        if ($row['medical_record'] !== null) {
            $row['addenda'] = $connection->execute(
                'SELECT id, recorded_by, reason, content, created_at
                 FROM medical_record_addenda
                 WHERE medical_record_id = :record_id
                 ORDER BY created_at, id',
                ['record_id' => $row['medical_record']['id']]
            )->fetchAll('assoc');
        }

        return $row;
    }

    public function completeEncounter(
        int $encounterId,
        int $doctorId,
        int $actorId,
        ?string $ipAddress
    ): array {
        $encounters = $this->getTableLocator()->get('Encounters');
        $connection = $encounters->getConnection();

        return $this->transactionalWithAudit($connection, function (Connection $connection, TransactionalAuditWriter $audit) use (
            $encounterId,
            $doctorId,
            $actorId,
            $ipAddress
        ): array {
            $encounter = $connection->execute(
                'SELECT * FROM encounters WHERE id = :id FOR UPDATE',
                ['id' => $encounterId]
            )->fetch('assoc');
            if (!$encounter || (int)$encounter['doctor_id'] !== $doctorId) {
                throw new RuntimeException('ENCOUNTER_NOT_FOUND');
            }
            if ($encounter['status'] === 'completed') {
                return ['id' => $encounterId, 'status' => 'completed', 'replayed' => true];
            }
            if ($encounter['status'] !== 'in_progress') {
                throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
            }

            $record = $connection->execute(
                'SELECT id, record_status, legacy_imported
                 FROM medical_records
                 WHERE encounter_id = :encounter_id
                 FOR UPDATE',
                ['encounter_id' => $encounterId]
            )->fetch('assoc');

            if (!$record) {
                $legacyRecords = $connection->execute(
                    'SELECT id, record_status, legacy_imported
                     FROM medical_records
                     WHERE appointment_id = (
                         SELECT appointment_id FROM check_ins WHERE id = :check_in_id
                     )
                       AND appointment_id IS NOT NULL
                       AND encounter_id IS NULL
                       AND legacy_imported IS TRUE
                     ORDER BY id LIMIT 2 FOR UPDATE',
                    ['check_in_id' => $encounter['check_in_id']]
                )->fetchAll('assoc');

                if (count($legacyRecords) > 1) {
                    throw new RuntimeException('MEDICAL_RECORD_AMBIGUOUS');
                }

                $record = $legacyRecords[0] ?? null;
            }
            if (!$record) {
                throw new RuntimeException('MEDICAL_RECORD_REQUIRED');
            }


            $checkIn = $connection->execute(
                'SELECT id, patient_id, appointment_id, status
                FROM check_ins
                WHERE id = :id',
                ['id' => $encounter['check_in_id']]
            )->fetch('assoc');

            if (
                !$checkIn
                || (int)$checkIn['patient_id'] !== (int)$encounter['patient_id']
                || $checkIn['status'] !== 'active'
            ) {
                throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
            }

            $now = $this->formatTimestamp($this->now());

            if ($record['record_status'] === 'draft' && !(bool)$record['legacy_imported']) {
                $updatedRecord = $connection->execute(
                    "UPDATE medical_records
                    SET record_status = 'confirmed', confirmed_at = :confirmed_at, confirmed_by = :confirmed_by
                    WHERE id = :id AND record_status = 'draft'",
                    ['confirmed_at' => $now, 'confirmed_by' => $actorId, 'id' => $record['id']]
                );

                if ($updatedRecord->rowCount() !== 1) {
                    throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
                }
            }

            if ($checkIn['appointment_id'] !== null) {
                $updatedAppointment = $connection->execute(
                    "UPDATE appointments
                    SET status = 'completed', completed_at = :completed_at, updated_at = NOW()
                    WHERE id = :id AND status = 'in_progress'",
                    ['completed_at' => $now, 'id' => $checkIn['appointment_id']]
                );

                if ($updatedAppointment->rowCount() !== 1) {
                    throw new RuntimeException('APPOINTMENT_NOT_COMPLETABLE');
                }
            }

            $updatedCheckIn = $connection->execute(
                "UPDATE check_ins
                SET status = 'closed', closed_at = :closed_at, closed_by = :closed_by,
                    close_reason = 'encounter_completed'
                WHERE id = :id AND status = 'active'",
                ['closed_at' => $now, 'closed_by' => $actorId, 'id' => $checkIn['id']]
            );

            if ($updatedCheckIn->rowCount() !== 1) {
                throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
            }

            $updatedEncounter = $connection->execute(
                "UPDATE encounters
                SET status = 'completed', completed_at = :completed_at,
                    completed_by = :completed_by, updated_at = NOW()
                WHERE id = :id AND status = 'in_progress'",
                ['completed_at' => $now, 'completed_by' => $actorId, 'id' => $encounterId]
            );

            if ($updatedEncounter->rowCount() !== 1) {
                throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
            }

            $this->audit(
                $audit,
                $connection,
                $actorId,
                'complete_encounter',
                'Encounter',
                $encounterId,
                ['from_status' => 'in_progress', 'to_status' => 'completed', 'medical_record_id' => (int)$record['id']],
                $ipAddress
            );

            return ['id' => $encounterId, 'status' => 'completed', 'replayed' => false];
        });
    }

    public function abandonEncounter(
        int $encounterId,
        int $doctorId,
        int $actorId,
        string $reason,
        ?string $ipAddress
    ): array {
        $reason = $this->requiredReason($reason);
        $connection = $this->getTableLocator()->get('Encounters')->getConnection();

        return $this->transactionalWithAudit($connection, function (Connection $connection, TransactionalAuditWriter $audit) use (
            $encounterId,
            $doctorId,
            $actorId,
            $reason,
            $ipAddress
        ): array {
            $encounter = $connection->execute(
                'SELECT * FROM encounters WHERE id = :id FOR UPDATE',
                ['id' => $encounterId]
            )->fetch('assoc');
            if (!$encounter || (int)$encounter['doctor_id'] !== $doctorId) {
                throw new RuntimeException('ENCOUNTER_NOT_FOUND');
            }
            if ($encounter['status'] === 'abandoned') {
                return ['id' => $encounterId, 'status' => 'abandoned', 'replayed' => true];
            }
            if ($encounter['status'] !== 'in_progress') {
                throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
            }

            $checkIn = $connection->execute(
                'SELECT id, patient_id, appointment_id, status
                FROM check_ins
                WHERE id = :id',
                ['id' => $encounter['check_in_id']]
            )->fetch('assoc');

            if (
                !$checkIn
                || (int)$checkIn['patient_id'] !== (int)$encounter['patient_id']
                || $checkIn['status'] !== 'active'
            ) {
                throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
            }

            $now = $this->formatTimestamp($this->now());

            if ($checkIn['appointment_id'] !== null) {
                $updatedAppointment = $connection->execute(
                    "UPDATE appointments
                    SET status = 'checked_in', updated_at = NOW()
                    WHERE id = :id AND status = 'in_progress'",
                    ['id' => $checkIn['appointment_id']]
                );

                if ($updatedAppointment->rowCount() !== 1) {
                    throw new RuntimeException('APPOINTMENT_NOT_ABANDONABLE');
                }
            }

            $updatedCheckIn = $connection->execute(
                "UPDATE check_ins
                SET status = 'closed', closed_at = :closed_at, closed_by = :closed_by,
                    close_reason = :reason
                WHERE id = :id AND status = 'active'",
                ['closed_at' => $now, 'closed_by' => $actorId, 'reason' => $reason, 'id' => $checkIn['id']]
            );

            if ($updatedCheckIn->rowCount() !== 1) {
                throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
            }

            $updatedEncounter = $connection->execute(
                "UPDATE encounters
                SET status = 'abandoned', abandoned_at = :abandoned_at,
                    abandoned_by = :abandoned_by, abandonment_reason = :reason, updated_at = NOW()
                WHERE id = :id AND status = 'in_progress'",
                [
                    'abandoned_at' => $now,
                    'abandoned_by' => $actorId,
                    'reason' => $reason,
                    'id' => $encounterId,
                ]
            );

            if ($updatedEncounter->rowCount() !== 1) {
                throw new RuntimeException('ENCOUNTER_NOT_ACTIVE');
            }

            $this->audit(
                $audit,
                $connection,
                $actorId,
                'abandon_encounter',
                'Encounter',
                $encounterId,
                ['from_status' => 'in_progress', 'to_status' => 'abandoned', 'reason_recorded' => true],
                $ipAddress
            );

            return ['id' => $encounterId, 'status' => 'abandoned', 'replayed' => false];
        });
    }


    private function idempotentQueueTransition(
        string $operation,
        int $entryId,
        array $allowedFrom,
        string $toStatus,
        string $eventType,
        string $reason,
        int $actorId,
        string $key,
        ?string $ipAddress
    ): array {
        $reason = $this->requiredReason($reason);

        return $this->runIdempotent(
            $operation,
            $actorId,
            $key,
            ['queue_entry_id' => $entryId, 'reason' => $reason],
            'QueueEntry',
            function (Connection $connection, TransactionalAuditWriter $audit) use (
                $entryId,
                $allowedFrom,
                $toStatus,
                $eventType,
                $reason,
                $actorId,
                $ipAddress
            ): array {
                $checkIn = null;

                if ($toStatus === 'withdrawn') {
                    $reference = $connection->execute(
                        'SELECT q.check_in_id, c.patient_id, c.appointment_id
                        FROM queue_entries q
                        JOIN check_ins c ON c.id = q.check_in_id
                        WHERE q.id = :entry_id',
                        ['entry_id' => $entryId]
                    )->fetch('assoc');

                    if (!$reference) {
                        throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
                    }

                    $patient = $connection->execute(
                        'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                        ['id' => $reference['patient_id']]
                    )->fetch('assoc');

                    if (!$patient) {
                        throw new RuntimeException('PATIENT_NOT_FOUND');
                    }

                    $appointment = null;
                    if ($reference['appointment_id'] !== null) {
                        $appointment = $connection->execute(
                            'SELECT id FROM appointments WHERE id = :id FOR UPDATE',
                            ['id' => $reference['appointment_id']]
                        )->fetch('assoc');

                        if (!$appointment) {
                            throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                        }
                    }

                    $checkIn = $connection->execute(
                        'SELECT * FROM check_ins WHERE id = :id FOR UPDATE',
                        ['id' => $reference['check_in_id']]
                    )->fetch('assoc');

                    if (!$checkIn) {
                        throw new RuntimeException('CHECK_IN_NOT_FOUND');
                    }

                    if ((int)$checkIn['patient_id'] !== (int)$reference['patient_id']
                        || (int)($checkIn['appointment_id'] ?? 0)
                            !== (int)($reference['appointment_id'] ?? 0)) {
                        throw new RuntimeException('OPERATION_CONFLICT');
                    }

                    if ($checkIn['status'] !== 'active') {
                        throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
                    }
                }

                $entry = $this->lockQueueEntry($connection, $entryId);

                if ($toStatus === 'withdrawn'
                    && $checkIn !== null
                    && (int)$entry['check_in_id'] !== (int)$checkIn['id']) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }

                if (!in_array($entry['status'], $allowedFrom, true)) {
                    throw new RuntimeException('QUEUE_TRANSITION_NOT_ALLOWED');
                }

                $from = $entry['status'];

                $this->transitionQueue(
                    $connection,
                    $entry,
                    $toStatus,
                    $eventType,
                    $actorId,
                    $reason
                );

                if ($toStatus === 'withdrawn') {
                    $closedCheckIn = $connection->execute(
                        "UPDATE check_ins SET status = 'closed', closed_at = :closed_at,
                            closed_by = :closed_by, close_reason = :reason
                        WHERE id = :id AND status = 'active'",
                        [
                            'closed_at' => $this->formatTimestamp($this->now()),
                            'closed_by' => $actorId,
                            'reason' => $reason,
                            'id' => $checkIn['id'],
                        ]
                    );

                    if ($closedCheckIn->rowCount() !== 1) {
                        throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
                    }
                }

                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    $eventType === 'skipped' ? 'skip_queue_entry' : 'withdraw_queue_entry',
                    'QueueEntry',
                    (int)$entry['id'],
                    ['from_status' => $from, 'to_status' => $toStatus, 'reason_recorded' => true],
                    $ipAddress
                );

                return ['id' => (int)$entry['id'], 'status' => $toStatus];
            }
        );
    }

    private function transitionWithoutIdempotency(
        int $entryId,
        array $allowedFrom,
        string $toStatus,
        string $eventType,
        int $actorId,
        ?string $reason,
        ?string $ipAddress
    ): array {
        $connection = $this->getTableLocator()->get('QueueEntries')->getConnection();
        return $this->transactionalWithAudit($connection, function (Connection $connection, TransactionalAuditWriter $audit) use (
            $entryId,
            $allowedFrom,
            $toStatus,
            $eventType,
            $actorId,
            $reason,
            $ipAddress
        ): array {
            $entry = $this->lockQueueEntry($connection, $entryId);
            if ($entry['status'] === $toStatus) {
                return ['id' => $entryId, 'status' => $toStatus, 'replayed' => true];
            }
            if (!in_array($entry['status'], $allowedFrom, true)) {
                throw new RuntimeException('QUEUE_TRANSITION_NOT_ALLOWED');
            }
            $from = $entry['status'];
            $this->transitionQueue($connection, $entry, $toStatus, $eventType, $actorId, $reason);
            $this->audit(
                $audit,
                $connection,
                $actorId,
                'call_queue_entry',
                'QueueEntry',
                $entryId,
                ['from_status' => $from, 'to_status' => $toStatus],
                $ipAddress
            );

            return ['id' => $entryId, 'status' => $toStatus, 'replayed' => false];
        });
    }

    private function recordLateArrivalReschedule(
        int $appointmentId,
        int $actorId,
        string $key,
        string $reason,
        ?string $ipAddress
    ): array {
        return $this->runIdempotent(
            'late_arrival_reschedule',
            $actorId,
            $key,
            ['appointment_id' => $appointmentId, 'disposition' => 'reschedule', 'reason' => $reason],
            'LateArrivalDisposition',
            function (Connection $connection, TransactionalAuditWriter $audit) use ($appointmentId, $actorId, $reason, $ipAddress): array {
                $appointment = $connection->execute(
                    'SELECT * FROM appointments WHERE id = :id FOR UPDATE',
                    ['id' => $appointmentId]
                )->fetch('assoc');
                if (!$appointment) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }
                if (!in_array($appointment['status'], ['confirmed', 'late'], true)) {
                    throw new RuntimeException('APPOINTMENT_NOT_CHECKINABLE');
                }
                $assessment = $this->buildLateArrivalAssessment($connection, $appointment, $this->now());
                $this->validateLateArrivalDisposition($assessment, 'reschedule', $reason);
                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'late_arrival_reschedule_recommended',
                    'Appointment',
                    $appointmentId,
                    [
                        'lateness_seconds' => $assessment['lateness_seconds'],
                        'thresholds_minutes' => $assessment['thresholds_minutes'],
                        'disposition' => 'reschedule',
                        'reason' => $reason,
                        'appointment_status_unchanged' => true,
                    ],
                    $ipAddress
                );

                return ['id' => $appointmentId, 'status' => 'reschedule_recommended'];
            }
        );
    }

    private function recordLateArrivalDeferral(
        int $appointmentId,
        int $actorId,
        string $key,
        string $reason,
        ?string $ipAddress
    ): array {
        return $this->runIdempotent(
            'late_arrival_defer',
            $actorId,
            $key,
            [
                'appointment_id' => $appointmentId,
                'disposition' => 'defer_to_end_of_day',
                'reason' => $reason,
            ],
            'LateArrivalDisposition',
            function (Connection $connection, TransactionalAuditWriter $audit) use (
                $appointmentId,
                $actorId,
                $reason,
                $ipAddress
            ): array {
                $patientReference = $connection->execute(
                    'SELECT patient_id FROM appointments WHERE id = :id',
                    ['id' => $appointmentId]
                )->fetch('assoc');

                if (!$patientReference) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }

                $patient = $connection->execute(
                    'SELECT id FROM patients WHERE id = :id FOR UPDATE',
                    ['id' => $patientReference['patient_id']]
                )->fetch('assoc');

                if (!$patient) {
                    throw new RuntimeException('PATIENT_NOT_FOUND');
                }

                $appointment = $connection->execute(
                    'SELECT * FROM appointments WHERE id = :id FOR UPDATE',
                    ['id' => $appointmentId]
                )->fetch('assoc');

                if (!$appointment) {
                    throw new RuntimeException('APPOINTMENT_NOT_FOUND');
                }

                if ((int)$appointment['patient_id'] !== (int)$patientReference['patient_id']) {
                    throw new RuntimeException('OPERATION_CONFLICT');
                }

                if (!empty($appointment['cancellation_requested_at'])) {
                    throw new RuntimeException('CANCELLATION_PENDING');
                }

                if (!in_array($appointment['status'], ['confirmed', 'late'], true)) {
                    throw new RuntimeException('APPOINTMENT_NOT_CHECKINABLE');
                }

                $scheduledAt = $this->localDateTime((string)$appointment['scheduled_at']);
                $now = $this->now();

                if ($scheduledAt->format('Y-m-d') !== $now->format('Y-m-d')) {
                    throw new RuntimeException('APPOINTMENT_NOT_TODAY');
                }

                $assessment = $this->buildLateArrivalAssessment(
                    $connection,
                    $appointment,
                    $now
                );

                $this->validateLateArrivalDisposition(
                    $assessment,
                    'defer_to_end_of_day',
                    $reason
                );

                $this->audit(
                    $audit,
                    $connection,
                    $actorId,
                    'late_arrival_deferred_to_end_of_day',
                    'Appointment',
                    $appointmentId,
                    [
                        'lateness_seconds' => $assessment['lateness_seconds'],
                        'thresholds_minutes' => $assessment['thresholds_minutes'],
                        'disposition' => 'defer_to_end_of_day',
                        'reason' => $reason,
                        'appointment_status_unchanged' => true,
                        'check_in_created' => false,
                        'queue_entry_created' => false,
                    ],
                    $ipAddress
                );

                return [
                    'id' => $appointmentId,
                    'status' => 'deferred_to_end_of_day',
                ];
            }
        );
    }
    private function buildLateArrivalAssessment(
        Connection $connection,
        array $appointment,
        DateTimeImmutable $now
    ): array {
        $settings = $connection->execute(
            'SELECT late_arrival_first_threshold_minutes, late_arrival_second_threshold_minutes
             FROM clinic_settings ORDER BY id LIMIT 1'
        )->fetch('assoc');
        if (!$settings) {
            throw new RuntimeException('CLINIC_SETTINGS_NOT_FOUND');
        }

        $firstThreshold = (int)$settings['late_arrival_first_threshold_minutes'];
        $secondThreshold = (int)$settings['late_arrival_second_threshold_minutes'];
        $scheduledAt = $this->localDateTime((string)$appointment['scheduled_at']);
        $latenessSeconds = max(0, $now->getTimestamp() - $scheduledAt->getTimestamp());
        $band = self::lateArrivalBand($latenessSeconds, $firstThreshold, $secondThreshold);
        $dispositions = match ($band) {
            'on_time' => [],
            'within_first_threshold' => ['accept_now'],
            'between_thresholds' => ['doctor_confirmed', 'defer_to_end_of_day'],
            default => ['move_to_queue_tail', 'reschedule', 'defer_to_end_of_day'],
        };

        $alternatives = [];
        if ($band === 'within_first_threshold') {
            $alternatives = $connection->execute(
                "SELECT d.id AS doctor_id, dp.display_name, ds.id AS doctor_schedule_id, ds.room
                 FROM doctors d
                 JOIN doctor_profiles dp ON dp.doctor_id = d.id
                 JOIN doctor_schedules ds ON ds.doctor_id = d.id
                 JOIN doctors current_doctor ON current_doctor.id = :current_doctor_id
                 WHERE d.id <> current_doctor.id
                   AND d.primary_specialty_id = COALESCE(
                       :specialty_id,
                       current_doctor.primary_specialty_id
                   )
                   AND d.employment_status = 'active'
                   AND ds.is_active = TRUE AND ds.status = 'approved'
                   AND ds.day_of_week = :day_of_week
                   AND ds.start_time <= :starts_by_time AND ds.end_time > :ends_after_time
                   AND NULLIF(BTRIM(ds.room), '') IS NOT NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM doctor_schedule_exceptions dse
                       WHERE dse.doctor_id = d.id AND dse.status = 'approved'
                         AND dse.starts_at <= :at AND dse.ends_at > :at
                   )
                 ORDER BY dp.display_name, ds.id
                 LIMIT 5",
                [
                    'current_doctor_id' => (int)$appointment['doctor_id'],
                    'specialty_id' => $appointment['specialty_id'] ?? null,
                    'day_of_week' => (int)$now->format('w'),
                    'starts_by_time' => $now->format('H:i:s'),
                    'ends_after_time' => $now->format('H:i:s'),
                    'at' => $this->formatTimestamp($now),
                ]
            )->fetchAll('assoc');
            $alternatives = array_map(static function (array $alternative): array {
                return [
                    'doctor_id' => (int)$alternative['doctor_id'],
                    'display_name' => (string)$alternative['display_name'],
                    'doctor_schedule_id' => (int)$alternative['doctor_schedule_id'],
                    'room' => (string)$alternative['room'],
                ];
            }, $alternatives);
        }

        return [
            'appointment_id' => (int)$appointment['id'],
            'scheduled_at' => $scheduledAt->format(DATE_ATOM),
            'assessed_at' => $now->format(DATE_ATOM),
            'lateness_seconds' => $latenessSeconds,
            'band' => $band,
            'decision_required' => $latenessSeconds > 0,
            'thresholds_minutes' => [
                'first' => $firstThreshold,
                'second' => $secondThreshold,
            ],
            'allowed_dispositions' => $dispositions,
            'same_specialty_doctor_suggestions' => $alternatives,
            'appointment_status_unchanged' => true,
        ];
    }

    public static function lateArrivalBand(int $latenessSeconds, int $firstThresholdMinutes, int $secondThresholdMinutes): string
    {
        if ($latenessSeconds <= 0) {
            return 'on_time';
        }
        if ($latenessSeconds <= $firstThresholdMinutes * 60) {
            return 'within_first_threshold';
        }
        if ($latenessSeconds <= $secondThresholdMinutes * 60) {
            return 'between_thresholds';
        }

        return 'above_second_threshold';
    }

    private function validateLateArrivalDisposition(
        array $assessment,
        ?string $disposition,
        ?string $reason
    ): ?string {
        if (!$assessment['decision_required']) {
            if ($disposition !== null || trim((string)$reason) !== '') {
                throw new RuntimeException('LATE_DISPOSITION_NOT_APPLICABLE');
            }
            return null;
        }
        if ($disposition === null || $disposition === '') {
            throw new RuntimeException('LATE_DECISION_REQUIRED');
        }
        if (!in_array($disposition, $assessment['allowed_dispositions'], true)) {
            throw new RuntimeException('LATE_DISPOSITION_NOT_ALLOWED');
        }
        $this->requiredReason((string)$reason);

        return $disposition;
    }

    private function closePreviousCheckIn(Connection $connection, int $checkInId, int $actorId, string $reason): void
    {
        $updated = $connection->execute(
            "UPDATE check_ins SET status = 'closed', closed_at = :closed_at,
                closed_by = :actor_id, close_reason = :reason WHERE id = :id AND status = 'active'",
            [
                'closed_at' => $this->formatTimestamp($this->now()),
                'actor_id' => $actorId,
                'reason' => $reason,
                'id' => $checkInId,
            ]
        );
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('CHECK_IN_NOT_ACTIVE');
        }
    }

    private function assertNoActiveCheckIn(
        Connection $connection,
        int $patientId
    ): void {
        $activeCheckIn = $connection->execute(
            "SELECT id
            FROM check_ins
            WHERE patient_id = :patient_id
            AND status = 'active'
            AND NOT legacy_imported
            LIMIT 1",
            ['patient_id' => $patientId]
        )->fetch('assoc');

        if ($activeCheckIn) {
            throw new RuntimeException('PATIENT_HAS_ACTIVE_INTAKE');
        }
    }

    private function createCheckInAndQueue(
        Connection $connection,
        int $patientId,
        int $doctorId,
        ?int $appointmentId,
        string $source,
        array $schedule,
        DateTimeImmutable $arrivedAt,
        int $actorId,
        ?int $previousCheckInId,
        ?string $reentryReason,
        string $eventType,
        ?string $eventReason
    ): array {
        $serviceDate = $arrivedAt->format('Y-m-d');
        $checkIn = $connection->execute(
            "INSERT INTO check_ins (
                patient_id, doctor_id, appointment_id, source, status, arrived_at,
                recorded_by, previous_check_in_id, reentry_reason
             ) VALUES (
                :patient_id, :doctor_id, :appointment_id, :source, 'active', :arrived_at,
                :recorded_by, :previous_check_in_id, :reentry_reason
             ) RETURNING id",
            [
                'patient_id' => $patientId,
                'doctor_id' => $doctorId,
                'appointment_id' => $appointmentId,
                'source' => $source,
                'arrived_at' => $this->formatTimestamp($arrivedAt),
                'recorded_by' => $actorId,
                'previous_check_in_id' => $previousCheckInId,
                'reentry_reason' => $reentryReason,
            ]
        )->fetch('assoc');
        $queueNumber = $this->allocateQueueNumber($connection, $serviceDate);
        $queueEntry = $connection->execute(
            "INSERT INTO queue_entries (
                check_in_id, doctor_id, doctor_schedule_id, service_date, queue_number,
                room_snapshot, status
             ) VALUES (
                :check_in_id, :doctor_id, :schedule_id, :service_date, :queue_number,
                :room, 'waiting'
             ) RETURNING id",
            [
                'check_in_id' => $checkIn['id'],
                'doctor_id' => $doctorId,
                'schedule_id' => $schedule['id'],
                'service_date' => $serviceDate,
                'queue_number' => $queueNumber,
                'room' => $schedule['room'],
            ]
        )->fetch('assoc');
        $this->insertQueueEvent(
            $connection,
            (int)$queueEntry['id'],
            $eventType,
            null,
            'waiting',
            null,
            $queueNumber,
            $actorId,
            $eventReason,
            1
        );

        return [
            'id' => (int)$queueEntry['id'],
            'check_in_id' => (int)$checkIn['id'],
            'patient_id' => $patientId,
            'doctor_id' => $doctorId,
            'doctor_schedule_id' => (int)$schedule['id'],
            'appointment_id' => $appointmentId,
            'service_date' => $serviceDate,
            'queue_number' => $queueNumber,
            'room_snapshot' => $schedule['room'],
            'status' => 'waiting',
            'version' => 1,
        ];
    }

    private function allocateQueueNumber(Connection $connection, string $serviceDate): int
    {
        $row = $connection->execute(
            'INSERT INTO queue_daily_sequences (service_date, last_number)
             VALUES (:service_date, 1)
             ON CONFLICT (service_date) DO UPDATE
                SET last_number = queue_daily_sequences.last_number + 1, updated_at = NOW()
             RETURNING last_number',
            ['service_date' => $serviceDate]
        )->fetch('assoc');

        return (int)$row['last_number'];
    }

    private function resolveSchedule(
    int $doctorId,
    DateTimeImmutable $dateTime,
    ?int $scheduleId
): array {
    $connection = $this->getTableLocator()->get('DoctorSchedules')->getConnection();

    return $this->resolveScheduleInTransaction(
        $connection,
        $doctorId,
        $dateTime,
        $scheduleId
    );
}

    private function resolveScheduleInTransaction(
        Connection $connection,
        int $doctorId,
        DateTimeImmutable $dateTime,
        ?int $scheduleId
    ): array {
        $time = $dateTime->format('H:i:s');
        $conditions = [
            'doctor_id = :doctor_id',
            'day_of_week = :day_of_week',
            'is_active = TRUE',
            "status = 'approved'",
            'start_time <= :time',
            'end_time > :time',
        ];
        $params = [
            'doctor_id' => $doctorId,
            'day_of_week' => (int)$dateTime->format('w'),
            'time' => $time,
        ];

        if ($scheduleId !== null) {
            $conditions[] = 'id = :schedule_id';
            $params['schedule_id'] = $scheduleId;
        }

        $schedule = $connection->execute(
            'SELECT id, doctor_id, start_time, end_time, room
            FROM doctor_schedules WHERE ' . implode(' AND ', $conditions) . '
            ORDER BY id LIMIT 1',
            $params
        )->fetch('assoc');

        if (!$schedule || trim((string)$schedule['room']) === '') {
            throw new RuntimeException('NO_ACTIVE_SCHEDULE_OR_ROOM');
        }

        $exception = $connection->execute(
            "SELECT id FROM doctor_schedule_exceptions
            WHERE doctor_id = :doctor_id AND status = 'approved'
            AND starts_at <= :at AND ends_at > :at
            LIMIT 1",
            ['doctor_id' => $doctorId, 'at' => $this->formatTimestamp($dateTime)]
        )->fetch('assoc');

        if ($exception) {
            throw new RuntimeException('SCHEDULE_BLOCKED');
        }

        return [
            'id' => (int)$schedule['id'],
            'doctor_id' => (int)$schedule['doctor_id'],
            'room' => trim((string)$schedule['room']),
        ];
    }

    private function assertShiftEnded(Connection $connection, array $entry): void
    {
        $schedule = $connection->execute(
            'SELECT end_time FROM doctor_schedules WHERE id = :id AND doctor_id = :doctor_id',
            ['id' => $entry['doctor_schedule_id'], 'doctor_id' => $entry['doctor_id']]
        )->fetch('assoc');
        if (!$schedule) {
            throw new RuntimeException('SCHEDULE_NOT_FOUND');
        }
        $now = $this->now();
        $shiftEnd = new DateTimeImmutable(
            $entry['service_date'] . ' ' . $schedule['end_time'],
            new DateTimeZone(self::TIMEZONE)
        );
        if ($now < $shiftEnd) {
            throw new RuntimeException('SHIFT_NOT_ENDED');
        }
    }

    private function lockQueueEntry(Connection $connection, int $entryId): array
    {
        $entry = $connection->execute(
            'SELECT * FROM queue_entries WHERE id = :id FOR UPDATE',
            ['id' => $entryId]
        )->fetch('assoc');
        if (!$entry) {
            throw new RuntimeException('QUEUE_ENTRY_NOT_FOUND');
        }
        return $entry;
    }

    private function transitionQueue(
        Connection $connection,
        array $entry,
        string $toStatus,
        string $eventType,
        int $actorId,
        ?string $reason,
        ?int $queueNumber = null
    ): void {
        (new ClinicOperationsStateMachine())->assertTransition('queue_entry', $entry['status'], $toStatus);
        $numberBefore = (int)$entry['queue_number'];
        $numberAfter = $queueNumber ?? $numberBefore;
        $timestampColumn = match ($toStatus) {
            'called' => 'called_at',
            'accepted' => 'accepted_at',
            'withdrawn' => 'withdrawn_at',
            'no_show' => 'no_show_at',
            default => null,
        };
        $timestampSet = $timestampColumn ? ", {$timestampColumn} = :transition_at" : '';
        $updated = $connection->execute(
            "UPDATE queue_entries SET status = :status, queue_number = :queue_number,
                version = version + 1, updated_at = NOW(){$timestampSet}
             WHERE id = :id AND status = :from_status AND version = :version",
            [
                'status' => $toStatus,
                'queue_number' => $numberAfter,
                'id' => $entry['id'],
                'from_status' => $entry['status'],
                'version' => $entry['version'],
                ...($timestampColumn ? ['transition_at' => $this->formatTimestamp($this->now())] : []),
            ]
        );
        if ($updated->rowCount() !== 1) {
            throw new RuntimeException('OPERATION_CONFLICT');
        }
        $this->insertQueueEvent(
            $connection,
            (int)$entry['id'],
            $eventType,
            $entry['status'],
            $toStatus,
            $numberBefore,
            $numberAfter,
            $actorId,
            $reason,
            (int)$entry['version'] + 1
        );
    }

    private function insertQueueEvent(
        Connection $connection,
        int $entryId,
        string $eventType,
        ?string $fromStatus,
        string $toStatus,
        ?int $numberBefore,
        ?int $numberAfter,
        int $actorId,
        ?string $reason,
        int $version
    ): void {
        $connection->execute(
            'INSERT INTO queue_entry_events (
                queue_entry_id, event_type, from_status, to_status,
                queue_number_before, queue_number_after, actor_user_id, reason, event_key, details
             ) VALUES (
                :queue_entry_id, :event_type, :from_status, :to_status,
                :number_before, :number_after, :actor_user_id, :reason, :event_key, CAST(:details AS JSONB)
             )',
            [
                'queue_entry_id' => $entryId,
                'event_type' => $eventType,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'number_before' => $numberBefore,
                'number_after' => $numberAfter,
                'actor_user_id' => $actorId,
                'reason' => $reason,
                'event_key' => sprintf('queue:%d:version:%d:%s', $entryId, $version, $eventType),
                'details' => json_encode([], JSON_THROW_ON_ERROR),
            ]
        );
    }

    private function runIdempotent(
        string $operation,
        int $actorId,
        string $key,
        array $payload,
        string $resourceType,
        callable $callback,
        ?callable $beforeReplay = null
    ): array {
        if ($key === '' || strlen($key) > 128) {
            throw new RuntimeException('IDEMPOTENCY_KEY_REQUIRED');
        }
        $connection = $this->getTableLocator()->get('ClinicOperationIdempotency')->getConnection();
        $hash = hash('sha256', json_encode($this->canonicalize($payload), JSON_THROW_ON_ERROR));

        return $this->transactionalWithAudit($connection, function (Connection $connection, TransactionalAuditWriter $audit) use (
                $operation,
                $actorId,
                $key,
                $hash,
                $resourceType,
                $callback,
                $beforeReplay
            ): array {
                $inserted = $connection->execute(
                    'INSERT INTO clinic_operation_idempotency (
                        actor_user_id, operation, idempotency_key, request_hash
                     ) VALUES (:actor_id, :operation, :key, :request_hash)
                     ON CONFLICT (actor_user_id, operation, idempotency_key) DO NOTHING',
                    [
                        'actor_id' => $actorId,
                        'operation' => $operation,
                        'key' => $key,
                        'request_hash' => $hash,
                    ]
                )->rowCount() === 1;
                $idempotency = $connection->execute(
                    'SELECT * FROM clinic_operation_idempotency
                     WHERE actor_user_id = :actor_id AND operation = :operation
                       AND idempotency_key = :key FOR UPDATE',
                    ['actor_id' => $actorId, 'operation' => $operation, 'key' => $key]
                )->fetch('assoc');
                if (!$idempotency || !hash_equals((string)$idempotency['request_hash'], $hash)) {
                    throw new RuntimeException('IDEMPOTENCY_KEY_REUSED');
                }
                if ($beforeReplay !== null) {
                    $beforeReplay($connection);
                    $audit->assertActive($connection);
                }
                if ($idempotency['resource_id'] !== null) {
                    $resourceId = filter_var(
                        $idempotency['resource_id'],
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    );
                    if ($resourceId === false || $idempotency['resource_type'] === null) {
                        throw new RuntimeException('LEGACY_IDEMPOTENCY_UNVERIFIABLE');
                    }
                    if ($idempotency['resource_type'] !== $resourceType) {
                        throw new RuntimeException('IDEMPOTENCY_KEY_REUSED');
                    }
                    $replay = [
                        'id' => $resourceId,
                        'resource_type' => $idempotency['resource_type'],
                        'replayed' => true,
                    ];
                    if ($operation === 'late_arrival_defer') {
                        $replay['status'] = 'deferred_to_end_of_day';
                    }
                    if ($operation === 'create_patient') {
                        $snapshot = $idempotency['result_snapshot'] ?? null;
                        $replay['warning_snapshot_available'] = $snapshot !== null;
                        $replay['possible_duplicates'] = $snapshot === null
                            ? []
                            : json_decode((string)$snapshot, true, 32, JSON_THROW_ON_ERROR);
                    }

                    return $replay;
                }
                if (!$inserted) {
                    throw new RuntimeException('LEGACY_IDEMPOTENCY_UNVERIFIABLE');
                }

                $audit->assertActive($connection);
                $result = $callback($connection, $audit);
                $audit->assertActive($connection);
                $resourceId = filter_var(
                    $result['id'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                if ($resourceId === false) {
                    throw new RuntimeException('IDEMPOTENCY_RESOURCE_MISSING');
                }
                $updateSql = 'UPDATE clinic_operation_idempotency
                              SET resource_type = :resource_type, resource_id = :resource_id';
                $updateParams = [
                    'resource_type' => $resourceType,
                    'resource_id' => $resourceId,
                    'id' => $idempotency['id'],
                ];
                if ($operation === 'create_patient' && array_key_exists('possible_duplicates', $result)) {
                    $updateSql .= ', result_snapshot = CAST(:result_snapshot AS JSONB)';
                    $updateParams['result_snapshot'] = json_encode(
                        $result['possible_duplicates'],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                    );
                }
                $updateSql .= ' WHERE id = :id';
                $updated = $connection->execute($updateSql, $updateParams);
                if ($updated->rowCount() !== 1) {
                    throw new RuntimeException('IDEMPOTENCY_RESULT_UPDATE_FAILED');
                }
                $result['resource_type'] = $resourceType;
                $result['replayed'] = false;
                if ($operation === 'create_patient') {
                    $result['warning_snapshot_available'] = array_key_exists('possible_duplicates', $result);
                }

                return $result;
            });
    }

    private function savePatientWithAuditGuard(
        Table $patients,
        Connection $connection,
        TransactionalAuditWriter $audit,
        array $data
    ): EntityInterface {
        $patient = $patients->newEntity($data);
        $audit->assertActive($connection);
        if ($patients->getConnection() !== $connection) {
            throw new RuntimeException('DOMAIN_CONNECTION_MISMATCH');
        }

        return $patients->saveOrFail($patient, ['atomic' => false]);
    }

    private function transactionalWithAudit(Connection $connection, callable $callback): mixed
    {
        $driver = $connection->getWriteDriver();
        if ($connection->inTransaction() || $driver->inTransaction()) {
            throw new RuntimeException('TRANSACTION_ALREADY_ACTIVE');
        }
        $writer = $this->auditLogger()->forTransaction($connection);

        try {
            $connection->begin();

            if (!$connection->inTransaction() || !$driver->inTransaction()) {
                throw new RuntimeException('BEGIN_NOT_CONFIRMED');
            }
        } catch (\Throwable $failure) {
            if ($failure instanceof ClinicTransactionOutcomeException) {
                throw $failure;
            }

            try {
                $driverActive = $driver->inTransaction();
                $connectionActive = $connection->inTransaction();
            } catch (\Throwable) {
                throw new ClinicTransactionOutcomeException(
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    $failure
                );
            }
            if ($driverActive || $connectionActive) {
                if (!$this->rollbackConfirmed($connection)) {
                    throw new ClinicTransactionOutcomeException(
                        ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                        ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                        $failure
                    );
                }

                throw new ClinicTransactionOutcomeException(
                    ClinicTransactionOutcomeException::ROLLED_BACK,
                    ClinicTransactionOutcomeException::BEGIN_FAILED,
                    $failure
                );
            }

            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                $failure
            );
        }

        try {
            $writer->assertActive($connection);
            $result = $callback($connection, $writer);
            if ($result === false) {
                throw new RuntimeException('TRANSACTION_CALLBACK_FAILED');
            }
            $writer->assertActive($connection);
        } catch (\Throwable $failure) {
            if ($failure instanceof ClinicTransactionOutcomeException) {
                throw $failure;
            }

            if (!$this->rollbackConfirmed($connection)) {
                throw new ClinicTransactionOutcomeException(
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    $failure
                );
            }

            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::ROLLED_BACK,
                $failure->getMessage() !== '' ? $failure->getMessage() : 'TRANSACTION_CALLBACK_FAILED',
                $failure
            );
        }

        try {
            if (!$connection->commit()
                || $driver->inTransaction()
                || $connection->inTransaction()
            ) {
                throw new RuntimeException('COMMIT_NOT_CONFIRMED');
            }
        } catch (\Throwable $failure) {
            if ($failure instanceof ClinicTransactionOutcomeException) {
                throw $failure;
            }

            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure
            );
        }

        return $result;
    }

    private function rollbackConfirmed(Connection $connection): bool
    {
        try {
            $driver = $connection->getWriteDriver();

            if (!$connection->rollback()) {
                return false;
            }

            return !$connection->inTransaction() && !$driver->inTransaction();
        } catch (\Throwable) {
            return false;
        }
    }

    private function audit(
        TransactionalAuditWriter $audit,
        Connection $connection,
        int $actorId,
        string $action,
        string $entityType,
        int $entityId,
        array $metadata,
        ?string $ipAddress
    ): void {
        $audit->log(
            $connection,
            $actorId,
            $action,
            $entityType,
            $entityId,
            $metadata,
            $ipAddress
        );
    }

    private function auditLogger(): AuditLogger
    {
        $logger = new AuditLogger();
        $logger->setTableLocator($this->getTableLocator());

        return $logger;
    }

    private function findPossibleDuplicates(Connection $connection, array $fields, int $excludeId): array
    {
        $phone = preg_replace('/[^0-9]/', '', (string)($fields['contact_phone'] ?? ''));
        $email = mb_strtolower(trim((string)($fields['contact_email'] ?? '')));
        $name = mb_strtolower(trim((string)$fields['full_name']));
        $dateOfBirth = $fields['date_of_birth'] ?? null;
        $rows = $connection->execute(
            "SELECT p.id, p.patient_code, p.full_name, p.date_of_birth
             FROM patients p
             LEFT JOIN users u ON u.id = p.user_id
             WHERE p.id <> :exclude_id AND (
                (:phone <> '' AND (
                    regexp_replace(COALESCE(p.contact_phone, ''), '[^0-9]', '', 'g') = :phone
                    OR regexp_replace(COALESCE(u.phone, ''), '[^0-9]', '', 'g') = :phone
                ))
                OR (:email <> '' AND (
                    lower(btrim(COALESCE(p.contact_email, ''))) = :email
                    OR lower(btrim(COALESCE(u.email, ''))) = :email
                ))
                OR (lower(btrim(p.full_name)) = :name AND p.date_of_birth IS NOT DISTINCT FROM :date_of_birth)
             )
             ORDER BY p.id LIMIT 10",
            [
                'exclude_id' => $excludeId,
                'phone' => $phone,
                'email' => $email,
                'name' => $name,
                'date_of_birth' => $dateOfBirth,
            ]
        )->fetchAll('assoc');

        return array_map(static function (array $row): array {
            $row['id'] = (int)$row['id'];
            return $row;
        }, $rows);
    }

    private function validatePatientData(array $data): array
    {
        $name = trim((string)($data['full_name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw new RuntimeException('INVALID_PATIENT_NAME');
        }
        $dob = $data['date_of_birth'] ?? null;
        if ($dob !== null && $dob !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$dob);
            if (!$parsed || $parsed->format('Y-m-d') !== $dob || $parsed > $this->now()) {
                throw new RuntimeException('INVALID_PATIENT_DOB');
            }
            $dob = $parsed->format('Y-m-d');
        } else {
            $dob = null;
        }
        $gender = $data['gender'] ?? null;
        if ($gender !== null && $gender !== '' && !in_array($gender, ['male', 'female', 'other'], true)) {
            throw new RuntimeException('INVALID_PATIENT_GENDER');
        }
        $phone = trim((string)($data['contact_phone'] ?? ''));
        if ($phone !== '' && !preg_match('/^\+?[0-9][0-9 ()-]{6,19}$/', $phone)) {
            throw new RuntimeException('INVALID_PATIENT_PHONE');
        }
        $email = mb_strtolower(trim((string)($data['contact_email'] ?? '')));
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255)) {
            throw new RuntimeException('INVALID_PATIENT_EMAIL');
        }
        $address = trim((string)($data['address'] ?? ''));
        if (mb_strlen($address) > 255) {
            throw new RuntimeException('INVALID_PATIENT_ADDRESS');
        }

        return [
            'full_name' => $name,
            'date_of_birth' => $dob,
            'gender' => $gender ?: null,
            'address' => $address !== '' ? $address : null,
            'contact_phone' => $phone !== '' ? $phone : null,
            'contact_email' => $email !== '' ? $email : null,
        ];
    }

    private function normalizeReviewedCandidateIds(array $candidateIds): array
    {
        if (!array_is_list($candidateIds) || count($candidateIds) > 100) {
            throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
        }
        $normalized = [];
        foreach ($candidateIds as $candidateId) {
            if (!is_int($candidateId) || $candidateId < 1) {
                throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
            }
            $normalized[] = $candidateId;
        }
        if (count($normalized) !== count(array_unique($normalized))) {
            throw new RuntimeException('DUPLICATE_REVIEW_REQUIRED');
        }
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function validateIdentityVerification(array $verification, string $dateOfBirth): array
    {
        if (array_diff(array_keys($verification), ['patient_identity_confirmed', 'representative']) !== []
            || ($verification['patient_identity_confirmed'] ?? null) !== true
        ) {
            throw new RuntimeException('IDENTITY_ATTESTATION_REQUIRED');
        }

        $representative = $verification['representative'] ?? null;
        $isMinor = $dateOfBirth > $this->now()->modify('-18 years')->format('Y-m-d');
        if ($representative === null) {
            if ($isMinor) {
                throw new RuntimeException('IDENTITY_ATTESTATION_REQUIRED');
            }

            return ['patient_identity_confirmed' => true];
        }
        if (!is_array($representative)
            || array_diff(array_keys($representative), ['identity_confirmed', 'relationship_confirmed']) !== []
            || ($representative['identity_confirmed'] ?? null) !== true
            || ($representative['relationship_confirmed'] ?? null) !== true
        ) {
            throw new RuntimeException('IDENTITY_ATTESTATION_REQUIRED');
        }

        return [
            'patient_identity_confirmed' => true,
            'representative' => [
                'identity_confirmed' => true,
                'relationship_confirmed' => true,
            ],
        ];
    }

    private function requiredReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new RuntimeException('REASON_REQUIRED');
        }
        return $reason;
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalize($item);
            }
        }
        unset($item);
        if (!array_is_list($value)) {
            ksort($value);
        }
        return $value;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE));
    }

    private function localDateTime(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone(self::TIMEZONE));
    }

    private function formatTimestamp(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d H:i:s');
    }
}
