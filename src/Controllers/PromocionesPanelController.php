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
use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\ForbiddenException;
use App\Domain\Exceptions\HttpException;
use App\Domain\Exceptions\ValidationException;
use App\Support\Acceso;
use App\Support\Actividad;
use App\Support\Formato;
use App\Support\LocalStore;

final class PromocionesPanelController
{
    private const DIAS = ['LUN', 'MAR', 'MIE', 'JUE', 'VIE', 'SAB', 'DOM'];

    private const PASOS = [
        'BORRADOR'   => ['PENDIENTE', 'PUBLICADA', 'BAJA'],
        'PENDIENTE'  => ['PUBLICADA', 'BORRADOR', 'BAJA'],
        'PUBLICADA'  => ['PAUSADA', 'FINALIZADA', 'BAJA'],
        'PAUSADA'    => ['PENDIENTE', 'PUBLICADA', 'FINALIZADA', 'BAJA'],
        'FINALIZADA' => ['BAJA'],
        'BAJA'       => [],
    ];

    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function listar(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $pag = Formato::paginacion($request, 100);
        $comercioId = Acceso::comercio($user, $request->getQueryParam('comercio_id'));
        $estado = strtoupper((string) $request->getQueryParam('estado', ''));
        $catId = (int) $request->getQueryParam('categoria_id', 0);
        $q = mb_substr(trim((string) $request->getQueryParam('q', '')), 0, 100);

        $filas = null;
        try {
            $filas = $this->sp->call('sp_promociones_gestion', [
                0,
                $comercioId,
                $estado,
                $catId,
                $q,
                $pag['limite'],
                $pag['offset'],
            ]);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarPromocionesPanel(0, $comercioId, $estado, $catId, $q, $pag['limite'], $pag['offset'])
                : self::listarPdo(0, $comercioId, $estado, $catId, $q, $pag['limite'], $pag['offset']);
        }

        return Response::ok(array_map(self::promocion(...), $filas), Formato::meta($filas, $pag));
    }

    public function ver(Request $request, array $params): Response
    {
        return Response::ok(self::promocion($this->buscar($request, (int) ($params['id'] ?? 0))));
    }

