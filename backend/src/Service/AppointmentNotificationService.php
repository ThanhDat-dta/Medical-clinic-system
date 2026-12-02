<?php
declare(strict_types=1);

namespace App\Service;

use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Datasource\ConnectionManager;
use Cake\Log\Log;
use RuntimeException;

/**
 * Tạo snapshot email có version nghiệp vụ và xếp vào queued_jobs/outbox.
 */
class AppointmentNotificationService
{
    use LocatorAwareTrait;

    public function queueConfirmation(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'confirmation', 'email_appointment_confirmation');
    }

    public function queueCancellation(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'cancellation', 'email_appointment_cancellation');
    }

    public function queueRescheduled(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'reschedule', 'email_appointment_rescheduled');
    }

    public function queueReminder(int $appointmentId): bool
    {
        return $this->queueForPatient($appointmentId, 'reminder', 'email_appointment_reminder');
    }

    public function queueResultReady(int $appointmentId): bool
    {
        $appointment = $this->getTableLocator()->get('Appointments')->find()
            ->where(['Appointments.id' => $appointmentId])
            ->contain(['Patients.Users'])
            ->first();
        if (!$appointment) {
            throw new RuntimeException(sprintf('Không tìm thấy lịch khám #%d để thông báo kết quả.', $appointmentId));
        }
        if ((string)$appointment->status !== 'completed') {
            throw new RuntimeException(sprintf(
                'Không thể thông báo kết quả cho lịch #%d ở trạng thái %s.',
                $appointmentId,
                (string)$appointment->status
            ));
        }

        $email = trim((string)($appointment->patient?->user?->email ?? ''));
        if ($email === '') {
            Log::warning(sprintf(
                'Result-ready email skipped because appointment %d has no patient email.',
                $appointmentId
            ));
            return false;
        }

        $versionRow = ConnectionManager::get('default')->execute(
            'SELECT notification_version FROM appointments WHERE id = :id',
            ['id' => $appointmentId]
        )->fetch('assoc');
        if (!$versionRow) {
            throw new RuntimeException(sprintf('Không tìm thấy phiên bản thông báo cho lịch #%d.', $appointmentId));
        }
        $version = (int)$versionRow['notification_version'];
        $eventId = sprintf('appointment-email:result_ready:%d:v%d', $appointmentId, $version);

        return (new QueueService())->enqueueAppointmentEmail('email_result_ready', $email, [
            'id' => (int)$appointment->id,
            'notification_version' => $version,
            'patient_name' => (string)$appointment->patient->full_name,
        ], $eventId);
    }

    public function supersedePendingAppointmentEmails(int $appointmentId, int $currentVersion): void
    {
        (new QueueService())->supersedePendingAppointmentEmails($appointmentId, $currentVersion);
    }

    public function incrementNotificationVersion(int $appointmentId): int
    {
        $row = ConnectionManager::get('default')->execute(
            'UPDATE appointments
             SET notification_version = notification_version + 1
             WHERE id = :id
             RETURNING notification_version',
            ['id' => $appointmentId]
        )->fetch('assoc');
        if (!$row) {
            throw new RuntimeException(sprintf('Không tìm thấy lịch khám #%d để cập nhật phiên bản thông báo.', $appointmentId));
        }

        return (int)$row['notification_version'];
    }

    private function queueForPatient(int $appointmentId, string $event, string $jobType): bool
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

        $expectedStatus = $event === 'cancellation' ? 'cancelled' : 'confirmed';
        if ((string)$appointment->status !== $expectedStatus) {
            throw new RuntimeException(sprintf(
                'Không thể tạo email %s cho lịch #%d ở trạng thái %s.',
                $event,
                $appointmentId,
                (string)$appointment->status
            ));
        }

        $email = (string)$appointment->patient->user->email;
        if ($email === '') {
            throw new RuntimeException('Bệnh nhân chưa có email để nhận thông báo.');
        }

        $versionRow = ConnectionManager::get('default')->execute(
            'SELECT notification_version FROM appointments WHERE id = :id',
            ['id' => $appointmentId]
        )->fetch('assoc');
        if (!$versionRow) {
            throw new RuntimeException(sprintf('Không tìm thấy phiên bản thông báo cho lịch #%d.', $appointmentId));
        }
        $version = (int)$versionRow['notification_version'];
        $eventId = sprintf('appointment-email:%s:%d:v%d', $event, $appointmentId, $version);
        $payload = [
            'id' => (int)$appointment->id,
            'scheduled_at' => $appointment->scheduled_at?->toIso8601String() ?? (string)$appointment->scheduled_at,
            'status' => (string)$appointment->status,
            'notification_version' => $version,
            'patient_name' => (string)$appointment->patient->full_name,
            'doctor_name' => (string)($appointment->doctor?->doctor_profile?->display_name ?? 'Bác sĩ'),
            'specialty_name' => (string)($appointment->specialty?->name ?? ''),
            'cancel_reason' => (string)($appointment->cancel_reason ?? ''),
        ];

        return (new QueueService())->enqueueAppointmentEmail($jobType, $email, $payload, $eventId);
    }
}
