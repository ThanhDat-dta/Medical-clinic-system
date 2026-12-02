<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Controller\Api\ArticleImageUploadTrait;
use App\Service\AuditLogger;
use Cake\Database\Exception\QueryException;
use Cake\I18n\FrozenTime;

/**
 * Hồ sơ cá nhân bệnh nhân đang đăng nhập - dùng cho trang Profile.
 * Toàn bộ số liệu (số đợt khám, số đơn thuốc, số lịch sắp tới) tính thật
 * từ dữ liệu appointments/prescriptions, không hard-code.
 */
class PatientsController extends AppController
{
    use ArticleImageUploadTrait;

    public function me()
    {
        $this->requireRole(['patient']);

        $patientsTable = $this->fetchTable('Patients');
        $patient = $patientsTable->find()
            ->where(['user_id' => $this->currentUserId()])
            ->contain([
                'Users' => function ($query) {
                    return $query->select(['Users.id', 'Users.email', 'Users.phone', 'Users.is_active']);
                },
                'PatientAllergies',
                'EmergencyContacts',
            ])
            ->firstOrFail();
        if ($patient->user) {
            $patient->status = $patient->user->is_active ? 'active' : 'inactive';
            unset($patient->user->is_active);
        }
        $this->logSensitiveAccess('view_patient_profile', 'Patient', (int)$patient->id, true);

        $appointmentsTable = $this->fetchTable('Appointments');
        $completedCount = $appointmentsTable->find()
            ->where(['patient_id' => $patient->id, 'status' => 'completed'])
            ->count();
        $upcomingCount = $appointmentsTable->find()
            ->where(['patient_id' => $patient->id, 'status IN' => ['pending', 'confirmed', 'checked_in', 'in_progress', 'late']])
            ->count();

        $prescriptionsTable = $this->fetchTable('Prescriptions');
        $prescriptionCount = $prescriptionsTable->find()
            ->matching('MedicalRecords.Appointments', function ($q) use ($patient) {
                return $q->where(['Appointments.patient_id' => $patient->id]);
            })
            ->where(['MedicalRecords.is_published' => true])
            ->count();

        return $this->respond([
            'patient' => $patient,
            'stats' => [
                'completed_appointments' => $completedCount,
                'upcoming_appointments' => $upcomingCount,
                'prescription_count' => $prescriptionCount,
            ],
        ]);
    }

