<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\Email;

use App\Integration\Email\SmtpEmailProvider;
use App\Integration\Email\ObservedSmtpTransport;
use Cake\Core\Configure;
use Cake\Mailer\TransportFactory;
use Cake\Mailer\TransportRegistry;
use Cake\Mailer\Message;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SmtpEmailProviderTest extends TestCase
{
    private mixed $originalRegistry;

    protected function setUp(): void
    {
        parent::setUp();

        Configure::write('App.encoding', 'UTF-8');

        $this->originalRegistry = TransportFactory::getRegistry();

        $registry = new TransportRegistry();
        TransportFactory::setRegistry($registry);

        Configure::write('Email.default', [
            'transport' => 'default',
        ]);

        Configure::write('Mail.fromAddress', 'clinic.test@example.com');
        Configure::write('Mail.fromName', 'Clinic Test');
    }

    protected function tearDown(): void
    {
        TransportFactory::setRegistry($this->originalRegistry);

        parent::tearDown();
    }

    public function testReturnsAcceptedWhenSmtpReturns250(): void
    {
        $transport = new ScriptedObservedTransport([
            'mode' => 'accepted',
        ]);

        TransportFactory::getRegistry()->set('default', $transport);

        $result = (new SmtpEmailProvider())->sendAppointmentEmailDetailed(
            'email_appointment_confirmation',
            'patient.test@example.com',
            $this->appointment(),
            'test-event-accepted'
        );

        $this->assertSame(
            'accepted',
            $result['outcome'],
            'Provider error: ' . ($result['error'] ?? 'none')
        );
        $this->assertSame('250', end($result['smtp_response'])['code']);
        $this->assertNotNull($result['message_id']);
    }

    public function testReturnsRejectedWhenSmtpRejectsBeforeData(): void
    {
        $transport = new ScriptedObservedTransport([
            'mode' => 'rejected',
        ]);

        TransportFactory::getRegistry()->set('default', $transport);

        $result = (new SmtpEmailProvider())->sendAppointmentEmailDetailed(
            'email_appointment_confirmation',
            'patient.test@example.com',
            $this->appointment(),
            'test-event-rejected'
        );

        $this->assertSame('rejected', $result['outcome']);
        $this->assertFalse($transport->hasStartedDataTransfer());
    }

    public function testReturnsUnknownWhenDataTransferHasUncertainResult(): void
    {
        $transport = new ScriptedObservedTransport([
            'mode' => 'unknown',
        ]);

        TransportFactory::getRegistry()->set('default', $transport);

        $result = (new SmtpEmailProvider())->sendAppointmentEmailDetailed(
            'email_appointment_confirmation',
            'patient.test@example.com',
            $this->appointment(),
            'test-event-unknown'
        );

        $this->assertSame(
            'unknown',
            $result['outcome'],
            'Provider error: ' . ($result['error'] ?? 'none')
        );
        $this->assertTrue($transport->hasStartedDataTransfer());
        $this->assertSame([], $result['smtp_response']);
    }

    private function appointment(): array
    {
        return [
            'id' => 999,
            'patient_name' => 'Test Patient',
            'scheduled_at' => '2026-11-23 10:00:00',
            'doctor_name' => 'Test Doctor',
            'specialty_name' => 'General',
        ];
    }
}

final class ScriptedObservedTransport extends ObservedSmtpTransport
{
    public function __construct(array $config = [])
    {
        parent::__construct($config);
    }

    public function send(Message $message): array
    {
        $mode = $this->getConfig('mode');

        if ($mode === 'rejected') {
            throw new RuntimeException('Simulated SMTP rejection before DATA.');
        }

        $dataStarted = new \ReflectionProperty(
            ObservedSmtpTransport::class,
            'dataStarted'
        );
        $dataStarted->setAccessible(true);

        $dataResponse = new \ReflectionProperty(
            ObservedSmtpTransport::class,
            'dataResponse'
        );
        $dataResponse->setAccessible(true);

        $dataStarted->setValue($this, true);

        if ($mode === 'accepted') {
            $dataResponse->setValue($this, [
                ['code' => '250', 'message' => 'Message accepted'],
            ]);

            return [];
        }

        if ($mode === 'unknown') {
            $dataResponse->setValue($this, []);

            throw new RuntimeException('Simulated uncertain DATA result.');
        }

        throw new RuntimeException('Unknown scripted transport mode.');
    }
}