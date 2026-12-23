<?php

declare(strict_types=1);

namespace Assistant\Database\Drivers;

use PDO;

/**
 * Database driver adapter. A driver knows how to build a DSN, open a PDO connection,
 * detect the engine, and answer engine-specific metadata queries. Additional drivers can
 * be added without touching the executor, inspector or tools.
 */
interface DatabaseDriverInterface
{
    /** Config driver key, e.g. "mysql", "maria", "sqlite". */
    public function driverName(): string;

    /** PDO driver name, e.g. "mysql", "sqlite". */
    public function pdoDriver(): string;

    public function defaultPort(): int;

    /**
     * Build a PDO DSN from a normalized connection config.
     *
     * @param array<string, mixed> $conn
     */
    public function buildDsn(array $conn): string;

    /**
     * @param array<string, mixed> $conn
     * @return array<int|string, mixed> PDO constructor attributes.
     */
    public function pdoAttributes(array $conn): array;

    /**
     * @return array{engine: string, version: string, detected: bool, note?: string}
     */
    public function engineInfo(PDO $pdo): array;

    /** @return list<array{name: string}> */
    public function listDatabases(PDO $pdo): array;

    /**
     * @return list<array<string, mixed>> table rows (table_name, engine, type, ...).
     */
    public function listTables(PDO $pdo, ?string $database): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listViews(PDO $pdo, ?string $database): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function describeTable(PDO $pdo, ?string $database, string $table): array;

    /**
     * @return array<string, mixed>
     */
    public function tableStatus(PDO $pdo, ?string $database, string $table): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function foreignKeys(PDO $pdo, ?string $database, string $table): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function tableRelationships(PDO $pdo, ?string $database, string $table): array;

    /**
     * @return list<array<string, mixed>> index rows (index_name, columns, unique, ...).
     */
    public function indexes(PDO $pdo, ?string $database, string $table): array;

    /**
     * @return list<array<string, mixed>> constraint rows (type, name, columns, ...).
     */
    public function constraints(PDO $pdo, ?string $database, string $table): array;

    /**
     * Quote a validated identifier for this driver.
     */
    public function quoteIdentifier(string $identifier): string;

    /**
     * Validate a column definition DDL fragment (used by create/alter table).
     */
    public function validateColumnType(string $type): void;

    /**
     * CREATE TABLE statement when the engine provides one; null otherwise.
     */
    public function createStatement(PDO $pdo, ?string $database, string $table): ?string;

    /**
     * @return array<string, mixed> connection-level capability info.
     */
    public function serverInfo(PDO $pdo, ?string $database): array;
}
