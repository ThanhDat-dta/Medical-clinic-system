<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use Cake\ORM\Table;
use RuntimeException;

final class TransactionalAuditWriter
{
    public function __construct(private Table $table, private Connection $connection)
    {
        $this->assertConnection($connection);
    }

    public function assertConnection(Connection $connection): void
    {
        if ($connection !== $this->connection || $this->table->getConnection() !== $connection) {
            throw new RuntimeException('AUDIT_CONNECTION_MISMATCH');
        }
    }

    public function assertActive(Connection $connection): void
    {
        $this->assertConnection($connection);
        if (!$connection->getWriteDriver()->inTransaction()) {
            throw new RuntimeException('AUDIT_TRANSACTION_REQUIRED');
        }
    }

    public function log(
        Connection $connection,
        int $userId,
        string $action,
        string $entityType,
        int $entityId,
        array $metadata,
        ?string $ipAddress
    ): void {
        $this->assertActive($connection);
        $entity = $this->table->newEntity([
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => $metadata,
            'ip_address' => $ipAddress,
        ]);
        $this->assertActive($connection);
        $this->table->saveOrFail($entity, ['atomic' => false]);
        $this->assertActive($connection);
    }
}
