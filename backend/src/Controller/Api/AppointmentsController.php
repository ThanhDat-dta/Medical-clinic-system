<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\AppointmentService;
use App\Service\ClinicTransactionOutcomeException;
use App\Service\ClinicOperationsService;
use App\Service\ClinicOperationsGateway;
use App\Service\InAppNotificationService;
use Cake\I18n\FrozenTime;
use Cake\Event\EventInterface;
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

    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireActiveDoctor();
    }

    protected function createClinicOperationsService(): ClinicOperationsGateway
    {
        return new ClinicOperationsService();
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
            ->contain([
                'Doctors.DoctorProfiles',
                'Doctors.Specialties',
                'Specialties',
            ])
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
                'MedicalRecords' => static fn($query) => $query
                    ->where(['MedicalRecords.doctor_id' => $doctor->id])
                    ->contain(['Prescriptions.PrescriptionItems.Medications']),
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
            'queue' => (new ClinicOperationsService())->queue($date, (int)$doctor->id, null),
            'date' => $date,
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

        $key = trim($this->request->getHeaderLine('Idempotency-Key'));
        if ($key === '') {
            return $this->respondError(
                'Thiếu hoặc sai khóa Idempotency-Key.',
                422
            );
        }
        try {
            $result = (new ClinicOperationsService())->acceptNextQueueEntry(
                (int)$doctor->id,
                $date,
                $this->currentUserId(),
                $key,
                $this->request->clientIp()
            );
            $operations = new ClinicOperationsService();
            return $this->respond([
                'encounter' => $operations->encounter((int)$result['id'], (int)$doctor->id),
                'queue' => $operations->queue($date, (int)$doctor->id, null),
            ]);
        } catch (RuntimeException $e) {
            if ($e instanceof ClinicTransactionOutcomeException
                && ($e->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                    || $e->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
            ) {
                return $this->respondTransactionOutcome($e);
            }
            if ($e->getMessage() === 'ENCOUNTER_IN_PROGRESS') {
                return $this->respondError('Hoàn thành ca khám hiện tại trước khi gọi bệnh nhân tiếp theo.', 409);
            }
            if ($e->getMessage() === 'NO_PATIENT_READY') {
                return $this->respondError('Chưa có bệnh nhân được gọi trong hàng đợi.', 409);
            }
            if ($e->getMessage() === 'IDEMPOTENCY_KEY_REUSED') {
                return $this->respondError('Khóa Idempotency-Key đã được dùng cho yêu cầu khác.', 409);
            }
            if ($e->getMessage() === 'LEGACY_IDEMPOTENCY_UNVERIFIABLE') {
                return $this->respondError('Không thể xác minh an toàn yêu cầu cũ.', 409);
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
        $this->requireRole(['patient', 'doctor', 'receptionist', 'admin']);
        $contain = [
            'Doctors.DoctorProfiles',
            'Doctors.Specialties',
            'Patients',
            'Specialties',
        ];
        if ($this->currentUserRole() === 'patient') {
            $contain['MedicalRecords'] = static fn($query) => $query->where(['MedicalRecords.is_published' => true]);
        } elseif ($this->currentUserRole() === 'doctor') {
            $doctor = $this->fetchTable('Doctors')->find()
                ->where(['user_id' => $this->currentUserId(), 'employment_status' => 'active'])
                ->firstOrFail();
            $contain['MedicalRecords'] = static fn($query) => $query->where(['MedicalRecords.doctor_id' => $doctor->id]);
        }
        $appointment = $this->fetchTable('Appointments')->get(
            $id,
            contain: $contain
        );
        $this->assertOwnership($appointment);
        if ($this->currentUserRole() === 'admin') {
            $appointment->doctor_visit_note = null;
        }
        if ($this->currentUserRole() === 'receptionist') {
            $appointment->patient_note = null;
            $appointment->admin_note = null;
            $appointment->cancel_reason = null;
            $appointment->doctor_visit_note = null;
        }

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
        $idempotencyKey = $this->request->getHeaderLine('Idempotency-Key');
        $idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : null;

        try {
            $appointment = $this->appointmentService->bookAppointment(
                $data,
                $idempotencyKey,
                $this->currentUserId()
            );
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
            if ($e->getMessage() === 'IDEMPOTENCY_KEY_REUSED') {
                return $this->respondError('Idempotency-Key đã được dùng cho một yêu cầu đặt lịch khác.', 409);
            }
            if ($e->getMessage() === 'INVALID_IDEMPOTENCY_KEY') {
                return $this->respondError('Idempotency-Key không hợp lệ.', 422);
            }

            return $this->respondError('Không thể đặt lịch: ' . $e->getMessage(), 422);
        } catch (\InvalidArgumentException $e) {
            return $this->respondError('Ngày giờ đặt lịch không hợp lệ.', 422);
        }

        unset($appointment['_idempotent_replay']);
        return $this->respond([
            'appointment' => $appointment,
            'notification_status' => 'queued',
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
        $this->requireRole(['patient', 'doctor', 'admin']);
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $reason = $this->request->getData('reason');

        try {
            $this->appointmentService->cancelAppointment(
                (int)$id,
                $this->currentUserRole(),
                $reason,
                $this->currentUserId()
            );
            if ($this->currentUserRole() !== 'doctor') {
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
        $this->requireRole(['patient', 'admin']);
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $newTime = $this->request->getData('scheduled_at');
        if (!is_string($newTime) || trim($newTime) === '') {
            return $this->respondError('Vui lòng cung cấp ngày giờ mới hợp lệ.', 422);
        }

        try {
            $updated = $this->appointmentService->rescheduleAppointment(
                (int)$id,
                $newTime,
                $this->currentUserRole(),
                $this->currentUserId()
            );
            (new InAppNotificationService())->notifyAppointmentDoctor(
                (int)$id,
                'appointment_rescheduled',
                'Lịch hẹn đã được đổi giờ',
                sprintf('Bệnh nhân đã đổi lịch hẹn #%d sang %s.', $id, (string)$updated['scheduled_at'])
            );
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
        $this->requireRole(['admin', 'receptionist']);
        $key = trim($this->request->getHeaderLine('Idempotency-Key'));
        if ($key === '') {
            $key = 'legacy-check-in-appointment-' . (int)$id;
        }
        try {
            $operations = $this->createClinicOperationsService();
            $result = $operations->checkInAppointment(
                (int)$id,
                $this->currentUserId(),
                $key,
                $this->request->clientIp()
            );
            return $this->respond([
                'message' => 'Check-in thành công.',
                'queue_entry' => $operations->queueEntry((int)$result['id']),
            ], $result['replayed'] ? 200 : 201);
        } catch (RuntimeException $exception) {
            if ($exception instanceof ClinicTransactionOutcomeException
                && ($exception->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                    || $exception->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
            ) {
                return $this->respondTransactionOutcome($exception);
            }
            $errors = [
                'IDEMPOTENCY_KEY_REUSED' => ['Khóa Idempotency-Key đã được dùng cho yêu cầu khác.', 409],
                'LEGACY_IDEMPOTENCY_UNVERIFIABLE' => ['Không thể xác minh an toàn yêu cầu cũ.', 409],
                'OPERATION_CONFLICT' => ['Lịch hẹn đã được tiếp nhận trong một yêu cầu khác.', 409],
                'APPOINTMENT_NOT_FOUND' => ['Không tìm thấy lịch hẹn.', 404],
                'APPOINTMENT_NOT_CHECKINABLE' => ['Chỉ có thể check-in lịch đã xác nhận hoặc đang trễ.', 409],
                'APPOINTMENT_NOT_TODAY' => ['Chỉ check-in lịch hẹn trong ngày khám theo giờ phòng khám.', 409],
                'CANCELLATION_PENDING' => ['Lịch đang có yêu cầu hủy chờ xử lý, chưa thể check-in.', 409],
                'LATE_DECISION_REQUIRED' => ['Cần chọn phương án xử lý đến muộn và nhập lý do.', 409],
                'LATE_DISPOSITION_NOT_ALLOWED' => ['Phương án xử lý không phù hợp với khoảng thời gian đến muộn.', 422],
                'LATE_DISPOSITION_NOT_APPLICABLE' => ['Lịch hẹn chưa đến giờ hoặc không cần quyết định xử lý đến muộn.', 422],
                'DOCTOR_CONFIRMATION_REQUIRED' => ['Cần bác sĩ phụ trách xác nhận trước khi tiếp nhận.', 409],
                'NO_ACTIVE_SCHEDULE_OR_ROOM' => ['Không tìm thấy khung giờ và phòng khám đang hoạt động phù hợp.', 409],
                'SCHEDULE_BLOCKED' => ['Khung giờ bác sĩ đang bị khóa.', 409],
            ];
            if (!isset($errors[$exception->getMessage()])) {
                throw $exception;
            }
            [$message, $status] = $errors[$exception->getMessage()];
            return $this->respondError($message, $status);
        }
    }

    /** Bác sĩ xác nhận đã khám xong */
    public function complete($id)
    {
        $this->requireRole(['doctor']);
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
        $appointment = $this->fetchTable('Appointments')->find()
            ->where(['id' => $id, 'doctor_id' => $doctor->id])
            ->first();
        if (!$appointment) {
            return $this->respondError('Lịch khám không thuộc bác sĩ đang đăng nhập.', 404);
        }
        $encounter = $this->fetchTable('Encounters')->find()
            ->where(['check_in_id IN' => $this->fetchTable('CheckIns')->find()
                ->select(['id'])
                ->where(['appointment_id' => $id])])
            ->first();
        if (!$encounter) {
            return $this->respondError('Lịch khám chưa được bác sĩ nhận thành một lượt khám.', 409);
        }
        try {
            $result = (new ClinicOperationsService())->completeEncounter(
                (int)$encounter->id,
                (int)$doctor->id,
                $this->currentUserId(),
                $this->request->clientIp()
            );
            return $this->respond([
                'message' => 'Đã xác nhận hoàn thành lượt khám.',
                'encounter' => $result,
            ]);
        } catch (RuntimeException $exception) {
            if ($exception instanceof ClinicTransactionOutcomeException
                && ($exception->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                    || $exception->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
            ) {
                return $this->respondTransactionOutcome($exception);
            }
            if ($exception->getMessage() === 'MEDICAL_RECORD_REQUIRED') {
                return $this->respondError('Hãy lưu hồ sơ bệnh án trước khi hoàn thành lượt khám.', 422);
            }
            throw $exception;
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


    public function doctorTransferSlots($id)
    {
        $this->requireRole(['patient']);
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $doctorId = (int)$this->request->getQuery('doctor_id');
        $date = (string)$this->request->getQuery(
            'date',
            FrozenTime::now()->format('Y-m-d')
        );

        if ($doctorId < 1 || !$this->isValidDate($date)) {
            return $this->respondError('Bác sĩ hoặc ngày khám không hợp lệ.', 422);
        }

        try {
            $slots = $this->appointmentService->getDoctorTransferSlots(
                (int)$id,
                $doctorId,
                $date,
                'patient'
            );
            return $this->respond([
                'slots' => $slots,
                'date' => $date,
                'doctor_id' => $doctorId,
            ]);
        } catch (RuntimeException $exception) {
            return $this->respondDoctorTransferError($exception);
        }
    }

    public function transferDoctor($id)
    {
        $this->requireRole(['patient']);
        $appointment = $this->fetchTable('Appointments')->get($id);
        $this->assertOwnership($appointment);

        $data = $this->request->getData();
        $doctorId = (int)($data['doctor_id'] ?? 0);
        $scheduledAt = $data['scheduled_at'] ?? null;
        $date = $data['date'] ?? null;

        if ($doctorId < 1
            || ($scheduledAt !== null && !is_string($scheduledAt))
            || ($date !== null && !is_string($date))
        ) {
            return $this->respondError('Thông tin chuyển bác sĩ không hợp lệ.', 422);
        }
        if ($date !== null && trim($date) !== '' && !$this->isValidDate($date)) {
            return $this->respondError('Ngày khám không hợp lệ.', 422);
        }

        try {
            $updated = $this->appointmentService->transferAppointmentDoctor(
                (int)$id,
                $doctorId,
                $scheduledAt,
                $date,
                'patient',
                $this->currentUserId()
            );

            (new InAppNotificationService())->notifyAppointmentDoctor(
                (int)$id,
                'appointment_doctor_transferred',
                'Lịch khám được chuyển đến bác sĩ mới',
                sprintf('Lịch hẹn #%d đã được chuyển sang bác sĩ mới.', $id)
            );

            return $this->respond([
                'message' => 'Chuyển bác sĩ và lịch khám thành công.',
                'appointment' => $updated,
            ]);
        } catch (RuntimeException $exception) {
            return $this->respondDoctorTransferError($exception);
        }
    }

    private function respondDoctorTransferError(RuntimeException $exception)
    {
        if ($exception instanceof ClinicTransactionOutcomeException
            && ($exception->outcome !== ClinicTransactionOutcomeException::ROLLED_BACK
                || $exception->getMessage() === ClinicTransactionOutcomeException::BEGIN_FAILED)
        ) {
            return $this->respondTransactionOutcome($exception);
        }

        $code = $exception->getMessage();
        $messages = [
            'INVALID_DOCTOR' => 'Bác sĩ được chọn không hợp lệ.',
            'INVALID_DATE' => 'Ngày khám không hợp lệ.',
            'INVALID_SCHEDULED_AT' => 'Thời gian khám không hợp lệ.',
            'DATE_TIME_MISMATCH' => 'Ngày và giờ khám không khớp.',
            'DATE_IN_PAST' => 'Không thể chuyển lịch vì ngày đã qua.',
            'SAME_DOCTOR' => 'Vui lòng chọn bác sĩ khác.',
            'DOCTOR_NOT_AVAILABLE' => 'Bác sĩ được chọn hiện không khả dụng.',
            'ONLINE_BOOKING_DISABLED' => 'Phòng khám hiện tạm ngừng chuyển lịch trực tuyến.',
            'NO_SLOTS_TODAY' => 'Bác sĩ này đã kín lịch hôm nay. Bạn có thể giữ lịch cũ, chọn ngày khác hoặc chọn bác sĩ khác.',
            'NO_SLOTS_ON_SELECTED_DATE' => 'Bác sĩ này không còn giờ trống trong ngày đã chọn.',
            'SLOT_TAKEN' => 'Khung giờ vừa được người khác đặt. Vui lòng chọn giờ khác.',
            'PATIENT_SLOT_TAKEN' => 'Bạn đã có lịch khám trong thời gian này.',
            'DAILY_CAPACITY_REACHED' => 'Phòng khám đã đạt giới hạn số lượt khám trong ngày.',
            'CANCELLATION_REQUESTED' => 'Lịch hẹn đang có yêu cầu hủy. Không thể chuyển bác sĩ cho đến khi yêu cầu hủy được xử lý.',
            'APPOINTMENT_NOT_TRANSFERABLE' => 'Lịch hẹn đã bắt đầu quy trình khám hoặc không còn đủ điều kiện chuyển.',
            'ACTOR_REQUIRED' => 'Không xác định được người thực hiện thao tác.',
        ];

        $status = in_array($code, [
            'INVALID_DOCTOR',
            'INVALID_DATE',
            'INVALID_SCHEDULED_AT',
            'DATE_TIME_MISMATCH',
            'DATE_IN_PAST',
            'SAME_DOCTOR',
        ], true) ? 422 : 409;

        if ($code === 'ONLINE_BOOKING_DISABLED') {
            $status = 503;
        }

        return $this->respondError(
            $messages[$code] ?? 'Không thể chuyển bác sĩ hoặc lịch khám. Lịch cũ vẫn được giữ nguyên.',
            $status,
            ['code' => $code]
        );
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}