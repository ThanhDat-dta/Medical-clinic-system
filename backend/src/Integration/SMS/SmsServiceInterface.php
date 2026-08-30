<?php
declare(strict_types=1);

namespace App\Integration\SMS;

/**
 * Interface generic cho SMS Gateway. Cắm provider thật (Viettel, Mobifone,
 * Infobip, Brandname SMS...) bằng cách implement interface này rồi đổi
 * binding trong DI/Factory - KHÔNG sửa code nghiệp vụ ở Controller/Service.
 */
interface SmsServiceInterface
{
    public function sendOtp(string $phoneNumber, string $code): bool;

    public function sendNotification(string $phoneNumber, string $message): bool;
}
