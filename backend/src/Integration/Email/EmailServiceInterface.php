<?php
declare(strict_types=1);

namespace App\Integration\Email;

/**
 * Interface generic cho Email Service. Cắm SendGrid/Mailgun/SES sau này
 * bằng cách implement interface này, không đổi code gọi ở Controller.
 */
interface EmailServiceInterface
{
    public function sendVerificationEmail(string $toEmail, string $code): bool;

    public function sendAppointmentConfirmation(string $toEmail, array $appointment, ?string $eventId = null): bool;

    public function sendAppointmentCancellation(string $toEmail, array $appointment, ?string $eventId = null): bool;

    public function sendAppointmentRescheduled(string $toEmail, array $appointment, ?string $eventId = null): bool;

    public function sendAppointmentReminder(string $toEmail, array $appointment, ?string $eventId = null): bool;

    public function sendResultReadyNotice(string $toEmail, array $appointment): bool;
}
