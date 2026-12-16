<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\AuthController;
use App\Controllers\TuristaCuponesController;
use App\Controllers\TuristaEncuestaController;
use App\Core\Http\Request;
use App\Database\SchemaInspector;
use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Services\GoogleAuthService;
use App\Services\JwtService;
use App\Support\Formato;
use App\Support\LocalStore;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class OutParametersResponseTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        date_default_timezone_set('America/Argentina/Tucuman');
        $this->tmpDir = sys_get_temp_dir() . '/wayki_out_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        LocalStore::setBaseDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        LocalStore::setBaseDir(null);
        $this->rmdirRecursive($this->tmpDir);
    }

    public function testGuardarEncuestaDevuelveOutIdYSeExponeEnRespuestas(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);

        $mockSp->method('call')->willReturnCallback(static function (string $sp): array {
            return match ($sp) {
                'sp_encuestas_turisticas_obtener' => [],
                default => [],
            };
        });

        $mockSp->expects($this->once())
            ->method('callWithOut')
            ->with('sp_encuestas_turisticas_crear', $this->countOf(9))
            ->willReturn(777);

        $adapter = new SpCrudAdapter($mockSp);
        $encuestaId = $adapter->guardarEncuesta(
            15,
            [
                'rango_edad_id' => 1,
                'duracion_id'   => 2,
                'motivo_id'     => 3,
                'compania_id'   => 4,
                'medio_id'      => 5,
            ],
            23,
            1
        );

        $this->assertSame(777, $encuestaId);

        $dto = TuristaEncuestaController::respuestas([
            'encuesta_id'   => $encuestaId,
            'respondida_en' => '2026-12-16 12:00:00',
            'rango_edad_id' => 1,
            'rango_edad'    => '25 a 34',
            'duracion_id'   => 2,
            'duracion'      => '2 a 3 días',
            'motivo_id'     => 3,
            'motivo'        => 'Vacaciones',
            'compania_id'   => 4,
            'compania'      => 'Pareja',
            'medio_id'      => 5,
            'medio'         => 'Instagram',
            'provincia_id'  => 23,
            'provincia'     => 'Tucumán',
            'pais_id'       => 1,
            'pais'          => 'Argentina',
        ]);

        $this->assertSame(777, $dto['id']);
    }

    public function testEmitirCuponCapturaOutIdYFormatoCuponLoExpone(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);

        $mockSp->method('call')->willReturnCallback(static function (string $sp, array $params): array {
            return match ($sp) {
                'sp_encuestas_turisticas_obtener' => [[
                    'encuesta_id'              => 10,
                    'turistas_id'              => 15,
                    'rango_edad_id'            => 1,
                    'duracion_id'              => 1,
                    'motivos_visita_motivo_id' => 1,
                    'companias_companias_id'   => 1,
                    'rrss_rrss_id'             => 1,
                    'provincias_provincia_id'  => 1,
                    'pais_procedencia_id'      => 1,
                    'borrado'                  => 0,
                ]],
                'sp_rangos_edad_obtener' => [['rango_edad_id' => 1, 'etiqueta' => '25-34']],
                'sp_duraciones_estadia_obtener' => [['duracion_id' => 1, 'etiqueta' => '2 días']],
                'sp_motivos_visita_obtener' => [['motivo_id' => 1, 'nombre' => 'Ocio']],
                'sp_companias_obtener' => [['companias_id' => 1, 'nombre' => 'Solo']],
                'sp_rrss_obtener' => [['rrss_id' => 1, 'nombre' => 'Web']],
                'sp_provincias_obtener' => [['provincia_id' => 1, 'nombre' => 'Tucumán']],
                'sp_paises_obtener' => [['pais_id' => 1, 'nombre' => 'Argentina']],
                'sp_promociones_obtener' => [[
                    'promocion_id'            => 20,
                    'comercio_id'             => 10,
                    'categoria_id'            => 2,
                    'modalidad_id'            => 1,
                    'titulo'                  => '2x1 Empanadas',
                    'descripcion'             => 'Promo',
                    'fecha_inicio'            => date('Y-m-d', strtotime('-1 day')),
                    'fecha_fin'               => date('Y-m-d', strtotime('+5 days')),
                    'dias_validos'            => null,
                    'hora_inicio'             => null,
                    'hora_fin'                => null,
                    'condiciones'             => null,
                    'stock_total'             => 10,
                    'stock_disponible'        => 8,
                    'estado'                  => 'PUBLICADA',
                    'creado_por'              => 1,
                    'circuitosturisticos_id'  => null,
                    'activo'                  => 1,
                    'borrado'                 => 0,
                    'orden'                   => 100,
                ]],
                'sp_comercios_obtener' => [[
                    'comercio_id'         => 10,
                    'nombre'              => 'Patio del Jardín',
                    'categoria_id'        => 2,
                    'localidad_id'        => 1,
                    'direccion'           => 'Av. Aconquija 100',
                    'estado_autorizacion' => 'AUTORIZADO',
                    'activo'              => 1,
                    'borrado'             => 0,
                ]],
                'sp_localidades_obtener' => [['localidad_id' => 1, 'nombre' => 'Yerba Buena', 'circuitosturisticos_id' => null]],
                'sp_categorias_comercio_obtener' => [['categoria_id' => 2, 'nombre' => 'Gastronomía']],
                'sp_modalidades_descuento_obtener' => [['modalidad_id' => 1, 'nombre' => '2x1', 'tipo' => 'PROMOCION', 'valor' => null]],
                'sp_circuitosturisticos_obtener' => [],
                'sp_usuarios_obtener' => [],
                'sp_cupones_obtener' => [],
                'sp_promociones_actualizar' => [],
                default => [],
            };
        });

        $mockSp->method('callSingle')->willReturnCallback(static function (string $sp): ?array {
            if ($sp === 'sp_promociones_obtener') {
                return [
                    'promocion_id'            => 20,
                    'comercio_id'             => 10,
                    'categoria_id'            => 2,
                    'modalidad_id'            => 1,
                    'titulo'                  => '2x1 Empanadas',
                    'descripcion'             => 'Promo',
                    'fecha_inicio'            => date('Y-m-d', strtotime('-1 day')),
                    'fecha_fin'               => date('Y-m-d', strtotime('+5 days')),
                    'dias_validos'            => null,
                    'hora_inicio'             => null,
                    'hora_fin'                => null,
                    'condiciones'             => null,
                    'stock_total'             => 10,
                    'stock_disponible'        => 7,
                    'estado'                  => 'PUBLICADA',
                    'creado_por'              => 1,
                    'circuitosturisticos_id'  => null,
                    'activo'                  => 1,
                    'borrado'                 => 0,
                    'orden'                   => 100,
                ];
            }
            return null;
        });

        $mockSp->expects($this->once())
            ->method('callWithOut')
            ->with('sp_cupones_crear', $this->countOf(5))
            ->willReturn(9123);

        $adapter = new SpCrudAdapter($mockSp);
        $res = $adapter->emitirCupon(15, 20);

        $this->assertSame('EMITIDO', $res['resultado']);
        $this->assertSame(9123, $res['cupon_id']);
        $this->assertNotEmpty($res['codigo']);

        $dto = Formato::cupon([
            'cupon_id'          => $res['cupon_id'],
            'codigo'            => $res['codigo'],
            'estado_cupon'      => 'EMITIDO',
            'emitido_en'        => '2026-12-16 12:00:00',
            'vence_en'          => '2026-12-21 23:59:59',
            'canjeado_en'       => null,
            'promocion_id'      => 20,
            'titulo'            => '2x1 Empanadas',
            'descripcion'       => 'Promo',
            'comercio_id'       => 10,
            'comercio_nombre'   => 'Patio del Jardín',
            'localidad_nombre'  => 'Yerba Buena',
            'categoria_id'      => 2,
            'categoria_nombre'  => 'Gastronomía',
            'descuento_visual'  => '2x1',
            'fecha_inicio'      => '2026-12-15',
            'fecha_fin'         => '2026-12-21',
            'dias_validos'      => null,
            'hora_inicio'       => null,
            'hora_fin'          => null,
            'stock_disponible'  => 7,
            'stock_total'       => 10,
            'imagen_url'        => null,
            'destacada'         => false,
        ]);

        $this->assertSame(9123, $dto['id']);
        $this->assertSame($res['codigo'], $dto['codigo']);
    }

    public function testCallWithOutsSoportaMultiplesParametrosOut(): void
    {
        SchemaInspector::reset();

        $mockPdo = $this->createMock(PDO::class);
        $mockPdo->method('getAttribute')->willReturn('mysql');

        $routinesStmt = $this->createStub(PDOStatement::class);
        $routinesStmt->method('fetchAll')->willReturn(['sp_demo_multi_out']);

        $callStmt = $this->createMock(PDOStatement::class);
        $callStmt->expects($this->once())->method('execute')->with(['abc', 123])->willReturn(true);
        $callStmt->method('columnCount')->willReturn(0);
        $callStmt->method('nextRowset')->willReturn(false);
        $callStmt->expects($this->once())->method('closeCursor')->willReturn(true);

        $selectOutStmt = $this->createMock(PDOStatement::class);
        $selectOutStmt->method('fetch')->willReturn([
            'p_id_generado' => 456,
            'p_estado_out'  => 'OK',
        ]);
        $selectOutStmt->expects($this->once())->method('closeCursor')->willReturn(true);

        $mockPdo->expects($this->once())
            ->method('prepare')
            ->with('CALL sp_demo_multi_out(?, ?, @p_id_generado, @p_estado_out)')
            ->willReturn($callStmt);

        $mockPdo->method('query')->willReturnCallback(static function (string $sql) use ($routinesStmt, $selectOutStmt) {
            if (str_contains($sql, 'information_schema.ROUTINES')) {
                return $routinesStmt;
            }
            if ($sql === 'SELECT @p_id_generado AS `p_id_generado`, @p_estado_out AS `p_estado_out`') {
                return $selectOutStmt;
            }
            return false;
        });

        $caller = new StoredProcedureCaller($mockPdo);
        $outs = $caller->callWithOuts('sp_demo_multi_out', ['abc', 123], ['p_id_generado', 'p_estado_out']);

        $this->assertSame([
            'p_id_generado' => 456,
            'p_estado_out'  => 'OK',
        ], $outs);
    }

    public function testAuthGoogleYCuponesDevuelvenPIdGeneradoYAceptanAliasP(): void
    {
        // 1. POST /v1/auth/google devuelve p_id_generado y acepta p_tyc
        $mockSpAuth = $this->createMock(StoredProcedureCaller::class);
        $mockGoogle = $this->createStub(GoogleAuthService::class);
        $mockGoogle->method('verifyIdToken')->willReturn([
            'sub'         => 'sub_alias_1',
            'email'       => 'alias@prueba.com',
            'name'        => 'Lucia Diaz',
            'given_name'  => 'Lucia',
            'family_name' => 'Diaz',
            'picture'     => '',
        ]);
        $mockSpAuth->method('callSingle')->willReturn(null);
        $mockSpAuth->expects($this->once())
            ->method('callWithOut')
            ->with('sp_turistas_crear', $this->callback(static fn (array $p): bool => count($p) === 10 && $p[9] === '2026-12-16 10:30:00'))
            ->willReturn(888);

        $auth = new AuthController($mockSpAuth, new JwtService(), $mockGoogle);
        $resAuth = $auth->googleLogin(Request::create('POST', '/v1/auth/google', [], [
            'id_token' => 'tok',
            'p_tyc'    => '2026-12-16T10:30:00-03:00',
        ]));
        $bodyAuth = json_decode($resAuth->getBody(), true);
        $this->assertSame(200, $resAuth->getStatusCode());
        $this->assertSame(888, $bodyAuth['data']['p_id_generado']);
        $this->assertSame(888, $bodyAuth['data']['turista']['id']);

        // 2. POST /v1/turista/cupones acepta p_promocion_id y devuelve p_id_generado
        $mockSpCup = $this->createStub(StoredProcedureCaller::class);
        $mockSpCup->method('callSingle')->willReturnCallback(static function (string $sp, array $params): ?array {
            if ($sp === 'sp_cupones_emitir') {
                return ['resultado' => 'EMITIDO', 'codigo' => $params[2], 'cupon_id' => 999];
            }
            if ($sp === 'sp_cupones_del_turista') {
                return [
                    'cupon_id'         => 999,
                    'codigo'           => $params[1],
                    'estado_cupon'     => 'EMITIDO',
                    'emitido_en'       => '2026-12-16 12:00:00',
                    'vence_en'         => '2026-12-31 23:59:59',
                    'canjeado_en'      => null,
                    'promocion_id'     => 201,
                    'titulo'           => '20% OFF',
                    'descripcion'      => 'Desc',
                    'comercio_id'      => 10,
                    'comercio_nombre'  => 'Bar Tuc',
                    'localidad_nombre' => 'SMT',
                    'categoria_id'     => 1,
                    'categoria_nombre' => 'Gastro',
                    'descuento_visual' => '20% OFF',
                    'fecha_inicio'     => '2026-12-01',
                    'fecha_fin'        => '2026-12-31',
                    'dias_validos'     => null,
                    'hora_inicio'      => null,
                    'hora_fin'         => null,
                    'stock_disponible' => 9,
                    'stock_total'      => 10,
                    'imagen_url'       => null,
                    'destacada'        => false,
                ];
            }
            return null;
        });

        $cuponCtrl = new TuristaCuponesController($mockSpCup);
        $resCup = $cuponCtrl->emitir(
            Request::create('POST', '/v1/turista/cupones', [], ['p_promocion_id' => 201])
                ->withAttribute('user', ['turistas_id' => 888, 'rol' => 'turista'])
        );
        $bodyCup = json_decode($resCup->getBody(), true);
        $this->assertSame(201, $resCup->getStatusCode());
        $this->assertSame(999, $bodyCup['data']['id']);
        $this->assertSame(999, $bodyCup['data']['p_id_generado']);
    }

    private function rmdirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rmdirRecursive($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
