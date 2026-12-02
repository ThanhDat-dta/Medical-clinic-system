<?php
declare(strict_types=1);

namespace App\Test\Support;

use Closure;
use LogicException;
use PDO;
use RuntimeException;
use SensitiveParameter;
use Throwable;

final class IsolatedTransactionPrototype
{
    public const BEGIN_FAILED = 'BEGIN_FAILED';
    public const ACTIVE = 'ACTIVE';
    public const COMMITTED = 'COMMITTED';
    public const ROLLED_BACK = 'ROLLED_BACK';
    public const COMMIT_UNKNOWN = 'COMMIT_UNKNOWN';
    public const ROLLBACK_UNKNOWN = 'ROLLBACK_UNKNOWN';

    private ?PDO $pdo = null;
    private string $state = 'NEW';
    private ?Throwable $failure = null;

    public function __construct(private readonly Closure $factory)
    {
    }

    public static function forPostgres(
        #[SensitiveParameter] string $dsn,
        #[SensitiveParameter] string $username,
        #[SensitiveParameter] string $password
    ): self {
        if (!str_starts_with($dsn, 'pgsql:')) {
            throw new \InvalidArgumentException('PostgreSQL DSN required');
        }

        return new self(static fn(): PDO => new PDO($dsn, $username, $password, [
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]));
    }

    public function begin(): string
    {
        if ($this->state !== 'NEW') {
            throw new LogicException('Prototype is single-use');
        }
        $this->state = self::BEGIN_FAILED;
        try {
            $this->pdo = ($this->factory)();
            if ($this->pdo->inTransaction()) {
                throw new RuntimeException('TRANSACTION_ALREADY_ACTIVE');
            }
            if (!$this->pdo->beginTransaction() || !$this->pdo->inTransaction()) {
                throw new RuntimeException('BEGIN_NOT_CONFIRMED');
            }
        } catch (Throwable $failure) {
            $this->failure = $failure;
            $this->pdo = null;

            return $this->state;
        }

        return $this->state = self::ACTIVE;
    }

    public function commit(): string
    {
        return $this->finish(true);
    }

    public function rollback(): string
    {
        return $this->finish(false);
    }

    public function failure(): ?Throwable
    {
        return $this->failure;
    }

    private function finish(bool $commit): string
    {
        if ($this->state !== self::ACTIVE || $this->pdo === null) {
            throw new LogicException('Prototype transaction is not active');
        }
        $unknown = $commit ? self::COMMIT_UNKNOWN : self::ROLLBACK_UNKNOWN;
        $this->state = $unknown;
        try {
            if (!$this->pdo->inTransaction()) {
                throw new RuntimeException('TRANSACTION_STATE_UNCERTAIN');
            }
            $confirmed = $commit ? $this->pdo->commit() : $this->pdo->rollBack();
            if (!$confirmed) {
                throw new RuntimeException($unknown);
            }
            $this->state = $commit ? self::COMMITTED : self::ROLLED_BACK;
        } catch (Throwable $failure) {
            $this->failure = $failure;
        } finally {
            $this->pdo = null;
        }

        return $this->state;
    }
}
