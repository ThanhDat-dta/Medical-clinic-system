<?php
declare(strict_types=1);

namespace App\Controller\Api\Admin;

use App\Controller\AppController;
use App\Service\AuditLogger;
use App\Service\AppointmentNotificationService;
use App\Service\InAppNotificationService;
use App\Service\AppointmentService;
use App\Service\ClinicQueueService;
use Cake\Event\EventInterface;
use Cake\I18n\FrozenTime;
use RuntimeException;

/** "Quản lý lịch hẹn" - admin xem/lọc/duyệt/hủy toàn bộ lịch khám trong hệ thống */
class AppointmentsController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['admin', 'receptionist']);
    }

    public function index()
    {
        $query = $this->fetchTable('Appointments')->find()
            ->contain(['Patients', 'Doctors.DoctorProfiles', 'Specialties'])
            ->order(['scheduled_at' => 'DESC']);

        $status = $this->request->getQuery('status');
        if ($status) {
            $query->where(['status' => $status]);
        }

        $date = $this->request->getQuery('date');
        if ($date) {
            $query->where(['scheduled_at >=' => "{$date} 00:00:00", 'scheduled_at <=' => "{$date} 23:59:59"]);
        }

        $search = $this->request->getQuery('search');
        if ($search) {
            $query->matching('Patients', function ($q) use ($search) {
                return $q->where(['Patients.full_name LIKE' => "%{$search}%"]);
            });
        }

        $appointments = $query->all()->toArray();

        $counts = [
            'all' => $this->fetchTable('Appointments')->find()->count(),
            'pending' => $this->fetchTable('Appointments')->find()->where(['status' => 'pending'])->count(),
            'confirmed' => $this->fetchTable('Appointments')->find()->where(['status' => 'confirmed'])->count(),
            'completed' => $this->fetchTable('Appointments')->find()->where(['status' => 'completed'])->count(),
            'cancelled' => $this->fetchTable('Appointments')->find()->where(['status IN' => ['cancelled', 'no_show']])->count(),
        ];

        return $this->respond(['appointments' => $appointments, 'counts' => $counts]);
    }

    public function patients()
    {
        $search = trim((string)$this->request->getQuery('search', ''));
        if (mb_strlen($search) < 2) {
            return $this->respond(['patients' => []]);
        }

        $patients = $this->fetchTable('Patients')->find()
            ->select(['Patients.id', 'Patients.user_id', 'Patients.full_name'])
            ->contain(['Users'])
            ->leftJoinWith('Users')
            ->where([
                'OR' => [
                    'Patients.full_name LIKE' => '%' . $search . '%',
                    'Users.phone LIKE' => '%' . $search . '%',
                ],
            ])
            ->distinct(['Patients.id'])
            ->limit(10)
            ->all()
            ->toArray();

        return $this->respond([
            'patients' => array_map(static fn($patient): array => [
                'id' => (int)$patient->id,
                'full_name' => (string)$patient->full_name,
                'phone' => (string)($patient->user->phone ?? ''),
            ], $patients),
        ]);
    }

    public function walkIn()
    {
        $data = $this->request->getData();
        $patientId = (int)($data['patient_id'] ?? 0);
        $doctorId = (int)($data['doctor_id'] ?? 0);
        if ($patientId < 1 || $doctorId < 1) {
            return $this->respondError('Vui lòng chọn bệnh nhân và bác sĩ.', 422);
        }
        $doctor = $this->fetchTable('Doctors')->find()
            ->where(['id' => $doctorId, 'employment_status' => 'active'])
            ->first();
        if (!$this->fetchTable('Patients')->exists(['id' => $patientId]) || !$doctor) {
            return $this->respondError('Bệnh nhân hoặc bác sĩ không tồn tại.', 404);
        }
        $data['patient_id'] = $patientId;
        $data['doctor_id'] = $doctorId;
        $data['specialty_id'] = $data['specialty_id'] ?? $doctor->primary_specialty_id;

        try {
            $appointment = (new AppointmentService())->createWalkIn($data);
        } catch (RuntimeException $e) {
            $messages = [
                'INVALID_APPOINTMENT_TYPE' => ['Loại khám không hợp lệ.', 422],
                'INVALID_WALK_IN' => ['Thông tin bệnh nhân hoặc bác sĩ không hợp lệ.', 422],
                'OUTSIDE_CLINIC_HOURS' => ['Phòng khám đã hết giờ tiếp nhận hôm nay.', 422],
                'DAILY_CAPACITY_REACHED' => ['Phòng khám đã đạt giới hạn bệnh nhân trong ngày.', 409],
                'NO_WALK_IN_GAP' => ['Không còn khoảng trống phù hợp cho lượt khám trực tiếp hôm nay.', 409],
                'PATIENT_SLOT_TAKEN' => ['Bệnh nhân đã có lịch khám trùng thời gian.', 409],
            ];
            [$message, $status] = $messages[$e->getMessage()] ?? ['Không thể đăng ký lượt khám trực tiếp.', 422];
            return $this->respondError($message, $status);
        }

        return $this->respond(['appointment' => $appointment], 201);
    }

    public function queue()
    {
        $doctorId = (int)$this->request->getQuery('doctor_id', 0);
        $date = (string)$this->request->getQuery('date', date('Y-m-d'));
        if ($doctorId < 1 || !$this->fetchTable('Doctors')->exists(['id' => $doctorId])) {
            return $this->respondError('Vui lòng chọn bác sĩ hợp lệ.', 422);
        }
        if (!$this->isValidDate($date)) {
            return $this->respondError('Ngày cần xem không hợp lệ.', 422);
        }

        return $this->respond(['queue' => (new ClinicQueueService())->queueForDoctor($doctorId, $date)]);
    }

    /** Xác nhận lịch đang chờ hoặc duyệt yêu cầu hủy do bác sĩ gửi. */
    public function approve($id)
    {
        $table = $this->fetchTable('Appointments');
        $connection = $table->getConnection();
        try {
            $action = $connection->transactional(function () use ($connection, $table, $id): string {
                $connection->execute('SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $id]);
                $appointment = $table->get($id);

                if ($appointment->cancellation_requested_at) {
                    if (!in_array($appointment->status, ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'], true)) {
                        throw new RuntimeException('Không thể duyệt yêu cầu hủy ở trạng thái lịch hiện tại.');
                    }
                    $appointment->status = 'cancelled';
                    $appointment->cancelled_at = FrozenTime::now();
                    $table->saveOrFail($appointment);
                    return 'cancellation';
                }

                if ($appointment->status !== 'pending') {
                    throw new RuntimeException('Chỉ có thể xác nhận lịch đang chờ duyệt.');
                }

                $appointment->status = 'confirmed';
                $table->saveOrFail($appointment);
                return 'confirmation';
            });
        } catch (RuntimeException $e) {
            return $this->respondError($e->getMessage(), 409);
        }

        $settings = $this->fetchTable('ClinicSettings')->find()->firstOrFail();
        $notifications = new AppointmentNotificationService();
        $inAppNotifications = new InAppNotificationService();
        if ($action === 'cancellation') {
            $notifications->queueCancellation((int)$id);
            $inAppNotifications->notifyAppointmentPatient(
                (int)$id,
                'appointment_cancelled',
                'Lịch hẹn đã được hủy',
                sprintf('Yêu cầu hủy lịch #%d đã được duyệt.', $id)
            );
            (new AuditLogger())->log($this->currentUserId(), 'approve_doctor_cancellation', 'Appointment', (int)$id);
            return $this->respond(['message' => 'Đã duyệt yêu cầu hủy lịch của bác sĩ.']);
        }

        $inAppNotifications->notifyAppointmentPatient(
            (int)$id,
            'appointment_confirmed',
            'Lịch hẹn đã được xác nhận',
            sprintf('Lịch hẹn #%d đã được phòng khám xác nhận.', $id)
        );
        $inAppNotifications->notifyAppointmentDoctor(
            (int)$id,
            'appointment_confirmed',
            'Lịch hẹn đã được xác nhận',
            sprintf('Lịch hẹn #%d đã được phòng khám xác nhận.', $id)
        );
        if ($settings->auto_email_confirmation) {
            $notifications->queueConfirmation((int)$id);
        }

        return $this->respond(['message' => 'Đã xác nhận lịch hẹn.']);
    }

    public function rejectCancellation($id)
    {
        $table = $this->fetchTable('Appointments');
        $connection = $table->getConnection();
        try {
            $connection->transactional(function () use ($connection, $table, $id): void {
                $connection->execute('SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $id]);
                $appointment = $table->get($id);
                if (!$appointment->cancellation_requested_at) {
                    throw new RuntimeException('Lịch hẹn không có yêu cầu hủy đang chờ xử lý.');
                }
                if (!in_array($appointment->status, ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'], true)) {
                    throw new RuntimeException('Không thể từ chối yêu cầu hủy ở trạng thái lịch hiện tại.');
                }

                $appointment->cancellation_requested_at = null;
                $appointment->cancel_reason = null;
                $appointment->cancelled_by = null;
                $appointment->cancelled_at = null;
                $appointment->admin_note = null;
                $table->saveOrFail($appointment);
            });
        } catch (RuntimeException $e) {
            return $this->respondError($e->getMessage(), 409);
        }

        (new AuditLogger())->log($this->currentUserId(), 'reject_doctor_cancellation', 'Appointment', (int)$id);
        (new InAppNotificationService())->notifyAppointmentPatient(
            (int)$id,
            'appointment_cancellation_rejected',
            'Yêu cầu hủy lịch chưa được chấp nhận',
            sprintf('Phòng khám đã từ chối yêu cầu hủy lịch #%d.', $id)
        );
        (new InAppNotificationService())->notifyAppointmentDoctor(
            (int)$id,
            'appointment_cancellation_rejected',
            'Yêu cầu hủy lịch chưa được chấp nhận',
            sprintf('Phòng khám đã từ chối yêu cầu hủy lịch #%d.', $id)
        );
        return $this->respond(['message' => 'Đã từ chối yêu cầu hủy lịch của bác sĩ.']);
    }

    public function cancel($id)
    {
        $table = $this->fetchTable('Appointments');
        $connection = $table->getConnection();
        try {
            $appointment = $connection->transactional(function () use ($connection, $table, $id) {
                $connection->execute('SELECT id FROM appointments WHERE id = :id FOR UPDATE', ['id' => $id]);
                $appointment = $table->get($id);
                if (!in_array($appointment->status, ['pending', 'confirmed', 'checked_in', 'in_progress', 'late'], true)) {
                    throw new RuntimeException('Không thể hủy lịch ở trạng thái hiện tại.');
                }
                $appointment->status = 'cancelled';
                $appointment->cancelled_by = 'admin';
                $appointment->cancelled_at = FrozenTime::now();
                $appointment->cancellation_requested_at = null;
                $appointment->cancel_reason = $this->request->getData('reason') ?? 'Admin hủy lịch';
                $table->saveOrFail($appointment);
                return $appointment;
            });
        } catch (RuntimeException $e) {
            return $this->respondError($e->getMessage(), 409);
        }
        (new AppointmentNotificationService())->queueCancellation((int)$id);
        (new InAppNotificationService())->notifyAppointmentPatient(
            (int)$id,
            'appointment_cancelled',
            'Lịch hẹn đã bị hủy',
            sprintf('Lịch hẹn #%d đã được phòng khám hủy.', $id)
        );
        (new InAppNotificationService())->notifyAppointmentDoctor(
            (int)$id,
            'appointment_cancelled',
            'Lịch hẹn đã bị hủy',
            sprintf('Lịch hẹn #%d đã bị phòng khám hủy.', $id)
        );

        (new AuditLogger())->log(
            $this->currentUserId(),
            'cancel_appointment',
            'Appointment',
            $appointment->id,
            ['reason' => $appointment->cancel_reason]
        );

        return $this->respond(['message' => 'Đã hủy lịch hẹn.']);
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}