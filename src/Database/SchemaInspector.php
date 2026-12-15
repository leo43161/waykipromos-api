<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Inspecciona tablas y columnas reales de la base conectada (MySQL/MariaDB y SQLite en tests)
 * sin modificar el esquema. Permite que la API funcione con o sin los ALTER TABLE / tablas nuevas.
 */
final class SchemaInspector
{
    /** @var array<int, array<string, array<string, array{nullable: bool}>>> */
    private static array $cache = [];

    /** @var array<int, array<string, true>> */
    private static array $routinesCache = [];

    /** @var array<int, array<string, array<string, true>>> */
    private static array $routineParamsCache = [];

    public static function hasTable(string $table, ?PDO $pdo = null): bool
    {
        $schema = self::load($pdo ?? Database::getConnection());
        return isset($schema[strtolower($table)]);
    }

    public static function hasProcedure(string $name, ?PDO $pdo = null): bool
    {
        $conn = $pdo ?? Database::getConnection();
        if (self::isSqlite($conn)) {
            return false;
        }
        $routines = self::loadRoutines($conn);
        return isset($routines[strtolower($name)]);
    }

    /**
     * Indica si un Stored Procedure en MySQL/MariaDB declara un parámetro por nombre.
     * Si no hay conexión disponible o no se pueden leer parámetros (ej. SQLite / mocks),
     * devuelve `$defaultWhenUnavailable`.
     */
    public static function procedureHasParameter(
        string $procedure,
        string $parameter,
        bool $defaultWhenUnavailable = false,
        ?PDO $pdo = null
    ): bool {
        try {
            $conn = $pdo ?? Database::getConnection();
            if (self::isSqlite($conn)) {
                return $defaultWhenUnavailable;
            }
            $all = self::loadRoutineParameters($conn);
            $procKey = strtolower($procedure);
            if (!isset($all[$procKey])) {
                return $defaultWhenUnavailable;
            }
            return isset($all[$procKey][strtolower($parameter)]);
        } catch (\Throwable) {
            return $defaultWhenUnavailable;
        }
    }

    public static function hasColumn(string $table, string $column, ?PDO $pdo = null): bool
    {
        $schema = self::load($pdo ?? Database::getConnection());
        return isset($schema[strtolower($table)][strtolower($column)]);
    }

    public static function isNullable(string $table, string $column, ?PDO $pdo = null): bool
    {
        $schema = self::load($pdo ?? Database::getConnection());
        return $schema[strtolower($table)][strtolower($column)]['nullable'] ?? false;
    }

    /**
     * Devuelve la condición SQL de borrado lógico solo si la columna `borrado` existe en la tabla.
     */
    public static function notDeleted(string $table, string $alias = '', ?PDO $pdo = null): string
    {
        if (!self::hasColumn($table, 'borrado', $pdo)) {
            return '1 = 1';
        }
        $prefix = $alias !== '' ? $alias . '.' : '';
        return "{$prefix}borrado = 0";
    }

    public static function isSqlite(?PDO $pdo = null): bool
    {
        $conn = $pdo ?? Database::getConnection();
        return $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public static function reset(): void
    {
        self::$cache = [];
        self::$routinesCache = [];
        self::$routineParamsCache = [];
    }

    /**
     * @return array<string, array<string, true>>
     */
    private static function loadRoutineParameters(PDO $pdo): array
    {
        $key = spl_object_id($pdo);
        if (isset(self::$routineParamsCache[$key])) {
            return self::$routineParamsCache[$key];
        }

        $params = [];
        try {
            $stmt = $pdo->query(
                'SELECT SPECIFIC_NAME, PARAMETER_NAME FROM information_schema.PARAMETERS WHERE SPECIFIC_SCHEMA = DATABASE() AND PARAMETER_NAME IS NOT NULL'
            );
            if ($stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $proc = strtolower((string) ($row['SPECIFIC_NAME'] ?? ''));
                    $param = strtolower((string) ($row['PARAMETER_NAME'] ?? ''));
                    if ($proc !== '' && $param !== '') {
                        $params[$proc][$param] = true;
                    }
                }
            }
        } catch (\Throwable) {
            $params = [];
        }

        return self::$routineParamsCache[$key] = $params;
    }

    /**
     * @return array<string, true>
     */
    private static function loadRoutines(PDO $pdo): array
    {
        $key = spl_object_id($pdo);
        if (isset(self::$routinesCache[$key])) {
            return self::$routinesCache[$key];
        }

        $routines = [];
        try {
            $stmt = $pdo->query(
                'SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()'
            );
            if ($stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
                    $routines[strtolower((string) $name)] = true;
                }
            }
        } catch (\Throwable) {
            $routines = [];
        }

        return self::$routinesCache[$key] = $routines;
    }

    /**
     * @return array<string, array<string, array{nullable: bool}>>
     */
    private static function load(PDO $pdo): array
    {
        $key = spl_object_id($pdo);
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $tables = [];
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'");
                $names = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
                foreach ($names as $name) {
                    $t = strtolower((string) $name);
                    $tables[$t] = [];
                    $cols = $pdo->query('PRAGMA table_info("' . str_replace('"', '""', (string) $name) . '")');
                    if ($cols) {
                        foreach ($cols->fetchAll(PDO::FETCH_ASSOC) as $col) {
                            $tables[$t][strtolower((string) $col['name'])] = [
                                'nullable' => ((int) ($col['notnull'] ?? 0)) === 0,
                            ];
                        }
                    }
                }
            } else {
                $stmt = $pdo->query(
                    'SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
                );
                if ($stmt) {
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $t = strtolower((string) ($row['TABLE_NAME'] ?? ''));
                        $c = strtolower((string) ($row['COLUMN_NAME'] ?? ''));
                        if ($t !== '' && $c !== '') {
                            $tables[$t][$c] = [
                                'nullable' => strtoupper((string) ($row['IS_NULLABLE'] ?? 'NO')) === 'YES',
                            ];
                        }
                    }
                }
            }
        } catch (\Throwable) {
            $tables = [];
        }

        return self::$cache[$key] = $tables;
    }
}
