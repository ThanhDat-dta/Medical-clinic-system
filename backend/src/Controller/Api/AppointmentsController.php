<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\AppointmentService;
use RuntimeException;

/**
 * AppointmentsController
 * Đặt/xem/hủy/dời lịch khám. Toàn bộ logic ràng buộc (slot, giờ hủy/dời)
 * nằm trong AppointmentService để dễ test độc lập với HTTP layer.
 */
class AppointmentsController extends AppController
{
    private AppointmentService $appointmentService;

    public function initialize(): void
    {
        parent::initialize();
        $this->appointmentService = new AppointmentService();
    }

    /** Bệnh nhân xem lịch khám của chính mình */
    public function index()
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $status = $this->request->getQuery('status'); // upcoming|past|cancelled
        $query = $this->fetchTable('Appointments')->find()
            ->where(['patient_id' => $patient->id])
            ->contain(['Doctors.DoctorProfiles', 'Specialties'])
            ->order(['scheduled_at' => 'DESC']);

        if ($status === 'upcoming') {
            $query->where(['status IN' => ['pending', 'confirmed', 'checked_in', 'in_progress']]);
        } elseif ($status === 'past') {
            $query->where(['status' => 'completed']);
        } elseif ($status === 'cancelled') {
            $query->where(['status IN' => ['cancelled', 'no_show']]);
        }

