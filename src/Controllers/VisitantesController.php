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

final class VisitantesController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function listar(Request $request): Response
    {
        $pag = Formato::paginacion($request, 100);
        $periodo = $request->getQueryParam('desde') || $request->getQueryParam('hasta') ? Formato::periodo($request) : [null, null];
        $q = mb_substr(trim((string) $request->getQueryParam('q', '')), 0, 100);
        $provId = (int) $request->getQueryParam('provincia_id', 0);
        $paisId = (int) $request->getQueryParam('pais_id', 0);
        $edadId = (int) $request->getQueryParam('rango_edad_id', 0);

        $filas = null;
        try {
            $filas = $this->sp->call('sp_visitantes_listar', [
                0,
                $q,
                $provId,
                $paisId,
                $edadId,
                $periodo[0],
                $periodo[1],
                $pag['limite'],
                $pag['offset'],
            ]);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarVisitantes(0, $q, $provId, $paisId, $edadId, $periodo[0], $periodo[1], $pag['limite'], $pag['offset'])
                : self::listarPdo(0, $q, $provId, $paisId, $edadId, $periodo[0], $periodo[1], $pag['limite'], $pag['offset']);
        }

        return Response::ok(array_map(self::visitante(...), $filas), Formato::meta($filas, $pag));
    }

    public function ver(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $fila = null;
        try {
            $fila = $this->sp->callSingle('sp_visitantes_listar', [$id, '', 0, 0, 0, null, null, 1, 0]);
        } catch (\Throwable) {}

        if ($fila === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarVisitantes($id, '', 0, 0, 0, null, null, 1, 0)
                : self::listarPdo($id, '', 0, 0, 0, null, null, 1, 0);
            $fila = $filas[0] ?? null;
        }

        if ($fila === null) {
            throw new NotFoundException('No existe ese visitante.', 'NO_ENCONTRADO');
        }

        return Response::ok(self::visitante($fila));
    }

    /**
     * Consulta reutilizable para panel y exportación CSV.
     *
     * @return list<array<string, mixed>>
     */
    public static function listarPdo(
        int $turistaId,
        string $q,
        int $provinciaId,
        int $paisId,
        int $rangoEdadId,
        ?string $desde,
        ?string $hasta,
        int $limite,
        int $offset
    ): array {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $tNotDel = SchemaInspector::notDeleted('turistas', 't', $pdo);
        $eNotDel = SchemaInspector::notDeleted('encuestas_turisticas', 'e', $pdo);
        $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);

        $joins = "
            FROM turistas t
            LEFT JOIN encuestas_turisticas e ON e.turistas_id = t.turistas_id AND {$eNotDel}
            LEFT JOIN provincias pr          ON pr.provincia_id = e.provincias_provincia_id
            LEFT JOIN paises pa              ON pa.pais_id = e.pais_procedencia_id
            LEFT JOIN rangos_edad re         ON re.rango_edad_id = e.rango_edad_id
            LEFT JOIN duraciones_estadia d   ON d.duracion_id = e.duracion_id
            LEFT JOIN motivos_visita m       ON m.motivo_id = e.motivos_visita_motivo_id
            LEFT JOIN companias co           ON co.companias_id = e.companias_companias_id
            LEFT JOIN rrss r                 ON r.rrss_id = e.rrss_rrss_id
        ";

        $where = [$tNotDel];
        $params = [];

        if ($turistaId > 0) {
            $where[] = 't.turistas_id = :tid';
            $params['tid'] = $turistaId;
        }
        if ($provinciaId > 0) {
            $where[] = 'e.provincias_provincia_id = :prov';
            $params['prov'] = $provinciaId;
        }
        if ($paisId > 0) {
            $where[] = 'e.pais_procedencia_id = :pais';
            $params['pais'] = $paisId;
        }
        if ($rangoEdadId > 0) {
            $where[] = 'e.rango_edad_id = :edad';
            $params['edad'] = $rangoEdadId;
        }
        if ($desde !== null && $desde !== '') {
            $where[] = 't.creado_en >= :desde';
            $params['desde'] = $desde . ' 00:00:00';
        }
        if ($hasta !== null && $hasta !== '') {
            $where[] = 't.creado_en <= :hasta';
            $params['hasta'] = $hasta . ' 23:59:59';
        }
        if ($q !== '') {
            $where[] = '(COALESCE(t.nombre, \'\') LIKE :q1 OR COALESCE(t.apellido, \'\') LIKE :q2 OR COALESCE(pr.nombre, \'\') LIKE :q3 OR COALESCE(pa.nombre, \'\') LIKE :q4)';
            $like = '%' . $q . '%';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        if ($total === 0) {
            return [];
        }

        $sql = "
            SELECT t.turistas_id, t.nombre AS t_nombre, t.apellido AS t_apellido, t.nombre_completo,
                   t.creado_en, t.ultimo_acceso,
                   pr.provincia_id, pr.nombre AS provincia, pa.pais_id, pa.nombre AS pais,
                   re.etiqueta AS rango_edad, d.etiqueta AS duracion, m.nombre AS motivo,
                   co.nombre AS compania, r.nombre AS medio,
                   (SELECT COUNT(*) FROM cupones cu WHERE cu.turistas_id = t.turistas_id AND {$cuNotDel}) AS cupones_emitidos,
                   (SELECT COUNT(*) FROM cupones cu WHERE cu.turistas_id = t.turistas_id AND {$cuNotDel} AND cu.estado = 'CANJEADO') AS cupones_canjeados
            {$joins}
            WHERE {$whereSql}
            ORDER BY t.creado_en DESC, t.turistas_id DESC
            LIMIT {$limite} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        foreach ($rows as &$row) {
            $nombreArmado = trim(((string) ($row['t_nombre'] ?? '')) . ' ' . ((string) ($row['t_apellido'] ?? '')));
            $row['nombre'] = $nombreArmado !== '' ? $nombreArmado : (string) ($row['nombre_completo'] ?? '');
            $row['total'] = $total;
        }
        unset($row);

        return $rows;
    }

    public static function visitante(array $f): array
    {
        return [
            'id'                => (int) ($f['turistas_id'] ?? 0),
            'nombre'            => $f['nombre'] ?? '',
            'procedencia'       => $f['provincia'] ?? ($f['pais'] ?? 'Desconocida'),
            'provincia'         => empty($f['provincia_id']) ? null : ['id' => (int) $f['provincia_id'], 'nombre' => $f['provincia']],
            'pais'              => empty($f['pais_id']) ? null : ['id' => (int) $f['pais_id'], 'nombre' => $f['pais']],
            'rango_edad'        => $f['rango_edad'] ?? null,
            'duracion'          => $f['duracion'] ?? null,
            'motivo'            => $f['motivo'] ?? null,
            'compania'          => $f['compania'] ?? null,
            'medio'             => $f['medio'] ?? null,
            'cupones_emitidos'  => (int) ($f['cupones_emitidos'] ?? 0),
            'cupones_canjeados' => (int) ($f['cupones_canjeados'] ?? 0),
            'registrado_el'     => Formato::fecha($f['creado_en'] ?? null),
            'ultimo_acceso'     => Formato::fecha($f['ultimo_acceso'] ?? null),
        ];
    }
}
