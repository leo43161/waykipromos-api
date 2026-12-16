<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Valida estáticamente que toda llamada a los 127 SPs instalados en `huakipromo`
 * dentro de `src/` coincida en tipo de llamada (call vs callWithOut) y cantidad
 * exacta de argumentos IN con las cabeceras verificadas en vivo.
 */
final class SpSignaturesContractTest extends TestCase
{
    /**
     * Catálogo real relevado en `huakipromo`:
     * nombre_sp => [cantidad_IN, tiene_OUT]
     *
     * @var array<string, array{0: int, 1: bool}>
     */
    private const HUAKIPROMO_SPS = [
        'sp_canjes_actualizar'                   => [2, false],
        'sp_canjes_crear'                        => [4, true],
        'sp_canjes_eliminar'                     => [1, false],
        'sp_canjes_obtener'                      => [1, false],
        'sp_categorias_comercio_activar'         => [1, false],
        'sp_categorias_comercio_actualizar'      => [4, false],
        'sp_categorias_comercio_crear'           => [1, true],
        'sp_categorias_comercio_desactivar'      => [1, false],
        'sp_categorias_comercio_eliminar'        => [1, false],
        'sp_categorias_comercio_obtener'         => [1, false],
        'sp_circuitosturisticos_activar'         => [1, false],
        'sp_circuitosturisticos_actualizar'      => [5, false],
        'sp_circuitosturisticos_crear'           => [3, true],
        'sp_circuitosturisticos_desactivar'      => [1, false],
        'sp_circuitosturisticos_eliminar'        => [1, false],
        'sp_circuitosturisticos_obtener'         => [1, false],
        'sp_comercios_activar'                   => [1, false],
        'sp_comercios_actualizar'                => [12, false],
        'sp_comercios_crear'                     => [9, true],
        'sp_comercios_desactivar'                => [1, false],
        'sp_comercios_eliminar'                  => [1, false],
        'sp_comercios_obtener'                   => [1, false],
        'sp_companias_activar'                   => [1, false],
        'sp_companias_actualizar'                => [4, false],
        'sp_companias_crear'                     => [2, false],
        'sp_companias_desactivar'                => [1, false],
        'sp_companias_eliminar'                  => [1, false],
        'sp_companias_obtener'                   => [1, false],
        'sp_cupones_activar'                     => [1, false],
        'sp_cupones_actualizar'                  => [4, false],
        'sp_cupones_crear'                       => [5, true],
        'sp_cupones_desactivar'                  => [1, false],
        'sp_cupones_eliminar'                    => [1, false],
        'sp_cupones_obtener'                     => [1, false],
        'sp_duraciones_estadia_activar'          => [1, false],
        'sp_duraciones_estadia_actualizar'       => [5, false],
        'sp_duraciones_estadia_crear'            => [2, true],
        'sp_duraciones_estadia_desactivar'       => [1, false],
        'sp_duraciones_estadia_eliminar'         => [1, false],
        'sp_duraciones_estadia_obtener'          => [1, false],
        'sp_encuestas_turisticas_activar'        => [1, false],
        'sp_encuestas_turisticas_actualizar'     => [12, false],
        'sp_encuestas_turisticas_crear'          => [9, true],
        'sp_encuestas_turisticas_desactivar'     => [1, false],
        'sp_encuestas_turisticas_eliminar'       => [1, false],
        'sp_encuestas_turisticas_listar_detalle' => [2, false],
        'sp_encuestas_turisticas_obtener'        => [1, false],
        'sp_localidades_activar'                 => [1, false],
        'sp_localidades_actualizar'              => [7, false],
        'sp_localidades_crear'                   => [4, true],
        'sp_localidades_desactivar'              => [1, false],
        'sp_localidades_eliminar'                => [1, false],
        'sp_localidades_obtener'                 => [1, false],
        'sp_modalidades_descuento_activar'       => [1, false],
        'sp_modalidades_descuento_actualizar'    => [6, false],
        'sp_modalidades_descuento_crear'         => [3, true],
        'sp_modalidades_descuento_desactivar'    => [1, false],
        'sp_modalidades_descuento_eliminar'      => [1, false],
        'sp_modalidades_descuento_obtener'       => [1, false],
        'sp_motivos_visita_activar'              => [1, false],
        'sp_motivos_visita_actualizar'           => [4, false],
        'sp_motivos_visita_crear'                => [1, true],
        'sp_motivos_visita_desactivar'           => [1, false],
        'sp_motivos_visita_eliminar'             => [1, false],
        'sp_motivos_visita_obtener'              => [1, false],
        'sp_paises_activar'                      => [1, false],
        'sp_paises_actualizar'                   => [5, false],
        'sp_paises_crear'                        => [2, true],
        'sp_paises_desactivar'                   => [1, false],
        'sp_paises_eliminar'                     => [1, false],
        'sp_paises_obtener'                      => [1, false],
        'sp_promociones_activar'                 => [1, false],
        'sp_promociones_actualizar'              => [21, false],
        'sp_promociones_crear'                   => [17, true],
        'sp_promociones_desactivar'              => [1, false],
        'sp_promociones_detalle_publico'         => [1, false],
        'sp_promociones_eliminar'                => [1, false],
        'sp_promociones_listar_gestion'          => [3, false],
        'sp_promociones_listar_por_circuito_lugar' => [2, false],
        'sp_promociones_listar_publicas'         => [5, false],
        'sp_promociones_obtener'                 => [1, false],
        'sp_provincias_activar'                  => [1, false],
        'sp_provincias_actualizar'               => [5, false],
        'sp_provincias_crear'                    => [2, true],
        'sp_provincias_desactivar'               => [1, false],
        'sp_provincias_eliminar'                 => [1, false],
        'sp_provincias_obtener'                  => [1, false],
        'sp_rangos_edad_activar'                 => [1, false],
        'sp_rangos_edad_actualizar'              => [5, false],
        'sp_rangos_edad_crear'                   => [2, true],
        'sp_rangos_edad_desactivar'              => [1, false],
        'sp_rangos_edad_eliminar'                => [1, false],
        'sp_rangos_edad_obtener'                 => [1, false],
        'sp_roles_activar'                       => [1, false],
        'sp_roles_actualizar'                    => [5, false],
        'sp_roles_crear'                         => [2, true],
        'sp_roles_desactivar'                    => [1, false],
        'sp_roles_eliminar'                      => [1, false],
        'sp_roles_obtener'                       => [1, false],
        'sp_rrss_activar'                        => [1, false],
        'sp_rrss_actualizar'                     => [4, false],
        'sp_rrss_crear'                          => [2, false],
        'sp_rrss_desactivar'                     => [1, false],
        'sp_rrss_eliminar'                       => [1, false],
        'sp_rrss_obtener'                        => [1, false],
        'sp_turistas_activar'                    => [1, false],
        'sp_turistas_actualizar'                 => [11, false],
        'sp_turistas_crear'                      => [10, true],
        'sp_turistas_desactivar'                 => [1, false],
        'sp_turistas_eliminar'                   => [1, false],
        'sp_turistas_obtener'                    => [1, false],
        'sp_turistas_obtener_por_google_sub'     => [1, false],
        'sp_usuarios_activar'                    => [1, false],
        'sp_usuarios_actualizar'                 => [9, false],
        'sp_usuarios_crear'                      => [5, true],
        'sp_usuarios_desactivar'                 => [1, false],
        'sp_usuarios_eliminar'                   => [1, false],
        'sp_usuarios_listar_por_comercio'        => [1, false],
        'sp_usuarios_obtener'                    => [1, false],
        'sp_usuarios_obtener_por_nombreu'        => [1, false],
        'sp_usuario_roles_activar'               => [2, false],
        'sp_usuario_roles_actualizar'            => [4, false],
        'sp_usuario_roles_crear'                 => [3, false],
        'sp_usuario_roles_desactivar'            => [2, false],
        'sp_usuario_roles_eliminar'              => [2, false],
        'sp_usuario_roles_obtener'               => [2, false],
        'sp_usuario_roles_obtener_por_usuario'   => [1, false],
    ];

