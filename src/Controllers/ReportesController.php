<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\PromocionQuery;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ForbiddenException;
use App\Domain\Exceptions\NotFoundException;
use App\Support\Acceso;
use App\Support\Formato;
use App\Support\LocalStore;

final class ReportesController
{
    private const TOPE_CSV = 20000;

    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function resumen(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $hoy = date('Y-m-d');

        if (($user['rol'] ?? '') === 'empleado') {
            $comercio = Acceso::comercio($user);
            $usuarioId = (int) ($user['usuario_id'] ?? 0);
            $canjes = $this->obtenerCanjes($comercio, $usuarioId, 0, $hoy, $hoy, 5, 0);
            return Response::ok([
                'rol'            => 'empleado',
                'canjes_hoy'     => (int) ($canjes[0]['total'] ?? count($canjes)),
                'ultimos_canjes' => array_map(CanjesController::canje(...), $canjes),
            ]);
        }

        $comercio = Acceso::comercio($user, $request->getQueryParam('comercio_id'));
        [$desde, $hasta] = Formato::periodo($request);
        $filasReporte = $this->obtenerReportes($desde, $hasta, $comercio, 0, 0);
        $r = self::agrupar($filasReporte, $desde, $hasta);
        $actividad = $this->obtenerActividad($comercio, 0, '', null, null, 6, 0);

        return Response::ok([
            'rol'             => $user['rol'] ?? 'encargado',
            'periodo'         => $r['periodo'],
            'totales'         => $r['totales'],
            'serie'           => $r['serie'],
            'promociones_top' => array_slice($r['grupos']['promocion'] ?? [], 0, 5),
            'categorias'      => $r['grupos']['categoria'] ?? [],
            'actividad'       => array_map(self::actividadItem(...), $actividad),
        ]);
    }

    public function reportes(Request $request): Response
    {
        [$desde, $hasta] = Formato::periodo($request);
        $filas = $this->obtenerReportes(
            $desde,
            $hasta,
            (int) $request->getQueryParam('comercio_id', 0) ?: null,
            (int) $request->getQueryParam('categoria_id', 0),
            (int) $request->getQueryParam('localidad_id', 0)
        );
        return Response::ok(self::agrupar($filas, $desde, $hasta));
    }

    public function actividad(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $pag = Formato::paginacion($request, 100);
        $periodo = $request->getQueryParam('desde') || $request->getQueryParam('hasta') ? Formato::periodo($request) : [null, null];

        $filas = $this->obtenerActividad(
            Acceso::comercio($user, $request->getQueryParam('comercio_id')),
            (int) $request->getQueryParam('usuario_id', 0),
            (string) $request->getQueryParam('accion', ''),
            $periodo[0],
            $periodo[1],
            $pag['limite'],
            $pag['offset']
        );

        return Response::ok(array_map(self::actividadItem(...), $filas), Formato::meta($filas, $pag));
    }

