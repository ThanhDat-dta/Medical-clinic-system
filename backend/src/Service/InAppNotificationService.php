<?php
declare(strict_types=1);

namespace App\Service;

use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Log\Log;
use Throwable;

class InAppNotificationService
{
    use LocatorAwareTrait;

    public function notifyUser(int $userId, string $type, string $title, string $content): bool
    {
        try {
            $table = $this->getTableLocator()->get('Notifications');
            $table->saveOrFail($table->newEntity([
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'content' => $content,
            ]));
            return true;
        } catch (Throwable $exception) {
            Log::error(sprintf('In-app notification failed for user %d (%s): %s', $userId, $type, $exception->getMessage()));
            return false;
        }
    }

    public function notifyRoles(array $roles, string $type, string $title, string $content): bool
    {
        try {
            $users = $this->getTableLocator()->get('Users')->find()
                ->select(['id'])
                ->where(['role IN' => $roles])
                ->all();
            $delivered = true;
            foreach ($users as $user) {
                if (!$this->notifyUser((int)$user->id, $type, $title, $content)) {
                    $delivered = false;
                }
            }
            return $delivered;
        } catch (Throwable $exception) {
            Log::error(sprintf('Role notification failed (%s): %s', $type, $exception->getMessage()));
            return false;
        }
    }

    public function notifyAppointmentPatient(int $appointmentId, string $type, string $title, string $content): bool
    {
        try {
            $appointment = $this->getTableLocator()->get('Appointments')->find()
                ->contain(['Patients'])
                ->where(['Appointments.id' => $appointmentId])
                ->firstOrFail();
            if (!$appointment->patient?->user_id) {
                return true;
            }
            return $this->notifyUser((int)$appointment->patient->user_id, $type, $title, $content);
        } catch (Throwable $exception) {
            Log::error(sprintf('Patient notification failed for appointment %d (%s): %s', $appointmentId, $type, $exception->getMessage()));
            return false;
        }
    }

    public function notifyAppointmentDoctor(int $appointmentId, string $type, string $title, string $content): bool
    {
        try {
            $appointment = $this->getTableLocator()->get('Appointments')->find()
                ->contain(['Doctors'])
                ->where(['Appointments.id' => $appointmentId])
                ->firstOrFail();
            if (!$appointment->doctor?->user_id) {
                return true;
            }
            return $this->notifyUser((int)$appointment->doctor->user_id, $type, $title, $content);
        } catch (Throwable $exception) {
            Log::error(sprintf('Doctor notification failed for appointment %d (%s): %s', $appointmentId, $type, $exception->getMessage()));
            return false;
        }
    }
}