    public function crear(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $b = $request->getParsedBody();

        $comercioId = Acceso::comercio($user, $b['comercio_id'] ?? $b['p_comercio_id'] ?? null)
            ?? throw new ValidationException('Elegí el comercio.', ['comercio_id' => 'Requerido']);

        $comercio = ComerciosController::obtenerUnoPdo($comercioId, $this->sp);
        if ($comercio === null) {
            throw new ValidationException('Ese comercio no existe.', ['comercio_id' => 'Inválido']);
        }

        $estadoSolicitado = strtoupper(trim((string) ($b['estado'] ?? 'BORRADOR')));
        if ($estadoSolicitado === '') {
            $estadoSolicitado = 'BORRADOR';
        }
        if (!in_array($estadoSolicitado, ['BORRADOR', 'PENDIENTE', 'PUBLICADA'], true)) {
            throw new ValidationException('Estado inicial inválido.', ['estado' => 'Usá BORRADOR, PENDIENTE o PUBLICADA']);
        }
        if ($estadoSolicitado === 'PUBLICADA' && !Acceso::esEnte($user)) {
            throw new ForbiddenException(
                'Solo el Ente de Turismo puede publicar promociones. Guardala en BORRADOR y enviala a PENDIENTE para su aprobación.',
                'ROL_NO_AUTORIZADO'
            );
        }

        $d = $this->datos($b, null, $user);
        $categoriaId = $d['categoria_id'] ?? (int) $comercio['categoria_id'];
        $circuitoRaw = $b['circuito_id'] ?? $b['p_circuitosturisticos_id'] ?? null;
        $circuitoId = $circuitoRaw !== null && (int) $circuitoRaw > 0
            ? (int) $circuitoRaw
            : (($comercio['circuito_id'] ?? null) !== null ? (int) $comercio['circuito_id'] : null);
        $orden = $d['orden'] ?? 100;
        $creadoPor = (int) ($user['usuario_id'] ?? 0);

        $id = 0;
        try {
            $id = (int) $this->sp->callWithOut('sp_promociones_crear', [
                $comercioId,
                $d['titulo'],
                $d['descripcion'],
                $d['modalidad_id'],
                $d['modalidad_personalizada'],
                $d['fecha_desde'],
                $d['fecha_hasta'],
                $d['dias_validos'],
                $d['hora_desde'],
                $d['hora_hasta'],
                $d['condiciones'],
                $d['cupos_totales'],
                $d['cupos_totales'],
                $creadoPor,
                $circuitoId,
                $categoriaId,
                $orden,
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ((new SpCrudAdapter($this->sp))->disponible()) {
                throw $e;
            }
            $pdo = Database::getConnection();
            $circuitoPdo = $circuitoId ?? (!SchemaInspector::isNullable('promociones', 'circuitosturisticos_id', $pdo)
                ? (($comercio['circuito_id'] ?? null) !== null ? (int) $comercio['circuito_id'] : null)
                : null);

            $cols = [
                'comercio_id', 'categoria_id', 'circuitosturisticos_id', 'titulo', 'descripcion',
                'modalidad_id', 'modalidad_personalizada', 'fecha_inicio', 'fecha_fin',
                'dias_validos', 'hora_inicio', 'hora_fin', 'condiciones',
                'stock_total', 'stock_disponible', 'estado', 'creado_por', 'activo',
            ];
            $vals = [
                $comercioId, $categoriaId, $circuitoPdo, $d['titulo'], $d['descripcion'],
                $d['modalidad_id'], $d['modalidad_personalizada'], $d['fecha_desde'], $d['fecha_hasta'],
                $d['dias_validos'], $d['hora_desde'], $d['hora_hasta'], $d['condiciones'],
                $d['cupos_totales'], $d['cupos_totales'], 'BORRADOR', $creadoPor, 1,
            ];
            if (SchemaInspector::hasColumn('promociones', 'orden', $pdo)) {
                $cols[] = 'orden';
                $vals[] = $orden;
            }
            if (SchemaInspector::hasColumn('promociones', 'borrado', $pdo)) {
                $cols[] = 'borrado';
                $vals[] = 0;
            }

            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $stmt = $pdo->prepare('INSERT INTO promociones (' . implode(', ', $cols) . ") VALUES ({$placeholders})");
            $stmt->execute($vals);
            $id = (int) $pdo->lastInsertId();

            if (!SchemaInspector::hasColumn('promociones', 'orden', $pdo)) {
                LocalStore::setPromocionOrden($id, $orden);
            }
        }

        if ($estadoSolicitado === 'PENDIENTE' || $estadoSolicitado === 'PUBLICADA') {
            $this->pasarA($request, $this->buscar($request, $id), $estadoSolicitado);
        }

        Actividad::registrar(
            $request,
            'PROMOCION_CREADA',
            sprintf('%s creó "%s"', $user['nombre'] ?? 'Usuario', $d['titulo']),
            $comercioId,
            'promocion',
            $id
        );

        return Response::ok(self::promocion($this->buscar($request, $id)) + ['p_id_generado' => $id], null, 201);
    }

    public function editar(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $actual = $this->buscar($request, (int) ($params['id'] ?? 0));

        if (in_array($actual['estado'], ['FINALIZADA', 'BAJA'], true)) {
            throw new ConflictException('Una promoción finalizada o dada de baja no se puede editar.', 'PROMOCION_CERRADA');
        }
        // Lo que el Ente está revisando no puede cambiar mientras lo lee: el encargado primero la vuelve a BORRADOR.
        if ($actual['estado'] === 'PENDIENTE' && !Acceso::esEnte($user)) {
            throw new ConflictException('El Ente la está revisando. Para cambiarla, primero volvela a borrador.', 'PROMOCION_EN_REVISION');
        }

        $b = $request->getParsedBody();
        $d = $this->datos($b, $actual, $user);
        $emitidos = (int) ($actual['emitidos'] ?? 0);

        if ($d['cupos_totales'] < $emitidos) {
            throw new ValidationException('No podés bajar los cupos por debajo de los ya entregados.', [
                'cupos_totales' => 'Mínimo ' . $emitidos,
            ]);
        }

        $promoId = (int) $actual['promocion_id'];
        $categoriaId = $d['categoria_id'] ?? (int) $actual['categoria_id'];
        $circuitoId = isset($b['circuito_id']) && (int) $b['circuito_id'] > 0
            ? (int) $b['circuito_id']
            : (($actual['circuito_id'] ?? null) !== null ? (int) $actual['circuito_id'] : null);
        $orden = $d['orden'] ?? (int) ($actual['orden'] ?? 100);
        $stockDisponible = $d['cupos_totales'] - $emitidos;
        $nuevoEstado = ($actual['estado'] === 'PUBLICADA' && !Acceso::esEnte($user))
            ? 'PENDIENTE'
            : (string) $actual['estado'];

        try {
            $this->sp->call('sp_promociones_actualizar', [
                $promoId,
                (int) $actual['comercio_id'],
                $d['titulo'],
                $d['descripcion'],
                $d['modalidad_id'],
                $d['modalidad_personalizada'],
                $d['fecha_desde'],
                $d['fecha_hasta'],
                $d['dias_validos'],
                $d['hora_desde'],
                $d['hora_hasta'],
                $d['condiciones'],
                $d['cupos_totales'],
                $stockDisponible,
                $nuevoEstado,
                (int) $actual['creado_por'],
                $circuitoId,
                $categoriaId,
                1,
                0,
                $orden,
            ]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ((new SpCrudAdapter($this->sp))->disponible()) {
                throw $e;
            }
            $pdo = Database::getConnection();
            $sets = [
                'titulo = ?', 'descripcion = ?', 'modalidad_id = ?', 'modalidad_personalizada = ?',
                'fecha_inicio = ?', 'fecha_fin = ?', 'dias_validos = ?', 'hora_inicio = ?', 'hora_fin = ?',
                'condiciones = ?', 'stock_total = ?', 'stock_disponible = ?', 'categoria_id = ?', 'estado = ?',
            ];
            $vals = [
                $d['titulo'], $d['descripcion'], $d['modalidad_id'], $d['modalidad_personalizada'],
                $d['fecha_desde'], $d['fecha_hasta'], $d['dias_validos'], $d['hora_desde'], $d['hora_hasta'],
                $d['condiciones'], $d['cupos_totales'], $stockDisponible, $categoriaId, $nuevoEstado,
            ];
            if (SchemaInspector::hasColumn('promociones', 'orden', $pdo)) {
                $sets[] = 'orden = ?';
                $vals[] = $orden;
            } else {
                LocalStore::setPromocionOrden($promoId, $orden);
            }
            $vals[] = $promoId;
            $stmt = $pdo->prepare('UPDATE promociones SET ' . implode(', ', $sets) . ' WHERE promocion_id = ?');
            $stmt->execute($vals);
        }

        Actividad::registrar(
            $request,
            'PROMOCION_EDITADA',
            sprintf(
                '%s editó "%s"%s',
                $user['nombre'] ?? 'Usuario',
                $d['titulo'],
                $nuevoEstado !== $actual['estado'] ? ' (pasó a PENDIENTE para nueva aprobación)' : ''
            ),
            (int) $actual['comercio_id'],
            'promocion',
            $promoId
        );

        return Response::ok(self::promocion($this->buscar($request, $promoId)));
    }

    public function cambiarEstado(Request $request, array $params): Response
    {
        $actual = $this->buscar($request, (int) ($params['id'] ?? 0));
        $b = $request->getParsedBody();
        $this->pasarA($request, $actual, strtoupper((string) ($b['estado'] ?? '')), trim((string) ($b['motivo'] ?? '')));
        return Response::ok(self::promocion($this->buscar($request, (int) $actual['promocion_id'])));
    }

    /**
     * Consulta reutilizable para panel y exportación CSV.
     *
     * @return list<array<string, mixed>>
     */
    public static function listarPdo(
        int $promocionId,
        ?int $comercioId,
        string $estado,
        int $categoriaId,
        string $q,
        int $limite,
        int $offset
    ): array {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);
        $hasNombreUsuario = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
        $colCreadorNombre = $hasNombreUsuario ? 'u.nombre' : 'NULL';

        $joins = PromocionQuery::fromJoins() . ' LEFT JOIN usuarios u ON u.usuario_id = p.creado_por';
        $where = [$pNotDel];
        $params = [];

        if ($promocionId > 0) {
            $where[] = 'p.promocion_id = :pid';
            $params['pid'] = $promocionId;
        }
        if ($comercioId !== null && $comercioId > 0) {
            $where[] = 'p.comercio_id = :cid';
            $params['cid'] = $comercioId;
        }
        if ($estado !== '') {
            $where[] = 'p.estado = :estado';
            $params['estado'] = $estado;
        } elseif ($promocionId === 0) {
            $where[] = "p.estado <> 'BAJA'";
        }
        if ($categoriaId > 0) {
            $where[] = 'p.categoria_id = :cat';
            $params['cat'] = $categoriaId;
        }
        if ($q !== '') {
            $where[] = '(p.titulo LIKE :q1 OR c.nombre LIKE :q2 OR l.nombre LIKE :q3)';
            $like = '%' . $q . '%';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        if ($total === 0) {
            return [];
        }

        $select = PromocionQuery::selectColumns($pdo);
        $orderEstado = "CASE p.estado WHEN 'PENDIENTE' THEN 1 WHEN 'PUBLICADA' THEN 2 WHEN 'BORRADOR' THEN 3 WHEN 'PAUSADA' THEN 4 WHEN 'FINALIZADA' THEN 5 WHEN 'BAJA' THEN 6 ELSE 7 END";
        $orderOrden = SchemaInspector::hasColumn('promociones', 'orden', $pdo) ? 'p.orden ASC,' : '';

        $sql = "
            SELECT {$select},
                   {$colCreadorNombre} AS creado_por_nombre, u.nombreu AS creado_por_usuario,
                   (SELECT COUNT(*) FROM cupones cu WHERE cu.promocion_id = p.promocion_id AND {$cuNotDel}) AS emitidos,
                   (SELECT COUNT(*) FROM cupones cu WHERE cu.promocion_id = p.promocion_id AND {$cuNotDel} AND cu.estado = 'CANJEADO') AS canjeados
            {$joins}
            WHERE {$whereSql}
            ORDER BY {$orderEstado}, {$orderOrden} p.fecha_fin DESC, p.promocion_id DESC
            LIMIT {$limite} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        $metaUsuarios = !$hasNombreUsuario ? LocalStore::allUsuariosMeta() : [];
        $result = [];
        foreach ($rows as $row) {
            $row = PromocionQuery::hydrate($row, $pdo);
            $uid = (string) ($row['creado_por'] ?? '');
            if (!$hasNombreUsuario && !empty($metaUsuarios[$uid]['nombre'])) {
                $row['creado_por_nombre'] = $metaUsuarios[$uid]['nombre'];
            }
            $row['total'] = $total;
            $result[] = $row;
        }

        return $result;
    }

    private function buscar(Request $request, int $id): array
    {
        $user = $request->getAttribute('user') ?? [];
        $fila = null;
        try {
            $fila = $this->sp->callSingle('sp_promociones_gestion', [$id, 0, '', 0, '', 1, 0]);
        } catch (\Throwable) {}

        if ($fila === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarPromocionesPanel($id, null, '', 0, '', 1, 0)
                : self::listarPdo($id, null, '', 0, '', 1, 0);
            $fila = $filas[0] ?? null;
        }

        return Acceso::delComercio($user, $fila, 'No existe esa promoción.');
    }

    private function pasarA(Request $request, array $actual, string $estado, string $motivo = ''): void
    {
        $user = $request->getAttribute('user') ?? [];
        $permitidos = self::PASOS[$actual['estado']] ?? [];
        if (!in_array($estado, $permitidos, true)) {
            throw new ConflictException(
                sprintf('Una promoción %s no puede pasar a %s.', $actual['estado'], $estado ?: '(vacío)'),
                'TRANSICION_INVALIDA',
                ['permitidos' => $permitidos]
            );
        }

        if ($estado === 'PUBLICADA' && !Acceso::esEnte($user)) {
            throw new ForbiddenException(
                'Solo el Ente de Turismo puede publicar promociones. Enviala a PENDIENTE para su aprobación.',
                'ROL_NO_AUTORIZADO'
            );
        }

        if ($estado === 'PUBLICADA') {
            $motivos = array_filter([
                ($actual['comercio_estado'] ?? '') !== 'AUTORIZADO' ? 'El comercio no está autorizado.' : null,
                ($actual['fecha_fin'] ?? '') < date('Y-m-d') ? 'La fecha de fin ya pasó.' : null,
                (int) ($actual['stock_disponible'] ?? 0) <= 0 ? 'No le quedan cupos.' : null,
            ]);
            if (!empty($motivos)) {
                throw new ConflictException('Todavía no se puede publicar.', 'NO_SE_PUEDE_PUBLICAR', ['motivos' => array_values($motivos)]);
            }
        }

        try {
            $this->sp->call('sp_promociones_cambiar_estado', [(int) $actual['promocion_id'], $estado]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $crud->cambiarEstadoPromocion($actual, $estado);
            } else {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare('UPDATE promociones SET estado = :e, activo = :a WHERE promocion_id = :id');
                $stmt->execute([
                    'e'  => $estado,
                    'a'  => $estado === 'BAJA' ? 0 : 1,
                    'id' => (int) $actual['promocion_id'],
                ]);
            }
        }
        Actividad::registrar(
            $request,
            'PROMOCION_ESTADO',
            sprintf('%s pasó "%s" a %s%s', $user['nombre'] ?? 'Usuario', $actual['titulo'] ?? '', $estado, $motivo !== '' ? " ($motivo)" : ''),
            (int) $actual['comercio_id'],
            'promocion',
            (int) $actual['promocion_id']
        );
    }

    private function buscarModalidad(int $modalidadId): ?array
    {
        if ($modalidadId <= 0) {
            return null;
        }
        try {
            $m = $this->sp->callSingle('sp_modalidades_descuento_obtener', [$modalidadId]);
            if ($m !== null) {
                return $m;
            }
        } catch (\Throwable) {}

        try {
            $pdo = Database::getConnection();
            $notDel = SchemaInspector::notDeleted('modalidades_descuento', '', $pdo);
            $stmt = $pdo->prepare("SELECT modalidad_id, nombre, tipo, valor FROM modalidades_descuento WHERE modalidad_id = ? AND activo = 1 AND {$notDel} LIMIT 1");
            $stmt->execute([$modalidadId]);
            return $stmt->fetch() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function datos(array $b, ?array $actual, array $user): array
    {
        $v = static function (string $campo, mixed $siFalta, ?string $alias = null) use ($b): mixed {
            if (array_key_exists($campo, $b)) {
                return $b[$campo];
            }
            if ($alias !== null && array_key_exists($alias, $b)) {
                return $b[$alias];
            }
            return $siFalta;
        };
        $err = [];
        $catPresent = array_key_exists('categoria_id', $b) || array_key_exists('p_categoria_id', $b);
        $d = [
            'titulo'                  => trim((string) $v('titulo', $actual['titulo'] ?? '', 'p_titulo')),
            'descripcion'             => trim((string) $v('descripcion', $actual['descripcion'] ?? '', 'p_descripcion')) ?: null,
            'condiciones'             => trim((string) $v('condiciones', $actual['condiciones'] ?? '', 'p_condiciones')) ?: null,
            'modalidad_id'            => (int) $v('modalidad_id', $actual['modalidad_id'] ?? 0, 'p_modalidad_id'),
            'modalidad_personalizada' => trim((string) $v('modalidad_personalizada', $actual['modalidad_personalizada'] ?? '', 'p_modalidad_personalizada')) ?: null,
            'fecha_desde'             => (string) $v('fecha_desde', $actual['fecha_inicio'] ?? '', 'p_fecha_inicio'),
            'fecha_hasta'             => (string) $v('fecha_hasta', $actual['fecha_fin'] ?? '', 'p_fecha_fin'),
            'cupos_totales'           => (int) $v('cupos_totales', $actual['stock_total'] ?? 0, 'p_stock_total'),
            'categoria_id'            => $catPresent ? (int) ($b['categoria_id'] ?? $b['p_categoria_id']) : null,
            'orden'                   => null,
        ];

        $dias = $v('dias_validos', Formato::dias($actual['dias_validos'] ?? null), 'p_dias_validos');
        if (is_string($dias)) {
            $dias = $dias === '' ? null : array_values(array_filter(array_map('trim', explode(',', strtoupper($dias)))));
        }
        $horario = $v('horario', Formato::horario($actual['hora_inicio'] ?? null, $actual['hora_fin'] ?? null));
        if (!array_key_exists('horario', $b) && (array_key_exists('p_hora_inicio', $b) || array_key_exists('p_hora_fin', $b))) {
            $hi = $b['p_hora_inicio'] ?? null;
            $hf = $b['p_hora_fin'] ?? null;
            $horario = ($hi === null && $hf === null)
                ? null
                : ['desde' => substr((string) $hi, 0, 5), 'hasta' => substr((string) $hf, 0, 5)];
        }

        if (mb_strlen($d['titulo']) < 3 || mb_strlen($d['titulo']) > 180) {
            $err['titulo'] = 'Entre 3 y 180 caracteres';
        }
        if (mb_strlen((string) $d['descripcion']) > 2000) {
            $err['descripcion'] = 'Hasta 2000 caracteres';
        }
        if (mb_strlen((string) $d['condiciones']) > 2000) {
            $err['condiciones'] = 'Hasta 2000 caracteres';
        }

        $modalidad = $this->buscarModalidad($d['modalidad_id']);
        if ($modalidad === null) {
            $err['modalidad_id'] = 'Elegí una modalidad';
        } elseif (($modalidad['tipo'] ?? '') === 'PERSONALIZADO' && $d['modalidad_personalizada'] === null) {
            $err['modalidad_personalizada'] = 'Escribí el beneficio (ej. "Postre de regalo")';
        } elseif (($modalidad['tipo'] ?? '') !== 'PERSONALIZADO') {
            $d['modalidad_personalizada'] = null;
        }

        $fecha = static fn (string $f): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) === 1 && strtotime($f) !== false;
        if (!$fecha($d['fecha_desde'])) {
            $err['fecha_desde'] = 'Formato yyyy-mm-dd';
        }
        if (!$fecha($d['fecha_hasta'])) {
            $err['fecha_hasta'] = 'Formato yyyy-mm-dd';
        } elseif ($d['fecha_hasta'] < $d['fecha_desde']) {
            $err['fecha_hasta'] = 'Tiene que ser igual o posterior a la de inicio';
        } elseif ($actual === null && $d['fecha_hasta'] < date('Y-m-d')) {
            $err['fecha_hasta'] = 'Ya pasó';
        }

        if ($d['cupos_totales'] < 1 || $d['cupos_totales'] > 100000) {
            $err['cupos_totales'] = 'Entre 1 y 100000';
        }

        if ($dias === null || $dias === []) {
            $d['dias_validos'] = null;
        } elseif (!is_array($dias) || array_diff($dias, self::DIAS) !== []) {
            $err['dias_validos'] = 'Lista de LUN, MAR, MIE, JUE, VIE, SAB, DOM';
        } else {
            $d['dias_validos'] = implode(',', array_values(array_intersect(self::DIAS, $dias)));
        }

        $hora = static fn (mixed $h): bool => is_string($h) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h) === 1;
        if ($horario === null) {
            $d['hora_desde'] = $d['hora_hasta'] = null;
        } elseif (!is_array($horario) || !$hora($horario['desde'] ?? null) || !$hora($horario['hasta'] ?? null)) {
            $err['horario'] = 'Objeto {desde: "HH:MM", hasta: "HH:MM"} o null';
        } else {
            [$d['hora_desde'], $d['hora_hasta']] = [$horario['desde'] . ':00', $horario['hasta'] . ':00'];
        }

        if (array_key_exists('destacada', $b)) {
            Acceso::exigirEnte($user);
            $d['orden'] = $b['destacada'] ? 0 : 100;
        }

        if ($err !== []) {
            throw new ValidationException('Revisá los datos de la promoción.', $err);
        }

        return $d;
    }

    public static function promocion(array $r): array
    {
        return Formato::promocion($r) + [
            'estado'                  => $r['estado'] ?? '',
            'publica'                 => (bool) ($r['publica'] ?? false),
            'descripcion'             => $r['descripcion'] ?? null,
            'condiciones'             => $r['condiciones'] ?? null,
            'modalidad'               => [
                'id'     => (int) ($r['modalidad_id'] ?? 0),
                'nombre' => $r['modalidad_nombre'] ?? '',
                'tipo'   => $r['modalidad_tipo'] ?? '',
                'valor'  => ($r['modalidad_valor'] ?? null) === null ? null : (float) $r['modalidad_valor'],
            ],
            'modalidad_personalizada' => $r['modalidad_personalizada'] ?? null,
            'cupos_emitidos'          => (int) ($r['emitidos'] ?? 0),
            'cupos_canjeados'         => (int) ($r['canjeados'] ?? 0),
            'creado_por'              => [
                'id'     => (int) ($r['creado_por'] ?? 0),
                'nombre' => $r['creado_por_nombre'] ?? ($r['creado_por_usuario'] ?? 'Admin'),
            ],
            'creado_el'               => Formato::fecha($r['creado_en'] ?? null),
            'actualizado_el'          => Formato::fecha($r['actualizado_en'] ?? null),
        ];
    }
}
