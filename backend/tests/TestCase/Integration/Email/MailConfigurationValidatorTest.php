<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\Email;

use App\Integration\Email\MailConfigurationValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MailConfigurationValidatorTest extends TestCase
{
    public function testAcceptsLocalMailpitConfiguration(): void
    {
        MailConfigurationValidator::validate(
            [
                'provider' => 'smtp_local',
                'fromAddress' => 'no-reply@clinic.local',
            ],
            [
                'host' => 'mailpit',
                'port' => 1025,
                'username' => null,
                'password' => null,
                'tls' => false,
            ]
        );

        $this->assertTrue(true);
    }

    public function testAcceptsValidGmailConfiguration(): void
    {
        MailConfigurationValidator::validate(
            [
                'provider' => 'gmail',
                'fromAddress' => 'clinic.test@gmail.com',
            ],
            [
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'clinic.test@gmail.com',
                'password' => 'test-app-password',
                'tls' => true,
            ]
        );

        $this->assertTrue(true);
    }

    public function testRejectsUnsupportedProvider(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MailConfigurationValidator::validate(
            ['provider' => 'unknown'],
            ['host' => 'localhost', 'port' => 1025]
        );
    }

    public function testRejectsGmailWithWrongHost(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MailConfigurationValidator::validate(
            [
                'provider' => 'gmail',
                'fromAddress' => 'clinic.test@gmail.com',
            ],
            [
                'host' => 'mailpit',
                'port' => 587,
                'username' => 'clinic.test@gmail.com',
                'password' => 'test-app-password',
                'tls' => true,
            ]
        );
    }

    public function testRejectsGmailWithoutStartTls(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MailConfigurationValidator::validate(
            [
                'provider' => 'gmail',
                'fromAddress' => 'clinic.test@gmail.com',
            ],
            [
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'clinic.test@gmail.com',
                'password' => 'test-app-password',
                'tls' => false,
            ]
        );
    }

    public function testRejectsMismatchedGmailSender(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MailConfigurationValidator::validate(
            [
                'provider' => 'gmail',
                'fromAddress' => 'other@gmail.com',
            ],
            [
                'host' => 'smtp.gmail.com',
                'port' => 587,
                'username' => 'clinic.test@gmail.com',
                'password' => 'test-app-password',
                'tls' => true,
            ]
        );
    }

    public function testRejectsIncompleteCredentials(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MailConfigurationValidator::validate(
            ['provider' => 'smtp_local'],
            [
                'host' => 'mailpit',
                'port' => 1025,
                'username' => 'test-user',
                'password' => null,
                'tls' => false,
            ]
        );
    }
}