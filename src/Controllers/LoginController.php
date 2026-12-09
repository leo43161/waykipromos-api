<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Env;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ForbiddenException;
use App\Domain\Exceptions\InternalServerErrorException;
use App\Domain\Exceptions\UnauthorizedException;
use App\Domain\Exceptions\ValidationException;
use App\Services\JwtService;
use App\Support\ApiException;
use App\Support\Formato;
use App\Support\LocalStore;

final class LoginController
{
    private const VENTANA_MINUTOS = 15;
    private const MAX_FALLIDOS_USUARIO = 5;
    private const MAX_FALLIDOS_IP = 20;
    private const HORAS_SESION = 12;
    private const HASH_FALSO = '$2y$10$abcdefghijklmnopqrstuu';

    public function __construct(
        private ?StoredProcedureCaller $sp = null,
        private ?JwtService $jwt = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
        $this->jwt ??= new JwtService();
    }

    public function ingresar(Request $request): Response
    {
        $b = $request->getParsedBody();
        $usuario = strtolower(trim((string) ($b['usuario'] ?? $b['nombreu'] ?? $b['email'] ?? '')));
        $password = (string) ($b['password'] ?? '');

        if ($usuario === '' || $password === '') {
            throw new ValidationException('Completá usuario y contraseña.', array_filter([
                'usuario'  => $usuario === '' ? 'Requerido' : null,
                'password' => $password === '' ? 'Requerido' : null,
            ]));
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        $intentos = $this->contarIntentosFallidos($usuario, $ip);
        if (
            $intentos['fallidos_usuario'] >= self::MAX_FALLIDOS_USUARIO
            || $intentos['fallidos_ip'] >= self::MAX_FALLIDOS_IP
        ) {
            throw new ApiException(429, 'Demasiados intentos. Esperá 15 minutos y probá de nuevo.', 'DEMASIADOS_INTENTOS');
        }

        $u = $this->buscarUsuarioPorIdentificador($usuario);
        $claveOk = password_verify($password, (string) ($u['password_hash'] ?? self::HASH_FALSO));

        if ($u === null || !$claveOk) {
            $this->registrarIntento($usuario, $ip, false, null);
            throw new UnauthorizedException('Usuario o contraseña incorrectos.', 'CREDENCIALES_INVALIDAS');
        }

        if (strtoupper((string) ($u['estado'] ?? '')) !== 'ACTIVO') {
            $this->registrarIntento($usuario, $ip, false, null);
            throw new ForbiddenException('Tu usuario está bloqueado. Pedile al Ente que lo habilite.', 'USUARIO_BLOQUEADO');
        }

        $usuarioId = (int) $u['usuario_id'];
        $this->registrarIntento($usuario, $ip, true, $usuarioId);

        if (password_needs_rehash((string) $u['password_hash'], PASSWORD_DEFAULT)) {
            $this->actualizarPasswordHash($usuarioId, password_hash($password, PASSWORD_DEFAULT));
        }

        $sesion = $this->obtenerSesionUsuario($usuarioId, $u);
        if ($sesion === null || empty($sesion['rol'])) {
            throw new ForbiddenException('Tu usuario no tiene un rol asignado. Pedile al Ente que lo configure.', 'ROL_NO_AUTORIZADO');
        }

        $expira = time() + self::HORAS_SESION * 3600;
        $secret = (string) Env::get('JWT_SECRET', '');
        if (strlen($secret) < 32) {
            throw new InternalServerErrorException('Configuración de seguridad JWT incompleta en el servidor.');
        }

        $token = $this->jwt->encode([
            'sub'         => 'usr_' . $usuarioId,
            'usuario_id'  => $usuarioId,
            'rol'         => (string) $sesion['rol'],
            'comercio_id' => ($sesion['comercio_id'] ?? null) === null ? null : (int) $sesion['comercio_id'],
            'iat'         => time(),
            'exp'         => $expira,
        ], $secret);

        return Response::ok([
            'token'     => $token,
            'expira_el' => Formato::fecha(date('Y-m-d H:i:s', $expira)),
            'usuario'   => self::usuario($sesion),
        ]);
    }

    public function sesion(Request $request): Response
    {
        $usuarioId = (int) ($request->getAttribute('user')['usuario_id'] ?? 0);
        $sesion = $this->obtenerSesionUsuario($usuarioId);
        if ($sesion === null) {
            throw new UnauthorizedException('Tu sesión terminó. Ingresá de nuevo.', 'SESION_INVALIDA');
        }
        return Response::ok(self::usuario($sesion));
    }

    public function cambiarPassword(Request $request): Response
    {
        $b = $request->getParsedBody();
        $actual = (string) ($b['actual'] ?? '');
        $nueva = (string) ($b['nueva'] ?? '');

        if (mb_strlen($nueva) < 10) {
            throw new ValidationException('La contraseña nueva tiene que tener al menos 10 caracteres.', ['nueva' => 'Mínimo 10 caracteres']);
        }

        $usuarioId = (int) ($request->getAttribute('user')['usuario_id'] ?? 0);
        $u = $this->buscarUsuarioPorId($usuarioId);
        if ($u === null || !password_verify($actual, (string) ($u['password_hash'] ?? ''))) {
            throw new ValidationException('La contraseña actual no es correcta.', ['actual' => 'Incorrecta'], 'PASSWORD_ACTUAL_INCORRECTA');
        }

        $this->actualizarPasswordHash($usuarioId, password_hash($nueva, PASSWORD_DEFAULT));
        return Response::ok(['mensaje' => 'Cambiaste tu contraseña.']);
    }

    /**
     * Consulta la sesión viva de un usuario (reutilizable desde RoleMiddleware).
     */
    public function obtenerSesionUsuario(int $usuarioId, ?array $uBase = null): ?array
    {
        if ($usuarioId <= 0) {
            return null;
        }

        try {
            $sesion = $this->sp->callSingle('sp_usuarios_sesion', [$usuarioId]);
            if ($sesion !== null) {
                return $this->completarMetadataUsuario($sesion);
            }
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            return $crud->obtenerSesionUsuario($usuarioId, $uBase);
        }

        try {
            $pdo = Database::getConnection();
            $hasNombre = SchemaInspector::hasColumn('usuarios', 'nombre', $pdo);
            $hasEmail = SchemaInspector::hasColumn('usuarios', 'email', $pdo);
            $hasUltimo = SchemaInspector::hasColumn('usuarios', 'ultimo_acceso', $pdo);
            $uNotDel = SchemaInspector::notDeleted('usuarios', 'u', $pdo);
            $cNotDel = SchemaInspector::notDeleted('comercios', 'c', $pdo);
            $urNotDel = SchemaInspector::notDeleted('usuario_roles', 'ur', $pdo);
            $rNotDel = SchemaInspector::notDeleted('roles', 'r', $pdo);

            $selectNombre = $hasNombre ? 'u.nombre' : 'NULL AS nombre';
            $selectEmail = $hasEmail ? 'u.email' : 'NULL AS email';
            $selectUltimo = $hasUltimo ? 'u.ultimo_acceso' : 'NULL AS ultimo_acceso';

            $sql = "
                SELECT u.usuario_id, u.nombreu, {$selectNombre}, {$selectEmail}, u.telefono, u.estado, {$selectUltimo},
                       (SELECT r.nombre FROM usuario_roles ur
                        JOIN roles r ON r.rol_id = ur.rol_id
                        WHERE ur.usuario_id = u.usuario_id AND {$urNotDel} AND r.activo = 1 AND {$rNotDel}
                        ORDER BY r.rol_id LIMIT 1) AS rol,
                       c.comercio_id, c.nombre AS comercio_nombre,
                       c.estado_autorizacion AS comercio_estado,
                       c.observaciones_autorizacion AS comercio_motivo
                FROM usuarios u
                LEFT JOIN comercios c ON c.comercio_id = u.comercio_id AND {$cNotDel}
                WHERE u.usuario_id = :id AND {$uNotDel}
                LIMIT 1
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['id' => $usuarioId]);
            $row = $stmt->fetch() ?: null;
            if ($row !== null) {
                return $this->completarMetadataUsuario($row);
            }
        } catch (\Throwable) {}

        return null;
    }

