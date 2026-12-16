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
use App\Domain\Exceptions\NotFoundException;
use App\Domain\Exceptions\ValidationException;
use App\Support\Acceso;
use App\Support\Actividad;
use App\Support\Formato;
use App\Support\LocalStore;
use PDOException;

final class UsuariosPanelController
{
    private const ADMINISTRA = [
        'encargado'  => ['empleado'],
        'admin_ente' => ['encargado', 'empleado'],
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
        $rolFiltro = ($user['rol'] ?? '') === 'encargado' ? 'empleado' : (string) $request->getQueryParam('rol', '');
        $estado = strtoupper((string) $request->getQueryParam('estado', ''));
        $q = mb_substr(trim((string) $request->getQueryParam('q', '')), 0, 100);

        $filas = null;
        try {
            $filas = $this->sp->call('sp_usuarios_listar', [
                0,
                $comercioId,
                $rolFiltro,
                $estado,
                $q,
                $pag['limite'],
                $pag['offset'],
            ]);
        } catch (\Throwable) {}

        if ($filas === null) {
            $crud = new SpCrudAdapter($this->sp);
            $filas = $crud->disponible()
                ? $crud->listarUsuarios(0, $comercioId, $rolFiltro, $estado, $q, $pag['limite'], $pag['offset'])
                : $this->listarPdo(0, $comercioId, $rolFiltro, $estado, $q, $pag['limite'], $pag['offset']);
        }

        return Response::ok(array_map(self::usuario(...), $filas), Formato::meta($filas, $pag));
    }

    public function crear(Request $request): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $b = $request->getParsedBody();
        $rol = ($user['rol'] ?? '') === 'encargado' ? 'empleado' : (string) ($b['rol'] ?? '');

        $this->exigirAdministra($user, $rol);

        $comercioId = $rol === 'admin_ente' || $rol === 'superadmin' ? null
            : (Acceso::comercio($user, $b['comercio_id'] ?? $b['p_comercio_id'] ?? null) ?? throw new ValidationException('Elegí el comercio.', ['comercio_id' => 'Requerido']));

        $usuario = strtolower(trim((string) ($b['usuario'] ?? $b['p_nombreu'] ?? '')));
        $nombre = trim((string) ($b['nombre'] ?? ''));

        $err = array_filter([
            'usuario'  => preg_match('/^[a-z0-9._-]{3,100}$/', $usuario) ? null : 'De 3 a 100 caracteres: letras, números, punto, guion',
            'nombre'   => mb_strlen($nombre) >= 3 ? null : 'Requerido',
            'email'    => empty($b['email']) || filter_var($b['email'], FILTER_VALIDATE_EMAIL) ? null : 'Email inválido',
            'password' => !isset($b['password']) || mb_strlen((string) $b['password']) >= 10 ? null : 'Mínimo 10 caracteres',
        ]);

        if ($err !== []) {
            throw new ValidationException('Revisá los datos del usuario.', $err);
        }

        $temporal = isset($b['password']) ? null : self::claveTemporal();
        $passwordHash = password_hash($temporal ?? (string) $b['password'], PASSWORD_DEFAULT);
        $email = trim((string) ($b['email'] ?? '')) ?: null;
        $telefono = trim((string) ($b['telefono'] ?? $b['p_telefono'] ?? '')) ?: null;
        $asignadoPor = (int) ($user['usuario_id'] ?? 0) ?: null;

        $id = 0;
        try {
            $fila = $this->sp->callSingle('sp_usuarios_alta', [
                $usuario,
                $passwordHash,
                $nombre,
                $email ?? '',
                $telefono ?? '',
                $comercioId,
                $rol,
                $asignadoPor ?? 0,
            ]);
            $id = (int) ($fila['usuario_id'] ?? 0);
        } catch (ConflictException) {
            throw new ConflictException('Ese nombre de usuario ya existe. Probá con otro.', 'USUARIO_REPETIDO', ['usuario' => 'Ya existe']);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            $id = $crud->disponible()
                ? $crud->crearUsuario($usuario, $passwordHash, $nombre, $email, $telefono, $comercioId, $rol, $asignadoPor)
                : $this->crearPdo($usuario, $passwordHash, $nombre, $email, $telefono, $comercioId, $rol, $asignadoPor);
        }

        Actividad::registrar(
            $request,
            'USUARIO_CREADO',
            sprintf('%s creó a %s (%s)', $user['nombre'] ?? 'Usuario', $nombre, $rol),
            $comercioId,
            'usuario',
            $id
        );