        return $this->respond(['appointments' => $query->all()->toArray()]);
    }

    /** Bác sĩ xem lịch khám của chính mình (route riêng /doctor/appointments) */
    public function myAppointments()
    {
        $this->requireRole(['doctor']);
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $query = $this->fetchTable('Appointments')->find()
            ->where(['doctor_id' => $doctor->id])
            ->contain(['Patients.PatientAllergies', 'Patients.PatientMedicalHistory', 'Patients.PatientMedications', 'Specialties'])
            ->order(['scheduled_at' => 'ASC']);

        $date = $this->request->getQuery('date'); // Y-m-d, dùng cho "Lịch hẹn hôm nay"
        if ($date) {
            $query->where(['scheduled_at >=' => "{$date} 00:00:00", 'scheduled_at <=' => "{$date} 23:59:59"]);
        }

        return $this->respond(['appointments' => $query->all()->toArray()]);
    }

    /** Bác sĩ lưu ghi chú nhanh khi đang khám (khác với hồ sơ bệnh án chính thức) */
    public function saveNote($id)
    {
        $this->requireRole(['doctor']);
        $appointmentsTable = $this->fetchTable('Appointments');
        $appointment = $appointmentsTable->get($id);
        $this->assertOwnership($appointment);

        $appointment->doctor_visit_note = $this->request->getData('note');
        $appointmentsTable->saveOrFail($appointment);

        return $this->respond(['message' => 'Đã lưu ghi chú.']);
    }

    public function view($id)
    {
        $appointment = $this->fetchTable('Appointments')->get($id, contain: ['Doctors.DoctorProfiles', 'Patients', 'Specialties', 'MedicalRecords']);
        $this->assertOwnership($appointment);

        return $this->respond(['appointment' => $appointment]);
    }

    public function add()
    {
        $this->requireRole(['patient']);
        $patientsTable = $this->fetchTable('Patients');
        $patient = $patientsTable->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();

        $data = $this->request->getData();
        $data['patient_id'] = $patient->id;

        // Lưu thật thông tin bệnh nhân điền ở bước "Thông tin" vào hồ sơ,
        // thay vì chỉ hiển thị trên giao diện rồi bỏ đi.
        $this->updatePatientProfileFromBookingForm($patient, $data);

        try {
            $appointment = $this->appointmentService->bookAppointment($data);
            return $this->respond(['appointment' => $appointment], 201);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'SLOT_TAKEN') {
                $suggestions = $this->appointmentService->findAvailableSlots(
                    (int)$data['doctor_id'],
                    new \Cake\I18n\FrozenTime($data['scheduled_at'])
                );
                return $this->respondError(
                    'Khung giờ này vừa có người đặt. Dưới đây là các khung giờ trống khác.',
                    409,
                    ['suggested_slots' => $suggestions]
                );
            }

            return $this->respondError('Không thể đặt lịch: ' . $e->getMessage(), 422);
        }
    }

    public function cancel($id)
    {
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $reason = $this->request->getData('reason');

        try {
            $this->appointmentService->cancelAppointment((int)$id, $this->currentUserRole(), $reason);
            return $this->respond(['message' => 'Hủy lịch khám thành công.']);
        } catch (RuntimeException $e) {
            return $this->respondError($e->getMessage(), 422);
        }
    }

    public function reschedule($id)
    {
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $newTime = $this->request->getData('scheduled_at');

        try {
            $updated = $this->appointmentService->rescheduleAppointment((int)$id, $newTime, $this->currentUserRole());
            return $this->respond(['appointment' => $updated]);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'SLOT_TAKEN') {
                return $this->respondError('Khung giờ mới đã có người đặt, vui lòng chọn khung giờ khác.', 409);
            }

            return $this->respondError($e->getMessage(), 422);
        }
    }

    public function checkIn($id)
    {
        $this->requireRole(['admin', 'receptionist']);
        $appointmentsTable = $this->fetchTable('Appointments');
        $appointment = $appointmentsTable->get($id);
        $appointment->status = 'checked_in';
        $appointment->checked_in_at = \Cake\I18n\FrozenTime::now();
        $appointmentsTable->saveOrFail($appointment);

        return $this->respond(['message' => 'Check-in thành công.']);
    }

    /** Bác sĩ xác nhận đã khám xong */
    public function complete($id)
    {
        $this->requireRole(['doctor']);
        $appointmentsTable = $this->fetchTable('Appointments');
        $appointment = $appointmentsTable->get($id);
        $appointment->status = 'completed';
        $appointment->completed_at = \Cake\I18n\FrozenTime::now();
        $appointmentsTable->saveOrFail($appointment);

        return $this->respond(['message' => 'Đã xác nhận hoàn thành lịch khám.']);
    }

    /**
     * Lưu lại các trường hồ sơ bệnh nhân được điền ở bước "Thông tin" của
     * wizard đặt lịch: họ tên/ngày sinh/giới tính/địa chỉ/nhóm máu vào bảng
     * patients, và tiền sử dị ứng (nếu có) vào bảng patient_allergies.
     * Không bắt buộc - nếu request không gửi field nào thì bỏ qua field đó.
     */
    private function updatePatientProfileFromBookingForm($patient, array $data): void
    {
        $patientsTable = $this->fetchTable('Patients');
        $patchable = array_intersect_key($data, array_flip([
            'full_name', 'date_of_birth', 'gender', 'address', 'blood_type',
        ]));

        if (!empty($patchable)) {
            $patientsTable->patchEntity($patient, $patchable);
            $patientsTable->save($patient);
        }

        if (!empty($data['allergies'])) {
            $allergiesTable = $this->fetchTable('PatientAllergies');
            $exists = $allergiesTable->find()
                ->where(['patient_id' => $patient->id, 'allergen' => $data['allergies']])
                ->count();

            if ($exists === 0) {
                $allergiesTable->save($allergiesTable->newEntity([
                    'patient_id' => $patient->id,
                    'allergen' => $data['allergies'],
                ]));
            }
        }
    }

    private function assertOwnership($appointment): void
    {
        $role = $this->currentUserRole();
        if ($role === 'admin' || $role === 'receptionist') {
            return;
        }

        if ($role === 'patient') {
            $patient = $this->fetchTable('Patients')->find()->where(['user_id' => $this->currentUserId()])->first();
            if (!$patient || $appointment->patient_id !== $patient->id) {
                $this->requireRole([]); // ném UnauthorizedException
            }
            return;
        }

        if ($role === 'doctor') {
            $doctor = $this->fetchTable('Doctors')->find()->where(['user_id' => $this->currentUserId()])->first();
            if (!$doctor || $appointment->doctor_id !== $doctor->id) {
                $this->requireRole([]);
            }
        }
    }
}