    /**
     * @return array{fallidos_usuario: int, fallidos_ip: int}
     */
    private function contarIntentosFallidos(string $usuario, string $ip): array
    {
        try {
            $f = $this->sp->callSingle('sp_login_intentos_fallidos', [$usuario, $ip, self::VENTANA_MINUTOS]);
            if ($f !== null) {
                return [
                    'fallidos_usuario' => (int) ($f['fallidos_usuario'] ?? 0),
                    'fallidos_ip'      => (int) ($f['fallidos_ip'] ?? 0),
                ];
            }
        } catch (\Throwable) {}

        return LocalStore::contarIntentosFallidos($usuario, $ip, self::VENTANA_MINUTOS);
    }

    private function registrarIntento(string $usuario, string $ip, bool $exito, ?int $usuarioId): void
    {
        $registradoEnBd = false;
        try {
            $this->sp->call('sp_login_intento_registrar', [$usuario, $ip, $exito ? 1 : 0, $usuarioId]);
            $registradoEnBd = true;
        } catch (\Throwable) {}

        if (!$registradoEnBd) {
            LocalStore::registrarIntentoLogin($usuario, $ip, $exito);
            if ($exito && $usuarioId !== null && $usuarioId > 0) {
                $ahora = date('Y-m-d H:i:s');
                $crud = new SpCrudAdapter($this->sp);
                if ($crud->disponible()) {
                    LocalStore::setUsuarioMeta($usuarioId, ['ultimo_acceso' => $ahora]);
                    return;
                }
                try {
                    $pdo = Database::getConnection();
                    if (SchemaInspector::hasColumn('usuarios', 'ultimo_acceso', $pdo)) {
                        $stmt = $pdo->prepare('UPDATE usuarios SET ultimo_acceso = ? WHERE usuario_id = ?');
                        $stmt->execute([$ahora, $usuarioId]);
                    } else {
                        LocalStore::setUsuarioMeta($usuarioId, ['ultimo_acceso' => $ahora]);
                    }
                } catch (\Throwable) {
                    LocalStore::setUsuarioMeta($usuarioId, ['ultimo_acceso' => $ahora]);
                }
            }
        }
    }