    public function exportar(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $recurso = (string) ($params['recurso'] ?? '');

        if (in_array($recurso, ['reportes', 'visitantes', 'comercios'], true)) {
            Acceso::exigirEnte($user);
        }

        if (in_array($recurso, ['promociones', 'actividad'], true) && ($user['rol'] ?? '') === 'empleado') {
            throw new ForbiddenException('Tu usuario no puede exportar esto.', 'ROL_NO_AUTORIZADO');
        }

        $comercio = in_array($recurso, ['reportes', 'visitantes', 'comercios'], true)
            ? ((int) $request->getQueryParam('comercio_id', 0) ?: null)
            : Acceso::comercio($user, $request->getQueryParam('comercio_id'));

        [$desde, $hasta] = Formato::periodo($request);
        $q = mb_substr(trim((string) $request->getQueryParam('q', '')), 0, 100);

        [$filas, $columnas] = match ($recurso) {
            'canjes' => [
                $this->obtenerCanjes($comercio, ($user['rol'] ?? '') === 'empleado' ? (int) ($user['usuario_id'] ?? 0) : 0, 0, $desde, $hasta, self::TOPE_CSV, 0),
                ['canjeado_en' => 'Fecha', 'codigo' => 'Código', 'titulo' => 'Promoción', 'descuento_visual' => 'Beneficio',
                 'comercio_nombre' => 'Comercio', 'turista_nombre' => 'Visitante', 'usuario_nombre' => 'Canjeó', 'observaciones' => 'Observaciones'],
            ],
            'promociones' => [
                $this->obtenerPromociones($comercio, strtoupper((string) $request->getQueryParam('estado', '')), $q),
                ['titulo' => 'Promoción', 'comercio_nombre' => 'Comercio', 'localidad_nombre' => 'Localidad', 'categoria_nombre' => 'Categoría',
                 'descuento_visual' => 'Beneficio', 'estado' => 'Estado', 'fecha_inicio' => 'Desde', 'fecha_fin' => 'Hasta',
                 'stock_total' => 'Cupos', 'emitidos' => 'Entregados', 'canjeados' => 'Canjeados'],
            ],
            'actividad' => [
                $this->obtenerActividad($comercio, 0, '', $desde, $hasta, self::TOPE_CSV, 0),
                ['ocurrido_en' => 'Fecha', 'accion' => 'Acción', 'descripcion' => 'Detalle', 'usuario_nombre' => 'Usuario', 'comercio_nombre' => 'Comercio'],
            ],
            'visitantes' => [
                $this->obtenerVisitantes($q, $desde, $hasta),
                ['creado_en' => 'Registro', 'nombre' => 'Visitante', 'provincia' => 'Provincia', 'pais' => 'País', 'rango_edad' => 'Edad',
                 'duracion' => 'Estadía', 'motivo' => 'Motivo', 'compania' => 'Viaja', 'medio' => 'Nos conoció por',
                 'cupones_emitidos' => 'Cupones', 'cupones_canjeados' => 'Canjeados'],
            ],
            'comercios' => [
                $this->obtenerComercios($q),
                ['nombre' => 'Comercio', 'cuit' => 'CUIT', 'categoria_nombre' => 'Categoría', 'localidad_nombre' => 'Localidad', 'direccion' => 'Dirección',
                 'telefono_contacto' => 'Teléfono', 'email_contacto' => 'Email', 'estado_autorizacion' => 'Estado',
                 'promociones_publicadas' => 'Promociones publicadas', 'cupones_emitidos' => 'Cupones', 'cupones_canjeados' => 'Canjeados'],
            ],
            'reportes' => [
                $this->obtenerReportes($desde, $hasta, $comercio, (int) $request->getQueryParam('categoria_id', 0), (int) $request->getQueryParam('localidad_id', 0)),
                ['grupo' => 'Grupo', 'etiqueta' => 'Indicador', 'cantidad' => 'Cantidad', 'canjeados' => 'Canjeados'],
            ],
            default => throw new NotFoundException('No se puede exportar eso.', 'RECURSO_INEXISTENTE'),
        };

        $csv = fopen('php://temp', 'r+');
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, array_values($columnas), ';', '"', '');
        foreach ($filas as $fila) {
            fputcsv($csv, array_map(static fn (string $k): string => self::celda($fila[$k] ?? ''), array_keys($columnas)), ';', '"', '');
        }
        rewind($csv);

