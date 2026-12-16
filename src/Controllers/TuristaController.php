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
use App\Domain\Exceptions\UnauthorizedException;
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
                $hasTyc = SchemaInspector::hasColumn('turistas', 'tyc', $pdo);
                $colTyc = $hasTyc ? ', tyc' : '';
                $stmt = $pdo->prepare(
                    "SELECT turistas_id, nombre, apellido, nombre_completo, email, foto_url, creado_en, activo{$colTyc} FROM turistas WHERE turistas_id = :id AND {$tNotDel} LIMIT 1"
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
            'tyc_aceptado_el'     => Formato::fecha(isset($t['tyc']) ? (string) $t['tyc'] : null),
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

        if ($turistaId <= 0) {
            throw new UnauthorizedException('Tu sesión terminó. Ingresá de nuevo.', 'SESION_INVALIDA');
        }

        $this->sp->call('sp_turistas_eliminar', [$turistaId]);

        return Response::ok(['mensaje' => 'Borramos tu cuenta y tus datos personales.']);
    }
}