        $nuevoFila = $this->obtenerUno($id);
        $nuevo = self::usuario($nuevoFila ?? ['usuario_id' => $id, 'nombreu' => $usuario, 'nombre' => $nombre, 'rol' => $rol, 'estado' => 'ACTIVO']);

        $respuesta = ($temporal === null ? $nuevo : $nuevo + ['password_temporal' => $temporal]) + ['p_id_generado' => $id];

        return Response::ok($respuesta, null, 201);
    }

    public function editar(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $actual = $this->buscar($user, (int) ($params['id'] ?? 0));
        $b = $request->getParsedBody();
        $rol = (string) ($b['rol'] ?? '');

        if ($rol !== '' && $rol !== $actual['rol']) {
            $this->exigirAdministra($user, $rol);
        }

        $targetId = (int) $actual['usuario_id'];
        $nombre = trim((string) ($b['nombre'] ?? $actual['nombre'] ?? ''));
        $email = trim((string) ($b['email'] ?? $actual['email'] ?? '')) ?: null;
        $telefono = trim((string) ($b['telefono'] ?? $actual['telefono'] ?? '')) ?: null;
        $asignadoPor = (int) ($user['usuario_id'] ?? 0) ?: null;

        try {
            $this->sp->call('sp_usuarios_editar', [
                $targetId,
                $nombre,
                $email ?? '',
                $telefono ?? '',
                $rol,
                $asignadoPor ?? 0,
            ]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $crud->editarUsuario($targetId, $nombre, $email, $telefono, $rol, $asignadoPor);
            } else {
                $this->editarPdo($targetId, $nombre, $email, $telefono, $rol, $asignadoPor);
            }
        }

        Actividad::registrar(
            $request,
            'USUARIO_EDITADO',
            sprintf('%s editó a %s', $user['nombre'] ?? 'Usuario', $actual['nombre'] ?? $actual['nombreu']),
            $actual['comercio_id'] === null ? null : (int) $actual['comercio_id'],
            'usuario',
            $targetId
        );

        return Response::ok(self::usuario($this->buscar($user, $targetId)));
    }

    public function cambiarEstado(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $actual = $this->buscar($user, (int) ($params['id'] ?? 0));
        $estado = strtoupper((string) ($request->getParsedBody()['estado'] ?? ''));

        if (!in_array($estado, ['ACTIVO', 'BLOQUEADO', 'BAJA'], true)) {
            throw new ValidationException('Estado inválido.', ['estado' => 'ACTIVO, BLOQUEADO o BAJA']);
        }

        $targetId = (int) $actual['usuario_id'];
        try {
            $this->sp->call('sp_usuarios_cambiar_estado', [$targetId, $estado]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $crud->cambiarEstadoUsuario($targetId, $estado);
            } else {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare('UPDATE usuarios SET estado = :e, activo = :a WHERE usuario_id = :id');
                $stmt->execute([
                    'e'  => $estado,
                    'a'  => $estado === 'ACTIVO' ? 1 : 0,
                    'id' => $targetId,
                ]);
            }
        }

        Actividad::registrar(
            $request,
            'USUARIO_ESTADO',
            sprintf('%s pasó a %s a %s', $user['nombre'] ?? 'Usuario', $actual['nombre'] ?? $actual['nombreu'], $estado),
            $actual['comercio_id'] === null ? null : (int) $actual['comercio_id'],
            'usuario',
            $targetId
        );

        return Response::ok(self::usuario($this->buscar($user, $targetId)));
    }

    public function nuevaPassword(Request $request, array $params): Response
    {
        $user = $request->getAttribute('user') ?? [];
        $actual = $this->buscar($user, (int) ($params['id'] ?? 0));
        $temporal = self::claveTemporal();
        $hash = password_hash($temporal, PASSWORD_DEFAULT);
        $targetId = (int) $actual['usuario_id'];

        try {
            $this->sp->call('sp_usuarios_cambiar_password', [$targetId, $hash]);
        } catch (\Throwable) {
            $crud = new SpCrudAdapter($this->sp);
            if ($crud->disponible()) {
                $crud->actualizarPasswordUsuario($targetId, $hash);
            } else {
                $pdo = Database::getConnection();
                $stmt = $pdo->prepare('UPDATE usuarios SET password_hash = :p WHERE usuario_id = :id');
                $stmt->execute(['p' => $hash, 'id' => $targetId]);
            }
        }

        Actividad::registrar(
            $request,
            'USUARIO_PASSWORD',
            sprintf('%s generó una contraseña nueva para %s', $user['nombre'] ?? 'Usuario', $actual['nombre'] ?? $actual['nombreu']),
            $actual['comercio_id'] === null ? null : (int) $actual['comercio_id'],
            'usuario',
            $targetId
        );

        return Response::ok(['password_temporal' => $temporal]);
    }

    private function crearPdo(
        string $usuario,
        string $passwordHash,
        string $nombre,
        ?string $email,
        ?string $telefono,
        ?int $comercioId,
        string $rol,
        ?int $asignadoPor
    ): int {
        $pdo = Database::getConnection();
        $uNotDel = SchemaInspector::notDeleted('usuarios', '', $pdo);
        $rNotDel = SchemaInspector::notDeleted('roles', '', $pdo);

        $stmtCheck = $pdo->prepare("SELECT 1 FROM usuarios WHERE LOWER(nombreu) = ? AND {$uNotDel} LIMIT 1");
        $stmtCheck->execute([$usuario]);
        if ($stmtCheck->fetchColumn() !== false) {
            throw new ConflictException('Ese nombre de usuario ya existe. Probá con otro.', 'USUARIO_REPETIDO', ['usuario' => 'Ya existe']);
        }

        $stmtRol = $pdo->prepare("SELECT rol_id FROM roles WHERE nombre = ? AND {$rNotDel} LIMIT 1");
        $stmtRol->execute([$rol]);
        $rolId = $stmtRol->fetchColumn();
        if ($rolId === false) {
            throw new ValidationException('Ese rol no existe en la base.', ['rol' => 'Rol inexistente']);
        }

        $hasNombre = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
        $hasEmail = SchemaInspector::hasColumn('usuarios', 'email', $pdo);
        $hasBorrado = SchemaInspector::hasColumn('usuarios', 'borrado', $pdo);

        $pdo->beginTransaction();
        try {
            $cols = ['nombreu', 'password_hash', 'telefono', 'comercio_id', 'estado', 'activo'];
            $vals = [$usuario, $passwordHash, $telefono, $comercioId, 'ACTIVO', 1];
            if ($hasNombre) {
                $cols[] = 'nombre';
                $vals[] = $nombre;
            }
            if ($hasEmail) {
                $cols[] = 'email';
                $vals[] = $email;
            }
            if ($hasBorrado) {
                $cols[] = 'borrado';
                $vals[] = 0;
            }

            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            try {
                $stmtIns = $pdo->prepare('INSERT INTO usuarios (' . implode(', ', $cols) . ") VALUES ({$placeholders})");
                $stmtIns->execute($vals);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new ConflictException('Ese nombre de usuario ya existe. Probá con otro.', 'USUARIO_REPETIDO', ['usuario' => 'Ya existe']);
                }
                throw $e;
            }

            $id = (int) $pdo->lastInsertId();

            $urCols = ['usuario_id', 'rol_id', 'asignado_por'];
            $urVals = [$id, (int) $rolId, $asignadoPor];
            if (SchemaInspector::hasColumn('usuario_roles', 'borrado', $pdo)) {
                $urCols[] = 'borrado';
                $urVals[] = 0;
            }
            $urPlaceholders = implode(', ', array_fill(0, count($urCols), '?'));
            $stmtUr = $pdo->prepare('INSERT INTO usuario_roles (' . implode(', ', $urCols) . ") VALUES ({$urPlaceholders})");
            $stmtUr->execute($urVals);

            $pdo->commit();

            if (!$hasNombre || !$hasEmail) {
                LocalStore::setUsuarioMeta($id, array_filter([
                    'nombre' => !$hasNombre ? $nombre : null,
                    'email'  => !$hasEmail ? $email : null,
                ], static fn ($v) => $v !== null));
            }

            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function editarPdo(
        int $usuarioId,
        string $nombre,
        ?string $email,
        ?string $telefono,
        string $rol,
        ?int $asignadoPor
    ): void {
        $pdo = Database::getConnection();
        $hasNombre = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
        $hasEmail = SchemaInspector::hasColumn('usuarios', 'email', $pdo);
        $urHasBorrado = SchemaInspector::hasColumn('usuario_roles', 'borrado', $pdo);
        $rNotDel = SchemaInspector::notDeleted('roles', '', $pdo);

        $pdo->beginTransaction();
        try {
            $sets = ['telefono = ?'];
            $vals = [$telefono];
            if ($hasNombre) {
                $sets[] = 'nombre = ?';
                $vals[] = $nombre;
            }
            if ($hasEmail) {
                $sets[] = 'email = ?';
                $vals[] = $email;
            }
            $vals[] = $usuarioId;

            $stmt = $pdo->prepare('UPDATE usuarios SET ' . implode(', ', $sets) . ' WHERE usuario_id = ?');
            $stmt->execute($vals);

            if ($rol !== '') {
                $stmtRol = $pdo->prepare("SELECT rol_id FROM roles WHERE nombre = ? AND {$rNotDel} LIMIT 1");
                $stmtRol->execute([$rol]);
                $rolId = $stmtRol->fetchColumn();
                if ($rolId === false) {
                    throw new ValidationException('Ese rol no existe en la base.', ['rol' => 'Rol inexistente']);
                }
                $rolIdInt = (int) $rolId;

                if ($urHasBorrado) {
                    $pdo->prepare('UPDATE usuario_roles SET borrado = 1 WHERE usuario_id = ? AND rol_id <> ?')
                        ->execute([$usuarioId, $rolIdInt]);
                    $stmtEx = $pdo->prepare('SELECT 1 FROM usuario_roles WHERE usuario_id = ? AND rol_id = ? LIMIT 1');
                    $stmtEx->execute([$usuarioId, $rolIdInt]);
                    if ($stmtEx->fetchColumn() !== false) {
                        $pdo->prepare('UPDATE usuario_roles SET borrado = 0, asignado_por = ? WHERE usuario_id = ? AND rol_id = ?')
                            ->execute([$asignadoPor, $usuarioId, $rolIdInt]);
                    } else {
                        $pdo->prepare('INSERT INTO usuario_roles (usuario_id, rol_id, asignado_por, borrado) VALUES (?, ?, ?, 0)')
                            ->execute([$usuarioId, $rolIdInt, $asignadoPor]);
                    }
                } else {
                    $pdo->prepare('DELETE FROM usuario_roles WHERE usuario_id = ? AND rol_id <> ?')
                        ->execute([$usuarioId, $rolIdInt]);
                    $stmtEx = $pdo->prepare('SELECT 1 FROM usuario_roles WHERE usuario_id = ? AND rol_id = ? LIMIT 1');
                    $stmtEx->execute([$usuarioId, $rolIdInt]);
                    if ($stmtEx->fetchColumn() === false) {
                        $pdo->prepare('INSERT INTO usuario_roles (usuario_id, rol_id, asignado_por) VALUES (?, ?, ?)')
                            ->execute([$usuarioId, $rolIdInt, $asignadoPor]);
                    }
                }
            }

            $pdo->commit();

            if (!$hasNombre || !$hasEmail) {
                $meta = [];
                if (!$hasNombre) {
                    $meta['nombre'] = $nombre;
                }
                if (!$hasEmail) {
                    $meta['email'] = $email;
                }
                LocalStore::setUsuarioMeta($usuarioId, $meta);
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listarPdo(
        int $usuarioId,
        ?int $comercioId,
        string $rolFiltro,
        string $estado,
        string $q,
        int $limite,
        int $offset
    ): array {
        try {
            $pdo = Database::getConnection();
        } catch (\Throwable) {
            return [];
        }

        $uNotDel = SchemaInspector::notDeleted('usuarios', 'u', $pdo);
        $urNotDel = SchemaInspector::notDeleted('usuario_roles', 'ur', $pdo);
        $rNotDel = SchemaInspector::notDeleted('roles', 'r', $pdo);
        $hasNombre = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
        $hasEmail = SchemaInspector::hasColumn('usuarios', 'email', $pdo);
        $hasUltimo = SchemaInspector::hasColumn('usuarios', 'ultimo_acceso', $pdo);

        $colNombre = $hasNombre ? 'u.nombre' : 'NULL AS nombre';
        $colEmail = $hasEmail ? 'u.email' : 'NULL AS email';
        $colUltimo = $hasUltimo ? 'u.ultimo_acceso' : 'NULL AS ultimo_acceso';

        $where = [$uNotDel];
        $params = [];
        if ($usuarioId > 0) {
            $where[] = 'u.usuario_id = :uid';
            $params['uid'] = $usuarioId;
        }
        if ($comercioId !== null && $comercioId > 0) {
            $where[] = 'u.comercio_id = :cid';
            $params['cid'] = $comercioId;
        }
        if ($estado !== '') {
            $where[] = 'u.estado = :estado';
            $params['estado'] = $estado;
        }

        $whereSql = implode(' AND ', $where);
        $sql = "
            SELECT u.usuario_id, u.nombreu, {$colNombre}, {$colEmail}, u.telefono, u.estado, {$colUltimo}, u.creado_en,
                   (SELECT r.nombre FROM usuario_roles ur JOIN roles r ON r.rol_id = ur.rol_id
                    WHERE ur.usuario_id = u.usuario_id AND {$urNotDel} AND {$rNotDel}
                    ORDER BY r.rol_id LIMIT 1) AS rol,
                   c.comercio_id, c.nombre AS comercio_nombre
            FROM usuarios u
            LEFT JOIN comercios c ON c.comercio_id = u.comercio_id
            WHERE {$whereSql}
            ORDER BY (CASE WHEN u.estado = 'ACTIVO' THEN 0 ELSE 1 END) ASC, u.nombreu ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        $metaAll = (!$hasNombre || !$hasEmail || !$hasUltimo) ? LocalStore::allUsuariosMeta() : [];
        $filtradas = [];
        $qLower = mb_strtolower($q);

        foreach ($rows as $row) {
            $uidKey = (string) ($row['usuario_id'] ?? '');
            $meta = $metaAll[$uidKey] ?? [];
            if (!$hasNombre && !empty($meta['nombre'])) {
                $row['nombre'] = $meta['nombre'];
            }
            if (!$hasEmail && array_key_exists('email', $meta)) {
                $row['email'] = $meta['email'];
            }
            if (!$hasUltimo && !empty($meta['ultimo_acceso'])) {
                $row['ultimo_acceso'] = $meta['ultimo_acceso'];
            }

            if ($rolFiltro !== '' && ($row['rol'] ?? '') !== $rolFiltro) {
                continue;
            }
            if ($qLower !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($row['nombreu'] ?? ''),
                    (string) ($row['nombre'] ?? ''),
                    (string) ($row['email'] ?? ''),
                    (string) ($row['comercio_nombre'] ?? ''),
                ]));
                if (!str_contains($haystack, $qLower)) {
                    continue;
                }
            }
            $filtradas[] = $row;
        }

        $total = count($filtradas);
        $slice = array_slice($filtradas, max(0, $offset), max(1, $limite));
        foreach ($slice as &$item) {
            $item['total'] = $total;
        }
        unset($item);

        return $slice;
    }

    private function obtenerUno(int $id): ?array
    {
        try {
            $fila = $this->sp->callSingle('sp_usuarios_listar', [$id, 0, '', '', '', 1, 0]);
            if ($fila !== null) {
                return $fila;
            }
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        $filas = $crud->disponible()
            ? $crud->listarUsuarios($id, null, '', '', '', 1, 0)
            : $this->listarPdo($id, null, '', '', '', 1, 0);
        return $filas[0] ?? null;
    }

    private function buscar(array $user, int $id): array
    {
        $fila = $this->obtenerUno($id);
        $puede = $fila !== null && $id !== (int) ($user['usuario_id'] ?? 0)
            && (($user['rol'] ?? '') === 'superadmin' || in_array($fila['rol'] ?? '', self::ADMINISTRA[$user['rol'] ?? ''] ?? [], true))
            && (Acceso::esEnte($user) || (int) ($fila['comercio_id'] ?? 0) === (int) ($user['comercio_id'] ?? 0));

        if (!$puede) {
            throw new NotFoundException('No existe ese usuario o no lo podés administrar.', 'NO_ENCONTRADO');
        }
        return $fila;
    }

    private function exigirAdministra(array $user, string $rol): void
    {
        $permitidos = ($user['rol'] ?? '') === 'superadmin'
            ? ['superadmin', 'admin_ente', 'encargado', 'empleado']
            : (self::ADMINISTRA[$user['rol'] ?? ''] ?? []);

        if (!in_array($rol, $permitidos, true)) {
            throw new ForbiddenException('No podés asignar ese rol.', 'ROL_NO_AUTORIZADO', ['permitidos' => $permitidos]);
        }
    }

    private static function claveTemporal(): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $res = '';
        for ($i = 0; $i < 12; $i++) {
            $res .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $res;
    }

    public static function usuario(array $f): array
    {
        return [
            'id'            => (int) ($f['usuario_id'] ?? 0),
            'usuario'       => $f['nombreu'] ?? '',
            'nombre'        => $f['nombre'] ?? ($f['nombreu'] ?? ''),
            'email'         => $f['email'] ?? null,
            'telefono'      => $f['telefono'] ?? null,
            'rol'           => $f['rol'] ?? '',
            'estado'        => $f['estado'] ?? '',
            'comercio'      => empty($f['comercio_id']) ? null : [
                'id'     => (int) $f['comercio_id'],
                'nombre' => $f['comercio_nombre'] ?? '',
            ],
            'ultimo_acceso' => Formato::fecha($f['ultimo_acceso'] ?? null),
            'creado_el'     => Formato::fecha($f['creado_en'] ?? null),
        ];
    }
}
