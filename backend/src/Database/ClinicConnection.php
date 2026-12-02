<?php
declare(strict_types=1);

namespace App\Database;

use Cake\Core\Retry\CommandRetry;
use Cake\Database\Connection;
use Closure;
use Throwable;

final class ClinicConnection extends Connection
{
    public function getDisconnectRetry(): CommandRetry
    {
        return new CommandRetry(
            new ClinicReconnectStrategy($this)
        );
    }

    public function afterCommit(Closure $callback): void
    {
        $driver = $this->getWriteDriver();

        if ($driver instanceof ClinicPostgresDriver) {
            $driver->assertUsable();
        }

        parent::afterCommit($callback);
    }

    public function createSavePoint(string|int $name): void
    {
        try {
            parent::createSavePoint($name);
        } catch (Throwable $failure) {
            $this->handleSavepointFailure('CREATE', $failure);
        }
    }

    public function releaseSavePoint(string|int $name): void
    {
        try {
            parent::releaseSavePoint($name);
        } catch (Throwable $failure) {
            $this->handleSavepointFailure('RELEASE', $failure);
        }
    }

    public function rollbackSavepoint(string|int $name): void
    {
        try {
            parent::rollbackSavepoint($name);
        } catch (Throwable $failure) {
            $this->handleSavepointFailure('ROLLBACK_TO', $failure);
        }
    }

    private function handleSavepointFailure(
        string $operation,
        Throwable $failure
    ): never {
        $driver = $this->getWriteDriver();

        if ($driver instanceof ClinicPostgresDriver) {
            $driver->poisonForTransactionStateFailure(
                $operation,
                $failure
            );
        }

        throw $failure;
    }
}