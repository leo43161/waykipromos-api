<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\ForbiddenException;
use App\Domain\Exceptions\HttpException;
use App\Domain\Exceptions\NotFoundException;
use App\Domain\Exceptions\ValidationException;
use App\Support\Acceso;
use App\Support\Actividad;
use App\Support\Codigo;
use App\Support\Formato;
use App\Support\LocalStore;
use PDOException;

final class CanjesController
{
    private const DIAS_SEMANA = ['DOM', 'LUN', 'MAR', 'MIE', 'JUE', 'VIE', 'SAB'];

    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    /**
     * Solo mira: no canjea. El empleado ve qué incluye y confirma después.
     */
    public function validar(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $codigo = self::codigo($request);
        $fila = $this->buscar($codigo, Acceso::comercioCanje($user));
        if (($fila['problema'] ?? null) !== null) {
            throw self::problema($fila);
        }
        return Response::ok(self::cupon($fila));
    }

    /**
     * Canjea. Atómico: si dos empleados confirman a la vez, uno solo gana; el otro recibe CUPON_YA_CANJEADO.
     */
    public function confirmar(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $codigo = self::codigo($request);
        $comercio = Acceso::comercioCanje($user);
        $body = $request->getParsedBody();
        $obs = mb_substr(trim((string) ($body['observaciones'] ?? $body['p_observaciones'] ?? '')), 0, 500);

        $r = null;
        try {
            $r = $this->sp->callSingle('sp_canjes_confirmar', [$codigo, (int) ($user['usuario_id'] ?? 0), $comercio, $obs]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            $r = $crud->disponible()
                ? $crud->confirmarCanje($codigo, (int) ($user['usuario_id'] ?? 0), $comercio, $obs)
                : $this->confirmarPdo($codigo, (int) ($user['usuario_id'] ?? 0), $comercio, $obs);
        }

        $fila = $this->buscar($codigo, $comercio);

        if (($r['resultado'] ?? '') !== 'CANJEADO') {
            throw self::problema($fila);
        }

        Actividad::registrar(
            $request,
            'CUPON_CANJEADO',
            sprintf('%s canjeó %s (%s)', $user['nombre'] ?? 'Empleado', $codigo, $fila['titulo'] ?? ''),
            (int) ($fila['comercio_id'] ?? 0),
            'cupon',
            (int) ($fila['cupon_id'] ?? 0)
        );

        $canjeId = (int) ($r['canje_id'] ?? 0);

        return Response::ok([
            'canje_id'      => $canjeId,
            'p_id_generado' => $canjeId,
            'canjeado_el'   => Formato::fecha($r['canjeado_en'] ?? date('Y-m-d H:i:s')),
        ] + self::cupon($fila), null, 201);
    }

    public function listar(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $pag = Formato::paginacion($request, 100);
        [$desde, $hasta] = Formato::periodo($request);
        $soloMios = (($user['rol'] ?? '') === 'empleado');
        $comercioId = Acceso::comercio($user, $request->getQueryParam('comercio_id'));
        $usuarioId = $soloMios ? (int) ($user['usuario_id'] ?? 0) : (int) $request->getQueryParam('usuario_id', 0);
        $promocionId = (int) $request->getQueryParam('promocion_id', 0);

        $filas = null;
        try {
            $filas = $this->sp->call('sp_canjes_listar', [
                $comercioId,
                $usuarioId,
                $promocionId,
                $desde,
                $hasta,
                $pag['limite'],
                $pag['offset'],
            ]);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarCanjes($comercioId, $usuarioId, $promocionId, $desde, $hasta, $pag['limite'], $pag['offset'])
                : self::listarPdo($comercioId, $usuarioId, $promocionId, $desde, $hasta, $pag['limite'], $pag['offset']);
        }

        return Response::ok(array_map(self::canje(...), $filas), Formato::meta($filas, $pag));
    }

    /**
     * Consulta reutilizable para GET /panel/canjes, resumen de empleado y exportación CSV.
     *
     * @return list<array<string, mixed>>
     */
    public static function listarPdo(
        ?int $comercioId,
        int $usuarioId,
        int $promocionId,
        string $desde,
        string $hasta,
        int $limite,
        int $offset
    ): array {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $caNotDel = SchemaInspector::notDeleted('canjes', 'ca', $pdo);
        $hasNombreUsuario = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
        $colUsuarioNombre = $hasNombreUsuario ? 'COALESCE(u.nombre, u.nombreu)' : 'u.nombreu';

        $from = "
            FROM canjes ca
            JOIN cupones cu              ON cu.cupon_id = ca.cupon_id
            JOIN promociones p           ON p.promocion_id = cu.promocion_id
            JOIN modalidades_descuento m ON m.modalidad_id = p.modalidad_id
            JOIN comercios c             ON c.comercio_id = p.comercio_id
            JOIN turistas t              ON t.turistas_id = cu.turistas_id
            JOIN usuarios u              ON u.usuario_id = ca.usuario_id
        ";

        $where = [$caNotDel, 'ca.canjeado_en >= :desde', 'ca.canjeado_en <= :hasta'];
        $params = [
            'desde' => $desde . ' 00:00:00',
            'hasta' => $hasta . ' 23:59:59',
        ];

        if ($comercioId !== null && $comercioId > 0) {
            $where[] = 'p.comercio_id = :comercio';
            $params['comercio'] = $comercioId;
        }
        if ($usuarioId > 0) {
            $where[] = 'ca.usuario_id = :usuario';
            $params['usuario'] = $usuarioId;
        }
        if ($promocionId > 0) {
            $where[] = 'p.promocion_id = :promo';
            $params['promo'] = $promocionId;
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) {$from} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        if ($total === 0) {
            return [];
        }

        $sql = "
            SELECT ca.canje_id, ca.canjeado_en, ca.observaciones, cu.codigo,
                   p.promocion_id, p.titulo,
                   CASE WHEN m.tipo = 'PERSONALIZADO' AND COALESCE(p.modalidad_personalizada, '') <> ''
                        THEN p.modalidad_personalizada ELSE REPLACE(m.nombre, 'x', '×') END AS descuento_visual,
                   p.comercio_id, c.nombre AS comercio_nombre,
                   COALESCE(t.nombre, t.nombre_completo, 'Turista') AS turista_nombre,
                   u.usuario_id, {$colUsuarioNombre} AS usuario_nombre
            {$from}
            WHERE {$whereSql}
            ORDER BY ca.canjeado_en DESC, ca.canje_id DESC
            LIMIT {$limite} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        $metaUsuarios = !$hasNombreUsuario ? LocalStore::allUsuariosMeta() : [];
        foreach ($rows as &$row) {
            $uid = (string) ($row['usuario_id'] ?? '');
            if (!$hasNombreUsuario && !empty($metaUsuarios[$uid]['nombre'])) {
                $row['usuario_nombre'] = $metaUsuarios[$uid]['nombre'];
            }
            $row['total'] = $total;
        }
        unset($row);

        return $rows;
    }

    /**
     * Evalúa todas las reglas de `fn_cupon_problema` en PHP (hora de Tucumán).
     */
    public static function evaluarProblema(array $fila, ?int $comercioId, ?int $ahoraTs = null): ?string
    {
        $ahoraTs ??= time();
        $estado = strtoupper((string) ($fila['estado'] ?? ''));
        $comercioPromo = (int) ($fila['comercio_id'] ?? 0);
        $comercioEstado = strtoupper((string) ($fila['comercio_estado'] ?? ''));
        $venceEn = strtotime((string) ($fila['vence_en'] ?? ''));

        if ($comercioId !== null && $comercioId > 0 && $comercioPromo !== $comercioId) {
            return 'CUPON_OTRO_COMERCIO';
        }
        if ($estado === 'CANJEADO' || !empty($fila['canjeado_en'])) {
            return 'CUPON_YA_CANJEADO';
        }
        if ($estado === 'ANULADO') {
            return 'CUPON_ANULADO';
        }
        if ($estado === 'VENCIDO' || ($venceEn !== false && $venceEn < $ahoraTs)) {
            return 'CUPON_VENCIDO';
        }
        if ($comercioEstado !== 'AUTORIZADO') {
            return 'COMERCIO_SUSPENDIDO';
        }

        $diasValidos = trim((string) ($fila['dias_validos'] ?? ''));
        if ($diasValidos !== '') {
            $hoyCodigo = self::DIAS_SEMANA[(int) date('w', $ahoraTs)];
            $lista = array_map('trim', explode(',', strtoupper($diasValidos)));
            if (!in_array($hoyCodigo, $lista, true)) {
                return 'FUERA_DE_DIA';
            }
        }

        $horaInicio = $fila['hora_inicio'] ?? null;
        $horaFin = $fila['hora_fin'] ?? null;
        if (!empty($horaInicio) && !empty($horaFin)) {
            $ahoraHora = date('H:i:s', $ahoraTs);
            $desde = strlen((string) $horaInicio) === 5 ? $horaInicio . ':00' : (string) $horaInicio;
            $hasta = strlen((string) $horaFin) === 5 ? $horaFin . ':00' : (string) $horaFin;
            $enHorario = $desde <= $hasta
                ? ($ahoraHora >= $desde && $ahoraHora <= $hasta)
                : ($ahoraHora >= $desde || $ahoraHora <= $hasta);
            if (!$enHorario) {
                return 'FUERA_DE_HORARIO';
            }
        }

        return null;
    }

    /**
     * @return array{resultado: string, canje_id?: int, canjeado_en?: string}
     */
    private function confirmarPdo(string $codigo, int $usuarioId, ?int $comercioId, string $obs): array
    {
        $pdo = Database::getConnection();
        $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);
        $forUpdate = SchemaInspector::isSqlite($pdo) ? '' : ' FOR UPDATE';

        $pdo->beginTransaction();
        try {
            $stmtLock = $pdo->prepare("SELECT cupon_id, turistas_id FROM cupones cu WHERE cu.codigo = :codigo AND {$cuNotDel} LIMIT 1{$forUpdate}");
            $stmtLock->execute(['codigo' => $codigo]);
            $locked = $stmtLock->fetch() ?: null;

            if ($locked === null) {
                $pdo->rollBack();
                return ['resultado' => 'CUPON_INEXISTENTE'];
            }

            $fila = $this->buscarFallback($codigo, $comercioId);
            if ($fila === null) {
                $pdo->rollBack();
                return ['resultado' => 'CUPON_INEXISTENTE'];
            }
            if (($fila['problema'] ?? null) !== null) {
                $pdo->rollBack();
                return ['resultado' => (string) $fila['problema']];
            }

            $ahora = date('Y-m-d H:i:s');
            $cuponId = (int) $locked['cupon_id'];
            $turistasId = (int) $locked['turistas_id'];

            $cols = ['cupon_id', 'usuario_id', 'canjeado_en', 'observaciones'];
            $vals = [$cuponId, $usuarioId, $ahora, $obs !== '' ? $obs : null];
            if (SchemaInspector::hasColumn('canjes', 'turistas_id', $pdo)) {
                $cols[] = 'turistas_id';
                $vals[] = $turistasId;
            }
            if (SchemaInspector::hasColumn('canjes', 'adquirido_en', $pdo)) {
                $cols[] = 'adquirido_en';
                $vals[] = $ahora;
            }
            if (SchemaInspector::hasColumn('canjes', 'borrado', $pdo)) {
                $cols[] = 'borrado';
                $vals[] = 0;
            }

            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            try {
                $stmtIns = $pdo->prepare('INSERT INTO canjes (' . implode(', ', $cols) . ") VALUES ({$placeholders})");
                $stmtIns->execute($vals);
                $canjeId = (int) $pdo->lastInsertId();
            } catch (PDOException $e) {
                $pdo->rollBack();
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    return ['resultado' => 'CUPON_YA_CANJEADO'];
                }
                throw $e;
            }

            $stmtUpd = $pdo->prepare("UPDATE cupones SET estado = 'CANJEADO' WHERE cupon_id = ?");
            $stmtUpd->execute([$cuponId]);

            $pdo->commit();
            return [
                'resultado'   => 'CANJEADO',
                'canje_id'    => $canjeId,
                'canjeado_en' => $ahora,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function buscar(string $codigo, ?int $comercioId): array
    {
        $fila = null;
        try {
            $fila = $this->sp->callSingle('sp_canjes_validar', [$codigo, $comercioId]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            $fila = $crud->disponible()
                ? $crud->validarCanje($codigo, $comercioId)
                : $this->buscarFallback($codigo, $comercioId);
        }

        if ($fila === null) {
            throw new NotFoundException('No encontramos ese código. Revisalo con el visitante.', 'CUPON_INEXISTENTE');
        }
        return $fila;
    }

    private function buscarFallback(string $codigo, ?int $comercioId): ?array
    {
        try {
            $pdo = Database::getConnection();
            $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);
            $caNotDel = SchemaInspector::notDeleted('canjes', 'ca', $pdo);
            $hasImagen = SchemaInspector::hasColumn('promociones', 'imagen_url', $pdo);
            $hasNombreUsuario = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
            $colImagen = $hasImagen ? 'p.imagen_url' : 'NULL AS imagen_url';
            $colValidador = $hasNombreUsuario ? 'COALESCE(u.nombre, u.nombreu)' : 'u.nombreu';

            $stmt = $pdo->prepare("
                SELECT cu.cupon_id, cu.codigo, cu.emitido_en, cu.vence_en, cu.estado,
                       p.promocion_id, p.titulo, p.condiciones, p.dias_validos, p.hora_inicio, p.hora_fin, {$colImagen},
                       CASE WHEN m.tipo = 'PERSONALIZADO' AND COALESCE(p.modalidad_personalizada, '') <> ''
                            THEN p.modalidad_personalizada ELSE REPLACE(m.nombre, 'x', '×') END AS descuento_visual,
                       p.comercio_id, c.nombre AS comercio_nombre, c.estado_autorizacion AS comercio_estado,
                       COALESCE(t.nombre, t.nombre_completo, 'Turista') AS turista_nombre, t.apellido AS turista_apellido,
                       ca.canjeado_en, ca.usuario_id AS canjeado_por_id,
                       {$colValidador} AS canjeado_por_nombre
                FROM cupones cu
                JOIN promociones p           ON p.promocion_id = cu.promocion_id
                JOIN modalidades_descuento m ON m.modalidad_id = p.modalidad_id
                JOIN comercios c             ON c.comercio_id = p.comercio_id
                JOIN turistas t              ON t.turistas_id = cu.turistas_id
                LEFT JOIN canjes ca          ON ca.cupon_id = cu.cupon_id AND {$caNotDel}
                LEFT JOIN usuarios u         ON u.usuario_id = ca.usuario_id
                WHERE cu.codigo = :codigo AND {$cuNotDel}
                LIMIT 1
            ");
            $stmt->execute(['codigo' => $codigo]);
            $fila = $stmt->fetch() ?: null;
        } catch (\Throwable) {
            $fila = null;
        }

        if ($fila === null) {
            return null;
        }

        if (($fila['imagen_url'] ?? null) === null && !empty($fila['promocion_id'])) {
            $fila['imagen_url'] = LocalStore::getPromocionImagen((int) $fila['promocion_id']);
        }
        if (!empty($fila['canjeado_por_id'])) {
            $meta = LocalStore::getUsuarioMeta((int) $fila['canjeado_por_id']);
            if (!empty($meta['nombre']) && empty($fila['canjeado_por_nombre'])) {
                $fila['canjeado_por_nombre'] = $meta['nombre'];
            }
        }

        $fila['problema'] = self::evaluarProblema($fila, $comercioId);
        return $fila;
    }

    public static function codigo(Request $request): string
    {
        $body = $request->getParsedBody();
        $texto = $body['codigo'] ?? $body['p_codigo'] ?? ($body['qr_hash'] ?? '');
        $codigo = Codigo::normalizar($texto);
        if ($codigo === '') {
            throw new ValidationException('Ingresá el código del cupón.', ['codigo' => 'Requerido']);
        }
        return $codigo;
    }

    private static function problema(array $f): HttpException
    {
        $detalles = self::cupon($f) + [
            'canjeado_el'  => Formato::fecha($f['canjeado_en'] ?? null),
            'canjeado_por' => ($f['canjeado_por_id'] ?? null) === null ? null : [
                'id'     => (int) $f['canjeado_por_id'],
                'nombre' => $f['canjeado_por_nombre'] ?? '',
            ],
        ];

        return match ($f['problema'] ?? null) {
            'CUPON_OTRO_COMERCIO' => new ForbiddenException('Este cupón es de otro comercio.', 'CUPON_OTRO_COMERCIO'),
            'CUPON_YA_CANJEADO'   => new ConflictException('Este cupón ya se usó.', 'CUPON_YA_CANJEADO', $detalles),
            'CUPON_VENCIDO'       => new ConflictException('Este cupón venció.', 'CUPON_VENCIDO', $detalles),
            'CUPON_ANULADO'       => new ConflictException('Este cupón fue anulado.', 'CUPON_ANULADO', $detalles),
            'COMERCIO_SUSPENDIDO' => new ConflictException('Tu comercio está suspendido: por ahora no se pueden canjear cupones.', 'COMERCIO_SUSPENDIDO'),
            'FUERA_DE_DIA'        => new ConflictException('Este cupón no vale hoy.', 'FUERA_DE_DIA', $detalles),
            'FUERA_DE_HORARIO'    => new ConflictException('Este cupón no vale en este horario.', 'FUERA_DE_HORARIO', $detalles),
            default               => new NotFoundException('No encontramos ese código. Revisalo con el visitante.', 'CUPON_INEXISTENTE'),
        };
    }

    public static function cupon(array $f): array
    {
        return [
            'cupon' => [
                'codigo'     => $f['codigo'] ?? '',
                'estado'     => $f['estado'] ?? '',
                'emitido_el' => Formato::fecha($f['emitido_en'] ?? null),
                'vence_el'   => Formato::fecha($f['vence_en'] ?? null),
            ],
            'promocion' => [
                'id'               => (int) ($f['promocion_id'] ?? 0),
                'titulo'           => $f['titulo'] ?? '',
                'descuento_visual' => $f['descuento_visual'] ?? '',
                'condiciones'      => $f['condiciones'] ?? null,
                'dias_validos'     => Formato::dias($f['dias_validos'] ?? null),
                'horario'          => Formato::horario($f['hora_inicio'] ?? null, $f['hora_fin'] ?? null),
                'imagen_url'       => Formato::url($f['imagen_url'] ?? null),
            ],
            'turista' => [
                'nombre' => $f['turista_nombre'] ?? 'Turista',
            ],
        ];
    }

    public static function canje(array $f): array
    {
        return [
            'id'          => (int) ($f['canje_id'] ?? 0),
            'canjeado_el' => Formato::fecha($f['canjeado_en'] ?? null),
            'codigo'      => $f['codigo'] ?? '',
            'promocion'   => [
                'id'               => (int) ($f['promocion_id'] ?? 0),
                'titulo'           => $f['titulo'] ?? '',
                'descuento_visual' => $f['descuento_visual'] ?? '',
            ],
            'comercio' => [
                'id'     => (int) ($f['comercio_id'] ?? 0),
                'nombre' => $f['comercio_nombre'] ?? '',
            ],
            'turista' => [
                'nombre' => $f['turista_nombre'] ?? '',
            ],
            'usuario' => [
                'id'     => (int) ($f['usuario_id'] ?? 0),
                'nombre' => $f['usuario_nombre'] ?? '',
            ],
            'observaciones' => $f['observaciones'] ?? null,
        ];
    }
}
