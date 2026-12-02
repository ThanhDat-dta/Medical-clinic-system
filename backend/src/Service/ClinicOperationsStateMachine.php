<?php
declare(strict_types=1);

namespace App\Service;

use DomainException;
use InvalidArgumentException;

final class ClinicOperationsStateMachine
{
    private const TRANSITIONS = [
        'check_in' => [
            'active' => ['closed', 'voided'],
        ],
        'queue_entry' => [
            'waiting' => ['called', 'skipped', 'withdrawn'],
            'called' => ['accepted', 'skipped', 'withdrawn'],
            'skipped' => ['withdrawn', 'no_show'],
        ],
        'encounter' => [
            'in_progress' => ['completed', 'abandoned'],
        ],
    ];

    public function canTransition(string $aggregate, string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$aggregate][$from] ?? [], true);
    }

    public function assertTransition(string $aggregate, string $from, string $to): void
    {
        if (!array_key_exists($aggregate, self::TRANSITIONS)) {
            throw new InvalidArgumentException('Unknown clinic operation aggregate.');
        }

        if (!$this->canTransition($aggregate, $from, $to)) {
            throw new DomainException(sprintf(
                'Invalid %s transition from %s to %s.',
                $aggregate,
                $from,
                $to
            ));
        }
    }
}
