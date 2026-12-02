<?php
declare(strict_types=1);

namespace App\Test\TestCase\Integration\Email;

use App\Integration\Email\ObservedSmtpTransport;
use Cake\Mailer\Message;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class ObservedSmtpTransportTest extends TestCase
{
    public function testRecordsDataResponseAfterSuccessfulTransfer(): void
    {
        $transport = new TestableObservedSmtpTransport();

        $transport->simulateDataResponse([
            ['code' => '250', 'message' => 'Message accepted'],
        ]);

        $this->assertTrue($transport->hasStartedDataTransfer());
        $this->assertSame(
            [['code' => '250', 'message' => 'Message accepted']],
            $transport->getDataResponse()
        );
    }

    public function testRecordsRejectedDataResponse(): void
    {
        $transport = new TestableObservedSmtpTransport();

        $transport->simulateDataResponse([
            ['code' => '550', 'message' => 'Message rejected'],
        ]);

        $this->assertTrue($transport->hasStartedDataTransfer());
        $this->assertSame('550', $transport->getDataResponse()[0]['code']);
    }

    public function testRecordsResponseWhenDataTransferThrows(): void
    {
        $transport = new TestableObservedSmtpTransport();

        try {
            $transport->simulateDataFailure([
                ['code' => '451', 'message' => 'Temporary failure'],
            ]);
            $this->fail('Expected simulated SMTP failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated SMTP failure.', $exception->getMessage());
        }

        $this->assertTrue($transport->hasStartedDataTransfer());
        $this->assertSame('451', $transport->getDataResponse()[0]['code']);
    }

    public function testStartsWithNoDataResponse(): void
    {
        $transport = new TestableObservedSmtpTransport();

        $this->assertFalse($transport->hasStartedDataTransfer());
        $this->assertSame([], $transport->getDataResponse());
    }
}

final class TestableObservedSmtpTransport extends ObservedSmtpTransport
{
    public function simulateDataResponse(array $response): void
    {
        $this->invokeDataMethod(function (): void {
            // Simulated successful DATA transfer.
        });

        $this->setDataResponseForTest($response);
    }

    public function simulateDataFailure(array $response): void
    {
        try {
            $this->invokeDataMethod(function (): void {
                throw new RuntimeException('Simulated SMTP failure.');
            });
        } finally {
            $this->setDataResponseForTest($response);
        }
    }

    private function invokeDataMethod(callable $callback): void
    {
        $method = new ReflectionMethod(ObservedSmtpTransport::class, '_sendData');
        $method->setAccessible(true);

        // Do not invoke the real SMTP socket.
        $this->markDataStartedForTest();
        $callback();
    }

    private function markDataStartedForTest(): void
    {
        $property = new \ReflectionProperty(
            ObservedSmtpTransport::class,
            'dataStarted'
        );
        $property->setAccessible(true);
        $property->setValue($this, true);
    }

    private function setDataResponseForTest(array $response): void
    {
        $property = new \ReflectionProperty(
            ObservedSmtpTransport::class,
            'dataResponse'
        );
        $property->setAccessible(true);
        $property->setValue($this, $response);
    }
}