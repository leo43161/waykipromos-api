<?php

declare(strict_types=1);

namespace App\Database;

use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\ValidationException;
use PDO;
use PDOException;
use Throwable;

class StoredProcedureCaller
{
    public function __construct(
        private ?PDO $pdo = null
    ) {}

    protected function getPdo(): PDO
    {
        return $this->pdo ?? Database::getConnection();
    }

    /**
     * Calls a stored procedure with positional parameters and returns associative rows.
     *
     * @param string $spName
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     * @throws Throwable
     */
    public function call(string $spName, array $params = []): array
    {
        $pdo = $this->getPdo();
        if (!SchemaInspector::hasProcedure($spName, $pdo)) {
            throw new \RuntimeException("Stored procedure {$spName} not available.");
        }
        $placeholders = count($params) > 0 ? implode(', ', array_fill(0, count($params), '?')) : '';
        $query = "CALL {$spName}({$placeholders})";

        try {
            $stmt = $pdo->prepare($query);
            $stmt->execute($params);

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows ?: [];
        } catch (PDOException $e) {
            $this->handleSqlException($e);
        }
    }

    /**
     * Calls a stored procedure with one or more OUT parameters and returns an
     * associative map [paramName => value] (e.g. ['p_id_generado' => 42]).
     *
     * @param string $spName
     * @param list<mixed> $inParams
     * @param list<string> $outVars
     * @return array<string, int|string|null>
     * @throws Throwable
     */
    public function callWithOuts(string $spName, array $inParams = [], array $outVars = ['p_id_generado']): array
    {
        $pdo = $this->getPdo();
        if (!SchemaInspector::hasProcedure($spName, $pdo)) {
            throw new \RuntimeException("Stored procedure {$spName} not available.");
        }

        $cleanNames = [];
        $sessionVars = [];
        $selectParts = [];
        foreach ($outVars as $rawVar) {
            $name = ltrim($rawVar, '@');
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
                throw new \InvalidArgumentException("Invalid OUT parameter name: {$rawVar}");
            }
            $cleanNames[] = $name;
            $sessionVars[] = '@' . $name;
            $selectParts[] = "@{$name} AS `{$name}`";
        }

        $placeholders = array_merge(
            array_fill(0, count($inParams), '?'),
            $sessionVars
        );
        $callQuery = "CALL {$spName}(" . implode(', ', $placeholders) . ')';

        try {
            $stmt = $pdo->prepare($callQuery);
            $stmt->execute($inParams);

            $firstRow = null;
            try {
                if ($stmt->columnCount() > 0) {
                    $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (is_array($fetched)) {
                        $firstRow = $fetched;
                    }
                }
                while ($stmt->nextRowset()) {
                    // Drenar result sets adicionales del SP antes de consultar variables OUT
                }
            } catch (PDOException) {
                // Algunos drivers/SPs sin result set lanzan HY000 en nextRowset()
            }
            $stmt->closeCursor();

            if ($selectParts === []) {
                return [];
            }

            $selectStmt = $pdo->query('SELECT ' . implode(', ', $selectParts));
            $result = $selectStmt ? $selectStmt->fetch(PDO::FETCH_ASSOC) : false;
            if ($selectStmt) {
                $selectStmt->closeCursor();
            }

            $out = [];
            foreach ($cleanNames as $name) {
                $val = is_array($result) && array_key_exists($name, $result) ? $result[$name] : null;
                if ($val === null && is_array($firstRow)) {
                    $val = $firstRow[$name]
                        ?? ($name === 'p_id_generado' ? ($firstRow['id_generado'] ?? $firstRow['id'] ?? null) : null);
                }
                $out[$name] = $val;
            }

            return $out;
        } catch (PDOException $e) {
            $this->handleSqlException($e);
        }
    }

    /**
     * Calls a stored procedure that has an OUT parameter for generated ID (e.g. OUT p_id_generado).
     *
     * @param string $spName
     * @param list<mixed> $inParams
     * @param string $outVar
     * @return int|string|null
     * @throws Throwable
     */
    public function callWithOut(string $spName, array $inParams = [], string $outVar = '@p_id_generado'): int|string|null
    {
        $name = ltrim($outVar, '@');
        $outs = $this->callWithOuts($spName, $inParams, [$name]);

        return $outs[$name] ?? null;
    }

    /**
     * Calls a stored procedure and returns the first row or null if empty.
     *
     * @param string $spName
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function callSingle(string $spName, array $params = []): ?array
    {
        $rows = $this->call($spName, $params);
        return $rows[0] ?? null;
    }

    /**
     * Translates database constraint violations into clean Domain Exceptions.
     */
    private function handleSqlException(PDOException $e): never
    {
        $code = (int) ($e->errorInfo[1] ?? $e->getCode());
        $message = $e->getMessage();

        error_log('[SQL Error] ' . $message);

        // 1062 = Duplicate entry (Unique key violation)
        if ($code === 1062) {
            throw new ConflictException(
                'El registro o código ya existe y genera duplicidad en el sistema.',
                'REGISTRO_DUPLICADO',
                null,
                $e
            );
        }

        // 1452 = Cannot add or update a child row (Foreign key fails)
        if ($code === 1452) {
            throw new ValidationException(
                'La entidad referenciada no existe o es inválida.',
                null,
                'CLAVE_FORANEA_INVALIDA',
                $e
            );
        }

        throw $e;
    }
}
