<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsStateMachine;
use App\Service\ClinicOperationsService;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ClinicOperationsStateMachineTest extends TestCase
{
    public function testPermittedTransitions(): void
    {
        $machine = new ClinicOperationsStateMachine();
        $transitions = [
            ['check_in', 'active', 'closed'],
            ['check_in', 'active', 'voided'],
            ['queue_entry', 'waiting', 'called'],
            ['queue_entry', 'waiting', 'skipped'],
            ['queue_entry', 'called', 'accepted'],
            ['queue_entry', 'called', 'skipped'],
            ['queue_entry', 'skipped', 'no_show'],
            ['queue_entry', 'waiting', 'withdrawn'],
            ['encounter', 'in_progress', 'completed'],
            ['encounter', 'in_progress', 'abandoned'],
        ];

        foreach ($transitions as [$aggregate, $from, $to]) {
            self::assertTrue($machine->canTransition($aggregate, $from, $to));
            $machine->assertTransition($aggregate, $from, $to);
        }
    }

    public function testTerminalAndOutOfOrderTransitionsAreRejected(): void
    {
        $machine = new ClinicOperationsStateMachine();
        $transitions = [
            ['check_in', 'closed', 'active'],
            ['queue_entry', 'skipped', 'accepted'],
            ['queue_entry', 'skipped', 'waiting'],
            ['queue_entry', 'accepted', 'waiting'],
            ['queue_entry', 'withdrawn', 'waiting'],
            ['encounter', 'completed', 'in_progress'],
            ['encounter', 'abandoned', 'completed'],
        ];

        foreach ($transitions as [$aggregate, $from, $to]) {
            self::assertFalse($machine->canTransition($aggregate, $from, $to));
            try {
                $machine->assertTransition($aggregate, $from, $to);
                self::fail(sprintf('Expected %s -> %s to be rejected.', $from, $to));
            } catch (DomainException) {
                self::assertFalse($machine->canTransition($aggregate, $from, $to));
            }
        }
    }

    public function testUnknownAggregateIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ClinicOperationsStateMachine())->assertTransition('appointment', 'confirmed', 'checked_in');
    }

    public function testLateArrivalThresholdBoundaries(): void
    {
        $cases = [
            [0, 'on_time'],
            [899, 'within_first_threshold'],
            [900, 'within_first_threshold'],
            [901, 'between_thresholds'],
            [1199, 'between_thresholds'],
            [1200, 'between_thresholds'],
            [1201, 'above_second_threshold'],
        ];

        foreach ($cases as [$latenessSeconds, $expectedBand]) {
            self::assertSame(
                $expectedBand,
                ClinicOperationsService::lateArrivalBand($latenessSeconds, 15, 20),
                sprintf('Unexpected band at %d seconds late.', $latenessSeconds)
            );
        }
    }
}
