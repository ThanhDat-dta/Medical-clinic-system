<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Test\Support\B06Checkpoint;
use App\Test\Support\B06FaultInjection;
use App\Test\Support\B06PdoPrototype;
use Closure;
use LogicException;
use PHPUnit\Framework\TestCase;
use TypeError;

final class B06FaultInjectionTest extends TestCase
{
    public function testSkippingCheckpointIsRejected(): void
    {
        $injection = new B06FaultInjection();
        $injection->start();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('INJECTION_CHECKPOINT_ORDER');
        $injection->hit(B06Checkpoint::AFTER_CLOSE_C1);
    }

    public function testRepeatingCheckpointIsRejected(): void
    {
        $injection = new B06FaultInjection();
        $injection->start();
        $injection->hit(B06Checkpoint::AFTER_LEDGER_INSERT);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('INJECTION_CHECKPOINT_ORDER');
        $injection->hit(B06Checkpoint::AFTER_LEDGER_INSERT);
    }

    public function testFinishedAdapterRejectsCheckpointAndReuse(): void
    {
        $injection = new B06FaultInjection();
        $injection->start();
        $injection->finish();
        foreach (['hit', 'start'] as $action) {
            try {
                if ($action === 'hit') {
                    $injection->hit(B06Checkpoint::AFTER_LEDGER_INSERT);
                } else {
                    $injection->start();
                }
                self::fail('Expected finished adapter to reject ' . $action);
            } catch (LogicException $exception) {
                self::assertContains($exception->getMessage(), ['INJECTION_NOT_ACTIVE', 'INJECTION_ALREADY_USED']);
            }
        }
    }

    public function testCallableCannotBeUsedAsInjectionAdapter(): void
    {
        $factory = static function (): never {
            throw new LogicException('Factory must not run.');
        };
        $this->expectException(TypeError::class);
        new B06PdoPrototype($factory, static function (): void {
        });
    }

    public function testAdapterExposesNoConnectionCallbackOrPdoArgument(): void
    {
        $constructor = new \ReflectionMethod(B06FaultInjection::class, '__construct');
        $hit = new \ReflectionMethod(B06FaultInjection::class, 'hit');
        self::assertCount(1, $constructor->getParameters());
        self::assertSame('?App\Test\Support\B06Checkpoint', (string)$constructor->getParameters()[0]->getType());
        self::assertCount(1, $hit->getParameters());
        self::assertSame(B06Checkpoint::class, (string)$hit->getParameters()[0]->getType());
        self::assertFalse(is_subclass_of(B06FaultInjection::class, Closure::class));
    }
}
