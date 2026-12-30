<?php
declare(strict_types=1);

namespace App\Integration\Email;

use Cake\Core\Configure;
use Cake\Log\Log;
use Cake\Mailer\Mailer;
use App\Integration\Email\ObservedSmtpTransport;

/**
 * SmtpEmailProvider - dùng cho development (Mailpit/SMTP local).
 * Production nên implement SendGridEmailProvider / MailgunEmailProvider
 * (không dùng Gmail SMTP cho production) implement cùng EmailServiceInterface.
 * Template HTML responsive đặt tại backend/templates/email/*.php (CakePHP View).
 */
class SmtpEmailProvider implements EmailServiceInterface
{
    public function sendVerificationEmail(string $toEmail, string $code): bool
    {
        return $this->send($toEmail, "Mã xác thực tài khoản của bạn", "verify_email", ["code" => $code]);
    }

    public function sendVerificationEmailDetailed(
        string $toEmail,
        string $code
    ): array {
        return $this->sendDetailed(
            $toEmail,
            "Mã xác thực tài khoản của bạn",
            "verify_email",
            ["code" => $code]
        );
    }

    public function sendAppointmentConfirmation(string $toEmail, array $appointment, ?string $eventId = null): bool
    {
        return $this->send($toEmail, "Xác nhận lịch khám", "appointment_confirmation", ["appointment" => $appointment], $eventId);
    }

    public function sendAppointmentCancellation(string $toEmail, array $appointment, ?string $eventId = null): bool
    {
        return $this->send($toEmail, "Lịch khám đã bị hủy", "appointment_cancellation", ["appointment" => $appointment], $eventId);
    }

    public function sendAppointmentRescheduled(string $toEmail, array $appointment, ?string $eventId = null): bool
    {
        return $this->send($toEmail, "Lịch khám đã được đổi", "appointment_rescheduled", ["appointment" => $appointment], $eventId);
    }

    public function sendAppointmentReminder(string $toEmail, array $appointment, ?string $eventId = null): bool
    {
        return $this->send($toEmail, "Nhắc lịch khám sắp tới", "appointment_reminder", ["appointment" => $appointment], $eventId);
    }

    public function sendAppointmentEmailDetailed(
        string $jobType,
        string $toEmail,
        array $appointment,
        string $eventId
    ): array {
        [$subject, $template] = match ($jobType) {
            'email_appointment_confirmation' => ['Xác nhận lịch khám', 'appointment_confirmation'],
            'email_appointment_cancellation' => ['Lịch khám đã bị hủy', 'appointment_cancellation'],
            'email_appointment_rescheduled' => ['Lịch khám đã được đổi', 'appointment_rescheduled'],
            'email_appointment_reminder' => ['Nhắc lịch khám sắp tới', 'appointment_reminder'],
            default => throw new \InvalidArgumentException('Unsupported appointment email job type.'),
        };

        return $this->sendDetailed(
            $toEmail,
            $subject,
            $template,
            ['appointment' => $appointment],
            $eventId
        );
    }

    public function sendResultReadyNotice(string $toEmail, array $appointment): bool
    {
        return $this->send($toEmail, "Kết quả khám đã sẵn sàng", "result_ready", ["appointment" => $appointment]);
    }

    private function send(string $toEmail, string $subject, string $template, array $viewVars, ?string $eventId = null): bool
    {
        return $this->sendDetailed($toEmail, $subject, $template, $viewVars, $eventId)['outcome'] === 'accepted';
    }
    
    private function sanitizeSmtpResponse(array $response): array
    {
        $sanitized = [];

        foreach (array_slice($response, 0, 10) as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $code = $entry['code'] ?? null;

            if (
                !is_string($code)
                || preg_match('/^[1-5]\d{2}$/', $code) !== 1
            ) {
                continue;
            }

            $sanitized[] = [
                'code' => $code,
            ];
        }

        return $sanitized;
    }

    private function sendDetailed(
        string $toEmail,
        string $subject,
        string $template,
        array $viewVars,
        ?string $eventId = null
    ): array {
        $messageId = $eventId === null ? null : hash('sha256', $eventId) . '@clinic.local';
        $mailer = null;
        try {
            $mailer = new Mailer(Configure::read("Email.default", []));
            $mailer->setFrom([
                Configure::read("Mail.fromAddress", "no-reply@clinic.local") =>
                    Configure::read("Mail.fromName", "Phong Kham Master"),
            ]);
            $mailer->setTo($toEmail)
                ->setSubject($subject)
                ->setEmailFormat("html")
                ->viewBuilder()->setTemplate($template)->setLayout("email_layout");

            if ($eventId !== null) {
                $mailer->setHeaders(['Message-ID' => '<' . $messageId . '>']);
            }

            $mailer->setViewVars($viewVars);
            $mailer->deliver();

            $transport = $mailer->getTransport();
            $response = $transport instanceof ObservedSmtpTransport
                ? $transport->getDataResponse()
                : [];

            if ($response === [] && $transport instanceof ObservedSmtpTransport) {
                $response = $transport->getLastResponse();
            }

            $lastResponse = $response === [] ? null : end($response);
            $lastCode = is_array($lastResponse) ? (string)($lastResponse['code'] ?? '') : null;

            return [
                'outcome' => $lastCode === '250' ? 'accepted' : 'unknown',
                'smtp_response' => $this->sanitizeSmtpResponse($response),
                'message_id' => $messageId,
                'provider_message_id' => null,
                'error' => $lastCode === '250' ? null : 'SMTP_ACCEPTANCE_NOT_CONFIRMED',
            ];
        } catch (\Throwable $e) {
            Log::error('SMTP delivery failed; inspect sanitized delivery evidence.');

            $transport = $mailer?->getTransport();
            $response = $transport instanceof ObservedSmtpTransport
                ? $transport->getDataResponse()
                : [];

            if ($response === [] && $transport instanceof ObservedSmtpTransport) {
                $response = $transport->getLastResponse();
            }

            $dataStarted = $transport instanceof ObservedSmtpTransport
                && $transport->hasStartedDataTransfer();

            $lastResponse = $response === [] ? null : end($response);
            $lastCode = is_array($lastResponse) ? (string)($lastResponse['code'] ?? '') : null;

            $outcome = $dataStarted && $lastCode === '250'
                ? 'accepted'
                : (!$dataStarted || ($lastCode !== null && preg_match('/^[45]\d\d$/', $lastCode))
                    ? 'rejected'
                    : 'unknown');

            return [
                'outcome' => $outcome,
                'smtp_response' => $this->sanitizeSmtpResponse($response),
                'message_id' => $messageId,
                'provider_message_id' => null,
                'error' => 'SMTP_DELIVERY_EXCEPTION',
            ];
        }
    }
}
