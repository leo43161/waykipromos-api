<?php

declare(strict_types=1);

namespace App\Support;

use App\Config\Env;

/**
 * Persistencia auxiliar en disco para datos que no requieren modificar el esquema de MySQL:
 * - Intentos de login (fuerza bruta) cuando falta la tabla `login_intentos`
 * - Auditoría de actividad cuando falta la tabla `actividad`
 * - Metadata opcional (nombre/email/ultimo_acceso de usuarios, imagen_url/logo_url/orden)
 */
final class LocalStore
{
    private static ?string $baseDirOverride = null;

    public static function setBaseDir(?string $dir): void
    {
        self::$baseDirOverride = $dir;
    }

    public static function baseDir(): string
    {
        if (self::$baseDirOverride !== null) {
            return rtrim(self::$baseDirOverride, '/');
        }
        $configured = (string) Env::get('STORAGE_DIR', '');
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        return dirname(__DIR__, 2) . '/storage';
    }

    /**
     * Ejecuta una operación crítica bajo un lock exclusivo en disco (para emisión/canje sin FOR UPDATE).
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withLock(string $name, callable $callback): mixed
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) ?: 'lock';
        $path = self::baseDir() . '/locks/' . $safe . '.lock';
        self::ensureDir(dirname($path));
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return $callback();
        }
        try {
            flock($fp, LOCK_EX);
            return $callback();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    // ---- Intentos de login --------------------------------------------------

    public static function registrarIntentoLogin(string $nombreu, string $ip, bool $exito): void
    {
        $path = self::baseDir() . '/security/login_intentos.json';
        $ahora = time();
        $corte = $ahora - 86400; // retener últimas 24 h

        self::updateJson($path, static function (array $data) use ($nombreu, $ip, $exito, $ahora, $corte): array {
            $items = array_values(array_filter(
                is_array($data['intentos'] ?? null) ? $data['intentos'] : [],
                static fn (array $i): bool => (int) ($i['ts'] ?? 0) >= $corte
            ));
            $items[] = [
                'nombreu' => strtolower($nombreu),
                'ip'      => $ip,
                'exito'   => $exito ? 1 : 0,
                'ts'      => $ahora,
            ];
            return ['intentos' => $items];
        });
    }

    /**
     * @return array{fallidos_usuario: int, fallidos_ip: int}
     */
    public static function contarIntentosFallidos(string $nombreu, string $ip, int $minutos): array
    {
        $path = self::baseDir() . '/security/login_intentos.json';
        $data = self::readJson($path);
        $items = is_array($data['intentos'] ?? null) ? $data['intentos'] : [];

        $usuario = strtolower($nombreu);
        $desde = time() - ($minutos * 60);
        $ultimoExitoUsuario = 0;

        foreach ($items as $item) {
            if (($item['nombreu'] ?? '') === $usuario && (int) ($item['exito'] ?? 0) === 1) {
                $ts = (int) ($item['ts'] ?? 0);
                if ($ts > $ultimoExitoUsuario) {
                    $ultimoExitoUsuario = $ts;
                }
            }
        }

        $fallidosUsuario = 0;
        $fallidosIp = 0;
        foreach ($items as $item) {
            if ((int) ($item['exito'] ?? 0) !== 0) {
                continue;
            }
            $ts = (int) ($item['ts'] ?? 0);
            if ($ts <= $desde) {
                continue;
            }
            if (($item['nombreu'] ?? '') === $usuario && $ts > $ultimoExitoUsuario) {
                $fallidosUsuario++;
            }
            if ($ip !== '' && ($item['ip'] ?? '') === $ip) {
                $fallidosIp++;
            }
        }

        return [
            'fallidos_usuario' => $fallidosUsuario,
            'fallidos_ip'      => $fallidosIp,
        ];
    }

    // ---- Actividad ----------------------------------------------------------

