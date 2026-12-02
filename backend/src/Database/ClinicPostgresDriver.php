<?php
declare(strict_types=1);

namespace App\Database;

use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Driver\Postgres;
use Cake\Database\StatementInterface;
use PDO;
use PDOException;
use Throwable;

final class ClinicPostgresDriver extends Postgres
{
    private ?ClinicTransactionOutcomeException $unsafeOutcome = null;

    private bool $transactionActive = false;

    public function canReconnect(): bool
    {
        return !$this->transactionActive && $this->unsafeOutcome === null;
    }

    public function disconnect(): void
    {
        $this->assertSafe();

        if ($this->transactionActive) {
            $this->poison(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                'DISCONNECT_DURING_ACTIVE_TRANSACTION'
            );
        }

        parent::disconnect();
    }

    protected function getPdo(): PDO
    {
        $this->assertSafe();

        return parent::getPdo();
    }

    public function connect(): void
    {
        $this->assertSafe();

        parent::connect();
    }

    public function prepare(\Cake\Database\Query|string $query): StatementInterface
    {
        try {
            return parent::prepare($query);
        } catch (PDOException $failure) {
            $this->handlePrepareFailure($failure);
        }
    }

    protected function executeStatement(
        StatementInterface $statement,
        ?array $params = null
    ): void {
        try {
            parent::executeStatement($statement, $params);
        } catch (PDOException $failure) {
            $this->handleExecutionFailure($failure);
        }
    }

    public function exec(string $sql): int|false
    {
        try {
            return parent::exec($sql);
        } catch (PDOException $failure) {
            $this->handleExecutionFailure($failure);
        }
    }

    public function beginTransaction(): bool
    {
        $this->assertSafe();

        try {
            if ($this->pdo !== null && $this->pdo->inTransaction()) {
                $this->poison(
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    'UNTRACKED_TRANSACTION_ALREADY_ACTIVE'
                );
            }
        } catch (ClinicTransactionOutcomeException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            $this->poison(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                'BEGIN_STATE_UNKNOWN',
                $failure
            );
        }

        try {
            $started = parent::beginTransaction();
        } catch (Throwable $failure) {
            // BEGIN may have reached PostgreSQL before the error occurred.
            // An inactive PDO state alone cannot prove that it did not.
            $this->poison(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                'TRANSACTION_BEGIN_UNKNOWN',
                $failure
            );
        }

        if (!$started) {
            try {
                $active = $this->pdo !== null && $this->pdo->inTransaction();
            } catch (Throwable $failure) {
                $this->poison(
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    'BEGIN_STATE_UNKNOWN',
                    $failure
                );
            }

            if ($active) {
                $this->poison(
                    ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                    'BEGIN_RETURNED_FALSE_BUT_TRANSACTION_ACTIVE'
                );
            }

            throw new ClinicTransactionOutcomeException(
                ClinicTransactionOutcomeException::BEGIN_FAILED,
                'TRANSACTION_BEGIN_FAILED'
            );
        }

        $this->transactionActive = true;

        return true;
    }

    public function commitTransaction(): bool
    {
        $this->assertSafe();

        try {
            $committed = parent::commitTransaction();
        } catch (Throwable $failure) {
            $this->poison(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                'TRANSACTION_COMMIT_UNKNOWN',
                $failure
            );
        }

        if (!$committed) {
            $this->poison(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                'PDO_COMMIT_RETURNED_FALSE'
            );
        }

        $this->transactionActive = false;

        return true;
    }

    public function rollbackTransaction(): bool
    {
        $this->assertSafe();

        try {
            $rolledBack = parent::rollbackTransaction();
        } catch (Throwable $failure) {
            $this->poison(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                'TRANSACTION_ROLLBACK_UNKNOWN',
                $failure
            );
        }

        if (!$rolledBack) {
            $this->poison(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                'PDO_ROLLBACK_RETURNED_FALSE'
            );
        }

        $this->transactionActive = false;

        return true;
    }

    public function assertUsable(): void
    {
        $this->assertSafe();
    }

    public function poisonForTransactionStateFailure(
        string $operation,
        Throwable $failure
    ): never {
        $this->poison(
            ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
            'TRANSACTION_SAVEPOINT_STATE_UNKNOWN: ' . $operation,
            $failure
        );
    }
    
    private function assertSafe(): void
    {
        if ($this->unsafeOutcome !== null) {
            throw $this->unsafeOutcome;
        }
    }

    private function poison(
        string $outcome,
        string $message,
        ?Throwable $previous = null
    ): never {
        $this->unsafeOutcome ??= new ClinicTransactionOutcomeException(
            $outcome,
            $message,
            $previous
        );

        throw $this->unsafeOutcome;
    }

    private function handleExecutionFailure(PDOException $failure): never
    {
        $sqlState = $this->extractSqlState($failure);

        $connectionFailure = $sqlState !== null && (
            str_starts_with($sqlState, '08')
            || in_array($sqlState, [
                '57P01',
                '57P02',
                '57P03',
                '58030',
            ], true)
        );

        if ($connectionFailure || $sqlState === null) {
            $this->poison(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                'DATABASE_EXECUTION_OUTCOME_UNKNOWN',
                $failure
            );
        }

        throw $failure;
    }

    private function handlePrepareFailure(PDOException $failure): never
    {
        $sqlState = $this->extractSqlState($failure);

        $connectionFailure = $sqlState !== null && (
            str_starts_with($sqlState, '08')
            || in_array($sqlState, [
                '57P01',
                '57P02',
                '57P03',
                '58030',
            ], true)
        );

        if ($connectionFailure || $sqlState === null) {
            $this->poison(
                ClinicTransactionOutcomeException::CONNECTION_UNUSABLE,
                'DATABASE_CONNECTION_UNUSABLE_DURING_PREPARE',
                $failure
            );
        }

        throw $failure;
    }

    private function extractSqlState(Throwable $failure): ?string
    {
        $current = $failure;

        while ($current !== null) {
            if ($current instanceof PDOException) {
                $errorInfo = $current->errorInfo ?? null;

                if (
                    is_array($errorInfo)
                    && isset($errorInfo[0])
                    && is_string($errorInfo[0])
                    && preg_match('/^[0-9A-Z]{5}$/D', $errorInfo[0])
                ) {
                    return $errorInfo[0];
                }

                $code = (string)$current->getCode();

                if (preg_match('/^[0-9A-Z]{5}$/D', $code)) {
                    return $code;
                }
            }

            $current = $current->getPrevious();
        }

        return null;
    }
}