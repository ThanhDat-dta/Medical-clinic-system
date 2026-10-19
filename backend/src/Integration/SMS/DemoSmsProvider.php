<?php
declare(strict_types=1);

namespace App\Integration\SMS;

class DemoSmsProvider implements SmsServiceInterface
{
    public function sendOtp(string $phoneNumber, string $code): bool
    {
        return true;
    }

    public function sendNotification(string $phoneNumber, string $message): bool
    {
        return false;
    }
}
