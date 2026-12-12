<?php
declare(strict_types=1);

namespace Fms;

use PDO;

final class Schema
{
    public static function ensureMaterialCatalog(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $definition = $driver === 'sqlite'
            ? 'Name TEXT PRIMARY KEY COLLATE NOCASE, Unit TEXT NOT NULL'
            : 'Name VARCHAR(100) NOT NULL PRIMARY KEY, Unit VARCHAR(30) NOT NULL';
        $engine = $driver === 'sqlite' ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS MaterialCatalog (' . $definition . ')' . $engine
        );

        $rows = $pdo->query(
            "SELECT MIN(TRIM(Name)) AS Name, MAX(TRIM(Unit)) AS Unit
             FROM RawMaterial
             WHERE TRIM(Name) <> ''
             GROUP BY LOWER(TRIM(Name))"
        )->fetchAll(PDO::FETCH_ASSOC);
        $insert = $pdo->prepare(
            'INSERT INTO MaterialCatalog (Name, Unit)
             SELECT ?, ?
             WHERE NOT EXISTS (
                 SELECT 1 FROM MaterialCatalog WHERE LOWER(TRIM(Name)) = LOWER(TRIM(?))
             )'
        );
        foreach ($rows as $row) {
            $insert->execute([$row['Name'], $row['Unit'], $row['Name']]);
        }
    }

    public static function ensureProductUnitPrice(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $columns = $pdo->query('PRAGMA table_info(Products)')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($columns as $column) {
                if (strtolower((string) $column['name']) === 'unitprice') {
                    return;
                }
            }
            $pdo->exec('ALTER TABLE Products ADD COLUMN UnitPrice REAL NULL');
            return;
        }

        $column = $pdo->query("SHOW COLUMNS FROM Products LIKE 'UnitPrice'")->fetch(PDO::FETCH_ASSOC);
        if ($column === false) {
            $pdo->exec('ALTER TABLE Products ADD COLUMN UnitPrice DECIMAL(18,2) NULL');
        }
    }

    public static function ensureSalesPaymentReconciliation(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $columns = $pdo->query('PRAGMA table_info(Sales)')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($columns as $column) {
                if (strtolower((string) $column['name']) === 'paymentreconciliationrequired') {
                    return;
                }
            }
            $pdo->exec('ALTER TABLE Sales ADD COLUMN PaymentReconciliationRequired INTEGER NOT NULL DEFAULT 0');
        } else {
            $column = $pdo->query("SHOW COLUMNS FROM Sales LIKE 'PaymentReconciliationRequired'")->fetch(PDO::FETCH_ASSOC);
            if ($column !== false) {
                return;
            }
            $pdo->exec('ALTER TABLE Sales ADD COLUMN PaymentReconciliationRequired TINYINT(1) NOT NULL DEFAULT 0');
        }

        $pdo->exec(
            "DELETE FROM SalesPayment
             WHERE SaleID IN (SELECT SaleID FROM Sales WHERE PaymentStatus = 'Pending')"
        );
        $pdo->exec(
            "UPDATE Sales SET PaymentReconciliationRequired = 1 WHERE PaymentStatus = 'Partial'"
        );
    }

    public static function apply(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $file = $driver === 'sqlite'
            ? dirname(__DIR__) . '/database/schema.sqlite.sql'
            : dirname(__DIR__) . '/database/schema.mysql.sql';
        if (!is_file($file)) {
            throw new \RuntimeException('Schema file not found: ' . $file);
        }
        if ($driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        foreach (self::statements((string) file_get_contents($file)) as $statement) {
            $pdo->exec($statement);
        }
        self::ensureProductUnitPrice($pdo);
        self::ensureSalesPaymentReconciliation($pdo);
    }

    /** @return list<string> */
    public static function statements(string $sql): array
    {
        $sql = preg_replace('/--.*$/m', '', $sql) ?? $sql;
        $parts = explode(';', $sql);
        $statements = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $statements[] = $part;
            }
        }
        return $statements;
    }
}
