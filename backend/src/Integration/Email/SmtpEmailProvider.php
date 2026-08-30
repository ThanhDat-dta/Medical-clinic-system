<?php
declare(strict_types=1);

namespace App\Integration\Email;

use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Mailer\Mailer;

/**
 * SmtpEmailProvider - dùng cho development (Mailpit/SMTP local).
 * Production nên implement SendGridEmailProvider / MailgunEmailProvider
 * (không dùng Gmail SMTP cho production) implement cùng EmailServiceInterface.
 * Template HTML responsive đặt tại backend/templates/email/*.php (CakePHP View).
 */
class SmtpEmailProvider implements EmailServiceInterface
{
    public function sendVerificationEmail(string $toEmail, string $rawToken): bool
    {
        $link = Configure::read("App.fullBaseUrl") . "/verify-email?token=" . urlencode($rawToken);
        return $this->send($toEmail, "Xác thực tài khoản của bạn", "verify_email", ["link" => $link]);
    }

    public function sendAppointmentConfirmation(string $toEmail, array $appointment): bool
    {
        return $this->send($toEmail, "Xác nhận lịch khám", "appointment_confirmation", $appointment);
    }

    public function sendAppointmentCancellation(string $toEmail, array $appointment): bool
    {
        return $this->send($toEmail, "Lịch khám đã bị hủy", "appointment_cancellation", $appointment);
    }

    public function sendAppointmentReminder(string $toEmail, array $appointment): bool
    {
        return $this->send($toEmail, "Nhắc lịch khám sắp tới", "appointment_reminder", $appointment);
    }

    public function sendResultReadyNotice(string $toEmail, array $appointment): bool
    {
        return $this->send($toEmail, "Kết quả khám đã sẵn sàng", "result_ready", $appointment);
    }

    private function send(string $toEmail, string $subject, string $template, array $viewVars): bool
    {
        try {
            $mailer = new Mailer("default");
            $mailer->setTo($toEmail)
                ->setSubject($subject)
                ->viewBuilder()->setTemplate($template)->setLayout("email_layout");
            $mailer->setViewVars($viewVars);
            $mailer->deliver();
            return true;
        } catch (\Throwable $e) {
            Log::error("Gửi email thất bại: " . $e->getMessage());
            return false;
        }
    }
}