        return new Response(200, (string) stream_get_contents($csv), [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="wayki-%s-%s.csv"', $recurso, date('Y-m-d')),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function obtenerCanjes(?int $comercio, int $usuarioId, int $promocionId, string $desde, string $hasta, int $limite, int $offset): array
    {
        try {
            return $this->sp->call('sp_canjes_listar', [$comercio, $usuarioId, $promocionId, $desde, $hasta, $limite, $offset]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            return $crud->disponible()
                ? $crud->listarCanjes($comercio, $usuarioId, $promocionId, $desde, $hasta, $limite, $offset)
                : CanjesController::listarPdo($comercio, $usuarioId, $promocionId, $desde, $hasta, $limite, $offset);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function obtenerPromociones(?int $comercio, string $estado, string $q): array
    {
        try {
            return $this->sp->call('sp_promociones_gestion', [0, $comercio, $estado, 0, $q, self::TOPE_CSV, 0]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            return $crud->disponible()
                ? $crud->listarPromocionesPanel(0, $comercio, $estado, 0, $q, self::TOPE_CSV, 0)
                : PromocionesPanelController::listarPdo(0, $comercio, $estado, 0, $q, self::TOPE_CSV, 0);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function obtenerVisitantes(string $q, string $desde, string $hasta): array
    {
        try {
            return $this->sp->call('sp_visitantes_listar', [0, $q, 0, 0, 0, $desde, $hasta, self::TOPE_CSV, 0]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            return $crud->disponible()
                ? $crud->listarVisitantes(0, $q, 0, 0, 0, $desde, $hasta, self::TOPE_CSV, 0)
                : VisitantesController::listarPdo(0, $q, 0, 0, 0, $desde, $hasta, self::TOPE_CSV, 0);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function obtenerComercios(string $q): array
    {
        try {
            return $this->sp->call('sp_comercios_listar', [0, $q, '', 0, 0, self::TOPE_CSV, 0]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            return $crud->disponible()
                ? $crud->listarComercios(0, $q, '', 0, 0, self::TOPE_CSV, 0)
                : ComerciosController::listarPdo(0, $q, '', 0, 0, self::TOPE_CSV, 0);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function obtenerActividad(?int $comercio, int $usuarioId, string $accion, ?string $desde, ?string $hasta, int $limite, int $offset): array
    {
        try {
            return $this->sp->call('sp_actividad_listar', [$comercio, $usuarioId, $accion, $desde, $hasta, $limite, $offset]);
        } catch (\Throwable) {}

        try {
            $pdo = Database::getConnection();
            if (SchemaInspector::hasTable('actividad', $pdo)) {
                $hasNombre = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
                $colNombre = $hasNombre ? 'COALESCE(u.nombre, u.nombreu)' : 'u.nombreu';
                $urNotDel = SchemaInspector::notDeleted('usuario_roles', 'ur', $pdo);
                $where = ['1 = 1'];
                $params = [];
                if ($comercio !== null && $comercio > 0) {
                    $where[] = 'a.comercio_id = :cid';
                    $params['cid'] = $comercio;
                }
                if ($usuarioId > 0) {
                    $where[] = 'a.usuario_id = :uid';
                    $params['uid'] = $usuarioId;
                }
                if ($accion !== '') {
                    $where[] = 'a.accion = :acc';
                    $params['acc'] = $accion;
                }
                if ($desde !== null && $desde !== '') {
                    $where[] = 'a.ocurrido_en >= :desde';
                    $params['desde'] = $desde . ' 00:00:00';
                }
                if ($hasta !== null && $hasta !== '') {
                    $where[] = 'a.ocurrido_en <= :hasta';
                    $params['hasta'] = $hasta . ' 23:59:59';
                }
                $whereSql = implode(' AND ', $where);

                $countStmt = $pdo->prepare("SELECT COUNT(*) FROM actividad a WHERE {$whereSql}");
                $countStmt->execute($params);
                $total = (int) $countStmt->fetchColumn();
                if ($total === 0) {
                    return [];
                }

                $stmt = $pdo->prepare("
                    SELECT a.actividad_id, a.ocurrido_en, a.accion, a.descripcion, a.entidad, a.entidad_id,
                           a.usuario_id, {$colNombre} AS usuario_nombre,
                           (SELECT r.nombre FROM usuario_roles ur JOIN roles r ON r.rol_id = ur.rol_id
                            WHERE ur.usuario_id = a.usuario_id AND {$urNotDel} ORDER BY r.rol_id LIMIT 1) AS usuario_rol,
                           a.turistas_id, a.comercio_id, c.nombre AS comercio_nombre
                    FROM actividad a
                    LEFT JOIN usuarios u  ON u.usuario_id = a.usuario_id
                    LEFT JOIN comercios c ON c.comercio_id = a.comercio_id
                    WHERE {$whereSql}
                    ORDER BY a.ocurrido_en DESC, a.actividad_id DESC
                    LIMIT {$limite} OFFSET {$offset}
                ");
                $stmt->execute($params);
                $rows = $stmt->fetchAll() ?: [];
                foreach ($rows as &$r) {
                    $r['total'] = $total;
                }
                unset($r);
                return $rows;
            }
        } catch (\Throwable) {}

        return LocalStore::listarActividad($comercio, $usuarioId, $accion, $desde, $hasta, $limite, $offset);
    }

    /**
     * Reemplazo PDO equivalente a `sp_reportes` cuando el SP no existe en la BD.
     *
     * @return list<array<string, mixed>>
     */
    private function obtenerReportes(string $desde, string $hasta, ?int $comercioId, int $categoriaId, int $localidadId): array
    {
        try {
            return $this->sp->call('sp_reportes', [$desde, $hasta, $comercioId, $categoriaId, $localidadId]);
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            return $crud->reportes($desde, $hasta, $comercioId, $categoriaId, $localidadId);
        }

        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);
        $caNotDel = SchemaInspector::notDeleted('canjes', 'ca', $pdo);
        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $cNotDel = SchemaInspector::notDeleted('comercios', 'c', $pdo);
        $eNotDel = SchemaInspector::notDeleted('encuestas_turisticas', 'e', $pdo);

        $desdeTs = $desde . ' 00:00:00';
        $hastaTs = $hasta . ' 23:59:59';

        $filtroPromo = [];
        $filtroParams = [];
        if ($comercioId !== null && $comercioId > 0) {
            $filtroPromo[] = 'c.comercio_id = :cid';
            $filtroParams['cid'] = $comercioId;
        }
        if ($categoriaId > 0) {
            $filtroPromo[] = 'p.categoria_id = :cat';
            $filtroParams['cat'] = $categoriaId;
        }
        if ($localidadId > 0) {
            $filtroPromo[] = 'l.localidad_id = :loc';
            $filtroParams['loc'] = $localidadId;
        }
        $filtroSql = $filtroPromo !== [] ? (' AND ' . implode(' AND ', $filtroPromo)) : '';

        // 1. Cupones emitidos en el período
        $stmtBase = $pdo->prepare("
            SELECT cu.cupon_id, cu.turistas_id, SUBSTR(cu.emitido_en, 1, 10) AS dia,
                   (CASE WHEN cu.estado = 'CANJEADO' THEN 1 ELSE 0 END) AS canjeado,
                   p.promocion_id, p.titulo, p.categoria_id, cat.nombre AS categoria_nombre,
                   l.localidad_id, l.nombre AS localidad_nombre,
                   c.comercio_id, c.nombre AS comercio_nombre
            FROM cupones cu
            JOIN promociones p           ON p.promocion_id = cu.promocion_id AND {$pNotDel}
            JOIN comercios c             ON c.comercio_id = p.comercio_id AND {$cNotDel}
            JOIN localidades l           ON l.localidad_id = c.localidad_id
            JOIN categorias_comercio cat ON cat.categoria_id = p.categoria_id
            WHERE {$cuNotDel} AND cu.emitido_en >= :desde AND cu.emitido_en <= :hasta{$filtroSql}
        ");
        $stmtBase->execute(['desde' => $desdeTs, 'hasta' => $hastaTs] + $filtroParams);
        $base = $stmtBase->fetchAll() ?: [];

        // 2. Canjes realizados en el período
        $stmtCanjes = $pdo->prepare("
            SELECT SUBSTR(ca.canjeado_en, 1, 10) AS dia
            FROM canjes ca
            JOIN cupones cu    ON cu.cupon_id = ca.cupon_id
            JOIN promociones p ON p.promocion_id = cu.promocion_id AND {$pNotDel}
            JOIN comercios c   ON c.comercio_id = p.comercio_id AND {$cNotDel}
            JOIN localidades l ON l.localidad_id = c.localidad_id
            WHERE {$caNotDel} AND ca.canjeado_en >= :desde AND ca.canjeado_en <= :hasta{$filtroSql}
        ");
        $stmtCanjes->execute(['desde' => $desdeTs, 'hasta' => $hastaTs] + $filtroParams);
        $canjesPeriodo = $stmtCanjes->fetchAll() ?: [];

        // 3. Promociones activas y comercios activos
        $publica = PromocionQuery::publicaCondition($pdo);
        $stmtPromosActivas = $pdo->prepare("
            SELECT COUNT(*)
            FROM promociones p
            JOIN comercios c   ON c.comercio_id = p.comercio_id
            JOIN localidades l ON l.localidad_id = c.localidad_id
            WHERE {$pNotDel} AND {$publica}{$filtroSql}
        ");
        $stmtPromosActivas->execute($filtroParams);
        $promosActivas = (int) $stmtPromosActivas->fetchColumn();

        $whereCom = ["{$cNotDel}", 'c.activo = 1', "c.estado_autorizacion = 'AUTORIZADO'"];
        $paramsCom = [];
        if ($comercioId !== null && $comercioId > 0) {
            $whereCom[] = 'c.comercio_id = :cid';
            $paramsCom['cid'] = $comercioId;
        }
        if ($categoriaId > 0) {
            $whereCom[] = 'c.categoria_id = :cat';
            $paramsCom['cat'] = $categoriaId;
        }
        if ($localidadId > 0) {
            $whereCom[] = 'c.localidad_id = :loc';
            $paramsCom['loc'] = $localidadId;
        }
        $stmtComActivos = $pdo->prepare('SELECT COUNT(*) FROM comercios c WHERE ' . implode(' AND ', $whereCom));
        $stmtComActivos->execute($paramsCom);
        $comerciosActivos = (int) $stmtComActivos->fetchColumn();

        // 4. Demografía de visitantes únicos con cupones en el período
        $turistaIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['turistas_id'], $base)));
        $visitantes = [];
        if ($turistaIds !== []) {
            $inSql = implode(',', array_fill(0, count($turistaIds), '?'));
            $stmtVis = $pdo->prepare("
                SELECT t.turistas_id,
                       COALESCE(pr.nombre, pa.nombre, 'Sin responder') AS procedencia,
                       COALESCE(re.etiqueta, 'Sin responder') AS rango_edad,
                       COALESCE(d.etiqueta, 'Sin responder') AS duracion,
                       COALESCE(m.nombre, 'Sin responder') AS motivo,
                       COALESCE(co.nombre, 'Sin responder') AS compania,
                       COALESCE(r.nombre, 'Sin responder') AS medio
                FROM turistas t
                LEFT JOIN encuestas_turisticas e ON e.turistas_id = t.turistas_id AND {$eNotDel}
                LEFT JOIN provincias pr          ON pr.provincia_id = e.provincias_provincia_id
                LEFT JOIN paises pa              ON pa.pais_id = e.pais_procedencia_id
                LEFT JOIN rangos_edad re         ON re.rango_edad_id = e.rango_edad_id
                LEFT JOIN duraciones_estadia d   ON d.duracion_id = e.duracion_id
                LEFT JOIN motivos_visita m       ON m.motivo_id = e.motivos_visita_motivo_id
                LEFT JOIN companias co           ON co.companias_id = e.companias_companias_id
                LEFT JOIN rrss r                 ON r.rrss_id = e.rrss_rrss_id
                WHERE t.turistas_id IN ({$inSql})
            ");
            $stmtVis->execute($turistaIds);
            $visitantes = $stmtVis->fetchAll() ?: [];
        }

        // 5. Armado del set unificado (idéntico al que devuelve sp_reportes)
        $filas = [
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'visitantes', 'cantidad' => count($turistaIds), 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'emitidos', 'cantidad' => count($base), 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'canjeados', 'cantidad' => count($canjesPeriodo), 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'promociones_activas', 'cantidad' => $promosActivas, 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'comercios_activos', 'cantidad' => $comerciosActivos, 'canjeados' => null],
        ];

        $dias = [];
        foreach ($base as $b) {
            $d = (string) $b['dia'];
            $dias[$d]['emitidos'] = ($dias[$d]['emitidos'] ?? 0) + 1;
            $dias[$d]['canjeados'] = $dias[$d]['canjeados'] ?? 0;
        }
        foreach ($canjesPeriodo as $c) {
            $d = (string) $c['dia'];
            $dias[$d]['emitidos'] = $dias[$d]['emitidos'] ?? 0;
            $dias[$d]['canjeados'] = ($dias[$d]['canjeados'] ?? 0) + 1;
        }
        foreach ($dias as $fecha => $cnt) {
            $filas[] = ['grupo' => 'dia', 'id' => null, 'etiqueta' => $fecha, 'cantidad' => $cnt['emitidos'], 'canjeados' => $cnt['canjeados']];
        }

        $dimensionesBase = [
            'categoria' => ['categoria_id', 'categoria_nombre'],
            'localidad' => ['localidad_id', 'localidad_nombre'],
            'comercio'  => ['comercio_id', 'comercio_nombre'],
            'promocion' => ['promocion_id', 'titulo'],
        ];
        foreach ($dimensionesBase as $grupo => [$idKey, $labelKey]) {
            $agg = [];
            foreach ($base as $b) {
                $k = (int) $b[$idKey];
                if (!isset($agg[$k])) {
                    $agg[$k] = ['grupo' => $grupo, 'id' => $k, 'etiqueta' => (string) $b[$labelKey], 'cantidad' => 0, 'canjeados' => 0];
                }
                $agg[$k]['cantidad']++;
                $agg[$k]['canjeados'] += (int) $b['canjeado'];
            }
            usort($agg, static fn (array $a, array $b): int => $b['cantidad'] <=> $a['cantidad'] ?: strcmp($a['etiqueta'], $b['etiqueta']));
            array_push($filas, ...$agg);
        }

        foreach (['procedencia', 'rango_edad', 'duracion', 'motivo', 'compania', 'medio'] as $grupo) {
            $agg = [];
            foreach ($visitantes as $v) {
                $lbl = (string) ($v[$grupo] ?? 'Sin responder');
                $agg[$lbl] = ($agg[$lbl] ?? 0) + 1;
            }
            arsort($agg);
            foreach ($agg as $lbl => $cnt) {
                $filas[] = ['grupo' => $grupo, 'id' => null, 'etiqueta' => $lbl, 'cantidad' => $cnt, 'canjeados' => null];
            }
        }

        return $filas;
    }

    public static function agrupar(array $filas, string $desde, string $hasta): array
    {
        $r = [
            'periodo' => ['desde' => $desde, 'hasta' => $hasta],
            'totales' => [],
            'serie'   => [],
            'grupos'  => [],
        ];

        foreach ($filas as $f) {
            $grupo = (string) ($f['grupo'] ?? '');
            if ($grupo === 'total') {
                $r['totales'][$f['etiqueta']] = (int) $f['cantidad'];
            } elseif ($grupo === 'dia') {
                $r['serie'][] = [
                    'fecha'     => $f['etiqueta'],
                    'emitidos'  => (int) $f['cantidad'],
                    'canjeados' => (int) ($f['canjeados'] ?? 0),
                ];
            } else {
                $r['grupos'][$grupo][] = array_filter([
                    'id'        => ($f['id'] ?? null) === null ? null : (int) $f['id'],
                    'etiqueta'  => $f['etiqueta'],
                    'cantidad'  => (int) $f['cantidad'],
                    'canjeados' => ($f['canjeados'] ?? null) === null ? null : (int) $f['canjeados'],
                ], static fn ($v) => $v !== null);
            }
        }

        usort($r['serie'], static fn (array $a, array $b): int => strcmp($a['fecha'], $b['fecha']));
        $emitidos = $r['totales']['emitidos'] ?? 0;
        $r['totales']['tasa_canje'] = $emitidos > 0 ? round(($r['totales']['canjeados'] ?? 0) / $emitidos, 3) : 0;

        return $r;
    }

    public static function actividadItem(array $f): array
    {
        return [
            'id'          => (int) ($f['actividad_id'] ?? 0),
            'ocurrido_el' => Formato::fecha($f['ocurrido_en'] ?? null),
            'accion'      => $f['accion'] ?? '',
            'descripcion' => $f['descripcion'] ?? '',
            'usuario'     => empty($f['usuario_id']) ? null : [
                'id'     => (int) $f['usuario_id'],
                'nombre' => $f['usuario_nombre'] ?? '',
                'rol'    => $f['usuario_rol'] ?? '',
            ],
            'comercio'    => empty($f['comercio_id']) ? null : [
                'id'     => (int) $f['comercio_id'],
                'nombre' => $f['comercio_nombre'] ?? '',
            ],
            'entidad'     => empty($f['entidad']) ? null : [
                'tipo' => $f['entidad'],
                'id'   => (int) ($f['entidad_id'] ?? 0),
            ],
        ];
    }

    private static function celda(mixed $valor): string
    {
        $s = (string) $valor;
        return preg_match('/^[=+\-@\t\r]/', $s) === 1 ? "'" . $s : $s;
    }
}
