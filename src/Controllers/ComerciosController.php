<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ValidationException;
use App\Support\Acceso;
use App\Support\Actividad;
use App\Support\Formato;
use App\Support\LocalStore;

final class ComerciosController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function listar(Request $request): Response
    {
        $pag = Formato::paginacion($request, 100);
        $q = mb_substr(trim((string) $request->getQueryParam('q', '')), 0, 100);
        $estado = strtoupper((string) $request->getQueryParam('estado', ''));
        $catId = (int) $request->getQueryParam('categoria_id', 0);
        $locId = (int) $request->getQueryParam('localidad_id', 0);

        $filas = null;
        try {
            $filas = $this->sp->call('sp_comercios_listar', [
                0,
                $q,
                $estado,
                $catId,
                $locId,
                $pag['limite'],
                $pag['offset'],
            ]);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarComercios(0, $q, $estado, $catId, $locId, $pag['limite'], $pag['offset'])
                : self::listarPdo(0, $q, $estado, $catId, $locId, $pag['limite'], $pag['offset']);
        }

        return Response::ok(array_map(self::comercio(...), $filas), Formato::meta($filas, $pag));
    }

    public function ver(Request $request, array $params): Response
    {
        return Response::ok(self::comercio($this->buscar($request, (int) ($params['id'] ?? 0))));
    }

    public function crear(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $d = self::datos($request->getParsedBody(), null);

        $id = 0;
        $crud = new SpCrudAdapter($this->sp);
        if (SchemaInspector::hasProcedure('sp_comercios_cambiar_estado')) {
            $crearParams = [
                $d['nombre'],
                $d['categoria_id'],
                $d['direccion'],
                $d['localidad_id'],
                $d['email_contacto'],
                $d['telefono_contacto'],
                null,
                null,
            ];
            if (SchemaInspector::procedureHasParameter('sp_comercios_crear', 'p_cuit', true)) {
                $crearParams[] = $d['cuit'];
            }
            $id = (int) $this->sp->callWithOut('sp_comercios_crear', $crearParams);
            $this->sp->call('sp_comercios_cambiar_estado', [$id, 'AUTORIZADO', null]);
        } elseif ($crud->disponible()) {
            $id = $crud->crearComercio($d);
        } else {
            $pdo = Database::getConnection();
            $ahora = date('Y-m-d H:i:s');
            $cols = [
                'nombre', 'categoria_id', 'direccion', 'localidad_id',
                'email_contacto', 'telefono_contacto', 'estado_autorizacion',
                'autorizado_por', 'autorizado_en', 'activo',
            ];
            $vals = [
                $d['nombre'], $d['categoria_id'], $d['direccion'], $d['localidad_id'],
                $d['email_contacto'], $d['telefono_contacto'], 'AUTORIZADO',
                (int) ($user['usuario_id'] ?? 0) ?: null, $ahora, 1,
            ];
            if (SchemaInspector::hasColumn('comercios', 'cuit', $pdo)) {
                $cols[] = 'cuit';
                $vals[] = $d['cuit'];
            }
            if (SchemaInspector::hasColumn('comercios', 'borrado', $pdo)) {
                $cols[] = 'borrado';
                $vals[] = 0;
            }
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $stmt = $pdo->prepare('INSERT INTO comercios (' . implode(', ', $cols) . ") VALUES ({$placeholders})");
            $stmt->execute($vals);
            $id = (int) $pdo->lastInsertId();
        }

        Actividad::registrar($request, 'COMERCIO_CREADO', sprintf('%s dio de alta a %s', $user['nombre'] ?? 'Usuario', $d['nombre']), $id, 'comercio', $id);

        return Response::ok(self::comercio($this->buscar($request, $id)) + ['p_id_generado' => $id], null, 201);
    }

    public function editar(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $actual = $this->buscar($request, (int) ($params['id'] ?? 0));
        $b = $request->getParsedBody();

        if (!Acceso::esEnte($user)) {
            $b = array_intersect_key($b, array_flip(['direccion', 'email_contacto', 'telefono_contacto']));
        }

        $d = self::datos($b, $actual);
        $comercioId = (int) $actual['comercio_id'];

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            $crud->actualizarComercio($comercioId, $d, $actual);
        } else {
            $pdo = Database::getConnection();
            $set = 'nombre = ?, categoria_id = ?, direccion = ?, localidad_id = ?, email_contacto = ?, telefono_contacto = ?';
            $vals = [
                $d['nombre'], $d['categoria_id'], $d['direccion'], $d['localidad_id'],
                $d['email_contacto'], $d['telefono_contacto'],
            ];
            if (SchemaInspector::hasColumn('comercios', 'cuit', $pdo)) {
                $set .= ', cuit = ?';
                $vals[] = $d['cuit'];
            }
            $vals[] = $comercioId;
            $stmt = $pdo->prepare("UPDATE comercios SET {$set} WHERE comercio_id = ?");
            $stmt->execute($vals);
        }

        Actividad::registrar(
            $request,
            'COMERCIO_EDITADO',
            sprintf('%s editó %s', $user['nombre'] ?? 'Usuario', $d['nombre']),
            $comercioId,
            'comercio',
            $comercioId
        );

        return Response::ok(self::comercio($this->buscar($request, $comercioId)));
    }

    public function cambiarEstado(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $actual = $this->buscar($request, (int) ($params['id'] ?? 0));
        $b = $request->getParsedBody();
        $estado = strtoupper((string) ($b['estado'] ?? ''));
        $motivo = trim((string) ($b['motivo'] ?? ''));

        if (!in_array($estado, ['AUTORIZADO', 'SUSPENDIDO'], true)) {
            throw new ValidationException('Estado inválido.', ['estado' => 'AUTORIZADO o SUSPENDIDO']);
        }
        if ($estado === 'SUSPENDIDO' && mb_strlen($motivo) < 5) {
            throw new ValidationException('Contá por qué se suspende.', ['motivo' => 'Requerido al suspender']);
        }

        $comercioId = (int) $actual['comercio_id'];
        try {
            $this->sp->call('sp_comercios_cambiar_estado', [$comercioId, $estado, $motivo]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $crud->cambiarEstadoComercio($actual, $estado, $motivo);
            } else {
                $pdo = Database::getConnection();
                $ahora = date('Y-m-d H:i:s');
                $stmt = $pdo->prepare("
                    UPDATE comercios
                    SET estado_autorizacion = :e,
                        observaciones_autorizacion = :o,
                        autorizado_en = CASE WHEN :e2 = 'AUTORIZADO' THEN :ahora ELSE autorizado_en END
                    WHERE comercio_id = :id
                ");
                $stmt->execute([
                    'e'     => $estado,
                    'o'     => $motivo !== '' ? $motivo : null,
                    'e2'    => $estado,
                    'ahora' => $ahora,
                    'id'    => $comercioId,
                ]);
            }
        }

        Actividad::registrar(
            $request,
            'COMERCIO_ESTADO',
            sprintf('%s pasó %s a %s%s', $user['nombre'] ?? 'Usuario', $actual['nombre'], $estado, $motivo ? " ($motivo)" : ''),
            $comercioId,
            'comercio',
            $comercioId
        );

        return Response::ok(self::comercio($this->buscar($request, $comercioId)));
    }

    public static function obtenerUnoPdo(int $id, ?StoredProcedureCaller $sp = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        if ($sp !== null) {
            try {
                $fila = $sp->callSingle('sp_comercios_listar', [$id, '', '', 0, 0, 1, 0]);
                if ($fila !== null) {
                    return $fila;
                }
            } catch (\Throwable) {}
        }
        $crud = new SpCrudAdapter($sp);
        $filas = $crud->disponible()
            ? $crud->listarComercios($id, '', '', 0, 0, 1, 0)
            : self::listarPdo($id, '', '', 0, 0, 1, 0);
        return $filas[0] ?? null;
    }

    /**
     * Consulta reutilizable para panel, validaciones cruzadas y exportación CSV.
     *
     * @return list<array<string, mixed>>
     */
    public static function listarPdo(
        int $comercioId,
        string $q,
        string $estado,
        int $categoriaId,
        int $localidadId,
        int $limite,
        int $offset
    ): array {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $cNotDel = SchemaInspector::notDeleted('comercios', 'c', $pdo);
        $pNotDel = SchemaInspector::notDeleted('promociones', 'p', $pdo);
        $uNotDel = SchemaInspector::notDeleted('usuarios', 'u', $pdo);
        $cuNotDel = SchemaInspector::notDeleted('cupones', 'cu', $pdo);
        $hasLogo = SchemaInspector::hasColumn('comercios', 'logo_url', $pdo);
        $colLogo = $hasLogo ? 'c.logo_url' : 'NULL AS logo_url';
        $hasCuit = SchemaInspector::hasColumn('comercios', 'cuit', $pdo);
        $colCuit = $hasCuit ? 'c.cuit' : "'' AS cuit";
        $todaySql = SchemaInspector::isSqlite($pdo) ? "date('now', 'localtime')" : 'CURDATE()';

        $joins = "
            FROM comercios c
            JOIN categorias_comercio cat ON cat.categoria_id = c.categoria_id
            JOIN localidades l           ON l.localidad_id = c.localidad_id
            LEFT JOIN circuitosturisticos ct ON ct.circuitosturisticos_id = l.circuitosturisticos_id
        ";

        $where = [$cNotDel];
        $params = [];

        if ($comercioId > 0) {
            $where[] = 'c.comercio_id = :cid';
            $params['cid'] = $comercioId;
        }
        if ($estado !== '') {
            $where[] = 'c.estado_autorizacion = :estado';
            $params['estado'] = $estado;
        }
        if ($categoriaId > 0) {
            $where[] = 'c.categoria_id = :cat';
            $params['cat'] = $categoriaId;
        }
        if ($localidadId > 0) {
            $where[] = 'c.localidad_id = :loc';
            $params['loc'] = $localidadId;
        }
        if ($q !== '') {
            $qParts = [
                'c.nombre LIKE :q1',
                'c.direccion LIKE :q2',
                'l.nombre LIKE :q3',
                "COALESCE(c.email_contacto, '') LIKE :q4",
            ];
            $like = '%' . $q . '%';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            if ($hasCuit) {
                $qDigits = preg_replace('/[^0-9]/', '', $q) ?? '';
                $qParts[] = "COALESCE(c.cuit, '') LIKE :q5";
                $params['q5'] = '%' . ($qDigits !== '' ? $qDigits : $q) . '%';
            }
            $where[] = '(' . implode(' OR ', $qParts) . ')';
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) {$joins} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        if ($total === 0) {
            return [];
        }

        $sql = "
            SELECT c.comercio_id, c.nombre, {$colCuit}, c.direccion, c.email_contacto, c.telefono_contacto, {$colLogo},
                   c.estado_autorizacion, c.observaciones_autorizacion, c.autorizado_en, c.creado_en,
                   cat.categoria_id, cat.nombre AS categoria_nombre,
                   l.localidad_id, l.nombre AS localidad_nombre,
                   ct.circuitosturisticos_id AS circuito_id, ct.nombre AS circuito_nombre,
                   (SELECT COUNT(*) FROM promociones p
                    WHERE p.comercio_id = c.comercio_id AND {$pNotDel} AND p.estado = 'PUBLICADA'
                      AND p.activo = 1 AND c.estado_autorizacion = 'AUTORIZADO' AND c.activo = 1
                      AND {$todaySql} BETWEEN p.fecha_inicio AND p.fecha_fin) AS promociones_publicadas,
                   (SELECT COUNT(*) FROM usuarios u
                    WHERE u.comercio_id = c.comercio_id AND {$uNotDel} AND u.estado = 'ACTIVO') AS usuarios_activos,
                   (SELECT COUNT(*) FROM cupones cu JOIN promociones p ON p.promocion_id = cu.promocion_id
                    WHERE p.comercio_id = c.comercio_id AND {$cuNotDel}) AS cupones_emitidos,
                   (SELECT COUNT(*) FROM cupones cu JOIN promociones p ON p.promocion_id = cu.promocion_id
                    WHERE p.comercio_id = c.comercio_id AND {$cuNotDel} AND cu.estado = 'CANJEADO') AS cupones_canjeados
            {$joins}
            WHERE {$whereSql}
            ORDER BY c.nombre ASC
            LIMIT {$limite} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        foreach ($rows as &$row) {
            if (!$hasLogo && ($row['logo_url'] ?? null) === null) {
                $row['logo_url'] = LocalStore::getComercioLogo((int) $row['comercio_id']);
            }
            $row['total'] = $total;
        }
        unset($row);

        return $rows;
    }

    private function buscar(Request $request, int $id): array
    {
        $user = $request->getAttribute('user') ?? [];
        $fila = self::obtenerUnoPdo($id, $this->sp);
        return Acceso::delComercio($user, $fila, 'No existe ese comercio.');
    }

    public static function comercio(array $f): array
    {
        $cuitRaw = trim((string) ($f['cuit'] ?? ''));
        return [
            'id'                => (int) $f['comercio_id'],
            'nombre'            => $f['nombre'],
            'cuit'              => $cuitRaw !== '' ? $cuitRaw : null,
            'categoria'         => ['id' => (int) $f['categoria_id'], 'nombre' => $f['categoria_nombre'] ?? ''],
            'direccion'         => $f['direccion'],
            'localidad'         => ['id' => (int) $f['localidad_id'], 'nombre' => $f['localidad_nombre'] ?? ''],
            'circuito'          => empty($f['circuito_id']) ? null : ['id' => (int) $f['circuito_id'], 'nombre' => $f['circuito_nombre'] ?? ''],
            'email_contacto'    => $f['email_contacto'] ?? null,
            'telefono_contacto' => $f['telefono_contacto'] ?? null,
            'logo_url'          => Formato::url($f['logo_url'] ?? null),
            'estado'            => $f['estado_autorizacion'],
            'motivo_estado'     => $f['observaciones_autorizacion'] ?? null,
            'autorizado_el'     => Formato::fecha($f['autorizado_en'] ?? null),
            'creado_el'         => Formato::fecha($f['creado_en'] ?? null),
            'numeros'           => [
                'promociones_publicadas' => (int) ($f['promociones_publicadas'] ?? 0),
                'usuarios_activos'       => (int) ($f['usuarios_activos'] ?? 0),
                'cupones_emitidos'       => (int) ($f['cupones_emitidos'] ?? 0),
                'cupones_canjeados'      => (int) ($f['cupones_canjeados'] ?? 0),
            ],
        ];
    }

    private static function datos(array $b, ?array $actual): array
    {
        $leer = static function (string $campo, ?string $alias = null) use ($b, $actual): mixed {
            if (array_key_exists($campo, $b)) {
                return $b[$campo];
            }
            if ($alias !== null && array_key_exists($alias, $b)) {
                return $b[$alias];
            }
            return $actual[$campo] ?? null;
        };
        $v = static fn (string $campo, ?string $alias = null): string => trim((string) ($leer($campo, $alias) ?? ''));
        $cuitRaw = $v('cuit', 'p_cuit');
        $cuitNormalizado = preg_replace('/[\s-]+/', '', $cuitRaw) ?? '';

        $d = [
            'nombre'            => $v('nombre', 'p_nombre'),
            'cuit'              => $cuitNormalizado,
            'categoria_id'      => (int) ($leer('categoria_id', 'p_categoria_id') ?? 0),
            'direccion'         => $v('direccion', 'p_direccion'),
            'localidad_id'      => (int) ($leer('localidad_id', 'p_localidad_id') ?? 0),
            'email_contacto'    => $v('email_contacto', 'p_email_contacto') ?: null,
            'telefono_contacto' => $v('telefono_contacto', 'p_telefono_contacto') ?: null,
        ];

        $cuitError = null;
        if ($actual === null) {
            if (preg_match('/^\d{11}$/', $d['cuit']) !== 1) {
                $cuitError = 'Requerido: 11 dígitos numéricos (ej. 30712345678)';
            }
        } elseif ($d['cuit'] !== '' && preg_match('/^\d{11}$/', $d['cuit']) !== 1) {
            $cuitError = 'Debe tener 11 dígitos numéricos (ej. 30712345678)';
        }

        $err = array_filter([
            'nombre'         => mb_strlen($d['nombre']) >= 2 && mb_strlen($d['nombre']) <= 180 ? null : 'Entre 2 y 180 caracteres',
            'cuit'           => $cuitError,
            'categoria_id'   => $d['categoria_id'] > 0 ? null : 'Requerido',
            'direccion'      => $d['direccion'] !== '' ? null : 'Requerido',
            'localidad_id'   => $d['localidad_id'] > 0 ? null : 'Requerido',
            'email_contacto' => $d['email_contacto'] === null || filter_var($d['email_contacto'], FILTER_VALIDATE_EMAIL) ? null : 'Email inválido',
        ]);

        if ($err !== []) {
            throw new ValidationException('Revisá los datos del comercio.', $err);
        }

        return $d;
    }
}
