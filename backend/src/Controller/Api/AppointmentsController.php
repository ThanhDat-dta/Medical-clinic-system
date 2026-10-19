<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\AppointmentService;
use App\Service\AppointmentNotificationService;
use App\Service\ClinicQueueService;
use App\Service\InAppNotificationService;
use Cake\I18n\FrozenTime;
use RuntimeException;

/**
 * AppointmentsController
 * Đặt/xem/hủy/dời lịch khám. Toàn bộ logic ràng buộc (slot, giờ hủy/dời)
 * nằm trong AppointmentService để dễ test độc lập với HTTP layer.
 */
class AppointmentsController extends AppController
{
    private AppointmentService $appointmentService;
    private AppointmentNotificationService $notificationService;

    public function initialize(): void
    {
        parent::initialize();
        $this->appointmentService = new AppointmentService();
        $this->notificationService = new AppointmentNotificationService();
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
            $query->where(['status IN' => ['pending', 'confirmed', 'checked_in', 'in_progress', 'late']]);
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
            ->where(['Appointments.doctor_id' => $doctor->id])
            ->contain([
                'Patients.Users',
                'Patients.PatientAllergies',
                'Patients.PatientMedicalHistory',
                'Patients.PatientMedications',
                'Specialties',
                'MedicalRecords.Prescriptions.PrescriptionItems.Medications',
            ])
            ->order(['Appointments.scheduled_at' => 'ASC']);

        $upcoming = $this->request->getQuery('upcoming');
        $date = $this->request->getQuery('date'); // Y-m-d, dùng cho "Lịch hẹn hôm nay"
        if ($upcoming === '1') {
            $query->where([
                'Appointments.scheduled_at >=' => \Cake\I18n\FrozenTime::now()->toDateTimeString(),
                'Appointments.status IN' => ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'],
            ]);
        } elseif ($date) {
            $query->where([
                'Appointments.scheduled_at >=' => "{$date} 00:00:00",
                'Appointments.scheduled_at <=' => "{$date} 23:59:59",
            ]);
        }

        return $this->respond(['appointments' => $query->all()->toArray()]);
    }

    public function doctorQueue()
    {
        $this->requireRole(['doctor']);
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $date = (string)$this->request->getQuery('date', date('Y-m-d'));
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }

