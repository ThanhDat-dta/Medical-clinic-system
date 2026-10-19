<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Controller\Api\ArticleImageUploadTrait;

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
            ->contain(['Users', 'PatientAllergies', 'EmergencyContacts'])
            ->firstOrFail();
        if ($patient->user) {
            unset($patient->user->password_hash);
        }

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
            if (!$date || $date->format('Y-m-d') !== $patientFields['date_of_birth']) {
                return $this->respondError('Ngày sinh không hợp lệ.', 422);
            }
        }
        if (isset($patientFields['gender']) && $patientFields['gender'] !== ''
            && !in_array($patientFields['gender'], ['male', 'female', 'other'], true)) {
            return $this->respondError('Giới tính không hợp lệ.', 422);
        }
        foreach (['weight_kg', 'height_cm'] as $measurement) {
            if (isset($patientFields[$measurement]) && $patientFields[$measurement] !== ''
                && (!is_numeric($patientFields[$measurement]) || (float)$patientFields[$measurement] <= 0)) {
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
        $connection->transactional(function () use ($patientsTable, $patient, $patientFields, $data): void {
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
        });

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
        $allergy = $table->newEntity([
            'patient_id' => $patient->id,
            'allergen' => $allergen,
            'reaction' => trim((string)($data['reaction'] ?? '')) ?: null,
            'severity' => $severity !== '' ? $severity : null,
        ]);
        $table->saveOrFail($allergy);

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
        if (isset($data['reaction']) && mb_strlen(trim((string)$data['reaction'])) > 255) {
            return $this->respondError('Mô tả phản ứng không quá 255 ký tự.', 422);
        }

        $fields = array_intersect_key($data, array_flip(['allergen', 'reaction', 'severity']));
        $table->patchEntity($allergy, $fields);
        $table->saveOrFail($allergy);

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
        $table->deleteOrFail($allergy);

        return $this->respond(['message' => 'Đã xóa thông tin dị ứng.']);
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
        $table->saveOrFail($contact);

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
        $table->saveOrFail($contact);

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
        $table->deleteOrFail($contact);

        return $this->respond(['message' => 'Đã xóa người liên hệ khẩn cấp.']);
    }

    private function getCurrentPatient()
    {
        return $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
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
            ->order(['Prescriptions.created_at' => 'DESC'])
            ->all()
            ->toArray();

        return $this->respond(['prescriptions' => $prescriptions]);
    }
}