    private function buscarUsuarioPorIdentificador(string $identificador): ?array
    {
        try {
            $u = $this->sp->callSingle('sp_usuarios_obtener_por_nombreu', [$identificador]);
            if ($u !== null) {
                return $u;
            }
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            return $crud->buscarUsuarioPorIdentificador($identificador);
        }

        try {
            $pdo = Database::getConnection();
            $notDel = SchemaInspector::notDeleted('usuarios', '', $pdo);
            $hasEmail = SchemaInspector::hasColumn('usuarios', 'email', $pdo);

            if ($hasEmail) {
                $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE (LOWER(nombreu) = :u OR LOWER(email) = :e) AND {$notDel} LIMIT 1");
                $stmt->execute(['u' => $identificador, 'e' => $identificador]);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE LOWER(nombreu) = :u AND {$notDel} LIMIT 1");
                $stmt->execute(['u' => $identificador]);
            }
            $u = $stmt->fetch() ?: null;

            if ($u === null && str_contains($identificador, '@')) {
                $alias = strtolower(explode('@', $identificador)[0]);
                $stmt2 = $pdo->prepare("SELECT * FROM usuarios WHERE LOWER(nombreu) = :u AND {$notDel} LIMIT 1");
                $stmt2->execute(['u' => $alias]);
                $u = $stmt2->fetch() ?: null;
            }

            return $u;
        } catch (\Throwable) {
            return null;
        }
    }

    private function buscarUsuarioPorId(int $usuarioId): ?array
    {
        if ($usuarioId <= 0) {
            return null;
        }
        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            return $crud->obtenerUsuarioPorId($usuarioId);
        }
        try {
            $pdo = Database::getConnection();
            $notDel = SchemaInspector::notDeleted('usuarios', '', $pdo);
            $stmt = $pdo->prepare("SELECT * FROM usuarios WHERE usuario_id = :id AND {$notDel} LIMIT 1");
            $stmt->execute(['id' => $usuarioId]);
            return $stmt->fetch() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function actualizarPasswordHash(int $usuarioId, string $hash): void
    {
        try {
            $this->sp->call('sp_usuarios_cambiar_password', [$usuarioId, $hash]);
            return;
        } catch (\Throwable) {}

        $crud = new SpCrudAdapter($this->sp);
        if ($crud->disponible()) {
            $crud->actualizarPasswordUsuario($usuarioId, $hash);
            return;
        }

        $pdo = Database::getConnection();
        $notDel = SchemaInspector::notDeleted('usuarios', '', $pdo);
        $stmt = $pdo->prepare("UPDATE usuarios SET password_hash = :h WHERE usuario_id = :id AND {$notDel}");
        $stmt->execute(['h' => $hash, 'id' => $usuarioId]);
    }

    private function completarMetadataUsuario(array $row): array
    {
        $id = (int) ($row['usuario_id'] ?? 0);
        if ($id <= 0) {
            return $row;
        }
        $meta = LocalStore::getUsuarioMeta($id);
        if (empty($row['nombre']) && !empty($meta['nombre'])) {
            $row['nombre'] = $meta['nombre'];
        }
        if (($row['email'] ?? null) === null && !empty($meta['email'])) {
            $row['email'] = $meta['email'];
        }
        if (($row['ultimo_acceso'] ?? null) === null && !empty($meta['ultimo_acceso'])) {
            $row['ultimo_acceso'] = $meta['ultimo_acceso'];
        }
        return $row;
    }

    public static function usuario(?array $sesion): array
    {
        if ($sesion === null) {
            return [];
        }
        return [
            'id'            => (int) ($sesion['usuario_id'] ?? 0),
            'usuario'       => $sesion['nombreu'] ?? '',
            'nombre'        => $sesion['nombre'] ?? ($sesion['nombreu'] ?? ''),
            'email'         => $sesion['email'] ?? null,
            'rol'           => $sesion['rol'] ?? '',
            'comercio'      => empty($sesion['comercio_id']) ? null : [
                'id'            => (int) $sesion['comercio_id'],
                'nombre'        => $sesion['comercio_nombre'] ?? '',
                'estado'        => $sesion['comercio_estado'] ?? 'AUTORIZADO',
                'motivo_estado' => $sesion['comercio_motivo'] ?? null,
            ],
            'ultimo_acceso' => Formato::fecha($sesion['ultimo_acceso'] ?? null),
        ];
    }
}
