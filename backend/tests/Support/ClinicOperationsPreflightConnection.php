<?php
declare(strict_types=1);

namespace App\Test\Support;

interface ClinicOperationsPreflightConnection
{
    public function beginReadOnlyTransaction(): void;

    public function fetchAll(string $query, array $parameters = []): array;

    public function rollbackReadOnlyTransaction(): void;
}
