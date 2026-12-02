<?php
declare(strict_types=1);

namespace App\Test\Support;

use LogicException;

/**
 * Test-only, single-use, no callable or connection access.
 */
final class B06FaultInjection
{
    private bool $started = false;
    private bool $finished = false;
    /** @var list<B06Checkpoint> */
    private array $seen = [];

    public function __construct(private readonly ?B06Checkpoint $failAt = null)
    {
    }

    public function start(): void
    {
        if ($this->started || $this->finished) {
            throw new LogicException('INJECTION_ALREADY_USED');
        }
        $this->started = true;
    }

    public function hit(B06Checkpoint $checkpoint): void
    {
        if (!$this->started || $this->finished) {
            throw new LogicException('INJECTION_NOT_ACTIVE');
        }
        $expected = B06Checkpoint::cases()[count($this->seen)] ?? null;
        if ($expected !== $checkpoint) {
            throw new LogicException('INJECTION_CHECKPOINT_ORDER');
        }
        $this->seen[] = $checkpoint;
        if ($this->failAt === $checkpoint) {
            throw new B06InjectedFault($checkpoint);
        }
    }

    public function finish(): void
    {
        if (!$this->started || $this->finished) {
            throw new LogicException('INJECTION_NOT_ACTIVE');
        }
        $this->finished = true;
    }

    /** @return list<B06Checkpoint> */
    public function seen(): array
    {
        return $this->seen;
    }
}
