<?php
declare(strict_types=1);

function sameIpAddress(string $first, string $second): bool
{
    $firstPacked = @inet_pton(trim($first, '[]'));
    $secondPacked = @inet_pton(trim($second, '[]'));

    return $firstPacked !== false && $secondPacked !== false && $firstPacked === $secondPacked;
}

function connectVerifiedPhase3TestDatabase(array $configuration): PDO
{
    $connection = new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5',
            $configuration['database_host'],
            $configuration['database_port'],
            $configuration['database_name']
        ),
        $configuration['database_username'],
        $configuration['database_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $identity = $connection->query(
        "SELECT current_database() AS database_name,
                (SELECT oid::text FROM pg_database WHERE datname = current_database()) AS database_oid,
                (SELECT system_identifier::text FROM pg_control_system()) AS system_identifier,
                host(inet_server_addr()) AS server_address,
                inet_server_port()::text AS server_port"
    )->fetch(PDO::FETCH_ASSOC);

    if (!is_array($identity)
        || $identity['database_name'] !== $configuration['database_name']
        || $identity['database_oid'] !== $configuration['database_oid']
        || $identity['system_identifier'] !== $configuration['database_system_identifier']
        || !sameIpAddress((string)$identity['server_address'], $configuration['database_host'])
        || (string)$identity['server_port'] !== $configuration['database_port']
    ) {
        throw new RuntimeException('Connected PostgreSQL identity differs from the approved test target.');
    }

    return $connection;
}
