<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\TuristaCuponesController;
use App\Core\Container\Container;
use App\Core\Http\Request;
use App\Core\Middleware\Pipeline;
use App\Core\Router\Router;
use App\Database\StoredProcedureCaller;
use App\Middleware\CorsMiddleware;
use App\Middleware\ErrorHandlerMiddleware;
use App\Middleware\JwtAuthMiddleware;
use App\Routes\ApiRoutes;
use App\Services\JwtService;
use PHPUnit\Framework\TestCase;

class TuristaCicloVidaTest extends TestCase
{
    private Pipeline $pipeline;
    private Container $container;
    private JwtService $jwt;
    private string $secret = 'test_secret_key_waykipromos_2026_at_least_32_chars';

    protected function setUp(): void
    {
        putenv("JWT_SECRET={$this->secret}");
        $_ENV['JWT_SECRET'] = $this->secret;
        $_ENV['RATE_LIMIT_ENABLED'] = 'false';

        $this->container = new Container();
        $router = new Router($this->container);
        ApiRoutes::register($router);

        $this->pipeline = new Pipeline([
            new CorsMiddleware(),
            new ErrorHandlerMiddleware(),
        ], $router);

        $this->jwt = new JwtService();
    }

    protected function tearDown(): void
    {
        unset($_ENV['RATE_LIMIT_ENABLED']);
        putenv('RATE_LIMIT_ENABLED');
    }

    private function generarToken(int $id, string $rol = 'turista'): string
    {
        return $this->jwt->encode([
            'sub'         => 'tur_' . $id,
            'turistas_id' => $id,
            'email'       => "turista{$id}@test.com",
            'nombre'      => "Turista {$id}",
            'rol'         => $rol,
            'comercio_id' => $rol === 'empleado' ? 10 : null,
            'iat'         => time(),
            'exp'         => time() + 86400 * 30,
        ], $this->secret);
    }

    public function testAccesoSinAutenticacionResponde401TokenRequerido(): void
    {
        foreach (['/api/v1/turista/encuesta', '/api/v1/turista/cupones', '/api/v1/turista/perfil'] as $uri) {
            $req = Request::create('GET', $uri);
            $res = $this->pipeline->handle($req);

            $this->assertSame(401, $res->getStatusCode(), "Fallo en URI: {$uri}");
            $body = json_decode($res->getBody(), true);
            $this->assertFalse($body['ok']);
            $this->assertSame('TOKEN_REQUERIDO', $body['error']['codigo']);
        }
    }

    public function testSoloTuristasPuedenGuardarCupones(): void
    {
        $tokenEmpleado = $this->generarToken(5, 'empleado');
        $req = Request::create('POST', '/api/v1/turista/cupones', [], ['promocion_id' => 201], [
            'authorization' => "Bearer {$tokenEmpleado}"
        ]);

        $res = $this->pipeline->handle($req);
        $this->assertSame(403, $res->getStatusCode());

        $body = json_decode($res->getBody(), true);
        $this->assertFalse($body['ok']);
        $this->assertSame('ROL_NO_AUTORIZADO', $body['error']['codigo']);
    }

    public function testContratoEmisionCuponCumpleDirectivaEatt(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);

        $mockSp->method('callSingle')
            ->willReturnCallback(static function (string $sp, array $params): ?array {
                if ($sp === 'sp_cupones_emitir') {
                    return [
                        'resultado' => 'EMITIDO',
                        'codigo'    => $params[2],
                        'cupon_id'  => 1842,
                    ];
                }
                if ($sp === 'sp_cupones_del_turista') {
                    return [
                        'cupon_id'         => 1842,
                        'codigo'           => $params[1],
                        'estado_cupon'     => 'EMITIDO',
                        'emitido_en'       => '2026-12-16 12:00:00',
                        'vence_en'         => '2026-12-31 23:59:59',
                        'canjeado_en'      => null,
                        'promocion_id'     => 201,
                        'titulo'           => '30% en Hotelería de Altura',
                        'descripcion'      => 'Beneficio turístico en Tafí',
                        'comercio_id'      => 10,
                        'comercio_nombre'  => 'Hotel Sol Tafí',
                        'localidad_nombre' => 'Tafí del Valle',
                        'categoria_id'     => 1,
                        'categoria_nombre' => 'Alojamiento',
                        'descuento_visual' => '30% OFF',
                        'fecha_inicio'     => '2026-12-01',
                        'fecha_fin'        => '2026-12-31',
                        'dias_validos'     => null,
                        'hora_inicio'      => null,
                        'hora_fin'         => null,
                        'stock_disponible' => 14,
                        'stock_total'      => 15,
                        'imagen_url'       => null,
                        'destacada'        => false,
                    ];
                }
                return null;
            });

