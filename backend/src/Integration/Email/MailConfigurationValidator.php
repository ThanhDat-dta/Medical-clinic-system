<?php
declare(strict_types=1);

namespace App\Integration\Email;

use InvalidArgumentException;

final class MailConfigurationValidator
{
    public static function validate(array $mail, array $transport): void
    {
        $provider = strtolower(trim((string)($mail['provider'] ?? '')));
        $host = strtolower(trim((string)($transport['host'] ?? '')));
        $port = (int)($transport['port'] ?? 0);
        $username = trim((string)($transport['username'] ?? ''));
        $password = (string)($transport['password'] ?? '');
        $tls = (bool)($transport['tls'] ?? false);
        $fromAddress = trim((string)($mail['fromAddress'] ?? ''));

        if (!in_array($provider, ['smtp_local', 'smtp', 'gmail'], true)) {
            throw new InvalidArgumentException('Unsupported MAIL_PROVIDER.');
        }

        if ($host === '' || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Invalid SMTP host or port.');
        }

        if (($username === '') !== ($password === '')) {
            throw new InvalidArgumentException(
                'SMTP_USERNAME and SMTP_PASSWORD must be configured together.'
            );
        }

        if ($provider === 'gmail') {
            if ($host !== 'smtp.gmail.com') {
                throw new InvalidArgumentException('Gmail requires smtp.gmail.com.');
            }

            if ($port !== 587 || !$tls) {
                throw new InvalidArgumentException(
                    'Gmail requires port 587 with STARTTLS enabled.'
                );
            }

            if ($username === '' ||
                filter_var($username, FILTER_VALIDATE_EMAIL) === false ||
                filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false ||
                strcasecmp($username, $fromAddress) !== 0
            ) {
                throw new InvalidArgumentException(
                    'Gmail sender must match the authenticated Gmail account.'
                );
            }
        }
    }
}