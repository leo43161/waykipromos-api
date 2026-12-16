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
use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\ForbiddenException;
use App\Domain\Exceptions\HttpException;
use App\Domain\Exceptions\InternalServerErrorException;
use App\Domain\Exceptions\UnauthorizedException;
use App\Domain\Exceptions\ValidationException;
use App\Services\GoogleAuthService;
use App\Services\JwtService;
use App\Support\Formato;

class AuthController
{
    public function __construct(
        private StoredProcedureCaller $sp = new StoredProcedureCaller(),
        private JwtService $jwt = new JwtService(),
        private GoogleAuthService $googleAuth = new GoogleAuthService()
    ) {}

    /**
     * POST /api/v1/auth/google
     * Autenticación federada para turistas móviles.
     */
    public function googleLogin(Request $request): Response
    {
        $body = $request->getParsedBody();
        $idToken = (string) ($body['id_token'] ?? $body['credential'] ?? '');

        if ($idToken === '') {
            throw new ValidationException('El parámetro id_token es obligatorio', ['campo' => 'id_token']);
        }

        $googleProfile = $this->googleAuth->verifyIdToken($idToken);

        $googleSub = (string) $googleProfile['sub'];
        $email     = (string) ($googleProfile['email'] ?? '');
        $nombre    = (string) ($googleProfile['given_name'] ?? $googleProfile['name'] ?? 'Turista');
        $apellido  = (string) ($googleProfile['family_name'] ?? '');
        $nombreCompleto = (string) ($googleProfile['name'] ?? trim($nombre . ' ' . $apellido));
        $fotoUrl   = (string) ($googleProfile['picture'] ?? '');

        // 1. Buscar o crear turista en la base huakipromo (SP con fallback PDO solo en entornos sin SPs)
        $turista = null;
        try {
            $turista = $this->sp->callSingle('sp_turistas_obtener_por_google_sub', [$googleSub]);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ((new SpCrudAdapter($this->sp))->disponible()) {
                throw $e;
            }
            $pdo = Database::getConnection();
            $notDel = SchemaInspector::notDeleted('turistas', '', $pdo);
            $stmt = $pdo->prepare("SELECT * FROM turistas WHERE google_sub = :sub AND {$notDel} LIMIT 1");
            $stmt->execute(['sub' => $googleSub]);
            $turista = $stmt->fetch() ?: null;
        }

        if ($turista !== null && (int) ($turista['borrado'] ?? 0) === 0 && (int) ($turista['activo'] ?? 1) !== 1) {
            throw new ForbiddenException('Tu cuenta está suspendida. Escribinos si creés que es un error.', 'TURISTA_SUSPENDIDO');
        }

        $ahora = date('Y-m-d H:i:s');
        $tyc = self::resolverFechaTyc($body, $ahora);

        if ($turista === null) {
            try {
                // Alta de nuevo turista (sp_turistas_crear recibe 9 o 10 parámetros IN según p_tyc + 1 OUT)
                $crearParams = [
                    $googleSub,
                    $email,
                    1, // email_verified
                    $nombreCompleto,
                    $fotoUrl,
                    $nombre,
                    $apellido,
                    $ahora, // p_creado_en
                    $ahora, // p_ultimo_acceso
                ];
                if (SchemaInspector::procedureHasParameter('sp_turistas_crear', 'p_tyc', true)) {
                    $crearParams[] = $tyc;
                }
                $nuevoId = $this->sp->callWithOut('sp_turistas_crear', $crearParams);
                $turistaId = (int) $nuevoId;
            } catch (ConflictException $dup) {
                $borradoId = $this->buscarTuristaBorradoPorGoogleSub($googleSub);
                if ($borradoId === null) {
                    throw $dup;
                }
                $turistaId = $borradoId;
                $this->sp->call('sp_turistas_actualizar', [
                    $turistaId,
                    $googleSub,
                    $email,
                    1,
                    $nombreCompleto,
                    $fotoUrl,
                    $nombre,
                    $apellido,
                    $ahora,
                    1,
                    0,
                ]);
            } catch (HttpException $e) {
                throw $e;
            } catch (\Throwable $e) {
                if ((new SpCrudAdapter($this->sp))->disponible()) {
                    throw $e;
                }
                $pdo = Database::getConnection();
                $cols = ['google_sub', 'email', 'email_verified', 'nombre_completo', 'foto_url', 'nombre', 'apellido', 'creado_en', 'ultimo_acceso', 'activo'];
                $vals = [$googleSub, $email, 1, $nombreCompleto, $fotoUrl, $nombre, $apellido, $ahora, $ahora, 1];
                if (SchemaInspector::hasColumn('turistas', 'borrado', $pdo)) {
                    $cols[] = 'borrado';
                    $vals[] = 0;
                }
                if (SchemaInspector::hasColumn('turistas', 'tyc', $pdo)) {
                    $cols[] = 'tyc';
                    $vals[] = $tyc;
                }
                $placeholders = implode(', ', array_fill(0, count($cols), '?'));
                $stmt = $pdo->prepare('INSERT INTO turistas (' . implode(', ', $cols) . ") VALUES ({$placeholders})");
                $stmt->execute($vals);
                $turistaId = (int) $pdo->lastInsertId();
            }
        } else {
            $turistaId = (int) ($turista['turistas_id'] ?? $turista['id']);

            // Actualizar último acceso (o reactivar si estaba con borrado = 1)
            try {
                $this->sp->call('sp_turistas_actualizar', [
                    $turistaId,
                    $googleSub,
                    $email,
                    1, // email_verified
                    $nombreCompleto,
                    $fotoUrl,
                    $nombre,
                    $apellido,
                    $ahora, // p_ultimo_acceso
                    1,      // p_activo
                    0,      // p_borrado
                ]);
            } catch (\Throwable $e) {
                if ((new SpCrudAdapter($this->sp))->disponible()) {
                    error_log('[AuthController] Advertencia al actualizar último acceso del turista: ' . $e->getMessage());
                } else {
                    try {
                        $pdo = Database::getConnection();
                        $stmt = $pdo->prepare(
                            'UPDATE turistas SET email = ?, email_verified = 1, nombre_completo = ?, foto_url = ?, nombre = ?, apellido = ?, ultimo_acceso = ? WHERE turistas_id = ?'
                        );
                        $stmt->execute([$email, $nombreCompleto, $fotoUrl, $nombre, $apellido, $ahora, $turistaId]);
                    } catch (\Throwable $pdoErr) {
                        error_log('[AuthController] Advertencia al actualizar último acceso del turista: ' . $pdoErr->getMessage());
                    }
                }
            }
        }

        // 2. Generar token JWT para la sesión del turista
        $secret = (string) Env::get('JWT_SECRET', '');
        if (strlen($secret) < 32) {
            throw new InternalServerErrorException('Configuración de seguridad JWT incompleta en el servidor.');
        }
        $payload = [
            'sub'         => 'tur_' . $turistaId,
            'turistas_id' => $turistaId,
            'email'       => $email,
            'nombre'      => $nombre,
            'rol'         => 'turista',
            'comercio_id' => null,
            'iat'         => time(),
            'exp'         => time() + (86400 * 30), // 30 días de vigencia móvil
        ];

        $token = $this->jwt->encode($payload, $secret);

        $tycRespuesta = $turista !== null ? ($turista['tyc'] ?? null) : $tyc;

        return Response::ok([
            'token'         => $token,
            'p_id_generado' => $turistaId,
            'turista'       => [
                'id'              => $turistaId,
                'email'           => $email,
                'nombre'          => $nombre,
                'apellido'        => $apellido,
                'foto_url'        => $fotoUrl,
                'rol'             => 'turista',
                'tyc_aceptado_el' => Formato::fecha($tycRespuesta !== null ? (string) $tycRespuesta : null),
            ],
        ]);
    }