        return $this->respond([
            'queue' => (new ClinicQueueService())->queueForDoctor((int)$doctor->id, $date),
        ]);
    }

    public function dispatchNext()
    {
        $this->requireRole(['doctor']);
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $date = (string)$this->request->getData('date', date('Y-m-d'));
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }

        try {
            return $this->respond((new ClinicQueueService())->dispatchNext((int)$doctor->id, $date));
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'EXAM_IN_PROGRESS') {
                return $this->respondError('Hoàn thành ca khám hiện tại trước khi gọi bệnh nhân tiếp theo.', 409);
            }
            if ($e->getMessage() === 'NO_PATIENT_READY') {
                return $this->respondError('Chưa có bệnh nhân check-in đến lượt khám.', 409);
            }
            throw $e;
        }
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
        $phone = trim((string)($data['phone'] ?? ''));
        if (!preg_match('/^0[0-9]{9,10}$/', $phone)) {
            return $this->respondError('Số điện thoại không hợp lệ.', 422);
        }
        if ($this->fetchTable('Users')->exists([
            'phone' => $phone,
            'id !=' => $this->currentUserId(),
        ])) {
            return $this->respondError('Số điện thoại đã được sử dụng.', 409);
        }
        if (!$this->fetchTable('ClinicSettings')->find()->firstOrFail()->allow_online_booking) {
            return $this->respondError('Phòng khám hiện tạm ngừng đặt lịch trực tuyến.', 503);
        }

        $data['patient_id'] = $patient->id;

        // Lưu thật thông tin bệnh nhân điền ở bước "Thông tin" vào hồ sơ,
        // thay vì chỉ hiển thị trên giao diện rồi bỏ đi.
        $this->updatePatientProfileFromBookingForm($patient, $data);

        try {
            $appointment = $this->appointmentService->bookAppointment($data);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'SLOT_TAKEN') {
                $suggestions = $this->appointmentService->findAvailableSlots(
                    (int)$data['doctor_id'],
                    new \Cake\I18n\FrozenTime($data['scheduled_at']),
                    (string)($data['appointment_type'] ?? 'regular')
                );
                return $this->respondError(
                    'Khung giờ này vừa có người đặt. Dưới đây là các khung giờ trống khác.',
                    409,
                    ['suggested_slots' => $suggestions]
                );
            }
            if ($e->getMessage() === 'INVALID_APPOINTMENT_TYPE') {
                return $this->respondError('Loại khám không hợp lệ.', 422);
            }
            if ($e->getMessage() === 'INVALID_SCHEDULED_AT') {
                return $this->respondError('Vui lòng chọn bác sĩ và khung giờ hợp lệ.', 422);
            }
            if ($e->getMessage() === 'APPOINTMENT_IN_PAST') {
                return $this->respondError('Không thể đặt lịch vào thời điểm đã qua.', 422);
            }
            if ($e->getMessage() === 'PATIENT_SLOT_TAKEN') {
                return $this->respondError('Bạn đã có lịch khám khác trùng thời gian này.', 409);
            }
            if ($e->getMessage() === 'ONLINE_BOOKING_DISABLED') {
                return $this->respondError('Phòng khám hiện tạm ngừng đặt lịch trực tuyến.', 503);
            }
            if ($e->getMessage() === 'DAILY_CAPACITY_REACHED') {
                return $this->respondError('Phòng khám đã đạt giới hạn lịch hẹn trong ngày đã chọn.', 409);
            }
            if ($e->getMessage() === 'OUTSIDE_CLINIC_HOURS') {
                return $this->respondError('Khung giờ đặt nằm ngoài giờ hoạt động của phòng khám.', 422);
            }
            if ($e->getMessage() === 'SLOT_HOLD_EXPIRED') {
                return $this->respondError('Thời gian giữ chỗ đã hết. Vui lòng chọn lại khung giờ.', 409);
            }

            return $this->respondError('Không thể đặt lịch: ' . $e->getMessage(), 422);
        } catch (\InvalidArgumentException $e) {
            return $this->respondError('Ngày giờ đặt lịch không hợp lệ.', 422);
        }

        $notifications = new InAppNotificationService();
        $notificationsDelivered = true;
        if ($appointment['status'] === 'pending') {
            $notificationsDelivered = $notifications->notifyRoles(
                ['admin'],
                'appointment_requires_approval',
                'Có lịch hẹn mới cần xác nhận',
                sprintf('Lịch hẹn #%d đang chờ xác nhận.', $appointment['id'])
            ) && $notificationsDelivered;
            $notificationsDelivered = $notifications->notifyUser(
                $this->currentUserId(),
                'appointment_pending',
                'Lịch hẹn đang chờ xác nhận',
                'Phòng khám sẽ thông báo khi lịch hẹn được xác nhận.'
            ) && $notificationsDelivered;
        } else {
            $notificationsDelivered = $notifications->notifyUser(
                $this->currentUserId(),
                'appointment_confirmed',
                'Đặt lịch thành công',
                sprintf('Lịch hẹn lúc %s đã được xác nhận.', (string)$appointment['scheduled_at'])
            ) && $notificationsDelivered;
        }
        $notificationsDelivered = $notifications->notifyAppointmentDoctor(
            (int)$appointment['id'],
            'appointment_booked',
            'Có lịch khám mới',
            sprintf('Lịch khám #%d đã được đặt.', $appointment['id'])
        ) && $notificationsDelivered;
        if ($appointment['status'] === 'confirmed' &&
            $this->fetchTable('ClinicSettings')->find()->firstOrFail()->auto_email_confirmation) {
            $this->notificationService->queueConfirmation((int)$appointment['id']);
        }
        return $this->respond([
            'appointment' => $appointment,
            'notification_warning' => $notificationsDelivered
                ? null
                : 'Lịch đã được đặt, nhưng có thể một số thông báo chưa được gửi.',
        ], 201);
    }

    public function createHold()
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $data = $this->request->getData();
        $data['patient_id'] = (int)$patient->id;

        try {
            $hold = $this->appointmentService->createSlotHold($data);
            return $this->respond([
                'hold' => $hold,
                'expires_at' => $hold['expires_at'],
            ], 201);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'INVALID_APPOINTMENT_TYPE') {
                return $this->respondError('Loại khám không hợp lệ.', 422);
            }
            if ($e->getMessage() === 'APPOINTMENT_IN_PAST') {
                return $this->respondError('Không thể giữ khung giờ đã qua.', 422);
            }
            if ($e->getMessage() === 'SLOT_TAKEN') {
                return $this->respondError('Khung giờ này không còn trống. Vui lòng chọn giờ khác.', 409);
            }
            if ($e->getMessage() === 'ONLINE_BOOKING_DISABLED') {
                return $this->respondError('Phòng khám hiện tạm ngừng đặt lịch trực tuyến.', 503);
            }
            if ($e->getMessage() === 'PATIENT_SLOT_TAKEN') {
                return $this->respondError('Bạn đã có lịch khám khác trùng thời gian này.', 409);
            }
            return $this->respondError('Không thể giữ khung giờ: ' . $e->getMessage(), 422);
        } catch (\InvalidArgumentException) {
            return $this->respondError('Ngày giờ giữ chỗ không hợp lệ.', 422);
        }
    }

    public function releaseHold($id)
    {
        $this->requireRole(['patient']);
        $patient = $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $this->appointmentService->releaseSlotHold((int)$id, (int)$patient->id);

        return $this->respond(['message' => 'Đã hủy giữ chỗ.']);
    }

    public function cancel($id)
    {
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $reason = $this->request->getData('reason');

        try {
            $this->appointmentService->cancelAppointment((int)$id, $this->currentUserRole(), $reason);
            if ($this->currentUserRole() !== 'doctor') {
                $this->notificationService->queueCancellation((int)$id);
                (new InAppNotificationService())->notifyRoles(
                    ['admin'],
                    'appointment_cancelled',
                    'Bệnh nhân đã hủy lịch',
                    sprintf('Lịch hẹn #%d đã được bệnh nhân hủy.', $id)
                );
                (new InAppNotificationService())->notifyAppointmentDoctor(
                    (int)$id,
                    'appointment_cancelled',
                    'Bệnh nhân đã hủy lịch',
                    sprintf('Lịch hẹn #%d đã được bệnh nhân hủy.', $id)
                );
            } else {
                (new InAppNotificationService())->notifyRoles(
                    ['admin'],
                    'doctor_cancellation_requested',
                    'Bác sĩ yêu cầu hủy lịch',
                    sprintf('Lịch hẹn #%d có yêu cầu hủy cần duyệt.', $id)
                );
            }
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
        if (!is_string($newTime) || trim($newTime) === '') {
            return $this->respondError('Vui lòng cung cấp ngày giờ mới hợp lệ.', 422);
        }

        try {
            $updated = $this->appointmentService->rescheduleAppointment((int)$id, $newTime, $this->currentUserRole());
            (new InAppNotificationService())->notifyAppointmentDoctor(
                (int)$id,
                'appointment_rescheduled',
                'Lịch hẹn đã được đổi giờ',
                sprintf('Bệnh nhân đã đổi lịch hẹn #%d sang %s.', $id, (string)$updated['scheduled_at'])
            );
            if ($updated['status'] === 'confirmed' &&
                $this->fetchTable('ClinicSettings')->find()->firstOrFail()->auto_email_confirmation) {
                $this->notificationService->queueConfirmation((int)$id);
            }
            return $this->respond(['appointment' => $updated]);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'SLOT_TAKEN') {
                return $this->respondError('Khung giờ mới đã có người đặt, vui lòng chọn khung giờ khác.', 409);
            }
            if ($e->getMessage() === 'PATIENT_SLOT_TAKEN') {
                return $this->respondError('Bạn đã có lịch khám khác trùng thời gian này.', 409);
            }
            if ($e->getMessage() === 'APPOINTMENT_IN_PAST') {
                return $this->respondError('Không thể dời lịch về thời điểm đã qua.', 422);
            }
            if ($e->getMessage() === 'ONLINE_BOOKING_DISABLED') {
                return $this->respondError('Phòng khám hiện tạm ngừng đặt lịch trực tuyến.', 503);
            }
            if ($e->getMessage() === 'DAILY_CAPACITY_REACHED') {
                return $this->respondError('Phòng khám đã đạt giới hạn lịch hẹn trong ngày đã chọn.', 409);
            }
            if ($e->getMessage() === 'OUTSIDE_CLINIC_HOURS') {
                return $this->respondError('Khung giờ mới nằm ngoài giờ hoạt động của phòng khám.', 422);
            }

            return $this->respondError($e->getMessage(), 422);
        } catch (\InvalidArgumentException) {
            return $this->respondError('Ngày giờ dời lịch không hợp lệ.', 422);
        }
    }

    public function checkIn($id)
    {
        $this->requireRole(['admin', 'receptionist', 'doctor']);
        $appointmentsTable = $this->fetchTable('Appointments');
        $appointment = $appointmentsTable->get($id);

        if ($this->currentUserRole() === 'doctor') {
            $doctor = $this->fetchTable('Doctors')->find()
                ->where(['user_id' => $this->currentUserId()])
                ->firstOrFail();
            if ((int)$appointment->doctor_id !== (int)$doctor->id) {
                return $this->respondError('Lịch khám không thuộc bác sĩ đang đăng nhập.', 403);
            }
        }

        if ($appointment->cancellation_requested_at) {
            return $this->respondError('Lịch đang có yêu cầu hủy chờ xử lý, chưa thể check-in.', 409);
        }
        if (!in_array($appointment->status, ['confirmed', 'late'], true)) {
            return $this->respondError('Chỉ có thể check-in lịch đã được xác nhận hoặc đang ở trạng thái trễ.', 422);
        }

        $appointment->status = 'checked_in';
        $appointment->checked_in_at = FrozenTime::now();
        $appointmentsTable->saveOrFail($appointment);

        return $this->respond(['message' => 'Check-in thành công.']);
    }

    /** Bác sĩ xác nhận đã khám xong */
    public function complete($id)
    {
        $this->requireRole(['doctor']);
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $appointmentsTable = $this->fetchTable('Appointments');
        $appointment = $appointmentsTable->get($id);
        if ((int)$appointment->doctor_id !== (int)$doctor->id) {
            return $this->respondError('Lịch khám không thuộc bác sĩ đang đăng nhập.', 403);
        }
        if (!in_array($appointment->status, ['checked_in', 'in_progress'], true)) {
            return $this->respondError('Chỉ có thể hoàn thành lịch đang được khám.', 422);
        }
        $medicalRecord = $this->fetchTable('MedicalRecords')->find()
            ->where([
                'appointment_id' => $appointment->id,
                'doctor_id' => $doctor->id,
            ])
            ->first();
        if (!$medicalRecord) {
            return $this->respondError('Hãy lưu chẩn đoán và hồ sơ bệnh án trước khi hoàn thành lịch khám.', 422);
        }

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
        $usersTable = $this->fetchTable('Users');
        $allergiesTable = $this->fetchTable('PatientAllergies');
        $patchable = array_intersect_key($data, array_flip([
            'full_name', 'date_of_birth', 'gender', 'address', 'blood_type',
        ]));

        $requestedAllergies = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string)($data['allergies'] ?? ''))),
            static fn(string $allergen): bool => $allergen !== ''
        )));
        $connection = $patientsTable->getConnection();
        $connection->transactional(function () use (
            $patientsTable,
            $usersTable,
            $allergiesTable,
            $patient,
            $patchable,
            $requestedAllergies,
            $data
        ): void {
            if (!empty($patchable)) {
                $patientsTable->patchEntity($patient, $patchable);
                $patientsTable->saveOrFail($patient);
            }

            $user = $usersTable->get($this->currentUserId());
            $user->phone = trim((string)$data['phone']);
            $usersTable->saveOrFail($user);

            $existingAllergies = $allergiesTable->find()
                ->where(['patient_id' => $patient->id])
                ->all()
                ->toList();
            $requestedByNormalizedName = [];
            foreach ($requestedAllergies as $allergen) {
                $requestedByNormalizedName[mb_strtolower($allergen, 'UTF-8')] = $allergen;
            }

            $existingByNormalizedName = [];
            foreach ($existingAllergies as $allergy) {
                $key = mb_strtolower(trim((string)$allergy->allergen), 'UTF-8');
                if (!isset($requestedByNormalizedName[$key])) {
                    $allergiesTable->deleteOrFail($allergy);
                    continue;
                }
                $existingByNormalizedName[$key] = true;
            }

            foreach ($requestedByNormalizedName as $key => $allergen) {
                if (isset($existingByNormalizedName[$key])) {
                    continue;
                }
                $allergiesTable->saveOrFail($allergiesTable->newEntity([
                    'patient_id' => $patient->id,
                    'allergen' => $allergen,
                ]));
            }
        });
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

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}