        $cuponesController = new TuristaCuponesController($mockSp);

        $req = Request::create('POST', '/api/v1/turista/cupones', [], ['promocion_id' => 201])
            ->withAttribute('user', [
                'turistas_id' => 2,
                'rol'         => 'turista',
            ]);

        $res = $cuponesController->emitir($req);

        $this->assertSame(201, $res->getStatusCode());
        $body = json_decode($res->getBody(), true);

        $this->assertTrue($body['ok']);
        $data = $body['data'];

        $this->assertSame(1842, $data['id']);
        $this->assertNotEmpty($data['codigo']);
        $this->assertSame('EMITIDO', $data['estado']);
        $this->assertNotNull($data['emitido_el']);
        $this->assertNotNull($data['vence_el']);
        $this->assertSame(201, $data['promocion']['id']);
        $this->assertSame('30% en Hotelería de Altura', $data['promocion']['titulo']);
        $this->assertSame('Hotel Sol Tafí', $data['promocion']['comercio']['nombre']);
    }

    public function testRechazaEmisionSiFaltaEncuestaPrevia(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);
        $mockSp->method('callSingle')
            ->willReturnCallback(static function (string $sp): ?array {
                if ($sp === 'sp_cupones_emitir') {
                    return ['resultado' => 'ENCUESTA_PENDIENTE', 'codigo' => null];
                }
                return null;
            });

        $cuponesController = new TuristaCuponesController($mockSp);

        $req = Request::create('POST', '/api/v1/turista/cupones', [], ['promocion_id' => 201])
            ->withAttribute('user', [
                'turistas_id' => 2,
                'rol'         => 'turista',
            ]);

        $this->expectException(\App\Domain\Exceptions\ConflictException::class);
        $cuponesController->emitir($req);
    }

    public function testTuristaNoPuedeValidarNiConfirmarCanjes(): void
    {
        $tokenTurista = $this->generarToken(2, 'turista');

        // Intento de validar
        $reqVal = Request::create('POST', '/api/v1/panel/canjes/validar', [], ['codigo' => 'W9BDSXB'], [
            'authorization' => "Bearer {$tokenTurista}"
        ]);
        $resVal = $this->pipeline->handle($reqVal);
        $this->assertSame(403, $resVal->getStatusCode());
        $bodyVal = json_decode($resVal->getBody(), true);
        $this->assertSame('ROL_NO_AUTORIZADO', $bodyVal['error']['codigo']);

        // Intento de confirmar
        $reqConf = Request::create('POST', '/api/v1/panel/canjes', [], ['codigo' => 'W9BDSXB'], [
            'authorization' => "Bearer {$tokenTurista}"
        ]);
        $resConf = $this->pipeline->handle($reqConf);
        $this->assertSame(403, $resConf->getStatusCode());
        $bodyConf = json_decode($resConf->getBody(), true);
        $this->assertSame('ROL_NO_AUTORIZADO', $bodyConf['error']['codigo']);
    }

    public function testRutasLegacySinRolEstanDeshabilitadas(): void
    {
        $tokenTurista = $this->generarToken(2, 'turista');

        foreach (['/api/v1/admin/promociones/1/aprobar', '/api/v1/admin/usuarios', '/api/v1/comercio/promociones', '/api/v1/promociones/999/canjear'] as $uri) {
            $req = Request::create('POST', $uri, [], [], [
                'authorization' => "Bearer {$tokenTurista}"
            ]);
            $res = $this->pipeline->handle($req);
            $this->assertSame(404, $res->getStatusCode(), "Ruta legacy debe responder 404: {$uri}");
        }
    }
}
