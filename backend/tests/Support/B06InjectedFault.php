<?php
declare(strict_types=1);

namespace App\Test\Support;

use RuntimeException;

final class B06InjectedFault extends RuntimeException
{
    public function __construct(public readonly B06Checkpoint $checkpoint)
    {
        parent::__construct('INJECTED_FAULT:' . $checkpoint->value);
    }
}
