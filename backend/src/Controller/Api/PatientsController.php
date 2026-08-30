<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;

/**
 * Hồ sơ cá nhân bệnh nhân đang đăng nhập - dùng cho trang Profile.
 * Toàn bộ số liệu (số đợt khám, số đơn thuốc, số lịch sắp tới) tính thật
 * từ dữ liệu appointments/prescriptions, không hard-code.
 */
class PatientsController extends AppController
{
    public function me()
    {
        $this->requireRole(['patient']);

        $patientsTable = $this->fetchTable('Patients');
        $patient = $patientsTable->find()
            ->where(['user_id' => $this->currentUserId()])
            ->contain(['Users', 'PatientAllergies'])
            ->firstOrFail();

        $appointmentsTable = $this->fetchTable('Appointments');
        $completedCount = $appointmentsTable->find()
            ->where(['patient_id' => $patient->id, 'status' => 'completed'])
            ->count();
        $upcomingCount = $appointmentsTable->find()
            ->where(['patient_id' => $patient->id, 'status IN' => ['pending', 'confirmed', 'checked_in', 'in_progress']])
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
        if (!empty($patientFields)) {
            $patientsTable->patchEntity($patient, $patientFields);
            $patientsTable->saveOrFail($patient);
        }

        // Số điện thoại nằm ở bảng users, không phải patients.
        if (!empty($data['phone'])) {
            $usersTable = $this->fetchTable('Users');
            $user = $usersTable->get($this->currentUserId());
            $user->phone = $data['phone'];
            $usersTable->save($user);
        }

        // Dị ứng: thay thế toàn bộ danh sách bằng chuỗi phân cách dấu phẩy gửi lên
        if (isset($data['allergies'])) {
            $allergiesTable = $this->fetchTable('PatientAllergies');
            $allergiesTable->deleteAll(['patient_id' => $patient->id]);

            $allergenNames = array_filter(array_map('trim', explode(',', (string)$data['allergies'])));
            foreach ($allergenNames as $allergen) {
                $allergiesTable->save($allergiesTable->newEntity([
                    'patient_id' => $patient->id,
                    'allergen' => $allergen,
                ]));
            }
        }

        return $this->respond(['message' => 'Đã cập nhật hồ sơ thành công.']);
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
                'PrescriptionItems',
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