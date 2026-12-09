<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Http\Request;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\StoredProcedureCaller;

/**
 * Registro de actividad. Nunca hace fallar la acción principal.
 * Si la tabla `actividad` o el SP no existen en la BD, persiste en LocalStore (`storage/logs/actividad.jsonl`).
 */
final class Actividad
{
    public static function registrar(
        Request $request,
        string $accion,
        string $descripcion,
        ?int $comercioId,
        string $entidad,
        int|string|null $entidadId
    ): void {
        $user = $request->getAttribute('user') ?? [];
        $usuarioId = (int) ($user['usuario_id'] ?? 0);
        $turistaId = (int) ($user['turistas_id'] ?? 0);
        $comId = (int) $comercioId;
        $entId = (int) $entidadId;
        $desc = mb_substr($descripcion, 0, 255);
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        try {
            (new StoredProcedureCaller())->call('sp_actividad_registrar', [
                $accion,
                $desc,
                $usuarioId,
                $turistaId,
                $comId,
                $entidad,
                $entId,
                $ip,
            ]);
            return;
        } catch (\Throwable) {}

        try {
            $pdo = Database::getConnection();
            if (SchemaInspector::hasTable('actividad', $pdo)) {
                $stmt = $pdo->prepare('
                    INSERT INTO actividad (accion, descripcion, usuario_id, turistas_id, comercio_id, entidad, entidad_id, ip)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ');
                $stmt->execute([
                    $accion,
                    $desc,
                    $usuarioId ?: null,
                    $turistaId ?: null,
                    $comId ?: null,
                    $entidad,
                    $entId ?: null,
                    $ip,
                ]);
                return;
            }
        } catch (\Throwable) {}

        // Fallback en disco sin tocar la base de datos
        try {
            $comercioNombre = null;
            if ($comId > 0) {
                try {
                    if (SchemaInspector::hasProcedure('sp_comercios_obtener')) {
                        $c = (new StoredProcedureCaller())->callSingle('sp_comercios_obtener', [$comId]);
                        $comercioNombre = is_string($c['nombre'] ?? null) ? $c['nombre'] : null;
                    } else {
                        $stmtC = Database::getConnection()->prepare('SELECT nombre FROM comercios WHERE comercio_id = ? LIMIT 1');
                        $stmtC->execute([$comId]);
                        $n = $stmtC->fetchColumn();
                        $comercioNombre = is_string($n) ? $n : null;
                    }
                } catch (\Throwable) {}
            }

            LocalStore::registrarActividad([
                'accion'          => $accion,
                'descripcion'     => $desc,
                'usuario_id'      => $usuarioId ?: null,
                'usuario_nombre'  => $user['nombre'] ?? ($user['nombreu'] ?? null),
                'usuario_rol'     => $user['rol'] ?? null,
                'turistas_id'     => $turistaId ?: null,
                'comercio_id'     => $comId ?: null,
                'comercio_nombre' => $comercioNombre,
                'entidad'         => $entidad,
                'entidad_id'      => $entId ?: null,
                'ip'              => $ip,
            ]);
        } catch (\Throwable $e) {
            error_log('[Actividad] ' . $e->getMessage());
        }
    }
}
