<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\AppointmentService;
use Cake\I18n\FrozenTime;
use PHPUnit\Framework\TestCase;

class AppointmentServiceTest extends TestCase
{
    public function testCompletedAppointmentCannotBeCancelled(): void
    {
        $result = (new AppointmentService())->checkActionAllowed([
            'status' => 'completed',
            'scheduled_at' => FrozenTime::now()->addHours(2),
            'cancellation_requested_at' => null,
        ], 'cancel', 'patient');

        $this->assertFalse($result['allowed']);
    }

    public function testDoctorCanRequestCancellationWithShortNotice(): void
    {
        $result = (new AppointmentService())->checkActionAllowed([
            'status' => 'confirmed',
            'scheduled_at' => FrozenTime::now()->addHours(1),
            'cancellation_requested_at' => null,
        ], 'cancel', 'doctor');

        $this->assertTrue($result['allowed']);
        $this->assertFalse($result['requiresConfirmation']);
    }

    public function testPatientMustConfirmCancellationWithinTwentyFourHours(): void
    {
        $result = (new AppointmentService())->checkActionAllowed([
            'status' => 'confirmed',
            'scheduled_at' => FrozenTime::now()->addHours(12),
            'cancellation_requested_at' => null,
        ], 'cancel', 'patient');

        $this->assertTrue($result['allowed']);
        $this->assertTrue($result['requiresConfirmation']);
    }

    public function testPatientCannotCancelAppointmentAfterCheckIn(): void
    {
        $result = (new AppointmentService())->checkActionAllowed([
            'status' => 'checked_in',
            'scheduled_at' => FrozenTime::now()->addHours(3),
            'cancellation_requested_at' => null,
        ], 'cancel', 'patient');

        $this->assertFalse($result['allowed']);
    }

    public function testPatientCannotRescheduleAnAppointmentInProgress(): void
    {
        $result = (new AppointmentService())->checkActionAllowed([
            'status' => 'in_progress',
            'scheduled_at' => FrozenTime::now()->addHours(3),
            'cancellation_requested_at' => null,
        ], 'reschedule', 'patient');

        $this->assertFalse($result['allowed']);
    }
}
