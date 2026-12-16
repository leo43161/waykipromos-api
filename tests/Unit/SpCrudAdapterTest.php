<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\SpCrudAdapter;
use App\Database\StoredProcedureCaller;
use App\Support\LocalStore;
use PHPUnit\Framework\TestCase;

/**
 * Verifica que SpCrudAdapter opera 100% mediante llamadas a los 127 SPs CRUD
 * sin tocar jamás ninguna tabla directamente (patrón GRANT EXECUTE-only de huakiuser).
 */
final class SpCrudAdapterTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        date_default_timezone_set('America/Argentina/Tucuman');
        $this->tmpDir = sys_get_temp_dir() . '/wayki_spcrud_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        LocalStore::setBaseDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        LocalStore::setBaseDir(null);
        $this->rmdirRecursive($this->tmpDir);
    }

    public function testSesionComercioMotivoEstadoYValidacionCanjeSoloConSpCrud(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);

        $mockSp->method('callSingle')->willReturnCallback(static function (string $sp, array $params): ?array {
            return match ($sp) {
                'sp_usuarios_obtener' => [
                    'usuario_id'  => 7,
                    'nombreu'     => 'encargado1',
                    'estado'      => 'ACTIVO',
                    'comercio_id' => 10,
                    'borrado'     => 0,
                ],
                'sp_comercios_obtener' => [
                    'comercio_id'                => 10,
                    'nombre'                     => 'Patio del Jardín',
                    'estado_autorizacion'        => 'SUSPENDIDO',
                    'observaciones_autorizacion' => 'Falta habilitación',
                    'borrado'                    => 0,
                ],
                'sp_turistas_obtener' => [
                    'turistas_id' => 5,
                    'nombre'      => 'Ana',
                    'apellido'    => 'Gómez',
                ],
                default => null,
            };
        });

        $mockSp->method('call')->willReturnCallback(static function (string $sp, array $params): array {
            return match ($sp) {
                'sp_usuario_roles_obtener_por_usuario' => [
                    ['rol_id' => 3, 'rol_nombre' => 'encargado'],
                ],
                'sp_cupones_obtener' => [[
                    'cupon_id'     => 99,
                    'codigo'       => 'W9BDSXB',
                    'promocion_id' => 20,
                    'turistas_id'  => 5,
                    'emitido_en'   => date('Y-m-d H:i:s'),
                    'vence_en'     => date('Y-m-d 23:59:59', strtotime('+5 days')),
                    'estado'       => 'EMITIDO',
                    'borrado'      => 0,
                ]],
                'sp_promociones_obtener' => [[
                    'promocion_id'            => 20,
                    'comercio_id'             => 10,
                    'categoria_id'            => 2,
                    'modalidad_id'            => 1,
                    'titulo'                  => '2x1 Empanadas',
                    'fecha_inicio'            => date('Y-m-d', strtotime('-1 day')),
                    'fecha_fin'               => date('Y-m-d', strtotime('+5 days')),
                    'stock_total'             => 10,
                    'stock_disponible'        => 8,
                    'estado'                  => 'PUBLICADA',
                    'creado_por'              => 7,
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
                'sp_canjes_obtener' => [],
                default => [],
            };
        });

        LocalStore::setPromocionImagen(20, 'promociones/20-img.webp');

        $adapter = new SpCrudAdapter($mockSp);

        // 1. Sesión trae rol_nombre y motivo_estado del comercio suspendido
        $sesion = $adapter->obtenerSesionUsuario(7);
        $this->assertNotNull($sesion);
        $this->assertSame('encargado', $sesion['rol']);
        $this->assertSame('SUSPENDIDO', $sesion['comercio_estado']);
        $this->assertSame('Falta habilitación', $sesion['comercio_motivo']);

        // 2. Validar canje trae imagen_url desde LocalStore y descuento_visual formateado
        $canje = $adapter->validarCanje('W9BDSXB', 10);
        $this->assertNotNull($canje);
        $this->assertNull($canje['problema']);
        $this->assertSame('promociones/20-img.webp', $canje['imagen_url']);
        $this->assertSame('2×1', $canje['descuento_visual']);
    }

    public function testCrearYListarComercioConCuitEnSpCrud(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);

        $capturedCrear = null;
        $capturedActualizar = null;

        $mockSp->expects($this->once())
            ->method('callWithOut')
            ->with(
                'sp_comercios_crear',
                $this->callback(static function (array $params) use (&$capturedCrear): bool {
                    $capturedCrear = $params;
                    return count($params) === 9 && $params[8] === '30712345678';
                })
            )
            ->willReturn(42);

        $mockSp->method('call')->willReturnCallback(static function (string $sp, array $params) use (&$capturedActualizar): array {
            if ($sp === 'sp_comercios_actualizar') {
                $capturedActualizar = $params;
                return [];
            }
            return match ($sp) {
                'sp_comercios_obtener' => [[
                    'comercio_id'         => 42,
                    'nombre'              => 'Bar Histórico',
                    'cuit'                => '30712345678',
                    'categoria_id'        => 1,
                    'localidad_id'        => 76,
                    'direccion'           => 'Congreso 143',
                    'estado_autorizacion' => 'AUTORIZADO',
                    'activo'              => 1,
                    'borrado'             => 0,
                ]],
                'sp_categorias_comercio_obtener' => [['categoria_id' => 1, 'nombre' => 'Gastronomía']],
                'sp_localidades_obtener' => [['localidad_id' => 76, 'nombre' => 'San Miguel de Tucumán', 'circuitosturisticos_id' => 3]],
                'sp_circuitosturisticos_obtener' => [['circuitosturisticos_id' => 3, 'nombre' => 'Ciudad Histórica']],
                default => [],
            };
        });

        $adapter = new SpCrudAdapter($mockSp);

        $newId = $adapter->crearComercio([
            'nombre'            => 'Bar Histórico',
            'cuit'              => '30712345678',
            'categoria_id'      => 1,
            'direccion'         => 'Congreso 143',
            'localidad_id'      => 76,
            'email_contacto'    => 'contacto@bar.com',
            'telefono_contacto' => '3814123456',
        ]);

        $this->assertSame(42, $newId);
        $this->assertCount(9, $capturedCrear);
        $this->assertSame('30712345678', $capturedCrear[8]);
        $this->assertCount(12, $capturedActualizar);

        // Filtrar por CUIT (con guiones) en listarComercios
        $lista = $adapter->listarComercios(0, '30-71234567-8', '', 0, 0, 20, 0);
        $this->assertCount(1, $lista);
        $this->assertSame('30712345678', $lista[0]['cuit']);
    }

    public function testCambiarEstadosUsaSpDedicadosYConfirmarCanjeNoDuplicaUpdate(): void
    {
        $mockSp = $this->createStub(StoredProcedureCaller::class);
        $calls = [];

        $mockSp->method('callWithOut')->willReturnCallback(static function (string $sp, array $params) use (&$calls): int {
            $calls[] = [$sp, $params];
            return 501;
        });

        $mockSp->method('callSingle')->willReturnCallback(static function (string $sp, array $params): ?array {
            return match ($sp) {
                'sp_usuarios_obtener' => [
                    'usuario_id'    => 7,
                    'nombreu'       => 'user7',
                    'password_hash' => 'hash',
                    'estado'        => 'BLOQUEADO',
                    'activo'        => 0,
                    'borrado'       => 0,
                ],
                'sp_cupones_obtener' => [
                    'cupon_id' => 99,
                    'estado'   => 'CANJEADO',
                ],
                'sp_turistas_obtener' => [
                    'turistas_id' => 5,
                    'nombre'      => 'Ana',
                    'apellido'    => 'Gómez',
                ],
                default => null,
            };
        });

        $mockSp->method('call')->willReturnCallback(static function (string $sp, array $params) use (&$calls): array {
            $calls[] = [$sp, $params];
            return match ($sp) {
                'sp_cupones_obtener' => [[
                    'cupon_id'     => 99,
                    'codigo'       => 'W9BDSXB',
                    'promocion_id' => 20,
                    'turistas_id'  => 5,
                    'emitido_en'   => date('Y-m-d H:i:s'),
                    'vence_en'     => date('Y-m-d 23:59:59', strtotime('+5 days')),
                    'estado'       => 'EMITIDO',
                    'borrado'      => 0,
                ]],
                'sp_promociones_obtener' => [[
                    'promocion_id'            => 20,
                    'comercio_id'             => 10,
                    'categoria_id'            => 2,
                    'modalidad_id'            => 1,
                    'titulo'                  => '2x1 Empanadas',
                    'fecha_inicio'            => date('Y-m-d', strtotime('-1 day')),
                    'fecha_fin'               => date('Y-m-d', strtotime('+5 days')),
                    'stock_total'             => 10,
                    'stock_disponible'        => 8,
                    'estado'                  => 'PUBLICADA',
                    'creado_por'              => 7,
                    'activo'                  => 1,
                    'borrado'                 => 0,
                    'orden'                   => 100,
                ]],
                'sp_comercios_obtener' => [[
                    'comercio_id'         => 10,
                    'nombre'              => 'Patio',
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
                'sp_canjes_obtener' => [],
                default => [],
            };
        });

        $adapter = new SpCrudAdapter($mockSp);

        // 1. cambiarEstadoUsuario -> usa sp_usuarios_desactivar y evita sp_usuarios_actualizar si ya coincidió
        $adapter->cambiarEstadoUsuario(7, 'BLOQUEADO');
        $spNames = array_column($calls, 0);
        $this->assertContains('sp_usuarios_desactivar', $spNames);
        $this->assertNotContains('sp_usuarios_actualizar', $spNames);

        // 2. cambiarEstadoComercio(SUSPENDIDO) -> usa sp_comercios_desactivar y pasa activo = 0
        $calls = [];
        $adapter->cambiarEstadoComercio([
            'comercio_id'  => 10,
            'nombre'       => 'Patio',
            'categoria_id' => 2,
            'direccion'    => 'Av. Aconquija 100',
            'localidad_id' => 1,
        ], 'SUSPENDIDO', 'Falta documentación');
        $this->assertSame('sp_comercios_desactivar', $calls[0][0]);
        $this->assertSame('sp_comercios_actualizar', $calls[1][0]);
        $this->assertSame(0, $calls[1][1][10]); // p_activo = 0

        // 3. cambiarEstadoPromocion(BAJA) -> usa sp_promociones_desactivar y preserva circuito_id
        $calls = [];
        $adapter->cambiarEstadoPromocion([
            'promocion_id'     => 20,
            'comercio_id'      => 10,
            'titulo'           => '2x1',
            'modalidad_id'     => 1,
            'fecha_inicio'     => '2026-01-01',
            'fecha_fin'        => '2026-12-31',
            'stock_total'      => 10,
            'stock_disponible' => 5,
            'creado_por'       => 7,
            'circuito_id'      => 3,
            'categoria_id'     => 2,
        ], 'BAJA');
        $this->assertSame('sp_promociones_desactivar', $calls[0][0]);
        $this->assertSame('sp_promociones_actualizar', $calls[1][0]);
        $this->assertSame(3, $calls[1][1][16]); // p_circuitosturisticos_id preservado
        $this->assertSame(0, $calls[1][1][18]); // p_activo = 0

        // 4. confirmarCanje -> si sp_canjes_crear ya dejó el cupón CANJEADO, no llama sp_cupones_actualizar
        $calls = [];
        $res = $adapter->confirmarCanje('W9BDSXB', 7, 10, 'OK');
        $this->assertSame('CANJEADO', $res['resultado']);
        $spNames = array_column($calls, 0);
        $this->assertContains('sp_canjes_crear', $spNames);
        $this->assertNotContains('sp_cupones_actualizar', $spNames);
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
