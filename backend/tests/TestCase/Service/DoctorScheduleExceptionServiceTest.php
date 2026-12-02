<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\DoctorScheduleExceptionService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DoctorScheduleExceptionServiceTest extends TestCase
{
    public function testRejectsMalformedDateTimeInput(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('INVALID_SCHEDULE_EXCEPTION');

        (new DoctorScheduleExceptionService())->create(
            1,
            'tomorrow',
            '2030-01-02T10:00',
            'leave',
            'Synthetic test',
            1,
            false
        );
    }

    public function testRejectsEndTimeBeforeStartTime(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('INVALID_SCHEDULE_EXCEPTION');

        (new DoctorScheduleExceptionService())->create(
            1,
            '2030-01-02T11:00',
            '2030-01-02T10:00',
            'leave',
            'Synthetic test',
            1,
            false
        );
    }

    public function testRequiresSupportedTypeAndNonEmptyReason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('INVALID_SCHEDULE_EXCEPTION');

        (new DoctorScheduleExceptionService())->create(
            1,
            '2030-01-02T09:00',
            '2030-01-02T10:00',
            'holiday',
            ' ',
            1,
            false
        );
    }

    public function testRejectsExceptionThatStartsInThePast(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SCHEDULE_EXCEPTION_IN_PAST');

        (new DoctorScheduleExceptionService())->create(
            1,
            '2000-01-02T09:00',
            '2000-01-02T10:00',
            'leave',
            'Synthetic test',
            1,
            false
        );
    }
}