    /**
     * POST /api/v1/auth/login (compatibilidad interna; la ruta oficial usa LoginController::ingresar)
     */
    public function emailLogin(Request $request): Response
    {
        return (new LoginController($this->sp, $this->jwt))->ingresar($request);
    }

    /**
     * GET /api/v1/auth/perfil
     * Retorna el perfil del usuario autenticado a partir del token JWT.
     */
    public function profile(Request $request): Response
    {
        $user = $request->getAttribute('user');
        if ($user === null) {
            throw new UnauthorizedException('Usuario no autenticado');
        }

        return Response::ok($user);
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): Response
    {
        return Response::ok(['mensaje' => 'Sesión cerrada correctamente']);
    }

    private static function resolverFechaTyc(array $body, string $default): string
    {
        $raw = $body['tyc'] ?? $body['p_tyc'] ?? $body['tyc_aceptado_el'] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return (new \DateTimeImmutable($raw))->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return $default;
            }
        }
        return $default;
    }

    private function buscarTuristaBorradoPorGoogleSub(string $googleSub): ?int
    {
        try {
            foreach ($this->sp->call('sp_turistas_obtener', [0]) as $row) {
                if ((string) ($row['google_sub'] ?? '') === $googleSub && (int) ($row['borrado'] ?? 0) === 1) {
                    return (int) ($row['turistas_id'] ?? 0) ?: null;
                }
            }
        } catch (\Throwable) {}

        return null;
    }
}