    public function updateMe()
    {
        $this->requireRole(['patient']);
        $data = $this->request->getData();

        $patientsTable = $this->fetchTable('Patients');
        $patient = $patientsTable->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $patientFields = array_intersect_key($data, array_flip([
            'full_name', 'date_of_birth', 'gender', 'address',
            'blood_type', 'weight_kg', 'height_cm',
        ]));
        if (isset($patientFields['full_name'])) {
            $patientFields['full_name'] = trim((string)$patientFields['full_name']);
            if ($patientFields['full_name'] === '' || mb_strlen($patientFields['full_name']) > 150) {
                return $this->respondError('Họ tên là bắt buộc và không quá 150 ký tự.', 422);
            }
        }
        if (isset($patientFields['date_of_birth']) && $patientFields['date_of_birth'] !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$patientFields['date_of_birth']);
            if (!$date || $date->format('Y-m-d') !== $patientFields['date_of_birth'] || $date > new \DateTimeImmutable('today')) {
                return $this->respondError('Ngày sinh không hợp lệ.', 422);
            }
        }
        if (isset($patientFields['gender']) && $patientFields['gender'] !== ''
            && !in_array($patientFields['gender'], ['male', 'female', 'other'], true)) {
            return $this->respondError('Giới tính không hợp lệ.', 422);
        }
        if (isset($patientFields['address'])) {
            $patientFields['address'] = trim((string)$patientFields['address']);
            if (mb_strlen($patientFields['address']) > 255) {
                return $this->respondError('Địa chỉ không được vượt quá 255 ký tự.', 422);
            }
        }
        foreach (['weight_kg', 'height_cm'] as $measurement) {
            if (isset($patientFields[$measurement]) && $patientFields[$measurement] !== ''
                && (!is_numeric($patientFields[$measurement]) || (float)$patientFields[$measurement] <= 0 || (float)$patientFields[$measurement] > 999.99)) {
                return $this->respondError('Cân nặng và chiều cao phải là số lớn hơn 0.', 422);
            }
            if (($patientFields[$measurement] ?? null) === '') {
                $patientFields[$measurement] = null;
            }
        }
        if (($patientFields['gender'] ?? null) === '') {
            $patientFields['gender'] = null;
        }
        if (($patientFields['date_of_birth'] ?? null) === '') {
            $patientFields['date_of_birth'] = null;
        }
        if (isset($patientFields['blood_type']) && $patientFields['blood_type'] !== ''
            && !in_array($patientFields['blood_type'], ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'A', 'B', 'AB', 'O'], true)) {
            return $this->respondError('Nhóm máu không hợp lệ.', 422);
        }
        if (isset($data['phone'])) {
            $phone = trim((string)$data['phone']);
            if ($phone !== '' && !preg_match('/^0[0-9]{9,10}$/', $phone)) {
                return $this->respondError('Số điện thoại không hợp lệ.', 422);
            }

            $usersTable = $this->fetchTable('Users');
            if ($phone !== '' && $usersTable->exists([
                'phone' => $phone,
                'id !=' => $this->currentUserId(),
            ])) {
                return $this->respondError('Số điện thoại đã được sử dụng.', 409);
            }
        }

        $connection = $patientsTable->getConnection();
        $changedFields = array_values(array_unique([
            ...array_keys($patientFields),
            ...(array_key_exists('phone', $data) ? ['phone'] : []),
        ]));
        try {
            $connection->transactional(function () use ($patientsTable, $patient, $patientFields, $data, $changedFields): void {
            if (!empty($patientFields)) {
                $patientsTable->patchEntity($patient, $patientFields);
                $patientsTable->saveOrFail($patient);
            }

            if (isset($data['phone'])) {
                $user = $this->fetchTable('Users')->get($this->currentUserId());
                $phone = trim((string)$data['phone']);
                $user->phone = $phone === '' ? null : $phone;
                $this->fetchTable('Users')->saveOrFail($user);
            }
            if ($changedFields !== []) {
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'update_patient_profile',
                    'Patient',
                    (int)$patient->id,
                    ['changed_fields' => $changedFields],
                    $this->request->clientIp()
                );
            }
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $this->respondError('Số điện thoại đã được sử dụng.', 409);
        }

        return $this->respond(['message' => 'Đã cập nhật hồ sơ thành công.']);
    }

    public function uploadAvatar()
    {
        $this->requireRole(['patient']);

        return $this->processImageUpload('patient-avatars', function (string $imageUrl, string $imagePath) {
            $patientsTable = $this->fetchTable('Patients');
            $patient = $patientsTable->find()
                ->where(['user_id' => $this->currentUserId()])
                ->firstOrFail();
            $patient->avatar = $imageUrl;
            $patientsTable->saveOrFail($patient);

            return $this->respond(['avatar' => $imageUrl, 'message' => 'Đã cập nhật ảnh đại diện.'], 200);
        });
    }

    public function addAllergy()
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $data = $this->request->getData();
        $allergen = trim((string)($data['allergen'] ?? ''));

        if ($allergen === '' || mb_strlen($allergen) > 255) {
            return $this->respondError('Tên dị ứng là bắt buộc và không quá 255 ký tự.', 422);
        }
        if (isset($data['reaction']) && mb_strlen(trim((string)$data['reaction'])) > 255) {
            return $this->respondError('Mô tả phản ứng không quá 255 ký tự.', 422);
        }
        $severity = trim((string)($data['severity'] ?? ''));
        if ($severity !== '' && !in_array($severity, ['mild', 'moderate', 'severe'], true)) {
            return $this->respondError('Mức độ dị ứng không hợp lệ.', 422);
        }

        $table = $this->fetchTable('PatientAllergies');
        if ($this->hasDuplicateAllergy($table, (int)$patient->id, $allergen)) {
            return $this->respondError('Thông tin dị ứng này đã được ghi nhận.', 409);
        }
        $allergy = $table->newEntity([
            'patient_id' => $patient->id,
            'allergen' => $allergen,
            'reaction' => trim((string)($data['reaction'] ?? '')) ?: null,
            'severity' => $severity !== '' ? $severity : null,
            'source' => 'patient_reported',
            'verification_status' => 'unverified',
            'recorded_by' => $this->currentUserId(),
        ]);
        try {
            $table->getConnection()->transactional(function () use ($table, $allergy, $patient): void {
                $table->saveOrFail($allergy);
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'record_patient_allergy',
                    'PatientAllergy',
                    (int)$allergy->id,
                    ['patient_id' => (int)$patient->id, 'source' => 'patient_reported'],
                    $this->request->clientIp()
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $this->respondError('Thông tin dị ứng này đã được ghi nhận.', 409);
        }

        return $this->respond(['allergy' => $allergy], 201);
    }

    public function updateAllergy($id)
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $table = $this->fetchTable('PatientAllergies');
        $allergy = $table->find()->where([
            'id' => $id,
            'patient_id' => $patient->id,
        ])->first();
        if (!$allergy) {
            return $this->respondError('Không tìm thấy thông tin dị ứng.', 404);
        }
        if ($allergy->source !== 'patient_reported' || $allergy->verification_status === 'verified') {
            return $this->respondError('Dị ứng đã được xác nhận hoặc ghi nhận từ hồ sơ; không thể tự sửa.', 403);
        }
        $data = $this->request->getData();

        if (array_key_exists('allergen', $data)) {
            $data['allergen'] = trim((string)$data['allergen']);
            if ($data['allergen'] === '' || mb_strlen($data['allergen']) > 255) {
                return $this->respondError('Tên dị ứng là bắt buộc và không quá 255 ký tự.', 422);
            }
        }
        if (array_key_exists('severity', $data)) {
            $severity = trim((string)($data['severity'] ?? ''));
            if ($severity !== '' && !in_array($severity, ['mild', 'moderate', 'severe'], true)) {
                return $this->respondError('Mức độ dị ứng không hợp lệ.', 422);
            }
            $data['severity'] = $severity !== '' ? $severity : null;
        }
        if (isset($data['allergen']) && $this->hasDuplicateAllergy(
            $table,
            (int)$patient->id,
            (string)$data['allergen'],
            (int)$id
        )) {
            return $this->respondError('Thông tin dị ứng này đã được ghi nhận.', 409);
        }
        if (isset($data['reaction']) && mb_strlen(trim((string)$data['reaction'])) > 255) {
            return $this->respondError('Mô tả phản ứng không quá 255 ký tự.', 422);
        }

        $fields = array_intersect_key($data, array_flip(['allergen', 'reaction', 'severity']));
        $table->patchEntity($allergy, $fields);
        $allergy->updated_at = FrozenTime::now();
        try {
            $table->getConnection()->transactional(function () use ($table, $allergy, $patient, $fields): void {
                $table->saveOrFail($allergy);
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'update_patient_allergy',
                    'PatientAllergy',
                    (int)$allergy->id,
                    ['patient_id' => (int)$patient->id, 'changed_fields' => array_keys($fields)],
                    $this->request->clientIp()
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $this->respondError('Thông tin dị ứng này đã được ghi nhận.', 409);
        }

        return $this->respond(['allergy' => $allergy]);
    }

    public function deleteAllergy($id)
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $table = $this->fetchTable('PatientAllergies');
        $allergy = $table->find()->where([
            'id' => $id,
            'patient_id' => $patient->id,
        ])->first();
        if (!$allergy) {
            return $this->respondError('Không tìm thấy thông tin dị ứng.', 404);
        }
        if ($allergy->source !== 'patient_reported' || $allergy->verification_status === 'verified') {
            return $this->respondError('Dị ứng đã được xác nhận hoặc ghi nhận từ hồ sơ; không thể xóa.', 403);
        }
        $table->getConnection()->transactional(function () use ($table, $allergy, $patient): void {
            $table->deleteOrFail($allergy);
            (new AuditLogger())->log(
                $this->currentUserId(),
                'remove_patient_reported_allergy',
                'PatientAllergy',
                (int)$allergy->id,
                ['patient_id' => (int)$patient->id],
                $this->request->clientIp()
            );
        });

        return $this->respond(['message' => 'Đã xóa thông tin dị ứng.']);
    }

    public function medicalHistory()
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $this->logSensitiveAccess('view_patient_medical_history', 'Patient', (int)$patient->id, true);

        $history = $this->fetchTable('PatientMedicalHistory')->find()
            ->where(['patient_id' => $patient->id])
            ->order(['created_at' => 'DESC', 'id' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond(['medical_history' => $history]);
    }

    public function addMedicalHistory()
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $data = $this->request->getData();
        $validationError = $this->validateMedicalHistory($data, true);
        if ($validationError !== null) {
            return $this->respondError($validationError, 422);
        }

        $table = $this->fetchTable('PatientMedicalHistory');
        $conditionName = trim((string)$data['condition_name']);
        $historyType = (string)$data['history_type'];
        if ($this->hasDuplicatePatientHistory((int)$patient->id, $conditionName, $historyType)) {
            return $this->respondError('Thông tin tiền sử này đã được ghi nhận.', 409);
        }

        $history = $table->newEntity([
            'patient_id' => $patient->id,
            'condition_name' => $conditionName,
            'history_type' => $historyType,
            'diagnosed_at' => $data['diagnosed_at'] ?? null,
            'status' => $data['status'] ?? null,
            'notes' => trim((string)($data['notes'] ?? '')) ?: null,
            'source' => 'patient_reported',
            'verification_status' => 'unverified',
            'recorded_by' => $this->currentUserId(),
        ]);
        try {
            $table->getConnection()->transactional(function () use ($table, $history, $patient): void {
                $table->saveOrFail($history);
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'record_patient_medical_history',
                    'PatientMedicalHistory',
                    (int)$history->id,
                    ['patient_id' => (int)$patient->id, 'source' => 'patient_reported'],
                    $this->request->clientIp()
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $this->respondError('Thông tin tiền sử này đã được ghi nhận.', 409);
        }

        return $this->respond(['medical_history' => $history], 201);
    }

    public function updateMedicalHistory($id)
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $table = $this->fetchTable('PatientMedicalHistory');
        $history = $table->find()->where([
            'id' => $id,
            'patient_id' => $patient->id,
        ])->first();
        if (!$history) {
            return $this->respondError('Không tìm thấy thông tin tiền sử.', 404);
        }
        if ($history->source !== 'patient_reported' || $history->verification_status === 'verified') {
            return $this->respondError('Thông tin đã được xác nhận hoặc ghi nhận từ hồ sơ; không thể tự sửa.', 403);
        }

        $data = $this->request->getData();
        $validationError = $this->validateMedicalHistory($data, false);
        if ($validationError !== null) {
            return $this->respondError($validationError, 422);
        }
        $fields = array_intersect_key($data, array_flip([
            'condition_name', 'history_type', 'diagnosed_at', 'status', 'notes',
        ]));
        if (isset($fields['condition_name'])) {
            $fields['condition_name'] = trim((string)$fields['condition_name']);
        }
        if (isset($fields['notes'])) {
            $fields['notes'] = trim((string)$fields['notes']) ?: null;
        }
        if (isset($fields['condition_name'], $fields['history_type'])
            && $this->hasDuplicatePatientHistory(
                (int)$patient->id,
                (string)$fields['condition_name'],
                (string)$fields['history_type'],
                (int)$history->id
            )) {
            return $this->respondError('Thông tin tiền sử này đã được ghi nhận.', 409);
        }
        $table->patchEntity($history, $fields);
        $history->updated_at = FrozenTime::now();
        try {
            $table->getConnection()->transactional(function () use ($table, $history, $patient, $fields): void {
                $table->saveOrFail($history);
                (new AuditLogger())->log(
                    $this->currentUserId(),
                    'update_patient_medical_history',
                    'PatientMedicalHistory',
                    (int)$history->id,
                    ['patient_id' => (int)$patient->id, 'changed_fields' => array_keys($fields)],
                    $this->request->clientIp()
                );
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '23505') {
                throw $exception;
            }

            return $this->respondError('Thông tin tiền sử này đã được ghi nhận.', 409);
        }

        return $this->respond(['medical_history' => $history]);
    }

    public function encounters()
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $this->logSensitiveAccess('view_patient_encounter_history', 'Patient', (int)$patient->id, true);

        $rows = $this->fetchTable('Encounters')->getConnection()->execute(
            "SELECT visit_history.*
             FROM (
                 SELECT e.id, e.id AS encounter_id, c.appointment_id, e.status,
                        COALESCE(a.scheduled_at, e.started_at, e.completed_at) AS scheduled_at,
                        a.patient_note AS reason, dp.display_name AS doctor_name, s.name AS specialty_name,
                        mr.id AS record_id, mr.diagnosis, mr.treatment_plan, mr.advice_note,
                        mr.follow_up_note, mr.published_at
                 FROM encounters e
                 JOIN check_ins c ON c.id = e.check_in_id
                 LEFT JOIN appointments a ON a.id = c.appointment_id
                 JOIN doctors d ON d.id = e.doctor_id
                 LEFT JOIN doctor_profiles dp ON dp.doctor_id = d.id
                 LEFT JOIN specialties s ON s.id = a.specialty_id
                 LEFT JOIN LATERAL (
                     SELECT id, diagnosis, treatment_plan, advice_note, follow_up_note, published_at
                     FROM medical_records
                     WHERE encounter_id = e.id AND is_published = TRUE
                     ORDER BY id DESC
                     LIMIT 1
                 ) mr ON TRUE
                 WHERE e.patient_id = :encounter_patient_id AND e.status = 'completed'

                 UNION ALL

                 SELECT a.id, NULL::BIGINT AS encounter_id, a.id AS appointment_id, a.status,
                        a.scheduled_at, a.patient_note AS reason, dp.display_name AS doctor_name,
                        s.name AS specialty_name, mr.id AS record_id, mr.diagnosis,
                        mr.treatment_plan, mr.advice_note, mr.follow_up_note, mr.published_at
                 FROM appointments a
                 JOIN doctors d ON d.id = a.doctor_id
                 LEFT JOIN doctor_profiles dp ON dp.doctor_id = d.id
                 LEFT JOIN specialties s ON s.id = a.specialty_id
                 LEFT JOIN LATERAL (
                     SELECT id, diagnosis, treatment_plan, advice_note, follow_up_note, published_at
                     FROM medical_records
                     WHERE appointment_id = a.id AND is_published = TRUE
                     ORDER BY id DESC
                     LIMIT 1
                 ) mr ON TRUE
                 WHERE a.patient_id = :legacy_patient_id AND a.status = 'completed'
                   AND NOT EXISTS (
                       SELECT 1
                       FROM check_ins ci
                       JOIN encounters existing ON existing.check_in_id = ci.id
                       WHERE ci.appointment_id = a.id
                   )
             ) visit_history
             ORDER BY visit_history.scheduled_at DESC, visit_history.id DESC",
            [
                'encounter_patient_id' => (int)$patient->id,
                'legacy_patient_id' => (int)$patient->id,
            ]
        )->fetchAll('assoc');

        $encounters = array_map(static function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'encounter_id' => $row['encounter_id'] !== null ? (int)$row['encounter_id'] : null,
                'appointment_id' => $row['appointment_id'] !== null ? (int)$row['appointment_id'] : null,
                'scheduled_at' => $row['scheduled_at'],
                'status' => (string)$row['status'],
                'reason' => $row['reason'],
                'doctor' => ['name' => $row['doctor_name']],
                'specialty' => ['name' => $row['specialty_name']],
                'medical_record' => $row['record_id'] !== null ? [
                    'id' => (int)$row['record_id'],
                    'diagnosis' => $row['diagnosis'],
                    'treatment_plan' => $row['treatment_plan'],
                    'advice_note' => $row['advice_note'],
                    'follow_up_note' => $row['follow_up_note'],
                    'published_at' => $row['published_at'],
                ] : null,
            ];
        }, $rows);

        return $this->respond(['encounters' => $encounters]);
    }

    public function addEmergencyContact()
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $data = $this->request->getData();
        $validationError = $this->validateEmergencyContact($data);
        if ($validationError !== null) {
            return $this->respondError($validationError, 422);
        }

        $table = $this->fetchTable('EmergencyContacts');
        $contact = $table->newEntity([
            'patient_id' => $patient->id,
            'name' => trim((string)$data['name']),
            'relationship' => trim((string)($data['relationship'] ?? '')) ?: null,
            'phone' => trim((string)$data['phone']),
        ]);
        $table->getConnection()->transactional(function () use ($table, $contact, $patient): void {
            $table->saveOrFail($contact);
            (new AuditLogger())->log(
                $this->currentUserId(),
                'add_patient_emergency_contact',
                'EmergencyContact',
                (int)$contact->id,
                ['patient_id' => (int)$patient->id],
                $this->request->clientIp()
            );
        });

        return $this->respond(['emergency_contact' => $contact], 201);
    }

    public function updateEmergencyContact($id)
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $table = $this->fetchTable('EmergencyContacts');
        $contact = $table->find()->where([
            'id' => $id,
            'patient_id' => $patient->id,
        ])->first();
        if (!$contact) {
            return $this->respondError('Không tìm thấy người liên hệ khẩn cấp.', 404);
        }
        $data = $this->request->getData();
        $validationError = $this->validateEmergencyContact($data, false);
        if ($validationError !== null) {
            return $this->respondError($validationError, 422);
        }

        $fields = array_intersect_key($data, array_flip(['name', 'relationship', 'phone']));
        if (isset($fields['name'])) {
            $fields['name'] = trim((string)$fields['name']);
        }
        if (isset($fields['relationship'])) {
            $fields['relationship'] = trim((string)$fields['relationship']) ?: null;
        }
        if (isset($fields['phone'])) {
            $fields['phone'] = trim((string)$fields['phone']);
        }
        $table->patchEntity($contact, $fields);
        $table->getConnection()->transactional(function () use ($table, $contact, $patient, $fields): void {
            $table->saveOrFail($contact);
            (new AuditLogger())->log(
                $this->currentUserId(),
                'update_patient_emergency_contact',
                'EmergencyContact',
                (int)$contact->id,
                ['patient_id' => (int)$patient->id, 'changed_fields' => array_keys($fields)],
                $this->request->clientIp()
            );
        });

        return $this->respond(['emergency_contact' => $contact]);
    }

    public function deleteEmergencyContact($id)
    {
        $this->requireRole(['patient']);
        $patient = $this->getCurrentPatient();
        $table = $this->fetchTable('EmergencyContacts');
        $contact = $table->find()->where([
            'id' => $id,
            'patient_id' => $patient->id,
        ])->first();
        if (!$contact) {
            return $this->respondError('Không tìm thấy người liên hệ khẩn cấp.', 404);
        }
        $table->getConnection()->transactional(function () use ($table, $contact, $patient): void {
            $table->deleteOrFail($contact);
            (new AuditLogger())->log(
                $this->currentUserId(),
                'remove_patient_emergency_contact',
                'EmergencyContact',
                (int)$contact->id,
                ['patient_id' => (int)$patient->id],
                $this->request->clientIp()
            );
        });

        return $this->respond(['message' => 'Đã xóa người liên hệ khẩn cấp.']);
    }

    private function getCurrentPatient()
    {
        return $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }

    private function hasDuplicateAllergy($table, int $patientId, string $allergen, ?int $exceptId = null): bool
    {
        $allergies = $table->find()
            ->select(['id', 'allergen'])
            ->where(['patient_id' => $patientId])
            ->all();

        foreach ($allergies as $existing) {
            if ($exceptId !== null && (int)$existing->id === $exceptId) {
                continue;
            }
            if (mb_strtolower(trim((string)$existing->allergen)) === mb_strtolower(trim($allergen))) {
                return true;
            }
        }

        return false;
    }

    private function hasDuplicatePatientHistory(
        int $patientId,
        string $conditionName,
        string $historyType,
        ?int $exceptId = null
    ): bool
    {
        $history = $this->fetchTable('PatientMedicalHistory')->find()
            ->select(['id', 'condition_name'])
            ->where([
                'patient_id' => $patientId,
                'history_type' => $historyType,
                'source' => 'patient_reported',
                'verification_status' => 'unverified',
            ])
            ->all();

        foreach ($history as $existing) {
            if ($exceptId !== null && (int)$existing->id === $exceptId) {
                continue;
            }
            if (mb_strtolower(trim((string)$existing->condition_name)) === mb_strtolower(trim($conditionName))) {
                return true;
            }
        }

        return false;
    }

    private function validateMedicalHistory(array $data, bool $requireAll): ?string
    {
        if ($requireAll || array_key_exists('condition_name', $data)) {
            $name = trim((string)($data['condition_name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 255) {
                return 'Tên bệnh hoặc thông tin y tế là bắt buộc và không quá 255 ký tự.';
            }
        }
        if ($requireAll || array_key_exists('history_type', $data)) {
            if (!in_array($data['history_type'] ?? null, [
                'condition', 'chronic_condition', 'surgical_history', 'family_history', 'medical_note',
            ], true)) {
                return 'Loại tiền sử y tế không hợp lệ.';
            }
        }
        if (array_key_exists('diagnosed_at', $data) && $data['diagnosed_at'] !== null && $data['diagnosed_at'] !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$data['diagnosed_at']);
            if (!$date || $date->format('Y-m-d') !== $data['diagnosed_at'] || $date > new \DateTimeImmutable('today')) {
                return 'Ngày ghi nhận không hợp lệ.';
            }
        }
        if (isset($data['status']) && !in_array($data['status'], ['active', 'resolved', 'chronic'], true)) {
            return 'Trạng thái tiền sử y tế không hợp lệ.';
        }
        if (isset($data['notes']) && mb_strlen(trim((string)$data['notes'])) > 2000) {
            return 'Ghi chú y tế không được vượt quá 2000 ký tự.';
        }
        if (!$requireAll && array_intersect(['condition_name', 'history_type', 'diagnosed_at', 'status', 'notes'], array_keys($data)) === []) {
            return 'Cần cung cấp ít nhất một trường để cập nhật.';
        }

        return null;
    }

    private function validateEmergencyContact(array $data, bool $requireAll = true): ?string
    {
        if ($requireAll || array_key_exists('name', $data)) {
            $name = trim((string)($data['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 150) {
                return 'Tên người liên hệ là bắt buộc và không quá 150 ký tự.';
            }
        }
        if ($requireAll || array_key_exists('phone', $data)) {
            $phone = trim((string)($data['phone'] ?? ''));
            if (!preg_match('/^0[0-9]{9,10}$/', $phone)) {
                return 'Số điện thoại người liên hệ không hợp lệ.';
            }
        }
        if (isset($data['relationship']) && mb_strlen(trim((string)$data['relationship'])) > 50) {
            return 'Quan hệ không được vượt quá 50 ký tự.';
        }

        return null;
    }

    /** Đổi mật khẩu - dùng cho mục "Bảo mật & Quyền riêng tư" ở Cài đặt */
    public function changePassword()
    {
        $this->requireRole(['patient']);
        $data = $this->request->getData();

        if (empty($data['current_password']) || empty($data['new_password'])) {
            return $this->respondError('Vui lòng nhập đầy đủ mật khẩu hiện tại và mật khẩu mới.', 422);
        }
        if (strlen($data['new_password']) < 8) {
            return $this->respondError('Mật khẩu mới phải có ít nhất 8 ký tự.', 422);
        }

        $usersTable = $this->fetchTable('Users');
        $user = $usersTable->get($this->currentUserId());

        if (!password_verify($data['current_password'], $user->password_hash)) {
            return $this->respondError('Mật khẩu hiện tại không chính xác.', 401);
        }

        $user->password_hash = password_hash($data['new_password'], PASSWORD_BCRYPT);
        $usersTable->saveOrFail($user);

        return $this->respond(['message' => 'Đã đổi mật khẩu thành công.']);
    }

    /** Toàn bộ đơn thuốc của bệnh nhân đang đăng nhập, mới nhất trước */
    public function myPrescriptions()
    {
        $this->requireRole(['patient']);

        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $prescriptions = $this->fetchTable('Prescriptions')->find()
            ->contain([
                'PrescriptionItems.Medications',
                'MedicalRecords.Doctors.DoctorProfiles',
                'MedicalRecords.Appointments.Specialties',
            ])
            ->matching('MedicalRecords.Appointments', function ($q) use ($patient) {
                return $q->where(['Appointments.patient_id' => $patient->id]);
            })
            ->where(['MedicalRecords.is_published' => true])
            ->order(['Prescriptions.created_at' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond(['prescriptions' => $prescriptions]);
    }
}