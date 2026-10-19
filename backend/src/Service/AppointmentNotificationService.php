<?php
declare(strict_types=1);

namespace App\Service;

use Cake\ORM\Locator\LocatorAwareTrait;
use RuntimeException;

/**
 * Tạo payload email từ dữ liệu trong DB rồi đẩy sang queue.
 * Không đưa entity ORM vào queue để payload luôn JSON-serializable.
 */
class AppointmentNotificationService
{
    use LocatorAwareTrait;

    public function queueConfirmation(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'email_appointment_confirmation');
    }

    public function queueCancellation(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'email_appointment_cancellation');
    }

    public function queueReminder(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'email_appointment_reminder');
    }

    public function queueResultReady(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'email_result_ready');
    }

    private function queueForPatient(int $appointmentId, string $jobType): bool
    {
        $appointment = $this->getTableLocator()->get('Appointments')->find()
            ->where(['Appointments.id' => $appointmentId])
            ->contain([
                'Patients.Users',
                'Doctors.DoctorProfiles',
                'Specialties',
            ])
            ->first();

        if (!$appointment || !$appointment->patient || !$appointment->patient->user) {
            throw new RuntimeException('Không tìm thấy email bệnh nhân cho lịch khám.');
        }

        $email = (string)$appointment->patient->user->email;
        if ($email === '') {
            throw new RuntimeException('Bệnh nhân chưa có email để nhận thông báo.');
        }

        $payload = [
            'id' => (int)$appointment->id,
            'scheduled_at' => $appointment->scheduled_at?->toIso8601String() ?? (string)$appointment->scheduled_at,
            'status' => (string)$appointment->status,
            'patient_name' => (string)$appointment->patient->full_name,
            'doctor_name' => (string)($appointment->doctor?->doctor_profile?->display_name ?? 'Bác sĩ'),
            'specialty_name' => (string)($appointment->specialty?->name ?? ''),
            'cancel_reason' => (string)($appointment->cancel_reason ?? ''),
        ];

        return (new QueueService())->enqueueAppointmentEmail($jobType, $email, $payload);
    }
}
