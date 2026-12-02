<?php
declare(strict_types=1);

namespace App\Service;

use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

class BookingNotificationService
{
    use LocatorAwareTrait;

    public function dispatch(int $appointmentId): void
    {
        $appointment = $this->getTableLocator()->get('Appointments')->find()
            ->where(['Appointments.id' => $appointmentId])
            ->contain(['Patients', 'Doctors'])
            ->first();
        if (!$appointment) {
            throw new RuntimeException('Không tìm thấy lịch khám cần gửi thông báo.');
        }
        if (!in_array($appointment->status, ['pending', 'confirmed'], true)) {
            return;
        }

        $notifications = new InAppNotificationService();
        $delivered = true;
        if ($appointment->status === 'pending') {
            $delivered = $notifications->notifyRoles(
                ['admin'],
                'appointment_requires_approval',
                'Có lịch hẹn mới cần xác nhận',
                sprintf('Lịch hẹn #%d đang chờ xác nhận.', $appointmentId),
                'appointment-booking:' . $appointmentId . ':pending:admin'
            ) && $delivered;
            $delivered = $notifications->notifyAppointmentPatient(
                $appointmentId,
                'appointment_pending',
                'Lịch hẹn đang chờ xác nhận',
                'Phòng khám sẽ thông báo khi lịch hẹn được xác nhận.',
                'appointment-booking:' . $appointmentId . ':pending:patient'
            ) && $delivered;
        } else {
            $delivered = $notifications->notifyAppointmentPatient(
                $appointmentId,
                'appointment_confirmed',
                'Đặt lịch thành công',
                sprintf('Lịch hẹn lúc %s đã được xác nhận.', (string)$appointment->scheduled_at),
                'appointment-booking:' . $appointmentId . ':confirmed:patient'
            ) && $delivered;
        }

        $delivered = $notifications->notifyAppointmentDoctor(
            $appointmentId,
            $appointment->status === 'pending' ? 'appointment_booked' : 'appointment_confirmed',
            $appointment->status === 'pending' ? 'Có lịch khám mới' : 'Lịch hẹn đã được xác nhận',
            sprintf('Lịch khám #%d đã được %s.', $appointmentId, $appointment->status === 'pending' ? 'đặt' : 'xác nhận'),
            'appointment-booking:' . $appointmentId . ':' . $appointment->status . ':doctor'
        ) && $delivered;

        if (!$delivered) {
            throw new RuntimeException(sprintf('Chưa gửi đủ thông báo cho lịch khám #%d.', $appointmentId));
        }

    }
}
