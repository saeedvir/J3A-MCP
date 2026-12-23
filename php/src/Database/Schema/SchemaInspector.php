<?php

declare(strict_types=1);

namespace Assistant\Database\Schema;

use Assistant\Database\DatabaseManager;
use Assistant\Database\Drivers\DatabaseDriverInterface;
use PDO;

/**
 * Thin driver-facing schema access. All metadata comes from the configured
 * connection's own grants, so agents can only see what the account can see.
 */
final class SchemaInspector
{
    public function __construct(private readonly DatabaseManager $manager)
    {
    }

    /** @return list<array<string, mixed>> */
    public function databases(string $connection): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->listDatabases($this->pdo($connection));
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function tables(string $connection, ?string $database, int $page, int $limit): array
    {
        $driver = $this->manager->driverFor($connection);
        $rows = $driver->listTables($this->pdo($connection), $database);
        return $this->paginate($rows, $page, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function views(string $connection, ?string $database): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->listViews($this->pdo($connection), $database);
    }

    /** @return list<array<string, mixed>> */
    public function columns(string $connection, ?string $database, string $table): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->describeTable($this->pdo($connection), $database, $table);
    }

    /** @return list<array<string, mixed>> */
    public function indexes(string $connection, ?string $database, string $table): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->indexes($this->pdo($connection), $database, $table);
    }

    /** @return list<array<string, mixed>> */
    public function foreignKeys(string $connection, ?string $database, string $table): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->foreignKeys($this->pdo($connection), $database, $table);
    }

    /** @return list<array<string, mixed>> */
    public function constraints(string $connection, ?string $database, string $table): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->constraints($this->pdo($connection), $database, $table);
    }

    /** @return array<string, mixed> */
    public function tableStatus(string $connection, ?string $database, string $table): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->tableStatus($this->pdo($connection), $database, $table);
    }

    /** @return array<string, mixed> */
    public function relationships(string $connection, ?string $database, string $table): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->tableRelationships($this->pdo($connection), $database, $table);
    }

    /** @return array<string, mixed> */
    public function serverInfo(string $connection, ?string $database): array
    {
        $driver = $this->manager->driverFor($connection);
        return $driver->serverInfo($this->pdo($connection), $database);
    }

    private function pdo(string $connection): PDO
    {
        return $this->manager->pdo($connection);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function paginate(array $rows, int $page, int $limit): array
    {
        $total = count($rows);
        $start = max(0, ($page - 1) * $limit);
        return [
            'items' => array_values(array_slice($rows, $start, $limit)),
            'total' => $total,
        ];
    }
}
