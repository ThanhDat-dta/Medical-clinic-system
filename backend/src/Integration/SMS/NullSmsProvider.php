<?php
declare(strict_types=1);

namespace App\Integration\SMS;

use Cake\Log\Log;

/**
 * NullSmsProvider - provider mặc định khi chưa cấu hình SMS_PROVIDER thật.
 * Chỉ ghi log thay vì gửi SMS thật, dùng cho môi trường development.
 * Thay bằng ViettelSmsProvider / InfobipSmsProvider... khi lên production.
 */
class NullSmsProvider implements SmsServiceInterface
{
    public function sendOtp(string $phoneNumber, string $code): bool
    {
        Log::info("[SMS-DEV] OTP gửi tới {$phoneNumber}: {$code}");
        return true;
    }

    public function sendNotification(string $phoneNumber, string $message): bool
    {
        Log::info("[SMS-DEV] Thông báo gửi tới {$phoneNumber}: {$message}");
        return true;
    }
}
