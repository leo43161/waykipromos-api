<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\CanjesController;
use App\Core\Container\Container;
use App\Core\Http\Request;
use App\Core\Middleware\Pipeline;
use App\Core\Router\Router;
use App\Database\Database;
use App\Database\SchemaInspector;
use App\Domain\Exceptions\UnauthorizedException;
use App\Middleware\CorsMiddleware;
use App\Middleware\ErrorHandlerMiddleware;
use App\Middleware\FileLoggerMiddleware;
use App\Routes\ApiRoutes;
use App\Services\GoogleAuthService;
use App\Services\JwtService;
use App\Support\LocalStore;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Prueba integral de punta a punta contra una base SQLite con el esquema base (0 SPs, 0 vistas,
 * sin tablas `actividad`/`login_intentos` y sin columnas `imagen_url`/`logo_url`/`orden`/`nombre`/`email`).
 * Verifica los 5 cambios del contrato (3.1 a 3.5) y todo el flujo operativo sin tocar la BD.
 */
final class SinStoredProceduresContratoTest extends TestCase
{
    private PDO $pdo;
    private Pipeline $pipeline;
    private string $secret = 'wayki_test_secret_key_2026_more_than_32_characters_long';
    private string $tmpStorage;
    private string $logFile;

    protected function setUp(): void
    {
        date_default_timezone_set('America/Argentina/Tucuman');
        $_ENV['JWT_SECRET'] = $this->secret;
        putenv("JWT_SECRET={$this->secret}");
        $_ENV['UPLOADS_URL'] = 'https://tucumanturismo.gob.ar/waykipromo/api/uploads';
        putenv('UPLOADS_URL=https://tucumanturismo.gob.ar/waykipromo/api/uploads');
        $_ENV['GOOGLE_CLIENT_ID'] = '57217166408-client-wayki.apps.googleusercontent.com';
        putenv('GOOGLE_CLIENT_ID=57217166408-client-wayki.apps.googleusercontent.com');
        $_ENV['CORS_ALLOWED_ORIGINS'] = '';
        putenv('CORS_ALLOWED_ORIGINS=');

        $this->tmpStorage = sys_get_temp_dir() . '/wayki_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpStorage, 0755, true);
        LocalStore::setBaseDir($this->tmpStorage);
        $this->logFile = $this->tmpStorage . '/requests.log';

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->crearEsquemaBaseSinSp();

        Database::setConnection($this->pdo);
        SchemaInspector::reset();

        $container = new Container();
        $router = new Router($container);
        ApiRoutes::register($router);

        $this->pipeline = new Pipeline([
            new CorsMiddleware(),
            new FileLoggerMiddleware($this->logFile),
            new ErrorHandlerMiddleware(),
        ], $router);
    }

    protected function tearDown(): void
    {
        Database::setConnection(null);
        SchemaInspector::reset();
        LocalStore::setBaseDir(null);
        $this->rmdirRecursive($this->tmpStorage);
    }

    public function testCambio31GoogleAuthRechazaAudIncorrectaYAceptaValida(): void
    {
        $service = new class extends GoogleAuthService {
            public string $fakePayload = '';
            protected function fetchTokenInfo(string $url): string|false
            {
                return $this->fakePayload;
            }
        };

        // Token de otra app -> 401 TOKEN_GOOGLE_INVALIDO
        $service->fakePayload = (string) json_encode([
            'sub'            => 'sub_123',
            'iss'            => 'https://accounts.google.com',
            'email'          => 'turista@test.com',
            'email_verified' => 'true',
            'aud'            => 'otro-client-id.apps.googleusercontent.com',
        ]);

        try {
            $service->verifyIdToken('fake-token');
            $this->fail('Debió rechazar un token con aud de otra aplicación');
        } catch (UnauthorizedException $e) {
            $this->assertSame(401, $e->getStatusCode());
            $this->assertSame('TOKEN_GOOGLE_INVALIDO', $e->getPayload()['error']['codigo']);
        }

        // Token con aud de Wayki Promo -> OK
        $service->fakePayload = (string) json_encode([
            'sub'            => 'sub_123',
            'iss'            => 'https://accounts.google.com',
            'email'          => 'turista@test.com',
            'email_verified' => 'true',
            'given_name'     => 'Ana',
            'aud'            => '57217166408-client-wayki.apps.googleusercontent.com',
        ]);
        $claims = $service->verifyIdToken('valid-token');
        $this->assertSame('sub_123', $claims['sub']);
    }