    public function testTodasLasLlamadasASpsInstaladosCumplenFirmasDeHuakipromo(): void
    {
        $srcDir = dirname(__DIR__, 2) . '/src';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir));

        $verificadas = 0;
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            $tokens = token_get_all((string) file_get_contents($path));
            $n = count($tokens);

            for ($i = 0; $i < $n; $i++) {
                if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING) {
                    continue;
                }
                $method = $tokens[$i][1];
                if (!in_array($method, ['call', 'callSingle', 'callWithOut', 'safeCall', 'safeCallSingle'], true)) {
                    continue;
                }

                // Verificar que sea llamada de método ($obj->call(...)) y no definición de función
                $prev = $i - 1;
                while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
                    $prev--;
                }
                if ($prev < 0 || !is_array($tokens[$prev]) || $tokens[$prev][0] !== T_OBJECT_OPERATOR) {
                    continue;
                }

                $open = $i + 1;
                while ($open < $n && is_array($tokens[$open]) && $tokens[$open][0] === T_WHITESPACE) {
                    $open++;
                }
                if ($open >= $n || $tokens[$open] !== '(') {
                    continue;
                }

                // Primer argumento: string literal con nombre del SP
                $arg1 = $open + 1;
                while ($arg1 < $n && is_array($tokens[$arg1]) && $tokens[$arg1][0] === T_WHITESPACE) {
                    $arg1++;
                }
                if ($arg1 >= $n || !is_array($tokens[$arg1]) || $tokens[$arg1][0] !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }

                $spName = trim($tokens[$arg1][1], "'\"");
                if (!isset(self::HUAKIPROMO_SPS[$spName])) {
                    continue;
                }

                [$expectedIn, $hasOut] = self::HUAKIPROMO_SPS[$spName];
                $line = $tokens[$i][2];
                $relPath = str_replace($srcDir . '/', 'src/', $path);

                // 1. Verificar método correcto según OUT
                if ($hasOut) {
                    $this->assertSame(
                        'callWithOut',
                        $method,
                        "{$relPath}:{$line} llama a {$spName} con {$method}() pero el SP tiene parámetro OUT"
                    );
                } else {
                    $this->assertNotSame(
                        'callWithOut',
                        $method,
                        "{$relPath}:{$line} llama a {$spName} con callWithOut() pero el SP NO tiene parámetro OUT"
                    );
                }

                // 2. Si el segundo argumento es un array literal [...], contar elementos top-level
                $comma = $arg1 + 1;
                while ($comma < $n && is_array($tokens[$comma]) && $tokens[$comma][0] === T_WHITESPACE) {
                    $comma++;
                }
                if ($comma < $n && $tokens[$comma] === ',') {
                    $arg2 = $comma + 1;
                    while ($arg2 < $n && is_array($tokens[$arg2]) && $tokens[$arg2][0] === T_WHITESPACE) {
                        $arg2++;
                    }
                    if ($arg2 < $n && $tokens[$arg2] === '[') {
                        $count = $this->countArrayElements($tokens, $arg2);
                        $this->assertSame(
                            $expectedIn,
                            $count,
                            "{$relPath}:{$line} pasa {$count} parámetros IN a {$spName}, pero huakipromo espera {$expectedIn}"
                        );
                    }
                }

                $verificadas++;
            }
        }

        $this->assertGreaterThan(50, $verificadas, 'Deben verificarse al menos 50 llamadas a SPs reales');
    }

    public function testControladoresYRutasLegacyNoExisten(): void
    {
        $root = dirname(__DIR__, 2);
        $legacy = [
            'src/Controllers/AdminController.php',
            'src/Controllers/ComercioPromocionesController.php',
            'src/Controllers/CuponesController.php',
            'src/Controllers/EncuestasController.php',
            'src/Controllers/OfertasController.php',
            'src/Routes/AdminRoutes.php',
            'src/Routes/ComercioRoutes.php',
            'src/Routes/TuristaRoutes.php',
        ];
        foreach ($legacy as $file) {
            $this->assertFileDoesNotExist($root . '/' . $file, "Archivo legacy no debería existir: {$file}");
        }
    }

    /**
     * @param list<mixed> $tokens
     */
    private function countArrayElements(array $tokens, int $startBracket): int
    {
        $n = count($tokens);
        $depthSquare = 0;
        $depthParen = 0;
        $depthCurly = 0;
        $count = 0;
        $hasTokenInCurrent = false;

        for ($k = $startBracket; $k < $n; $k++) {
            $t = $tokens[$k];
            $text = is_array($t) ? $t[1] : $t;

            if ($k === $startBracket) {
                $depthSquare = 1;
                continue;
            }

            if ($text === '[') {
                $depthSquare++;
                $hasTokenInCurrent = true;
            } elseif ($text === ']') {
                $depthSquare--;
                if ($depthSquare === 0) {
                    if ($hasTokenInCurrent) {
                        $count++;
                    }
                    break;
                }
            } elseif ($text === '(') {
                $depthParen++;
                $hasTokenInCurrent = true;
            } elseif ($text === ')') {
                $depthParen--;
            } elseif ($text === '{') {
                $depthCurly++;
                $hasTokenInCurrent = true;
            } elseif ($text === '}') {
                $depthCurly--;
            } elseif ($text === ',' && $depthSquare === 1 && $depthParen === 0 && $depthCurly === 0) {
                if ($hasTokenInCurrent) {
                    $count++;
                    $hasTokenInCurrent = false;
                }
            } elseif (!is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $hasTokenInCurrent = true;
            }
        }

        return $count;
    }
}
