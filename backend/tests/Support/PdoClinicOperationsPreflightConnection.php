<?php
declare(strict_types=1);

namespace App\Test\Support;

use PDO;
use RuntimeException;
use Throwable;

final class PdoClinicOperationsPreflightConnection implements ClinicOperationsPreflightConnection
{
    private bool $readOnlyVerified = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function beginReadOnlyTransaction(): void
    {
        $this->readOnlyVerified = false;
        try {
            if ($this->pdo->exec('BEGIN TRANSACTION READ ONLY') === false) {
                throw new RuntimeException('BEGIN failed.');
            }
            $statement = $this->pdo->query('SHOW transaction_read_only');
            $readOnly = $statement === false ? null : $statement->fetchColumn();
        } catch (Throwable) {
            throw new RuntimeException('PostgreSQL read-only transaction could not be established or verified.');
        }
        if (strtolower((string)$readOnly) !== 'on') {
            throw new RuntimeException('PostgreSQL did not confirm a read-only transaction.');
        }

        try {
            if ($this->pdo->exec('SET LOCAL ROLE schema_owner') === false) {
                throw new RuntimeException('SET LOCAL ROLE failed.');
            }
        } catch (Throwable) {
            throw new RuntimeException('Preflight could not assume the approved schema inspection role.');
        }

        $this->readOnlyVerified = true;
    }

    public function fetchAll(string $query, array $parameters = []): array
    {
        if (!$this->readOnlyVerified) {
            throw new RuntimeException('Read-only transaction must be confirmed before metadata queries.');
        }
        if (!preg_match('/^\s*SELECT\b[^;]*$/is', $query)) {
            throw new RuntimeException('Read-only preflight accepts SELECT statements only.');
        }

        $statement = $this->pdo->prepare($query);
        $statement->execute($parameters);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function rollbackReadOnlyTransaction(): void
    {
        try {
            if ($this->pdo->exec('ROLLBACK') === false) {
                throw new RuntimeException('ROLLBACK failed.');
            }
        } finally {
            $this->readOnlyVerified = false;
        }
    }
}
