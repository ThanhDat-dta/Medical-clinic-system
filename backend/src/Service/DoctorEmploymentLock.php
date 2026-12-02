<?php
declare(strict_types=1);

namespace App\Service;

use Cake\Database\Connection;
use LogicException;

final class DoctorEmploymentLock
{
    public static function acquire(Connection $connection, int $doctorId): void
    {
        if (!$connection->inTransaction() || !$connection->getWriteDriver()->inTransaction()) {
            throw new LogicException('DOCTOR_EMPLOYMENT_TRANSACTION_REQUIRED');
        }

        $connection->execute(
            'SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))',
            ['lock_key' => 'mcs:doctor-employment:' . $doctorId]
        );
    }
}
