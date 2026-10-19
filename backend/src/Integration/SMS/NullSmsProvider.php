<?php
declare(strict_types=1);

namespace App\Integration\SMS;

/**
 * Provider fail-closed. It never logs OTPs or reports unsent SMS as delivered.
 */
class NullSmsProvider implements SmsServiceInterface
{
    public function sendOtp(string $phoneNumber, string $code): bool
    {
        return false;
    }

    public function sendNotification(string $phoneNumber, string $message): bool
    {
        return false;
    }
}
