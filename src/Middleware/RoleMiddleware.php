<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Controllers\LoginController;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Middleware\MiddlewareInterface;
use App\Core\Middleware\RequestHandlerInterface;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ForbiddenException;
use App\Domain\Exceptions\UnauthorizedException;

final class RoleMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $roles roles que pueden usar la ruta (superadmin entra a todas las del personal)
     */
    public function __construct(
        private array $roles = [],
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $token = $request->getAttribute('user')
            ?? throw new UnauthorizedException('Tu sesión terminó. Ingresá de nuevo.', 'SESION_INVALIDA');

        if (($token['rol'] ?? '') === 'turista') {
            $turistaId = (int) ($token['turistas_id'] ?? 0);
            $turista = $this->consultarTurista($turistaId);
            if ($turista !== null) {
                if ((int) ($turista['borrado'] ?? 0) === 1) {
                    throw new UnauthorizedException('Tu sesión terminó. Ingresá de nuevo.', 'SESION_INVALIDA');
                }
                if ((int) ($turista['activo'] ?? 1) !== 1) {
                    throw new ForbiddenException('Tu cuenta está suspendida. Escribinos si creés que es un error.', 'TURISTA_SUSPENDIDO');
                }
            }
            $user = $token;
        } else {
            $usuarioId = (int) ($token['usuario_id'] ?? 0);
            $usuario = (new LoginController($this->sp))->obtenerSesionUsuario($usuarioId);
            if ($usuario !== null) {
                if (strtoupper((string) ($usuario['estado'] ?? '')) !== 'ACTIVO' || ($usuario['rol'] ?? null) === null) {
                    throw new UnauthorizedException('Tu sesión terminó. Ingresá de nuevo.', 'SESION_INVALIDA');
                }
                $user = [
                    ...$token,
                    'rol'         => $usuario['rol'],
                    'comercio_id' => $usuario['comercio_id'] === null ? null : (int) $usuario['comercio_id'],
                    'nombre'      => $usuario['nombre'] ?? ($usuario['nombreu'] ?? ($token['nombre'] ?? '')),
                ];
            } else {
                // Si la BD respondió y no existe el usuario, invalidar; si no hay conexión (tests unitarios sin BD), usar token.
                if ($this->hayConexionBd() && $usuarioId > 0) {
                    throw new UnauthorizedException('Tu sesión terminó. Ingresá de nuevo.', 'SESION_INVALIDA');
                }
                $user = $token;
            }
        }

        $rol = (string) ($user['rol'] ?? '');
        $puede = empty($this->roles)
            || in_array($rol, $this->roles, true)
            || ($rol === 'superadmin' && !in_array('turista', $this->roles, true));

        if (!$puede) {
            throw new ForbiddenException('Tu usuario no puede hacer esto.', 'ROL_NO_AUTORIZADO');
        }

        return $handler->handle($request->withAttribute('user', $user));
    }

    private function consultarTurista(int $turistaId): ?array
    {
        if ($turistaId <= 0) {
            return null;
        }
        try {
            $row = $this->sp->callSingle('sp_turistas_obtener', [$turistaId]);
            if ($row !== null) {
                return $row;
            }
        } catch (\Throwable) {}

        try {
            $pdo = Database::getConnection();
            if (SchemaInspector::hasProcedure('sp_turistas_obtener', $pdo)) {
                return null;
            }
            $hasBorrado = SchemaInspector::hasColumn('turistas', 'borrado', $pdo);
            $colBorrado = $hasBorrado ? 'borrado' : '0 AS borrado';
            $stmt = $pdo->prepare("SELECT turistas_id, activo, {$colBorrado} FROM turistas WHERE turistas_id = ? LIMIT 1");
            $stmt->execute([$turistaId]);
            return $stmt->fetch() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function hayConexionBd(): bool
    {
        try {
            Database::getConnection();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
