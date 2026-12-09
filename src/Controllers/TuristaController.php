<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\NotFoundException;
use App\Support\Formato;

final class TuristaController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function perfil(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $turistaId = (int) ($user['turistas_id'] ?? 0);
        $t = null;

        try {
            $t = $this->sp->callSingle('sp_turistas_perfil', [$turistaId]);
        } catch (\Throwable) {}

        if ($t === null) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $t = $crud->perfilTurista($turistaId);
            }
        }

        if ($t === null && !(new SpCrudAdapter($this->sp))->disponible()) {
            try {
                $pdo = Database::getConnection();
                $tNotDel = SchemaInspector::notDeleted('turistas', '', $pdo);
                $stmt = $pdo->prepare(
                    "SELECT turistas_id, nombre, apellido, nombre_completo, email, foto_url, creado_en, activo FROM turistas WHERE turistas_id = :id AND {$tNotDel} LIMIT 1"
                );
                $stmt->execute(['id' => $turistaId]);
                $t = $stmt->fetch() ?: null;
            } catch (\Throwable) {}
        }

        if ($t === null) {
            throw new NotFoundException('No encontramos tu cuenta.', 'TURISTA_INEXISTENTE');
        }

        $encuestaRespondida = (bool) ($t['encuesta_respondida'] ?? false);
        $cuponesParaUsar = (int) ($t['cupones_para_usar'] ?? 0);
        $cuponesUsados = (int) ($t['cupones_usados'] ?? 0);
        $cuponesVencidos = (int) ($t['cupones_vencidos'] ?? 0);

        if (!isset($t['cupones_para_usar'])) {
            try {
                $pdo = Database::getConnection();
                $cuNotDel = SchemaInspector::notDeleted('cupones', '', $pdo);
                $enNotDel = SchemaInspector::notDeleted('encuestas_turisticas', '', $pdo);
                $ahora = date('Y-m-d H:i:s');

                $stmt = $pdo->prepare("
                    SELECT
                        SUM(CASE WHEN estado = 'EMITIDO' AND vence_en >= :ahora1 THEN 1 ELSE 0 END) AS para_usar,
                        SUM(CASE WHEN estado = 'CANJEADO' THEN 1 ELSE 0 END) AS usados,
                        SUM(CASE WHEN estado = 'VENCIDO' OR (estado = 'EMITIDO' AND vence_en < :ahora2) THEN 1 ELSE 0 END) AS vencidos
                    FROM cupones
                    WHERE turistas_id = :turista AND {$cuNotDel}
                ");
                $stmt->execute(['ahora1' => $ahora, 'ahora2' => $ahora, 'turista' => $turistaId]);
                $counts = $stmt->fetch() ?: [];
                $cuponesParaUsar = (int) ($counts['para_usar'] ?? 0);
                $cuponesUsados = (int) ($counts['usados'] ?? 0);
                $cuponesVencidos = (int) ($counts['vencidos'] ?? 0);

                $stmtEnc = $pdo->prepare("SELECT 1 FROM encuestas_turisticas WHERE turistas_id = :turista AND {$enNotDel} LIMIT 1");
                $stmtEnc->execute(['turista' => $turistaId]);
                $encuestaRespondida = (bool) $stmtEnc->fetchColumn();
            } catch (\Throwable) {}
        }

        return Response::ok([
            'id'                  => (int) $t['turistas_id'],
            'nombre'              => $t['nombre'] ?? null,
            'apellido'            => $t['apellido'] ?? null,
            'nombre_completo'     => $t['nombre_completo'] ?? trim(($t['nombre'] ?? '') . ' ' . ($t['apellido'] ?? '')),
            'email'               => $t['email'],
            'foto_url'            => $t['foto_url'] ?? null,
            'creado_el'           => Formato::fecha($t['creado_en'] ?? null),
            'encuesta_respondida' => $encuestaRespondida,
            'cupones'             => [
                'para_usar' => $cuponesParaUsar,
                'usados'    => $cuponesUsados,
                'vencidos'  => $cuponesVencidos,
            ],
        ]);
    }

    public function borrarCuenta(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $turistaId = (int) ($user['turistas_id'] ?? 0);

        try {
            $this->sp->call('sp_turistas_anonimizar', [$turistaId]);
            return Response::ok(['mensaje' => 'Borramos tu cuenta y tus datos personales.']);
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            $crud->anonimizarTurista($turistaId);
            return Response::ok(['mensaje' => 'Borramos tu cuenta y tus datos personales.']);
        }

        $pdo = Database::getConnection();
        $cuNotDel = SchemaInspector::notDeleted('cupones', '', $pdo);
        $hasBorradoTuristas = SchemaInspector::hasColumn('turistas', 'borrado', $pdo);

        $pdo->beginTransaction();
        try {
            // 1. Devolver stock de cupones sin usar (EMITIDO)
            $stmtCount = $pdo->prepare("
                SELECT promocion_id, COUNT(*) AS n
                FROM cupones
                WHERE turistas_id = :id AND estado = 'EMITIDO' AND {$cuNotDel}
                GROUP BY promocion_id
            ");
            $stmtCount->execute(['id' => $turistaId]);
            $devoluciones = $stmtCount->fetchAll() ?: [];

            $stmtStock = $pdo->prepare('
                UPDATE promociones
                SET stock_disponible = CASE WHEN stock_disponible + :n1 > stock_total THEN stock_total ELSE stock_disponible + :n2 END
                WHERE promocion_id = :pid
            ');
            foreach ($devoluciones as $dev) {
                $n = (int) $dev['n'];
                $stmtStock->execute(['n1' => $n, 'n2' => $n, 'pid' => (int) $dev['promocion_id']]);
            }

            // 2. Anular cupones emitidos
            $stmtAnular = $pdo->prepare("UPDATE cupones SET estado = 'ANULADO' WHERE turistas_id = :id AND estado = 'EMITIDO'");
            $stmtAnular->execute(['id' => $turistaId]);

            // 3. Anonimizar datos personales conservando lo estadístico
            $setBorrado = $hasBorradoTuristas ? ', borrado = 1' : '';
            $stmtAnon = $pdo->prepare("
                UPDATE turistas
                SET google_sub = :sub, email = :email, email_verified = NULL,
                    nombre_completo = NULL, foto_url = NULL, nombre = NULL, apellido = NULL,
                    activo = 0{$setBorrado}
                WHERE turistas_id = :id
            ");
            $stmtAnon->execute([
                'sub'   => 'borrado-' . $turistaId,
                'email' => 'borrado-' . $turistaId . '@invalid',
                'id'    => $turistaId,
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Response::ok(['mensaje' => 'Borramos tu cuenta y tus datos personales.']);
    }
}