    public function testFlujoCompletoSinStoredProceduresCumpleContrato(): void
    {
        // 1. Login fallido x5 bloquea con 429 usando LocalStore (sin tabla login_intentos)
        for ($i = 0; $i < 5; $i++) {
            $resFail = $this->pipeline->handle(Request::create('POST', '/v1/auth/login', [], [
                'usuario'  => 'admin',
                'password' => 'incorrecta',
            ]));
            $this->assertSame(401, $resFail->getStatusCode());
        }
        $resLocked = $this->pipeline->handle(Request::create('POST', '/v1/auth/login', [], [
            'usuario'  => 'admin',
            'password' => 'AdminSuper123!',
        ]));
        $this->assertSame(429, $resLocked->getStatusCode());
        $this->assertSame('DEMASIADOS_INTENTOS', json_decode($resLocked->getBody(), true)['error']['codigo']);

        // Verificar que FileLoggerMiddleware logueó 401 y 429 (y NO 500)
        $logContent = (string) file_get_contents($this->logFile);
        $this->assertStringContainsString('Status: 401', $logContent);
        $this->assertStringContainsString('Status: 429', $logContent);
        $this->assertStringNotContainsString('Status: 500', $logContent);

        // Limpiar bloqueo local para continuar con el flujo
        @unlink($this->tmpStorage . '/security/login_intentos.json');

        // 2. Login exitoso del superadmin
        $resLogin = $this->pipeline->handle(Request::create('POST', '/v1/auth/login', [], [
            'usuario'  => 'admin',
            'password' => 'AdminSuper123!',
        ]));
        $this->assertSame(200, $resLogin->getStatusCode());
        $adminToken = json_decode($resLogin->getBody(), true)['data']['token'];

        // 3. Usuario sin rol -> fail-closed (403 ROL_NO_AUTORIZADO, jamás superadmin)
        $resSinRol = $this->pipeline->handle(Request::create('POST', '/v1/auth/login', [], [
            'usuario'  => 'sinrol',
            'password' => 'SinRolPass123!',
        ]));
        $this->assertSame(403, $resSinRol->getStatusCode());
        $this->assertSame('ROL_NO_AUTORIZADO', json_decode($resSinRol->getBody(), true)['error']['codigo']);

        // 4. Ente da de alta un comercio (primero verifica rechazo por CUIT inválido y luego alta válida)
        $resComercioInvalido = $this->pipeline->handle(Request::create('POST', '/v1/panel/comercios', [], [
            'nombre'            => 'Patio del Jardín',
            'cuit'              => '123',
            'categoria_id'      => 2,
            'direccion'         => 'Av. Aconquija 1200',
            'localidad_id'      => 1,
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(400, $resComercioInvalido->getStatusCode());

        $resComercio = $this->pipeline->handle(Request::create('POST', '/v1/panel/comercios', [], [
            'nombre'            => 'Patio del Jardín',
            'cuit'              => '30-71234567-8',
            'categoria_id'      => 2,
            'direccion'         => 'Av. Aconquija 1200',
            'localidad_id'      => 1,
            'email_contacto'    => 'patio@test.com',
            'telefono_contacto' => '3815551234',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(201, $resComercio->getStatusCode());
        $comercioBody = json_decode($resComercio->getBody(), true)['data'];
        $comercioId = (int) $comercioBody['id'];
        $this->assertSame('30712345678', $comercioBody['cuit']);

        // 5. Ente crea encargado y empleado para el comercio
        $resEnc = $this->pipeline->handle(Request::create('POST', '/v1/panel/usuarios', [], [
            'usuario'     => 'encargado1',
            'nombre'      => 'Laura Encargada',
            'email'       => 'laura@patio.com',
            'rol'         => 'encargado',
            'comercio_id' => $comercioId,
            'password'    => 'ClaveEncargado123!',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(201, $resEnc->getStatusCode());

        // 6. Cambio 3.3: Suspender comercio y verificar `motivo_estado` en GET /v1/panel/sesion del encargado
        $resSusp = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/comercios/{$comercioId}/estado", [], [
            'estado' => 'SUSPENDIDO',
            'motivo' => 'Falta renovar la habilitación municipal',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resSusp->getStatusCode());

        $resLoginEnc = $this->pipeline->handle(Request::create('POST', '/v1/auth/login', [], [
            'usuario'  => 'encargado1',
            'password' => 'ClaveEncargado123!',
        ]));
        $this->assertSame(200, $resLoginEnc->getStatusCode());
        $loginEncData = json_decode($resLoginEnc->getBody(), true)['data'];
        $this->assertSame('SUSPENDIDO', $loginEncData['usuario']['comercio']['estado']);
        $this->assertSame('Falta renovar la habilitación municipal', $loginEncData['usuario']['comercio']['motivo_estado']);

        $encToken = $loginEncData['token'];
        $resSesionEnc = $this->pipeline->handle(Request::create('GET', '/v1/panel/sesion', [], [], [
            'authorization' => "Bearer {$encToken}",
        ]));
        $this->assertSame(200, $resSesionEnc->getStatusCode());
        $this->assertSame('Falta renovar la habilitación municipal', json_decode($resSesionEnc->getBody(), true)['data']['comercio']['motivo_estado']);

        // Rehabilitar comercio para publicar promociones
        $this->pipeline->handle(Request::create('PATCH', "/v1/panel/comercios/{$comercioId}/estado", [], [
            'estado' => 'AUTORIZADO',
            'motivo' => '',
        ], ['authorization' => "Bearer {$adminToken}"]));

        // 7. Encargado NO puede publicar directo (403 ROL_NO_AUTORIZADO); crea BORRADOR, cierra a PENDIENTE y el Ente aprueba a PUBLICADA
        $resPromoProhibida = $this->pipeline->handle(Request::create('POST', '/v1/panel/promociones', [], [
            'titulo'        => 'Intento publicar directo',
            'modalidad_id'  => 1,
            'fecha_desde'   => date('Y-m-d', strtotime('-1 day')),
            'fecha_hasta'   => date('Y-m-d', strtotime('+10 days')),
            'cupos_totales' => 5,
            'estado'        => 'PUBLICADA',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(403, $resPromoProhibida->getStatusCode());
        $this->assertSame('ROL_NO_AUTORIZADO', json_decode($resPromoProhibida->getBody(), true)['error']['codigo']);

        $resPromo = $this->pipeline->handle(Request::create('POST', '/v1/panel/promociones', [], [
            'titulo'        => '2x1 en Empanadas Tucumanas',
            'descripcion'   => 'Válido en salón todos los días',
            'modalidad_id'  => 1,
            'fecha_desde'   => date('Y-m-d', strtotime('-1 day')),
            'fecha_hasta'   => date('Y-m-d', strtotime('+10 days')),
            'cupos_totales' => 5,
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(201, $resPromo->getStatusCode());
        $promoCreada = json_decode($resPromo->getBody(), true)['data'];
        $this->assertSame('BORRADOR', $promoCreada['estado']);
        $promoId = (int) $promoCreada['id'];
        LocalStore::setPromocionImagen($promoId, "promociones/{$promoId}-abc12345.webp");

        // Encargado cierra el borrador pasándolo a PENDIENTE
        $resPend = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PENDIENTE',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(200, $resPend->getStatusCode());
        $this->assertSame('PENDIENTE', json_decode($resPend->getBody(), true)['data']['estado']);

        // Mientras está PENDIENTE el encargado no la edita ni le toca la foto (409); el Ente sí la edita y sigue PENDIENTE
        foreach ([['PUT', "/v1/panel/promociones/{$promoId}", ['titulo' => 'Cambio a escondidas']], ['DELETE', "/v1/panel/promociones/{$promoId}/imagen", []]] as [$metodo, $ruta, $cuerpo]) {
            $resBloq = $this->pipeline->handle(Request::create($metodo, $ruta, [], $cuerpo, ['authorization' => "Bearer {$encToken}"]));
            $this->assertSame(409, $resBloq->getStatusCode());
            $this->assertSame('PROMOCION_EN_REVISION', json_decode($resBloq->getBody(), true)['error']['codigo']);
        }
        $resEditEnte = $this->pipeline->handle(Request::create('PUT', "/v1/panel/promociones/{$promoId}", [], [
            'condiciones' => 'No acumulable',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resEditEnte->getStatusCode());
        $this->assertSame('PENDIENTE', json_decode($resEditEnte->getBody(), true)['data']['estado']);

        // Encargado intenta publicar desde PENDIENTE -> 403 ROL_NO_AUTORIZADO
        $resEncPub = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PUBLICADA',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(403, $resEncPub->getStatusCode());
        $this->assertSame('ROL_NO_AUTORIZADO', json_decode($resEncPub->getBody(), true)['error']['codigo']);

        // Ente puede devolver a BORRADOR con motivo y el encargado volver a enviar a PENDIENTE
        $resDev = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'BORRADOR',
            'motivo' => 'Agregar horario exacto en la descripción',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resDev->getStatusCode());
        $this->assertSame('BORRADOR', json_decode($resDev->getBody(), true)['data']['estado']);

        $resRePend = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PENDIENTE',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(200, $resRePend->getStatusCode());

        // Ente aprueba y publica la promoción PENDIENTE
        $resPub = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PUBLICADA',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resPub->getStatusCode());
        $this->assertSame('PUBLICADA', json_decode($resPub->getBody(), true)['data']['estado']);

        // 8. Catálogo público (sin token) devuelve la promoción con su imagen_url completa
        $resCat = $this->pipeline->handle(Request::create('GET', '/v1/promociones'));
        $this->assertSame(200, $resCat->getStatusCode());
        $catData = json_decode($resCat->getBody(), true)['data'];
        $this->assertCount(1, $catData);
        $this->assertSame("https://tucumanturismo.gob.ar/waykipromo/api/uploads/promociones/{$promoId}-abc12345.webp", $catData[0]['imagen_url']);

        // 9. Turista responde encuesta -> Cambio 3.2: devuelve `provincia` y `pais` (y NO `procedencia`)
        $turistaToken = (new JwtService())->encode([
            'sub'         => 'tur_1',
            'turistas_id' => 1,
            'email'       => 'visitante@test.com',
            'nombre'      => 'Juan',
            'rol'         => 'turista',
            'comercio_id' => null,
            'iat'         => time(),
            'exp'         => time() + 3600,
        ], $this->secret);

        // Emitir cupón sin encuesta -> 409 ENCUESTA_PENDIENTE
        $resSinEnc = $this->pipeline->handle(Request::create('POST', '/v1/turista/cupones', [], [
            'promocion_id' => $promoId,
        ], ['authorization' => "Bearer {$turistaToken}"]));
        $this->assertSame(409, $resSinEnc->getStatusCode());
        $this->assertSame('ENCUESTA_PENDIENTE', json_decode($resSinEnc->getBody(), true)['error']['codigo']);

        $resEncuesta = $this->pipeline->handle(Request::create('POST', '/v1/turista/encuesta', [], [
            'rango_edad_id' => 2,
            'duracion_id'   => 2,
            'motivo_id'     => 1,
            'compania_id'   => 2,
            'medio_id'      => 1,
            'provincia_id'  => 10,
        ], ['authorization' => "Bearer {$turistaToken}"]));
        $this->assertSame(200, $resEncuesta->getStatusCode());
        $encBody = json_decode($resEncuesta->getBody(), true)['data'];
        $this->assertArrayNotHasKey('procedencia', $encBody);
        $this->assertSame(['id' => 10, 'nombre' => 'Córdoba'], $encBody['provincia']);
        $this->assertNull($encBody['pais']);

        // 10. Emitir cupón (201), re-emitir mismo cupón (200 idempotente) y consultar perfil
        $resCup1 = $this->pipeline->handle(Request::create('POST', '/v1/turista/cupones', [], [
            'promocion_id' => $promoId,
        ], ['authorization' => "Bearer {$turistaToken}"]));
        $this->assertSame(201, $resCup1->getStatusCode());
        $codigo = json_decode($resCup1->getBody(), true)['data']['codigo'];

        $resCup2 = $this->pipeline->handle(Request::create('POST', '/v1/turista/cupones', [], [
            'promocion_id' => $promoId,
        ], ['authorization' => "Bearer {$turistaToken}"]));
        $this->assertSame(200, $resCup2->getStatusCode());
        $this->assertSame($codigo, json_decode($resCup2->getBody(), true)['data']['codigo']);

        // 11. Cambio 3.4: Validar y canjear cupón devuelve `promocion.imagen_url`
        $resVal = $this->pipeline->handle(Request::create('POST', '/v1/panel/canjes/validar', [], [
            'codigo' => $codigo,
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(200, $resVal->getStatusCode());
        $valData = json_decode($resVal->getBody(), true)['data'];
        $this->assertSame("https://tucumanturismo.gob.ar/waykipromo/api/uploads/promociones/{$promoId}-abc12345.webp", $valData['promocion']['imagen_url']);

        $resCanje = $this->pipeline->handle(Request::create('POST', '/v1/panel/canjes', [], [
            'codigo'        => $codigo,
            'observaciones' => 'Mesa 4',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(201, $resCanje->getStatusCode());
        $canjeData = json_decode($resCanje->getBody(), true)['data'];
        $this->assertSame("https://tucumanturismo.gob.ar/waykipromo/api/uploads/promociones/{$promoId}-abc12345.webp", $canjeData['promocion']['imagen_url']);

        // Doble canje -> 409 CUPON_YA_CANJEADO
        $resDoble = $this->pipeline->handle(Request::create('POST', '/v1/panel/canjes', [], [
            'codigo' => $codigo,
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(409, $resDoble->getStatusCode());
        $this->assertSame('CUPON_YA_CANJEADO', json_decode($resDoble->getBody(), true)['error']['codigo']);

        // 12. Reportes, resumen, actividad (LocalStore), visitantes y exportación CSV sin SPs
        $resResumen = $this->pipeline->handle(Request::create('GET', '/v1/panel/resumen', [], [], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resResumen->getStatusCode());
        $resumenData = json_decode($resResumen->getBody(), true)['data'];
        $this->assertSame(1, $resumenData['totales']['emitidos']);
        $this->assertSame(1, $resumenData['totales']['canjeados']);
        $this->assertNotEmpty($resumenData['actividad']);

        $resVisitantes = $this->pipeline->handle(Request::create('GET', '/v1/panel/visitantes', [], [], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resVisitantes->getStatusCode());
        $this->assertSame('Córdoba', json_decode($resVisitantes->getBody(), true)['data'][0]['procedencia']);

        foreach (['canjes', 'promociones', 'actividad', 'visitantes', 'comercios', 'reportes'] as $recurso) {
            $resCsv = $this->pipeline->handle(Request::create('GET', "/v1/panel/exportar/{$recurso}", [], [], ['authorization' => "Bearer {$adminToken}"]));
            $this->assertSame(200, $resCsv->getStatusCode(), "Falló CSV de {$recurso}");
            $this->assertStringContainsString('text/csv', $resCsv->getHeader('Content-Type') ?? '');
        }
    }

    public function testEvaluacionDiaYHorarioEnCanjesSinFuncionSql(): void
    {
        $tsLunesMediodia = strtotime('2026-12-07 12:00:00'); // Lunes
        $base = [
            'estado'          => 'EMITIDO',
            'comercio_id'     => 10,
            'comercio_estado' => 'AUTORIZADO',
            'vence_en'        => '2026-12-31 23:59:59',
            'dias_validos'    => 'SAB,DOM',
            'hora_inicio'     => '10:00:00',
            'hora_fin'        => '14:00:00',
        ];
        $this->assertSame('FUERA_DE_DIA', CanjesController::evaluarProblema($base, 10, $tsLunesMediodia));

        $base['dias_validos'] = 'LUN,MAR';
        $base['hora_inicio'] = '18:00:00';
        $base['hora_fin'] = '23:00:00';
        $this->assertSame('FUERA_DE_HORARIO', CanjesController::evaluarProblema($base, 10, $tsLunesMediodia));

        $base['hora_inicio'] = '10:00:00';
        $base['hora_fin'] = '14:00:00';
        $this->assertNull(CanjesController::evaluarProblema($base, 10, $tsLunesMediodia));
    }

    public function testCorsRespetaAllowlistCuandoEstaConfigurada(): void
    {
        $_ENV['CORS_ALLOWED_ORIGINS'] = 'https://tucumanturismo.gob.ar,https://www.tucumanturismo.gob.ar';
        putenv('CORS_ALLOWED_ORIGINS=https://tucumanturismo.gob.ar,https://www.tucumanturismo.gob.ar');

        $okRes = $this->pipeline->handle(Request::create('GET', '/v1/categorias', [], [], [
            'origin' => 'https://tucumanturismo.gob.ar',
        ]));
        $this->assertSame('https://tucumanturismo.gob.ar', $okRes->getHeader('Access-Control-Allow-Origin'));
        $this->assertSame('true', $okRes->getHeader('Access-Control-Allow-Credentials'));

        $badRes = $this->pipeline->handle(Request::create('GET', '/v1/categorias', [], [], [
            'origin' => 'https://evil.example',
        ]));
        $this->assertNull($badRes->getHeader('Access-Control-Allow-Origin'));
        $this->assertNull($badRes->getHeader('Access-Control-Allow-Credentials'));

        $_ENV['CORS_ALLOWED_ORIGINS'] = '';
        putenv('CORS_ALLOWED_ORIGINS=');
    }

    public function testEncargadoEditaOPausaPublicadaYRequiereNuevaAprobacionDelEnte(): void
    {
        $jwt = new JwtService();
        $adminToken = $jwt->encode([
            'sub'         => 'usr_1',
            'usuario_id'  => 1,
            'usuario'     => 'admin',
            'nombre'      => 'Admin Ente',
            'rol'         => 'admin_ente',
            'comercio_id' => null,
            'iat'         => time(),
            'exp'         => time() + 3600,
        ], $this->secret);

        // Alta de comercio y encargado
        $resCom = $this->pipeline->handle(Request::create('POST', '/v1/panel/comercios', [], [
            'nombre'       => 'Bodegón Norte',
            'cuit'         => '30712345678',
            'categoria_id' => 2,
            'direccion'    => 'Av. Aconquija 100',
            'localidad_id' => 1,
        ], ['authorization' => "Bearer {$adminToken}"]));
        $comercioId = (int) json_decode($resCom->getBody(), true)['data']['id'];

        $resUsr = $this->pipeline->handle(Request::create('POST', '/v1/panel/usuarios', [], [
            'usuario'     => 'enc_bodegon',
            'nombre'      => 'Encargado Bodegón',
            'rol'         => 'encargado',
            'comercio_id' => $comercioId,
            'password'    => 'ClaveSegura123',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $encId = (int) json_decode($resUsr->getBody(), true)['data']['id'];

        $encToken = $jwt->encode([
            'sub'         => 'usr_' . $encId,
            'usuario_id'  => $encId,
            'usuario'     => 'enc_bodegon',
            'nombre'      => 'Encargado Bodegón',
            'rol'         => 'encargado',
            'comercio_id' => $comercioId,
            'iat'         => time(),
            'exp'         => time() + 3600,
        ], $this->secret);

        // Encargado crea directamente en PENDIENTE y el Ente la publica
        $resCreate = $this->pipeline->handle(Request::create('POST', '/v1/panel/promociones', [], [
            'titulo'        => 'Menú Regional 20% OFF',
            'modalidad_id'  => 3,
            'fecha_desde'   => date('Y-m-d', strtotime('-1 day')),
            'fecha_hasta'   => date('Y-m-d', strtotime('+10 days')),
            'cupos_totales' => 20,
            'estado'        => 'PENDIENTE',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(201, $resCreate->getStatusCode());
        $promoData = json_decode($resCreate->getBody(), true)['data'];
        $this->assertSame('PENDIENTE', $promoData['estado']);
        $promoId = (int) $promoData['id'];

        $resPub = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PUBLICADA',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resPub->getStatusCode());
        $this->assertSame('PUBLICADA', json_decode($resPub->getBody(), true)['data']['estado']);

        // La foto de una PUBLICADA tampoco la cambia sin revisión
        $resFoto = $this->pipeline->handle(Request::create('DELETE', "/v1/panel/promociones/{$promoId}/imagen", [], [], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(409, $resFoto->getStatusCode());

        // Encargado edita la promoción PUBLICADA -> vuelve automáticamente a PENDIENTE y sale del catálogo público
        $resEdit = $this->pipeline->handle(Request::create('PUT', "/v1/panel/promociones/{$promoId}", [], [
            'titulo' => 'Menú Regional 25% OFF Actualizado',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(200, $resEdit->getStatusCode());
        $this->assertSame('PENDIENTE', json_decode($resEdit->getBody(), true)['data']['estado']);

        $resCat = $this->pipeline->handle(Request::create('GET', '/v1/promociones'));
        $this->assertCount(0, json_decode($resCat->getBody(), true)['data']);

        // Ente vuelve a aprobarla -> PUBLICADA
        $resRePub = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PUBLICADA',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resRePub->getStatusCode());

        // Encargado pausa -> PAUSADA; no puede reactivar directo (403); sí puede enviar a PENDIENTE y el Ente publica
        $resPausa = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PAUSADA',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(200, $resPausa->getStatusCode());
        $this->assertSame('PAUSADA', json_decode($resPausa->getBody(), true)['data']['estado']);

        $resReactFail = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PUBLICADA',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(403, $resReactFail->getStatusCode());
        $this->assertSame('ROL_NO_AUTORIZADO', json_decode($resReactFail->getBody(), true)['error']['codigo']);

        $resPausaPend = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PENDIENTE',
        ], ['authorization' => "Bearer {$encToken}"]));
        $this->assertSame(200, $resPausaPend->getStatusCode());
        $this->assertSame('PENDIENTE', json_decode($resPausaPend->getBody(), true)['data']['estado']);

        $resFinalPub = $this->pipeline->handle(Request::create('PATCH', "/v1/panel/promociones/{$promoId}/estado", [], [
            'estado' => 'PUBLICADA',
        ], ['authorization' => "Bearer {$adminToken}"]));
        $this->assertSame(200, $resFinalPub->getStatusCode());
        $this->assertSame('PUBLICADA', json_decode($resFinalPub->getBody(), true)['data']['estado']);
    }

    private function crearEsquemaBaseSinSp(): void
    {
        $sql = <<<'SQL'
        CREATE TABLE paises (pais_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, codigo_iso2 TEXT, activo INTEGER DEFAULT 1);
        CREATE TABLE provincias (provincia_id INTEGER PRIMARY KEY AUTOINCREMENT, pais_id INTEGER NOT NULL, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1);
        CREATE TABLE circuitosturisticos (circuitosturisticos_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE localidades (localidad_id INTEGER PRIMARY KEY AUTOINCREMENT, provincia_id INTEGER NOT NULL, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1, circuitosturisticos_id INTEGER);
        CREATE TABLE categorias_comercio (categoria_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE modalidades_descuento (modalidad_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, tipo TEXT NOT NULL, valor REAL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE rangos_edad (rango_edad_id INTEGER PRIMARY KEY AUTOINCREMENT, etiqueta TEXT NOT NULL, orden INTEGER NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE duraciones_estadia (duracion_id INTEGER PRIMARY KEY AUTOINCREMENT, etiqueta TEXT NOT NULL, orden INTEGER NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE motivos_visita (motivo_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE companias (companias_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE rrss (rrss_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE roles (rol_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, descripcion TEXT, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0);
        CREATE TABLE comercios (
            comercio_id INTEGER PRIMARY KEY AUTOINCREMENT, nombre TEXT NOT NULL, cuit TEXT NOT NULL DEFAULT '',
            categoria_id INTEGER NOT NULL, direccion TEXT NOT NULL, localidad_id INTEGER NOT NULL,
            email_contacto TEXT, telefono_contacto TEXT, estado_autorizacion TEXT DEFAULT 'PENDIENTE',
            observaciones_autorizacion TEXT, autorizado_por INTEGER, autorizado_en TEXT,
            activo INTEGER DEFAULT 1, creado_en TEXT DEFAULT CURRENT_TIMESTAMP, borrado INTEGER DEFAULT 0
        );
        CREATE TABLE usuarios (
            usuario_id INTEGER PRIMARY KEY AUTOINCREMENT, nombreu TEXT NOT NULL UNIQUE, password_hash TEXT,
            telefono TEXT, localidad_id INTEGER, comercio_id INTEGER, estado TEXT DEFAULT 'ACTIVO',
            creado_en TEXT DEFAULT CURRENT_TIMESTAMP, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0
        );
        CREATE TABLE usuario_roles (usuario_id INTEGER NOT NULL, rol_id INTEGER NOT NULL, asignado_por INTEGER, asignado_en TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (usuario_id, rol_id));
        CREATE TABLE promociones (
            promocion_id INTEGER PRIMARY KEY AUTOINCREMENT, comercio_id INTEGER NOT NULL, categoria_id INTEGER NOT NULL,
            circuitosturisticos_id INTEGER, titulo TEXT NOT NULL, descripcion TEXT, modalidad_id INTEGER NOT NULL,
            modalidad_personalizada TEXT, fecha_inicio TEXT NOT NULL, fecha_fin TEXT NOT NULL, dias_validos TEXT,
            hora_inicio TEXT, hora_fin TEXT, condiciones TEXT, stock_total INTEGER NOT NULL, stock_disponible INTEGER NOT NULL,
            estado TEXT DEFAULT 'BORRADOR', creado_por INTEGER NOT NULL, creado_en TEXT DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TEXT DEFAULT CURRENT_TIMESTAMP, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0
        );
        CREATE TABLE turistas (
            turistas_id INTEGER PRIMARY KEY AUTOINCREMENT, google_sub TEXT NOT NULL UNIQUE, email TEXT NOT NULL,
            email_verified INTEGER DEFAULT 1, nombre_completo TEXT, foto_url TEXT, nombre TEXT, apellido TEXT,
            creado_en TEXT DEFAULT CURRENT_TIMESTAMP, ultimo_acceso TEXT, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0
        );
        CREATE TABLE cupones (
            cupon_id INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT NOT NULL UNIQUE, qr_hash TEXT NOT NULL UNIQUE,
            promocion_id INTEGER NOT NULL, turistas_id INTEGER NOT NULL, emitido_en TEXT DEFAULT CURRENT_TIMESTAMP,
            vence_en TEXT NOT NULL, estado TEXT DEFAULT 'EMITIDO', activo INTEGER DEFAULT 1
        );
        CREATE TABLE canjes (
            canje_id INTEGER PRIMARY KEY AUTOINCREMENT, cupon_id INTEGER NOT NULL UNIQUE, turistas_id INTEGER NOT NULL,
            usuario_id INTEGER NOT NULL, adquirido_en TEXT DEFAULT CURRENT_TIMESTAMP,
            canjeado_en TEXT DEFAULT CURRENT_TIMESTAMP, observaciones TEXT
        );
        CREATE TABLE encuestas_turisticas (
            encuesta_id INTEGER PRIMARY KEY AUTOINCREMENT, turistas_id INTEGER NOT NULL, comercio_id INTEGER,
            rango_edad_id INTEGER NOT NULL, pais_procedencia_id INTEGER, provincias_provincia_id INTEGER,
            localidad_procedencia_id INTEGER, duracion_id INTEGER NOT NULL, companias_companias_id INTEGER NOT NULL,
            motivos_visita_motivo_id INTEGER NOT NULL, rrss_rrss_id INTEGER NOT NULL,
            respondida_en TEXT DEFAULT CURRENT_TIMESTAMP, activo INTEGER DEFAULT 1, borrado INTEGER DEFAULT 0
        );
        SQL;
        $this->pdo->exec($sql);

        // Datos maestros mínimos
        $this->pdo->exec("INSERT INTO paises (pais_id, nombre, codigo_iso2) VALUES (1, 'Argentina', 'AR'), (2, 'Chile', 'CL')");
        $this->pdo->exec("INSERT INTO provincias (provincia_id, pais_id, nombre) VALUES (1, 1, 'Tucumán'), (10, 1, 'Córdoba')");
        $this->pdo->exec("INSERT INTO localidades (localidad_id, provincia_id, nombre) VALUES (1, 1, 'Yerba Buena')");
        $this->pdo->exec("INSERT INTO categorias_comercio (categoria_id, nombre) VALUES (1, 'Alojamiento'), (2, 'Gastronomía'), (3, 'Actividades y experiencias')");
        $this->pdo->exec("INSERT INTO modalidades_descuento (modalidad_id, nombre, tipo, valor) VALUES (1, '2x1', 'PROMOCION', NULL), (3, '10%', 'PORCENTAJE', 10)");
        $this->pdo->exec("INSERT INTO rangos_edad (rango_edad_id, etiqueta, orden) VALUES (2, '18 a 29 años', 2)");
        $this->pdo->exec("INSERT INTO duraciones_estadia (duracion_id, etiqueta, orden) VALUES (2, '1 a 2 noches', 2)");
        $this->pdo->exec("INSERT INTO motivos_visita (motivo_id, nombre) VALUES (1, 'Vacaciones / Ocio / Recreación')");
        $this->pdo->exec("INSERT INTO companias (companias_id, nombre) VALUES (2, 'En pareja')");
        $this->pdo->exec("INSERT INTO rrss (rrss_id, nombre) VALUES (1, 'Redes sociales')");
        $this->pdo->exec("INSERT INTO roles (rol_id, nombre) VALUES (1, 'superadmin'), (2, 'admin_ente'), (3, 'encargado'), (4, 'empleado')");

        $adminHash = password_hash('AdminSuper123!', PASSWORD_DEFAULT);
        $sinRolHash = password_hash('SinRolPass123!', PASSWORD_DEFAULT);
        $stmtU = $this->pdo->prepare("INSERT INTO usuarios (nombreu, password_hash, estado) VALUES (?, ?, 'ACTIVO')");
        $stmtU->execute(['admin', $adminHash]);
        $stmtU->execute(['sinrol', $sinRolHash]);
        $this->pdo->exec('INSERT INTO usuario_roles (usuario_id, rol_id) VALUES (1, 1)');
        $this->pdo->exec("INSERT INTO turistas (turistas_id, google_sub, email, nombre_completo, nombre, apellido) VALUES (1, 'gsub_1', 'visitante@test.com', 'Juan Pérez', 'Juan', 'Pérez')");
    }

    private function rmdirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rmdirRecursive($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
