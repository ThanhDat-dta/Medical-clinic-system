<?php
declare(strict_types=1);

namespace App\Service;

use RuntimeException;
use Throwable;

final class ClinicTransactionOutcomeException extends RuntimeException
{
    public const BEGIN_FAILED = 'BEGIN_FAILED';
    public const COMMITTED = 'COMMITTED';
    public const ROLLED_BACK = 'ROLLED_BACK';
    public const COMMIT_UNKNOWN = 'COMMIT_UNKNOWN';
    public const ROLLBACK_UNKNOWN = 'ROLLBACK_UNKNOWN';
    public const EXECUTION_UNKNOWN = 'EXECUTION_UNKNOWN';
    public const CONNECTION_UNUSABLE = 'CONNECTION_UNUSABLE';

    public function __construct(
        public readonly string $outcome,
        string $message,
        ?Throwable $previous = null
    ) {
        if (!in_array($outcome, [
            self::BEGIN_FAILED,
            self::COMMITTED,
            self::ROLLED_BACK,
            self::COMMIT_UNKNOWN,
            self::ROLLBACK_UNKNOWN,
            self::EXECUTION_UNKNOWN,
            self::CONNECTION_UNUSABLE,
        ], true)) {
            throw new \InvalidArgumentException('Invalid transaction outcome.');
        }

        parent::__construct($message, 0, $previous);
    }
}
