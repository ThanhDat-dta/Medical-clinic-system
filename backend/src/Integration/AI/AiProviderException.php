<?php
declare(strict_types=1);

namespace App\Integration\AI;

use RuntimeException;
use Throwable;

final class AiProviderException extends RuntimeException
{
    public const NOT_STARTED = 'not_started';
    public const REJECTED = 'rejected';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $outcome,
        string $message,
        ?Throwable $previous = null
    ) {
        if (!in_array($outcome, [
            self::NOT_STARTED,
            self::REJECTED,
            self::UNKNOWN,
        ], true)) {
            throw new RuntimeException('AI_PROVIDER_OUTCOME_INVALID');
        }

        parent::__construct($message, 0, $previous);
    }
}