    public static function registrarActividad(array $entry): void
    {
        $path = self::baseDir() . '/logs/actividad.jsonl';
        self::ensureDir(dirname($path));

        $record = [
            'actividad_id'    => (int) round(microtime(true) * 1000),
            'ocurrido_en'     => date('Y-m-d H:i:s'),
            'accion'          => (string) ($entry['accion'] ?? ''),
            'descripcion'     => (string) ($entry['descripcion'] ?? ''),
            'usuario_id'      => ($entry['usuario_id'] ?? null) ? (int) $entry['usuario_id'] : null,
            'usuario_nombre'  => $entry['usuario_nombre'] ?? null,
            'usuario_rol'     => $entry['usuario_rol'] ?? null,
            'turistas_id'     => ($entry['turistas_id'] ?? null) ? (int) $entry['turistas_id'] : null,
            'comercio_id'     => ($entry['comercio_id'] ?? null) ? (int) $entry['comercio_id'] : null,
            'comercio_nombre' => $entry['comercio_nombre'] ?? null,
            'entidad'         => $entry['entidad'] ?? null,
            'entidad_id'      => ($entry['entidad_id'] ?? null) ? (int) $entry['entidad_id'] : null,
            'ip'              => $entry['ip'] ?? null,
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function listarActividad(
        ?int $comercioId,
        int $usuarioId,
        string $accion,
        ?string $desde,
        ?string $hasta,
        int $limite,
        int $offset
    ): array {
        $path = self::baseDir() . '/logs/actividad.jsonl';
        if (!is_file($path)) {
            return [];
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || $lines === []) {
            return [];
        }

        $filtrados = [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $row = json_decode($lines[$i], true);
            if (!is_array($row)) {
                continue;
            }
            if ($comercioId !== null && $comercioId > 0 && (int) ($row['comercio_id'] ?? 0) !== $comercioId) {
                continue;
            }
            if ($usuarioId > 0 && (int) ($row['usuario_id'] ?? 0) !== $usuarioId) {
                continue;
            }
            if ($accion !== '' && ($row['accion'] ?? '') !== $accion) {
                continue;
            }
            $fecha = substr((string) ($row['ocurrido_en'] ?? ''), 0, 10);
            if ($desde !== null && $desde !== '' && $fecha < $desde) {
                continue;
            }
            if ($hasta !== null && $hasta !== '' && $fecha > $hasta) {
                continue;
            }
            $filtrados[] = $row;
        }

        $total = count($filtrados);
        $slice = array_slice($filtrados, max(0, $offset), max(1, $limite));
        foreach ($slice as &$item) {
            $item['total'] = $total;
        }
        unset($item);

        return $slice;
    }

    // ---- Metadata de usuarios (nombre, email, ultimo_acceso) ----------------

    /**
     * @return array<string, mixed>
     */
    public static function getUsuarioMeta(int $usuarioId): array
    {
        $all = self::allUsuariosMeta();
        return is_array($all[(string) $usuarioId] ?? null) ? $all[(string) $usuarioId] : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function allUsuariosMeta(): array
    {
        return self::readJson(self::baseDir() . '/data/usuarios_meta.json');
    }

    public static function setUsuarioMeta(int $usuarioId, array $fields): void
    {
        $path = self::baseDir() . '/data/usuarios_meta.json';
        self::updateJson($path, static function (array $data) use ($usuarioId, $fields): array {
            $key = (string) $usuarioId;
            $actual = is_array($data[$key] ?? null) ? $data[$key] : [];
            $data[$key] = array_merge($actual, $fields);
            return $data;
        });
    }

    // ---- Media y orden de promociones/comercios -----------------------------

    public static function getPromocionImagen(int $promocionId): ?string
    {
        $data = self::readJson(self::baseDir() . '/data/media_index.json');
        $val = $data['promociones'][(string) $promocionId] ?? null;
        return is_string($val) && $val !== '' ? $val : null;
    }

    public static function setPromocionImagen(int $promocionId, ?string $archivo): void
    {
        $path = self::baseDir() . '/data/media_index.json';
        self::updateJson($path, static function (array $data) use ($promocionId, $archivo): array {
            if (!isset($data['promociones']) || !is_array($data['promociones'])) {
                $data['promociones'] = [];
            }
            if ($archivo === null || $archivo === '') {
                unset($data['promociones'][(string) $promocionId]);
            } else {
                $data['promociones'][(string) $promocionId] = $archivo;
            }
            return $data;
        });
    }

    public static function getComercioLogo(int $comercioId): ?string
    {
        $data = self::readJson(self::baseDir() . '/data/media_index.json');
        $val = $data['comercios'][(string) $comercioId] ?? null;
        return is_string($val) && $val !== '' ? $val : null;
    }

    public static function setComercioLogo(int $comercioId, ?string $archivo): void
    {
        $path = self::baseDir() . '/data/media_index.json';
        self::updateJson($path, static function (array $data) use ($comercioId, $archivo): array {
            if (!isset($data['comercios']) || !is_array($data['comercios'])) {
                $data['comercios'] = [];
            }
            if ($archivo === null || $archivo === '') {
                unset($data['comercios'][(string) $comercioId]);
            } else {
                $data['comercios'][(string) $comercioId] = $archivo;
            }
            return $data;
        });
    }

    public static function getPromocionOrden(int $promocionId): int
    {
        $data = self::readJson(self::baseDir() . '/data/promos_meta.json');
        return isset($data[(string) $promocionId]['orden']) ? (int) $data[(string) $promocionId]['orden'] : 100;
    }

    public static function setPromocionOrden(int $promocionId, int $orden): void
    {
        $path = self::baseDir() . '/data/promos_meta.json';
        self::updateJson($path, static function (array $data) use ($promocionId, $orden): array {
            $data[(string) $promocionId]['orden'] = $orden;
            return $data;
        });
    }

    // ---- Helpers internos ---------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private static function readJson(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutator
     */
    private static function updateJson(string $path, callable $mutator): void
    {
        self::ensureDir(dirname($path));
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return;
        }
        try {
            if (flock($fp, LOCK_EX)) {
                $raw = stream_get_contents($fp);
                $current = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
                if (!is_array($current)) {
                    $current = [];
                }
                $next = $mutator($current);
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, (string) json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                fflush($fp);
                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }
}
