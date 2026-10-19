<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController;
use App\Service\AppointmentNotificationService;
use App\Service\InAppNotificationService;
use App\Service\WaitlistService;
use Cake\Event\EventInterface;
use RuntimeException;

class WaitlistController extends AppController
{
    public function beforeFilter(EventInterface $event)
    {
        parent::beforeFilter($event);
        $this->requireRole(['patient']);
    }

    public function index()
    {
        $patient = $this->currentPatient();
        return $this->respond([
            'waitlist_entries' => (new WaitlistService())->entriesForPatient((int)$patient->id),
        ]);
    }

    public function add()
    {
        $patient = $this->currentPatient();
        $data = $this->request->getData();
        $doctorId = filter_var($data['doctor_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$doctorId) {
            return $this->respondError('Bác sĩ không hợp lệ.', 422);
        }

        try {
            $entry = (new WaitlistService())->join(
                (int)$patient->id,
                $doctorId,
                (string)($data['desired_date'] ?? ''),
                (string)($data['desired_shift'] ?? ''),
                (string)($data['appointment_type'] ?? 'regular')
            );
        } catch (RuntimeException $exception) {
            $messages = [
                'INVALID_WAITLIST_DATE' => 'Ngày chờ phải là ngày hợp lệ trong tương lai.',
                'INVALID_WAITLIST_PREFERENCES' => 'Ca hoặc loại khám không hợp lệ.',
                'DOCTOR_NOT_AVAILABLE' => 'Bác sĩ không tồn tại hoặc hiện không hoạt động.',
                'WAITLIST_ALREADY_JOINED' => 'Bạn đã đăng ký hàng chờ cho bác sĩ, ngày và ca này.',
            ];
            $status = $exception->getMessage() === 'WAITLIST_ALREADY_JOINED' ? 409 : 422;
            return $this->respondError($messages[$exception->getMessage()] ?? 'Không thể đăng ký hàng chờ.', $status);
        }

        return $this->respond(['waitlist_entry' => $entry], 201);
    }

    public function cancel($id)
    {
        $patient = $this->currentPatient();
        try {
            (new WaitlistService())->cancel((int)$patient->id, (int)$id);
        } catch (RuntimeException $exception) {
            return $this->respondError('Không tìm thấy yêu cầu hàng chờ đang hoạt động.', 404);
        }

        return $this->respond(['message' => 'Đã hủy đăng ký hàng chờ.']);
    }

    public function accept($id)
    {
        $patient = $this->currentPatient();
        try {
            $appointment = (new WaitlistService())->accept((int)$patient->id, (int)$id);
        } catch (RuntimeException $exception) {
            $messages = [
                'WAITLIST_OFFER_NOT_AVAILABLE' => 'Lời mời không còn khả dụng.',
                'WAITLIST_OFFER_EXPIRED' => 'Lời mời đã hết hạn. Bạn có thể tiếp tục chờ lượt tiếp theo.',
                'SLOT_TAKEN' => 'Khung giờ vừa được đặt. Yêu cầu chờ vẫn còn hiệu lực để thử lượt tiếp theo.',
                'PATIENT_SLOT_TAKEN' => 'Bạn đã có lịch khác trùng khung giờ này.',
                'APPOINTMENT_IN_PAST' => 'Khung giờ mời đã qua.',
            ];
            return $this->respondError($messages[$exception->getMessage()] ?? 'Không thể nhận lời mời hàng chờ.', 409);
        }

        $notifications = new InAppNotificationService();
        $notificationDelivered = $notifications->notifyAppointmentPatient(
            (int)$appointment['id'],
            'appointment_waitlist_booked',
            'Đã xác nhận lịch khám từ hàng chờ',
            sprintf('Lịch khám của bạn lúc %s đã được tạo.', (string)$appointment['scheduled_at'])
        );
        if ($appointment['status'] === 'confirmed'
            && $this->fetchTable('ClinicSettings')->find()->firstOrFail()->auto_email_confirmation) {
            (new AppointmentNotificationService())->queueConfirmation((int)$appointment['id']);
        }

        return $this->respond([
            'appointment' => $appointment,
            'notification_warning' => $notificationDelivered
                ? null
                : 'Lịch đã được đặt, nhưng thông báo trong ứng dụng chưa gửi được.',
        ], 201);
    }

    private function currentPatient()
    {
        return $this->fetchTable('Patients')->find()
            ->where(['user_id' => $this->currentUserId()])
            ->firstOrFail();
    }
}
