<?php

declare(strict_types=1);

namespace App\Database;

use App\Controllers\CanjesController;
use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\ValidationException;
use App\Support\Codigo;
use App\Support\LocalStore;

/**
 * Capa de acceso basada EXCLUSIVAMENTE en los 127 Stored Procedures CRUD/listado
 * instalados en `huakipromo` + `LocalStore`.
 *
 * No ejecuta ningún SELECT/INSERT/UPDATE/DELETE directo sobre tablas, por lo que
 * funciona al 100% bajo `GRANT EXECUTE ON huakipromo.*` (permiso real de `huakiuser`).
 */
final class SpCrudAdapter
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    /**
     * Indica si la base conectada tiene el set de SPs CRUD instalado.
     */
    public function disponible(): bool
    {
        try {
            return SchemaInspector::hasProcedure('sp_usuarios_obtener')
                && SchemaInspector::hasProcedure('sp_comercios_obtener')
                && SchemaInspector::hasProcedure('sp_promociones_obtener');
        } catch (\Throwable) {
            return false;
        }
    }

    // =========================================================================
    // Catálogos y opciones de encuesta
    // =========================================================================

    /**
     * @return array<string, list<array{id: int, nombre: string}>>
     */
    public function encuestaOpciones(): array
    {
        $grupos = [
            'rangos_edad' => [],
            'duraciones'  => [],
            'motivos'     => [],
            'companias'   => [],
            'medios'      => [],
            'provincias'  => [],
            'paises'      => [],
        ];

        $mapear = static function (array $rows, string $idKey, string $nameKey, ?callable $filtro = null, ?string $ordenKey = null): array {
            $filtradas = array_values(array_filter($rows, static function (array $r) use ($filtro): bool {
                if ((int) ($r['activo'] ?? 1) !== 1 || (int) ($r['borrado'] ?? 0) !== 0) {
                    return false;
                }
                return $filtro === null ? true : (bool) $filtro($r);
            }));

            usort($filtradas, static function (array $a, array $b) use ($ordenKey, $nameKey): int {
                if ($ordenKey !== null && isset($a[$ordenKey], $b[$ordenKey])) {
                    $cmp = ((int) $a[$ordenKey]) <=> ((int) $b[$ordenKey]);
                    if ($cmp !== 0) {
                        return $cmp;
                    }
                }
                return strcoll((string) ($a[$nameKey] ?? ''), (string) ($b[$nameKey] ?? ''));
            });

            return array_values(array_map(static fn (array $r): array => [
                'id'     => (int) ($r[$idKey] ?? 0),
                'nombre' => (string) ($r[$nameKey] ?? ''),
            ], $filtradas));
        };

        $grupos['rangos_edad'] = $mapear($this->safeCall('sp_rangos_edad_obtener', [0]), 'rango_edad_id', 'etiqueta', null, 'orden');
        $grupos['duraciones']  = $mapear($this->safeCall('sp_duraciones_estadia_obtener', [0]), 'duracion_id', 'etiqueta', null, 'orden');
        $grupos['motivos']     = $mapear($this->safeCall('sp_motivos_visita_obtener', [0]), 'motivo_id', 'nombre', null, 'motivo_id');
        $grupos['companias']   = $mapear($this->safeCall('sp_companias_obtener', [0]), 'companias_id', 'nombre', null, 'companias_id');
        $grupos['medios']      = $mapear($this->safeCall('sp_rrss_obtener', [0]), 'rrss_id', 'nombre', null, 'rrss_id');
        $grupos['provincias']  = $mapear($this->safeCall('sp_provincias_obtener', [0]), 'provincia_id', 'nombre', static fn (array $r): bool => (int) ($r['pais_id'] ?? 0) === 1);
        $grupos['paises']      = $mapear($this->safeCall('sp_paises_obtener', [0]), 'pais_id', 'nombre', static fn (array $r): bool => (int) ($r['pais_id'] ?? 0) !== 1);

        return $grupos;
    }

    // =========================================================================
    // Usuarios y Sesión
    // =========================================================================

    public function buscarUsuarioPorIdentificador(string $identificador): ?array
    {
        $id = strtolower(trim($identificador));
        if ($id === '') {
            return null;
        }

        $u = $this->safeCallSingle('sp_usuarios_obtener_por_nombreu', [$id]);
        if ($u === null && str_contains($id, '@')) {
            $alias = strtolower(explode('@', $id)[0]);
            $u = $this->safeCallSingle('sp_usuarios_obtener_por_nombreu', [$alias]);
        }

        if ($u !== null && (int) ($u['borrado'] ?? 0) === 1) {
            return null;
        }
        return $u;
    }

    public function obtenerUsuarioPorId(int $usuarioId): ?array
    {
        if ($usuarioId <= 0) {
            return null;
        }
        $u = $this->safeCallSingle('sp_usuarios_obtener', [$usuarioId]);
        if ($u === null || (int) ($u['borrado'] ?? 0) === 1) {
            return null;
        }
        return $u;
    }

    public function obtenerSesionUsuario(int $usuarioId, ?array $uBase = null): ?array
    {
        $u = $uBase ?? $this->obtenerUsuarioPorId($usuarioId);
        if ($u === null || (int) ($u['borrado'] ?? 0) === 1) {
            return null;
        }

        $roles = $this->safeCall('sp_usuario_roles_obtener_por_usuario', [$usuarioId]);
        $rol = null;
        foreach ($roles as $r) {
            if ((int) ($r['borrado'] ?? 0) === 0 && (int) ($r['activo'] ?? 1) === 1) {
                $rol = $r['rol_nombre'] ?? ($r['nombre'] ?? null);
                if ($rol !== null && $rol !== '') {
                    break;
                }
            }
        }

        $comercioId = empty($u['comercio_id']) ? null : (int) $u['comercio_id'];
        $comercioNombre = null;
        $comercioEstado = null;
        $comercioMotivo = null;
        if ($comercioId !== null) {
            $c = $this->safeCallSingle('sp_comercios_obtener', [$comercioId]);
            if ($c !== null && (int) ($c['borrado'] ?? 0) === 0) {
                $comercioNombre = $c['nombre'] ?? null;
                $comercioEstado = $c['estado_autorizacion'] ?? 'AUTORIZADO';
                $comercioMotivo = $c['observaciones_autorizacion'] ?? null;
            }
        }

        $meta = LocalStore::getUsuarioMeta($usuarioId);
        return [
            'usuario_id'      => $usuarioId,
            'nombreu'         => $u['nombreu'] ?? '',
            'nombre'          => $u['nombre'] ?? ($meta['nombre'] ?? ($u['nombreu'] ?? '')),
            'email'           => $u['email'] ?? ($meta['email'] ?? null),
            'telefono'        => $u['telefono'] ?? null,
            'estado'          => $u['estado'] ?? '',
            'rol'             => $rol,
            'comercio_id'     => $comercioId,
            'comercio_nombre' => $comercioNombre,
            'comercio_estado' => $comercioEstado,
            'comercio_motivo' => $comercioMotivo,
            'ultimo_acceso'   => $u['ultimo_acceso'] ?? ($meta['ultimo_acceso'] ?? null),
        ];
    }

    public function actualizarPasswordUsuario(int $usuarioId, string $hash): void
    {
        $u = $this->obtenerUsuarioPorId($usuarioId);
        if ($u === null) {
            return;
        }
        $this->sp->call('sp_usuarios_actualizar', [
            $usuarioId,
            $u['nombreu'],
            $hash,
            $u['telefono'] ?? null,
            $u['localidad_id'] ?? null,
            $u['estado'] ?? 'ACTIVO',
            (int) ($u['activo'] ?? 1),
            (int) ($u['borrado'] ?? 0),
            $u['comercio_id'] ?? null,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarUsuarios(
        int $usuarioId,
        ?int $comercioId,
        string $rolFiltro,
        string $estado,
        string $q,
        int $limite,
        int $offset
    ): array {
        if ($usuarioId > 0) {
            $raw = $this->safeCall('sp_usuarios_obtener', [$usuarioId]);
        } elseif ($comercioId !== null && $comercioId > 0) {
            $raw = $this->safeCall('sp_usuarios_listar_por_comercio', [$comercioId]);
        } else {
            $raw = $this->safeCall('sp_usuarios_obtener', [0]);
        }

        $comerciosMap = $this->indexBy($this->safeCall('sp_comercios_obtener', [0]), 'comercio_id');
        $metaAll = LocalStore::allUsuariosMeta();
        $qLower = mb_strtolower($q);
        $filtrados = [];

        foreach ($raw as $u) {
            if ((int) ($u['borrado'] ?? 0) === 1) {
                continue;
            }
            $uid = (int) ($u['usuario_id'] ?? 0);
            if ($usuarioId > 0 && $uid !== $usuarioId) {
                continue;
            }
            $cid = empty($u['comercio_id']) ? null : (int) $u['comercio_id'];
            if ($comercioId !== null && $comercioId > 0 && $cid !== $comercioId) {
                continue;
            }
            if ($estado !== '' && strtoupper((string) ($u['estado'] ?? '')) !== $estado) {
                continue;
            }

            $roles = $this->safeCall('sp_usuario_roles_obtener_por_usuario', [$uid]);
            $rol = '';
            foreach ($roles as $r) {
                if ((int) ($r['borrado'] ?? 0) === 0 && (int) ($r['activo'] ?? 1) === 1) {
                    $rol = (string) ($r['rol_nombre'] ?? ($r['nombre'] ?? ''));
                    if ($rol !== '') {
                        break;
                    }
                }
            }
            if ($rolFiltro !== '' && $rol !== $rolFiltro) {
                continue;
            }

            $meta = $metaAll[(string) $uid] ?? [];
            $nombre = $u['nombre'] ?? ($meta['nombre'] ?? ($u['nombreu'] ?? ''));
            $email = $u['email'] ?? ($meta['email'] ?? null);
            $comercioNombre = $cid !== null ? ($comerciosMap[$cid]['nombre'] ?? null) : null;

            if ($qLower !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($u['nombreu'] ?? ''),
                    (string) $nombre,
                    (string) ($email ?? ''),
                    (string) ($comercioNombre ?? ''),
                ]));
                if (!str_contains($haystack, $qLower)) {
                    continue;
                }
            }

            $filtrados[] = [
                'usuario_id'      => $uid,
                'nombreu'         => $u['nombreu'] ?? '',
                'nombre'          => $nombre,
                'email'           => $email,
                'telefono'        => $u['telefono'] ?? null,
                'estado'          => $u['estado'] ?? '',
                'rol'             => $rol,
                'comercio_id'     => $cid,
                'comercio_nombre' => $comercioNombre,
                'ultimo_acceso'   => $u['ultimo_acceso'] ?? ($meta['ultimo_acceso'] ?? null),
                'creado_en'       => $u['creado_en'] ?? null,
            ];
        }

        usort($filtrados, static fn (array $a, array $b): int =>
            (($a['estado'] === 'ACTIVO') ? 0 : 1) <=> (($b['estado'] === 'ACTIVO') ? 0 : 1)
            ?: strcasecmp((string) $a['nombre'], (string) $b['nombre'])
            ?: strcasecmp((string) $a['nombreu'], (string) $b['nombreu'])
        );

        return $this->paginar($filtrados, $limite, $offset);
    }

    public function crearUsuario(
        string $usuario,
        string $passwordHash,
        string $nombre,
        ?string $email,
        ?string $telefono,
        ?int $comercioId,
        string $rol,
        ?int $asignadoPor
    ): int {
        if ($this->buscarUsuarioPorIdentificador($usuario) !== null) {
            throw new ConflictException('Ese nombre de usuario ya existe. Probá con otro.', 'USUARIO_REPETIDO', ['usuario' => 'Ya existe']);
        }

        $rolId = $this->resolverRolId($rol);
        if ($rolId === null) {
            throw new ValidationException('Ese rol no existe en la base.', ['rol' => 'Rol inexistente']);
        }

        $id = (int) $this->sp->callWithOut('sp_usuarios_crear', [
            $usuario,
            $passwordHash,
            $telefono,
            null,
            $comercioId,
        ]);

        $this->sp->call('sp_usuario_roles_crear', [$id, $rolId, $asignadoPor]);
        LocalStore::setUsuarioMeta($id, [
            'nombre' => $nombre,
            'email'  => $email,
        ]);

        return $id;
    }

    public function editarUsuario(
        int $usuarioId,
        string $nombre,
        ?string $email,
        ?string $telefono,
        string $rol,
        ?int $asignadoPor
    ): void {
        $u = $this->obtenerUsuarioPorId($usuarioId);
        if ($u === null) {
            return;
        }

        $this->sp->call('sp_usuarios_actualizar', [
            $usuarioId,
            $u['nombreu'],
            $u['password_hash'],
            $telefono,
            $u['localidad_id'] ?? null,
            $u['estado'] ?? 'ACTIVO',
            (int) ($u['activo'] ?? 1),
            (int) ($u['borrado'] ?? 0),
            $u['comercio_id'] ?? null,
        ]);

        if ($rol !== '') {
            $rolId = $this->resolverRolId($rol);
            if ($rolId === null) {
                throw new ValidationException('Ese rol no existe en la base.', ['rol' => 'Rol inexistente']);
            }
            $actuales = $this->safeCall('sp_usuario_roles_obtener_por_usuario', [$usuarioId]);
            $yaTiene = false;
            foreach ($actuales as $r) {
                $rid = (int) ($r['rol_id'] ?? 0);
                if ($rid === $rolId) {
                    $yaTiene = true;
                } elseif ($rid > 0) {
                    try {
                        $this->sp->call('sp_usuario_roles_eliminar', [$usuarioId, $rid]);
                    } catch (\Throwable) {
                        $this->sp->call('sp_usuario_roles_actualizar', [$usuarioId, $rid, $asignadoPor, 1]);
                    }
                }
            }
            if ($yaTiene) {
                $this->sp->call('sp_usuario_roles_actualizar', [$usuarioId, $rolId, $asignadoPor, 0]);
            } else {
                try {
                    $this->sp->call('sp_usuario_roles_crear', [$usuarioId, $rolId, $asignadoPor]);
                } catch (\Throwable) {
                    $this->sp->call('sp_usuario_roles_actualizar', [$usuarioId, $rolId, $asignadoPor, 0]);
                }
            }
        }

        LocalStore::setUsuarioMeta($usuarioId, [
            'nombre' => $nombre,
            'email'  => $email,
        ]);
    }

    public function cambiarEstadoUsuario(int $usuarioId, string $estado): void
    {
        $u = $this->obtenerUsuarioPorId($usuarioId);
        if ($u === null) {
            return;
        }
        $this->sp->call('sp_usuarios_actualizar', [
            $usuarioId,
            $u['nombreu'],
            $u['password_hash'],
            $u['telefono'] ?? null,
            $u['localidad_id'] ?? null,
            $estado,
            $estado === 'ACTIVO' ? 1 : 0,
            (int) ($u['borrado'] ?? 0),
            $u['comercio_id'] ?? null,
        ]);
    }

    // =========================================================================
    // Comercios
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listarComercios(
        int $comercioId,
        string $q,
        string $estado,
        int $categoriaId,
        int $localidadId,
        int $limite,
        int $offset
    ): array {
        $raw = $this->safeCall('sp_comercios_obtener', [$comercioId]);
        $cats = $this->indexBy($this->safeCall('sp_categorias_comercio_obtener', [0]), 'categoria_id');
        $locs = $this->indexBy($this->safeCall('sp_localidades_obtener', [0]), 'localidad_id');
        $cirs = $this->indexBy($this->safeCall('sp_circuitosturisticos_obtener', [0]), 'circuitosturisticos_id');
        $promos = $this->safeCall('sp_promociones_obtener', [0]);
        $usuarios = $this->safeCall('sp_usuarios_obtener', [0]);
        $cupones = $this->safeCall('sp_cupones_obtener', [0]);

        $promoComercio = [];
        $promosPublicasPorComercio = [];
        $hoy = date('Y-m-d');
        foreach ($promos as $p) {
            if ((int) ($p['borrado'] ?? 0) === 1) {
                continue;
            }
            $pid = (int) ($p['promocion_id'] ?? 0);
            $cid = (int) ($p['comercio_id'] ?? 0);
            $promoComercio[$pid] = $cid;
            if (
                ($p['estado'] ?? '') === 'PUBLICADA'
                && (int) ($p['activo'] ?? 0) === 1
                && $hoy >= (string) ($p['fecha_inicio'] ?? '')
                && $hoy <= (string) ($p['fecha_fin'] ?? '')
            ) {
                $promosPublicasPorComercio[$cid] = ($promosPublicasPorComercio[$cid] ?? 0) + 1;
            }
        }

        $usuariosActivosPorComercio = [];
        foreach ($usuarios as $u) {
            if ((int) ($u['borrado'] ?? 0) === 0 && strtoupper((string) ($u['estado'] ?? '')) === 'ACTIVO' && !empty($u['comercio_id'])) {
                $cid = (int) $u['comercio_id'];
                $usuariosActivosPorComercio[$cid] = ($usuariosActivosPorComercio[$cid] ?? 0) + 1;
            }
        }

        $emitidosPorComercio = [];
        $canjeadosPorComercio = [];
        foreach ($cupones as $cu) {
            if ((int) ($cu['borrado'] ?? 0) === 1) {
                continue;
            }
            $cid = $promoComercio[(int) ($cu['promocion_id'] ?? 0)] ?? 0;
            if ($cid > 0) {
                $emitidosPorComercio[$cid] = ($emitidosPorComercio[$cid] ?? 0) + 1;
                if (($cu['estado'] ?? '') === 'CANJEADO') {
                    $canjeadosPorComercio[$cid] = ($canjeadosPorComercio[$cid] ?? 0) + 1;
                }
            }
        }

        $qLower = mb_strtolower($q);
        $filtrados = [];

        foreach ($raw as $c) {
            if ((int) ($c['borrado'] ?? 0) === 1) {
                continue;
            }
            $cid = (int) ($c['comercio_id'] ?? 0);
            if ($comercioId > 0 && $cid !== $comercioId) {
                continue;
            }
            if ($estado !== '' && strtoupper((string) ($c['estado_autorizacion'] ?? '')) !== $estado) {
                continue;
            }
            if ($categoriaId > 0 && (int) ($c['categoria_id'] ?? 0) !== $categoriaId) {
                continue;
            }
            if ($localidadId > 0 && (int) ($c['localidad_id'] ?? 0) !== $localidadId) {
                continue;
            }

            $loc = $locs[(int) ($c['localidad_id'] ?? 0)] ?? [];
            $cirId = empty($loc['circuitosturisticos_id']) ? null : (int) $loc['circuitosturisticos_id'];
            $catNombre = $cats[(int) ($c['categoria_id'] ?? 0)]['nombre'] ?? '';
            $locNombre = $loc['nombre'] ?? '';
            $cirNombre = $cirId !== null ? ($cirs[$cirId]['nombre'] ?? null) : null;

            if ($qLower !== '') {
                $cuitStr = (string) ($c['cuit'] ?? '');
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($c['nombre'] ?? ''),
                    (string) ($c['direccion'] ?? ''),
                    (string) $locNombre,
                    (string) ($c['email_contacto'] ?? ''),
                    $cuitStr,
                ]));
                $qDigits = preg_replace('/[^0-9]/', '', $qLower) ?? '';
                $matchCuit = $qDigits !== '' && $cuitStr !== '' && str_contains($cuitStr, $qDigits);
                if (!str_contains($haystack, $qLower) && !$matchCuit) {
                    continue;
                }
            }

            $autorizado = ($c['estado_autorizacion'] ?? '') === 'AUTORIZADO' && (int) ($c['activo'] ?? 1) === 1;
            $filtrados[] = [
                'comercio_id'                => $cid,
                'nombre'                     => $c['nombre'] ?? '',
                'cuit'                       => (string) ($c['cuit'] ?? ''),
                'direccion'                  => $c['direccion'] ?? '',
                'email_contacto'             => $c['email_contacto'] ?? null,
                'telefono_contacto'          => $c['telefono_contacto'] ?? null,
                'logo_url'                   => $c['logo_url'] ?? LocalStore::getComercioLogo($cid),
                'estado_autorizacion'        => $c['estado_autorizacion'] ?? 'PENDIENTE',
                'observaciones_autorizacion' => $c['observaciones_autorizacion'] ?? null,
                'autorizado_en'              => $c['autorizado_en'] ?? null,
                'creado_en'                  => $c['creado_en'] ?? null,
                'categoria_id'               => (int) ($c['categoria_id'] ?? 0),
                'categoria_nombre'           => $catNombre,
                'localidad_id'               => (int) ($c['localidad_id'] ?? 0),
                'localidad_nombre'           => $locNombre,
                'circuito_id'                => $cirId,
                'circuito_nombre'            => $cirNombre,
                'promociones_publicadas'     => $autorizado ? ($promosPublicasPorComercio[$cid] ?? 0) : 0,
                'usuarios_activos'           => $usuariosActivosPorComercio[$cid] ?? 0,
                'cupones_emitidos'           => $emitidosPorComercio[$cid] ?? 0,
                'cupones_canjeados'          => $canjeadosPorComercio[$cid] ?? 0,
            ];
        }

        usort($filtrados, static fn (array $a, array $b): int => strcasecmp((string) $a['nombre'], (string) $b['nombre']));

        return $this->paginar($filtrados, $limite, $offset);
    }

    public function crearComercio(array $d): int
    {
        $ahora = date('Y-m-d H:i:s');
        $cuit = (string) ($d['cuit'] ?? '');
        $crearParams = [
            $d['nombre'],
            $d['categoria_id'],
            $d['direccion'],
            $d['localidad_id'],
            $d['email_contacto'],
            $d['telefono_contacto'],
            null,
            $ahora,
        ];
        if (SchemaInspector::procedureHasParameter('sp_comercios_crear', 'p_cuit', true)) {
            $crearParams[] = $cuit;
        }
        $id = (int) $this->sp->callWithOut('sp_comercios_crear', $crearParams);

        // Asegurar estado AUTORIZADO al dar de alta desde el Ente
        $this->llamarActualizarComercio(
            $id,
            $d['nombre'],
            (int) $d['categoria_id'],
            $d['direccion'],
            (int) $d['localidad_id'],
            $d['email_contacto'],
            $d['telefono_contacto'],
            'AUTORIZADO',
            null,
            $ahora,
            1,
            0,
            $cuit
        );

        return $id;
    }

    public function actualizarComercio(int $comercioId, array $d, array $actual): void
    {
        $this->llamarActualizarComercio(
            $comercioId,
            $d['nombre'],
            (int) $d['categoria_id'],
            $d['direccion'],
            (int) $d['localidad_id'],
            $d['email_contacto'],
            $d['telefono_contacto'],
            (string) ($actual['estado_autorizacion'] ?? 'AUTORIZADO'),
            $actual['observaciones_autorizacion'] ?? null,
            $actual['autorizado_en'] ?? null,
            1,
            0,
            (string) ($d['cuit'] ?? ($actual['cuit'] ?? ''))
        );
    }

    public function cambiarEstadoComercio(array $actual, string $estado, string $motivo): void
    {
        $ahora = date('Y-m-d H:i:s');
        $this->llamarActualizarComercio(
            (int) $actual['comercio_id'],
            $actual['nombre'],
            (int) $actual['categoria_id'],
            $actual['direccion'],
            (int) $actual['localidad_id'],
            $actual['email_contacto'] ?? null,
            $actual['telefono_contacto'] ?? null,
            $estado,
            $motivo !== '' ? $motivo : null,
            $estado === 'AUTORIZADO' ? $ahora : ($actual['autorizado_en'] ?? null),
            1,
            0,
            (string) ($actual['cuit'] ?? '')
        );
    }

    private function llamarActualizarComercio(
        int $comercioId,
        string $nombre,
        int $categoriaId,
        string $direccion,
        int $localidadId,
        ?string $emailContacto,
        ?string $telefonoContacto,
        string $estadoAutorizacion,
        ?string $observacionesAutorizacion,
        ?string $autorizadoEn,
        int $activo,
        int $borrado,
        string $cuit
    ): void {
        $params = [
            $comercioId,
            $nombre,
            $categoriaId,
            $direccion,
            $localidadId,
            $emailContacto,
            $telefonoContacto,
            $estadoAutorizacion,
            $observacionesAutorizacion,
            $autorizadoEn,
            $activo,
            $borrado,
        ];
        if (SchemaInspector::procedureHasParameter('sp_comercios_actualizar', 'p_cuit', false)) {
            $params[] = $cuit;
        }
        $this->sp->call('sp_comercios_actualizar', $params);
    }

    // =========================================================================
    // Promociones (Catálogo y Panel)
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listarCatalogo(
        int $promocionId,
        int $catId,
        int $locId,
        int $comId,
        int $modId,
        int $cirId,
        string $q,
        int $limite,
        int $offset
    ): array {
        $enriquecidas = $this->obtenerPromocionesEnriquecidas($promocionId);
        $qLower = mb_strtolower($q);
        $filtradas = [];

        foreach ($enriquecidas as $v) {
            if (!$v['publica']) {
                continue;
            }
            if ($promocionId === 0 && (int) ($v['stock_disponible'] ?? 0) <= 0) {
                continue;
            }
            if ($promocionId > 0 && (int) $v['promocion_id'] !== $promocionId) {
                continue;
            }
            if ($catId > 0 && (int) $v['categoria_id'] !== $catId) {
                continue;
            }
            if ($locId > 0 && (int) $v['localidad_id'] !== $locId) {
                continue;
            }
            if ($comId > 0 && (int) $v['comercio_id'] !== $comId) {
                continue;
            }
            if ($modId > 0 && (int) $v['modalidad_id'] !== $modId) {
                continue;
            }
            if ($cirId > 0 && (int) ($v['circuito_id'] ?? 0) !== $cirId) {
                continue;
            }
            if ($qLower !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($v['titulo'] ?? ''),
                    (string) ($v['descripcion'] ?? ''),
                    (string) ($v['comercio_nombre'] ?? ''),
                    (string) ($v['localidad_nombre'] ?? ''),
                ]));
                if (!str_contains($haystack, $qLower)) {
                    continue;
                }
            }
            $filtradas[] = $v;
        }

        usort($filtradas, static fn (array $a, array $b): int =>
            ((int) $a['orden']) <=> ((int) $b['orden'])
            ?: strcmp((string) $a['fecha_fin'], (string) $b['fecha_fin'])
            ?: ((int) $a['promocion_id']) <=> ((int) $b['promocion_id'])
        );

        return $this->paginar($filtradas, $limite, $offset);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarPromocionesPanel(
        int $promocionId,
        ?int $comercioId,
        string $estado,
        int $categoriaId,
        string $q,
        int $limite,
        int $offset
    ): array {
        $enriquecidas = $this->obtenerPromocionesEnriquecidas($promocionId, true);
        $qLower = mb_strtolower($q);
        $filtradas = [];

        foreach ($enriquecidas as $v) {
            if ($promocionId > 0 && (int) $v['promocion_id'] !== $promocionId) {
                continue;
            }
            if ($comercioId !== null && $comercioId > 0 && (int) $v['comercio_id'] !== $comercioId) {
                continue;
            }
            if ($estado !== '') {
                if (strtoupper((string) $v['estado']) !== $estado) {
                    continue;
                }
            } elseif ($promocionId === 0 && strtoupper((string) $v['estado']) === 'BAJA') {
                continue;
            }
            if ($categoriaId > 0 && (int) $v['categoria_id'] !== $categoriaId) {
                continue;
            }
            if ($qLower !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($v['titulo'] ?? ''),
                    (string) ($v['comercio_nombre'] ?? ''),
                    (string) ($v['localidad_nombre'] ?? ''),
                ]));
                if (!str_contains($haystack, $qLower)) {
                    continue;
                }
            }
            $filtradas[] = $v;
        }

        $pesoEstado = ['PUBLICADA' => 1, 'BORRADOR' => 2, 'PAUSADA' => 3, 'FINALIZADA' => 4, 'BAJA' => 5];
        usort($filtradas, static fn (array $a, array $b): int =>
            ($pesoEstado[$a['estado']] ?? 9) <=> ($pesoEstado[$b['estado']] ?? 9)
            ?: ((int) $a['orden']) <=> ((int) $b['orden'])
            ?: strcmp((string) $b['fecha_fin'], (string) $a['fecha_fin'])
        );

        return $this->paginar($filtradas, $limite, $offset);
    }

    public function cambiarEstadoPromocion(array $actual, string $estado): void
    {
        $this->sp->call('sp_promociones_actualizar', [
            (int) $actual['promocion_id'],
            (int) $actual['comercio_id'],
            $actual['titulo'],
            $actual['descripcion'] ?? null,
            (int) $actual['modalidad_id'],
            $actual['modalidad_personalizada'] ?? null,
            $actual['fecha_inicio'],
            $actual['fecha_fin'],
            $actual['dias_validos'] ?? null,
            $actual['hora_inicio'] ?? null,
            $actual['hora_fin'] ?? null,
            $actual['condiciones'] ?? null,
            (int) $actual['stock_total'],
            (int) $actual['stock_disponible'],
            $estado,
            (int) $actual['creado_por'],
            $actual['circuito_id'] ?? null,
            (int) $actual['categoria_id'],
            $estado === 'BAJA' ? 0 : 1,
            0,
            (int) ($actual['orden'] ?? 100),
        ]);
    }

    // =========================================================================
    // Turistas, Encuestas y Cupones
    // =========================================================================

    public function perfilTurista(int $turistaId): ?array
    {
        $t = $this->safeCallSingle('sp_turistas_obtener', [$turistaId]);
        if ($t === null || (int) ($t['borrado'] ?? 0) === 1) {
            return null;
        }

        $encuestas = $this->safeCall('sp_encuestas_turisticas_obtener', [0]);
        $respondida = false;
        foreach ($encuestas as $e) {
            if ((int) ($e['turistas_id'] ?? 0) === $turistaId && (int) ($e['borrado'] ?? 0) === 0) {
                $respondida = true;
                break;
            }
        }

        $ahora = date('Y-m-d H:i:s');
        $paraUsar = 0;
        $usados = 0;
        $vencidos = 0;
        foreach ($this->safeCall('sp_cupones_obtener', [0]) as $cu) {
            if ((int) ($cu['turistas_id'] ?? 0) !== $turistaId || (int) ($cu['borrado'] ?? 0) === 1) {
                continue;
            }
            $est = (string) ($cu['estado'] ?? '');
            $vence = (string) ($cu['vence_en'] ?? '');
            if ($est === 'EMITIDO' && $vence >= $ahora) {
                $paraUsar++;
            } elseif ($est === 'CANJEADO') {
                $usados++;
            } elseif ($est === 'VENCIDO' || ($est === 'EMITIDO' && $vence < $ahora)) {
                $vencidos++;
            }
        }

        $t['encuesta_respondida'] = $respondida;
        $t['cupones_para_usar'] = $paraUsar;
        $t['cupones_usados'] = $usados;
        $t['cupones_vencidos'] = $vencidos;
        return $t;
    }

    public function anonimizarTurista(int $turistaId): void
    {
        $devoluciones = [];
        foreach ($this->safeCall('sp_cupones_obtener', [0]) as $cu) {
            if ((int) ($cu['turistas_id'] ?? 0) !== $turistaId || (int) ($cu['borrado'] ?? 0) === 1) {
                continue;
            }
            if (($cu['estado'] ?? '') === 'EMITIDO') {
                $this->sp->call('sp_cupones_actualizar', [
                    (int) $cu['cupon_id'],
                    $cu['vence_en'],
                    'ANULADO',
                    0,
                ]);
                $pid = (int) $cu['promocion_id'];
                $devoluciones[$pid] = ($devoluciones[$pid] ?? 0) + 1;
            }
        }

        foreach ($devoluciones as $pid => $n) {
            $p = $this->safeCallSingle('sp_promociones_obtener', [$pid]);
            if ($p !== null) {
                $nuevoStock = min((int) $p['stock_total'], (int) $p['stock_disponible'] + $n);
                $this->sp->call('sp_promociones_actualizar', [
                    $pid,
                    (int) $p['comercio_id'],
                    $p['titulo'],
                    $p['descripcion'] ?? null,
                    (int) $p['modalidad_id'],
                    $p['modalidad_personalizada'] ?? null,
                    $p['fecha_inicio'],
                    $p['fecha_fin'],
                    $p['dias_validos'] ?? null,
                    $p['hora_inicio'] ?? null,
                    $p['hora_fin'] ?? null,
                    $p['condiciones'] ?? null,
                    (int) $p['stock_total'],
                    $nuevoStock,
                    $p['estado'],
                    (int) $p['creado_por'],
                    $p['circuitosturisticos_id'] ?? null,
                    (int) $p['categoria_id'],
                    (int) ($p['activo'] ?? 1),
                    (int) ($p['borrado'] ?? 0),
                    (int) ($p['orden'] ?? 100),
                ]);
            }
        }

        $this->sp->call('sp_turistas_actualizar', [
            $turistaId,
            'borrado-' . $turistaId,
            'borrado-' . $turistaId . '@invalid',
            0,
            null,
            null,
            null,
            null,
            date('Y-m-d H:i:s'),
            0,
            1,
        ]);
    }

    public function buscarEncuestaTurista(int $turistaId): ?array
    {
        $encuesta = null;
        foreach ($this->safeCall('sp_encuestas_turisticas_obtener', [0]) as $e) {
            if ((int) ($e['turistas_id'] ?? 0) === $turistaId && (int) ($e['borrado'] ?? 0) === 0) {
                $encuesta = $e;
            }
        }
        if ($encuesta === null) {
            return null;
        }

        $edades = $this->indexBy($this->safeCall('sp_rangos_edad_obtener', [0]), 'rango_edad_id');
        $durs   = $this->indexBy($this->safeCall('sp_duraciones_estadia_obtener', [0]), 'duracion_id');
        $mots   = $this->indexBy($this->safeCall('sp_motivos_visita_obtener', [0]), 'motivo_id');
        $comps  = $this->indexBy($this->safeCall('sp_companias_obtener', [0]), 'companias_id');
        $medios = $this->indexBy($this->safeCall('sp_rrss_obtener', [0]), 'rrss_id');
        $provs  = $this->indexBy($this->safeCall('sp_provincias_obtener', [0]), 'provincia_id');
        $paises = $this->indexBy($this->safeCall('sp_paises_obtener', [0]), 'pais_id');

        $reId = (int) ($encuesta['rango_edad_id'] ?? 0);
        $duId = (int) ($encuesta['duracion_id'] ?? 0);
        $moId = (int) ($encuesta['motivos_visita_motivo_id'] ?? 0);
        $coId = (int) ($encuesta['companias_companias_id'] ?? 0);
        $meId = (int) ($encuesta['rrss_rrss_id'] ?? 0);
        $prId = empty($encuesta['provincias_provincia_id']) ? null : (int) $encuesta['provincias_provincia_id'];
        $paId = empty($encuesta['pais_procedencia_id']) ? null : (int) $encuesta['pais_procedencia_id'];

        return [
            'respondida_en' => $encuesta['respondida_en'] ?? null,
            'rango_edad_id' => $reId,
            'rango_edad'    => $edades[$reId]['etiqueta'] ?? '',
            'duracion_id'   => $duId,
            'duracion'      => $durs[$duId]['etiqueta'] ?? '',
            'motivo_id'     => $moId,
            'motivo'        => $mots[$moId]['nombre'] ?? '',
            'compania_id'   => $coId,
            'compania'      => $comps[$coId]['nombre'] ?? '',
            'medio_id'      => $meId,
            'medio'         => $medios[$meId]['nombre'] ?? '',
            'provincia_id'  => $prId,
            'provincia'     => $prId !== null ? ($provs[$prId]['nombre'] ?? '') : null,
            'pais_id'       => $paId,
            'pais'          => $paId !== null ? ($paises[$paId]['nombre'] ?? '') : null,
        ];
    }

    /**
     * @param array<string, int> $ids
     */
    public function guardarEncuesta(int $turistaId, array $ids, ?int $provinciaId, ?int $paisId): void
    {
        $existenteId = null;
        foreach ($this->safeCall('sp_encuestas_turisticas_obtener', [0]) as $e) {
            if ((int) ($e['turistas_id'] ?? 0) === $turistaId) {
                $existenteId = (int) $e['encuesta_id'];
            }
        }

        if ($existenteId !== null) {
            $this->sp->call('sp_encuestas_turisticas_actualizar', [
                $existenteId,
                $ids['rango_edad_id'],
                null,
                $paisId,
                $ids['duracion_id'],
                $provinciaId,
                $ids['compania_id'],
                $ids['motivo_id'],
                $ids['medio_id'],
                1,
                0,
                $turistaId,
            ]);
            return;
        }

        $this->sp->callWithOut('sp_encuestas_turisticas_crear', [
            $ids['rango_edad_id'],
            null,
            $paisId,
            $ids['duracion_id'],
            $provinciaId,
            $ids['compania_id'],
            $ids['motivo_id'],
            $ids['medio_id'],
            $turistaId,
        ]);
    }

    /**
     * @return array{resultado: string, codigo: ?string}
     */
    public function emitirCupon(int $turistaId, int $promocionId): array
    {
        return LocalStore::withLock('cupon_emitir_' . $promocionId, function () use ($turistaId, $promocionId): array {
            if ($this->buscarEncuestaTurista($turistaId) === null) {
                return ['resultado' => 'ENCUESTA_PENDIENTE', 'codigo' => null];
            }

            $promos = $this->obtenerPromocionesEnriquecidas($promocionId);
            $promo = $promos[0] ?? null;
            if ($promo === null) {
                return ['resultado' => 'PROMOCION_INEXISTENTE', 'codigo' => null];
            }

            foreach ($this->safeCall('sp_cupones_obtener', [0]) as $cu) {
                if ((int) ($cu['borrado'] ?? 0) === 0 && (int) $cu['turistas_id'] === $turistaId && (int) $cu['promocion_id'] === $promocionId) {
                    return ['resultado' => 'YA_LO_TENIA', 'codigo' => (string) $cu['codigo']];
                }
            }

            if (!$promo['publica']) {
                return ['resultado' => 'PROMOCION_NO_DISPONIBLE', 'codigo' => null];
            }
            $stockAntes = (int) ($promo['stock_disponible'] ?? 0);
            if ($stockAntes <= 0) {
                return ['resultado' => 'STOCK_AGOTADO', 'codigo' => null];
            }

            $venceEn = $promo['fecha_fin'] . ' 23:59:59';
            $codigoEmitido = null;
            for ($intento = 1; $intento <= 3; $intento++) {
                $codigo = Codigo::nuevo();
                try {
                    $this->sp->callWithOut('sp_cupones_crear', [
                        $codigo,
                        hash('sha256', $codigo),
                        $promocionId,
                        $venceEn,
                        $turistaId,
                    ]);
                    $codigoEmitido = $codigo;
                    break;
                } catch (ConflictException $dup) {
                    if ($intento >= 3) {
                        throw $dup;
                    }
                }
            }

            // Verificar si sp_cupones_crear ya descontó stock; si no, descontarlo vía SP
            $promoDespues = $this->safeCallSingle('sp_promociones_obtener', [$promocionId]);
            if ($promoDespues !== null && (int) ($promoDespues['stock_disponible'] ?? 0) >= $stockAntes) {
                $this->sp->call('sp_promociones_actualizar', [
                    $promocionId,
                    (int) $promoDespues['comercio_id'],
                    $promoDespues['titulo'],
                    $promoDespues['descripcion'] ?? null,
                    (int) $promoDespues['modalidad_id'],
                    $promoDespues['modalidad_personalizada'] ?? null,
                    $promoDespues['fecha_inicio'],
                    $promoDespues['fecha_fin'],
                    $promoDespues['dias_validos'] ?? null,
                    $promoDespues['hora_inicio'] ?? null,
                    $promoDespues['hora_fin'] ?? null,
                    $promoDespues['condiciones'] ?? null,
                    (int) $promoDespues['stock_total'],
                    max(0, $stockAntes - 1),
                    $promoDespues['estado'],
                    (int) $promoDespues['creado_por'],
                    $promoDespues['circuitosturisticos_id'] ?? null,
                    (int) $promoDespues['categoria_id'],
                    (int) ($promoDespues['activo'] ?? 1),
                    (int) ($promoDespues['borrado'] ?? 0),
                    (int) ($promoDespues['orden'] ?? 100),
                ]);
            }

            return ['resultado' => 'EMITIDO', 'codigo' => $codigoEmitido];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cuponesDelTurista(int $turistaId, string $codigo = ''): array
    {
        $cupones = $this->safeCall('sp_cupones_obtener', [0]);
        $promosMap = $this->indexBy($this->obtenerPromocionesEnriquecidas(0), 'promocion_id');
        $canjesPorCupon = [];
        foreach ($this->safeCall('sp_canjes_obtener', [0]) as $ca) {
            if ((int) ($ca['borrado'] ?? 0) === 0) {
                $canjesPorCupon[(int) $ca['cupon_id']] = $ca['canjeado_en'] ?? null;
            }
        }

        $ahora = date('Y-m-d H:i:s');
        $resultado = [];
        foreach ($cupones as $cu) {
            if ((int) ($cu['borrado'] ?? 0) === 1 || (int) ($cu['turistas_id'] ?? 0) !== $turistaId) {
                continue;
            }
            if ($codigo !== '' && ($cu['codigo'] ?? '') !== $codigo) {
                continue;
            }
            $promo = $promosMap[(int) ($cu['promocion_id'] ?? 0)] ?? null;
            if ($promo === null) {
                continue;
            }
            $estadoCupon = (($cu['estado'] ?? '') === 'EMITIDO' && (string) ($cu['vence_en'] ?? '') < $ahora)
                ? 'VENCIDO'
                : (string) ($cu['estado'] ?? '');

            $resultado[] = $promo + [
                'cupon_id'     => (int) $cu['cupon_id'],
                'codigo'       => $cu['codigo'],
                'emitido_en'   => $cu['emitido_en'] ?? null,
                'vence_en'     => $cu['vence_en'] ?? null,
                'canjeado_en'  => $canjesPorCupon[(int) $cu['cupon_id']] ?? null,
                'estado_cupon' => $estadoCupon,
            ];
        }

        usort($resultado, static function (array $a, array $b) use ($ahora): int {
            $aActivo = ($a['estado_cupon'] === 'EMITIDO' && (string) $a['vence_en'] >= $ahora) ? 0 : 1;
            $bActivo = ($b['estado_cupon'] === 'EMITIDO' && (string) $b['vence_en'] >= $ahora) ? 0 : 1;
            return $aActivo <=> $bActivo
                ?: strcmp((string) $a['vence_en'], (string) $b['vence_en'])
                ?: strcmp((string) $b['emitido_en'], (string) $a['emitido_en']);
        });

        return $resultado;
    }

    // =========================================================================
    // Canjes (Validar, Confirmar y Listar)
    // =========================================================================

    public function validarCanje(string $codigo, ?int $comercioId): ?array
    {
        $cupon = null;
        foreach ($this->safeCall('sp_cupones_obtener', [0]) as $cu) {
            if ((int) ($cu['borrado'] ?? 0) === 0 && strtoupper((string) ($cu['codigo'] ?? '')) === strtoupper($codigo)) {
                $cupon = $cu;
                break;
            }
        }
        if ($cupon === null) {
            return null;
        }

        $promo = $this->obtenerPromocionesEnriquecidas((int) $cupon['promocion_id'])[0] ?? null;
        if ($promo === null) {
            return null;
        }

        $turista = $this->safeCallSingle('sp_turistas_obtener', [(int) $cupon['turistas_id']]);
        $canje = null;
        foreach ($this->safeCall('sp_canjes_obtener', [0]) as $ca) {
            if ((int) ($ca['borrado'] ?? 0) === 0 && (int) ($ca['cupon_id'] ?? 0) === (int) $cupon['cupon_id']) {
                $canje = $ca;
                break;
            }
        }

        $validadorNombre = null;
        if ($canje !== null && !empty($canje['usuario_id'])) {
            $valId = (int) $canje['usuario_id'];
            $valUser = $this->obtenerUsuarioPorId($valId);
            $meta = LocalStore::getUsuarioMeta($valId);
            $validadorNombre = $valUser['nombre'] ?? ($meta['nombre'] ?? ($valUser['nombreu'] ?? ''));
        }

        $fila = [
            'cupon_id'            => (int) $cupon['cupon_id'],
            'codigo'              => $cupon['codigo'],
            'emitido_en'          => $cupon['emitido_en'] ?? null,
            'vence_en'            => $cupon['vence_en'] ?? null,
            'estado'              => $cupon['estado'] ?? '',
            'promocion_id'        => (int) $promo['promocion_id'],
            'titulo'              => $promo['titulo'],
            'condiciones'         => $promo['condiciones'] ?? null,
            'dias_validos'        => $promo['dias_validos'] ?? null,
            'hora_inicio'         => $promo['hora_inicio'] ?? null,
            'hora_fin'            => $promo['hora_fin'] ?? null,
            'imagen_url'          => $promo['imagen_url'] ?? null,
            'descuento_visual'    => $promo['descuento_visual'] ?? '',
            'comercio_id'         => (int) $promo['comercio_id'],
            'comercio_nombre'     => $promo['comercio_nombre'],
            'comercio_estado'     => $promo['comercio_estado'],
            'turista_nombre'      => $turista['nombre'] ?? ($turista['nombre_completo'] ?? 'Turista'),
            'turista_apellido'    => $turista['apellido'] ?? '',
            'canjeado_en'         => $canje['canjeado_en'] ?? null,
            'canjeado_por_id'     => $canje['usuario_id'] ?? null,
            'canjeado_por_nombre' => $validadorNombre,
        ];

        $fila['problema'] = CanjesController::evaluarProblema($fila, $comercioId);
        return $fila;
    }

    /**
     * @return array{resultado: string, canje_id?: int, canjeado_en?: string}
     */
    public function confirmarCanje(string $codigo, int $usuarioId, ?int $comercioId, string $obs): array
    {
        return LocalStore::withLock('canje_' . strtoupper($codigo), function () use ($codigo, $usuarioId, $comercioId, $obs): array {
            $fila = $this->validarCanje($codigo, $comercioId);
            if ($fila === null) {
                return ['resultado' => 'CUPON_INEXISTENTE'];
            }
            if (($fila['problema'] ?? null) !== null) {
                return ['resultado' => (string) $fila['problema']];
            }

            $ahora = date('Y-m-d H:i:s');
            $cuponId = (int) $fila['cupon_id'];

            try {
                $canjeId = (int) $this->sp->callWithOut('sp_canjes_crear', [
                    $cuponId,
                    $usuarioId,
                    $obs !== '' ? $obs : null,
                    $ahora,
                ]);
            } catch (ConflictException) {
                return ['resultado' => 'CUPON_YA_CANJEADO'];
            }

            $this->sp->call('sp_cupones_actualizar', [
                $cuponId,
                $fila['vence_en'],
                'CANJEADO',
                1,
            ]);

            return [
                'resultado'   => 'CANJEADO',
                'canje_id'    => $canjeId,
                'canjeado_en' => $ahora,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listarCanjes(
        ?int $comercioId,
        int $usuarioId,
        int $promocionId,
        string $desde,
        string $hasta,
        int $limite,
        int $offset
    ): array {
        $canjes = $this->safeCall('sp_canjes_obtener', [0]);
        $cuponesMap = $this->indexBy($this->safeCall('sp_cupones_obtener', [0]), 'cupon_id');
        $promosMap = $this->indexBy($this->obtenerPromocionesEnriquecidas(0), 'promocion_id');
        $turistasMap = $this->indexBy($this->safeCall('sp_turistas_obtener', [0]), 'turistas_id');
        $usuariosMap = $this->indexBy($this->safeCall('sp_usuarios_obtener', [0]), 'usuario_id');
        $metaAll = LocalStore::allUsuariosMeta();

        $desdeTs = $desde . ' 00:00:00';
        $hastaTs = $hasta . ' 23:59:59';
        $filtrados = [];

        foreach ($canjes as $ca) {
            if ((int) ($ca['borrado'] ?? 0) === 1) {
                continue;
            }
            $fecha = (string) ($ca['canjeado_en'] ?? '');
            if ($fecha < $desdeTs || $fecha > $hastaTs) {
                continue;
            }
            $cupon = $cuponesMap[(int) ($ca['cupon_id'] ?? 0)] ?? null;
            if ($cupon === null) {
                continue;
            }
            $promo = $promosMap[(int) ($cupon['promocion_id'] ?? 0)] ?? null;
            if ($promo === null) {
                continue;
            }
            if ($comercioId !== null && $comercioId > 0 && (int) $promo['comercio_id'] !== $comercioId) {
                continue;
            }
            if ($usuarioId > 0 && (int) ($ca['usuario_id'] ?? 0) !== $usuarioId) {
                continue;
            }
            if ($promocionId > 0 && (int) $promo['promocion_id'] !== $promocionId) {
                continue;
            }

            $uid = (int) ($ca['usuario_id'] ?? 0);
            $u = $usuariosMap[$uid] ?? [];
            $t = $turistasMap[(int) ($cupon['turistas_id'] ?? 0)] ?? [];

            $filtrados[] = [
                'canje_id'         => (int) $ca['canje_id'],
                'canjeado_en'      => $ca['canjeado_en'] ?? null,
                'observaciones'    => $ca['observaciones'] ?? null,
                'codigo'           => $cupon['codigo'] ?? '',
                'promocion_id'     => (int) $promo['promocion_id'],
                'titulo'           => $promo['titulo'] ?? '',
                'descuento_visual' => $promo['descuento_visual'] ?? '',
                'comercio_id'      => (int) $promo['comercio_id'],
                'comercio_nombre'  => $promo['comercio_nombre'] ?? '',
                'turista_nombre'   => $t['nombre'] ?? ($t['nombre_completo'] ?? 'Turista'),
                'usuario_id'       => $uid,
                'usuario_nombre'   => $u['nombre'] ?? ($metaAll[(string) $uid]['nombre'] ?? ($u['nombreu'] ?? '')),
            ];
        }

        usort($filtrados, static fn (array $a, array $b): int =>
            strcmp((string) $b['canjeado_en'], (string) $a['canjeado_en'])
            ?: ((int) $b['canje_id']) <=> ((int) $a['canje_id'])
        );

        return $this->paginar($filtrados, $limite, $offset);
    }

    // =========================================================================
    // Visitantes y Reportes
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listarVisitantes(
        int $turistaId,
        string $q,
        int $provinciaId,
        int $paisId,
        int $rangoEdadId,
        ?string $desde,
        ?string $hasta,
        int $limite,
        int $offset
    ): array {
        $turistas = $this->safeCall('sp_turistas_obtener', [$turistaId]);
        $encuestasPorTurista = [];
        foreach ($this->safeCall('sp_encuestas_turisticas_obtener', [0]) as $e) {
            if ((int) ($e['borrado'] ?? 0) === 0) {
                $encuestasPorTurista[(int) $e['turistas_id']] = $e;
            }
        }

        $edades = $this->indexBy($this->safeCall('sp_rangos_edad_obtener', [0]), 'rango_edad_id');
        $durs   = $this->indexBy($this->safeCall('sp_duraciones_estadia_obtener', [0]), 'duracion_id');
        $mots   = $this->indexBy($this->safeCall('sp_motivos_visita_obtener', [0]), 'motivo_id');
        $comps  = $this->indexBy($this->safeCall('sp_companias_obtener', [0]), 'companias_id');
        $medios = $this->indexBy($this->safeCall('sp_rrss_obtener', [0]), 'rrss_id');
        $provs  = $this->indexBy($this->safeCall('sp_provincias_obtener', [0]), 'provincia_id');
        $paises = $this->indexBy($this->safeCall('sp_paises_obtener', [0]), 'pais_id');

        $emitidosPorTurista = [];
        $canjeadosPorTurista = [];
        foreach ($this->safeCall('sp_cupones_obtener', [0]) as $cu) {
            if ((int) ($cu['borrado'] ?? 0) === 1) {
                continue;
            }
            $tid = (int) $cu['turistas_id'];
            $emitidosPorTurista[$tid] = ($emitidosPorTurista[$tid] ?? 0) + 1;
            if (($cu['estado'] ?? '') === 'CANJEADO') {
                $canjeadosPorTurista[$tid] = ($canjeadosPorTurista[$tid] ?? 0) + 1;
            }
        }

        $qLower = mb_strtolower($q);
        $filtrados = [];

        foreach ($turistas as $t) {
            if ((int) ($t['borrado'] ?? 0) === 1) {
                continue;
            }
            $tid = (int) ($t['turistas_id'] ?? 0);
            if ($turistaId > 0 && $tid !== $turistaId) {
                continue;
            }
            $creado = (string) ($t['creado_en'] ?? '');
            if ($desde !== null && $desde !== '' && $creado < $desde . ' 00:00:00') {
                continue;
            }
            if ($hasta !== null && $hasta !== '' && $creado > $hasta . ' 23:59:59') {
                continue;
            }

            $e = $encuestasPorTurista[$tid] ?? null;
            $prId = empty($e['provincias_provincia_id']) ? null : (int) $e['provincias_provincia_id'];
            $paId = empty($e['pais_procedencia_id']) ? null : (int) $e['pais_procedencia_id'];
            $reId = empty($e['rango_edad_id']) ? null : (int) $e['rango_edad_id'];

            if ($provinciaId > 0 && $prId !== $provinciaId) {
                continue;
            }
            if ($paisId > 0 && $paId !== $paisId) {
                continue;
            }
            if ($rangoEdadId > 0 && $reId !== $rangoEdadId) {
                continue;
            }

            $nombre = trim(((string) ($t['nombre'] ?? '')) . ' ' . ((string) ($t['apellido'] ?? '')));
            if ($nombre === '') {
                $nombre = (string) ($t['nombre_completo'] ?? '');
            }
            $provNombre = $prId !== null ? ($provs[$prId]['nombre'] ?? null) : null;
            $paisNombre = $paId !== null ? ($paises[$paId]['nombre'] ?? null) : null;

            if ($qLower !== '') {
                $haystack = mb_strtolower(implode(' ', [$nombre, (string) ($provNombre ?? ''), (string) ($paisNombre ?? '')]));
                if (!str_contains($haystack, $qLower)) {
                    continue;
                }
            }

            $filtrados[] = [
                'turistas_id'       => $tid,
                'nombre'            => $nombre,
                'creado_en'         => $t['creado_en'] ?? null,
                'ultimo_acceso'     => $t['ultimo_acceso'] ?? null,
                'provincia_id'      => $prId,
                'provincia'         => $provNombre,
                'pais_id'           => $paId,
                'pais'              => $paisNombre,
                'rango_edad'        => $reId !== null ? ($edades[$reId]['etiqueta'] ?? null) : null,
                'duracion'          => !empty($e['duracion_id']) ? ($durs[(int) $e['duracion_id']]['etiqueta'] ?? null) : null,
                'motivo'            => !empty($e['motivos_visita_motivo_id']) ? ($mots[(int) $e['motivos_visita_motivo_id']]['nombre'] ?? null) : null,
                'compania'          => !empty($e['companias_companias_id']) ? ($comps[(int) $e['companias_companias_id']]['nombre'] ?? null) : null,
                'medio'             => !empty($e['rrss_rrss_id']) ? ($medios[(int) $e['rrss_rrss_id']]['nombre'] ?? null) : null,
                'cupones_emitidos'  => $emitidosPorTurista[$tid] ?? 0,
                'cupones_canjeados' => $canjeadosPorTurista[$tid] ?? 0,
            ];
        }

        usort($filtrados, static fn (array $a, array $b): int =>
            strcmp((string) $b['creado_en'], (string) $a['creado_en'])
            ?: ((int) $b['turistas_id']) <=> ((int) $a['turistas_id'])
        );

        return $this->paginar($filtrados, $limite, $offset);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function reportes(string $desde, string $hasta, ?int $comercioId, int $categoriaId, int $localidadId): array
    {
        $promos = $this->obtenerPromocionesEnriquecidas(0);
        $promosMap = $this->indexBy($promos, 'promocion_id');
        $comercios = $this->safeCall('sp_comercios_obtener', [0]);
        $cupones = $this->safeCall('sp_cupones_obtener', [0]);
        $canjes = $this->safeCall('sp_canjes_obtener', [0]);

        $desdeTs = $desde . ' 00:00:00';
        $hastaTs = $hasta . ' 23:59:59';

        $cumpleFiltro = static function (array $p) use ($comercioId, $categoriaId, $localidadId): bool {
            if ($comercioId !== null && $comercioId > 0 && (int) $p['comercio_id'] !== $comercioId) {
                return false;
            }
            if ($categoriaId > 0 && (int) $p['categoria_id'] !== $categoriaId) {
                return false;
            }
            if ($localidadId > 0 && (int) $p['localidad_id'] !== $localidadId) {
                return false;
            }
            return true;
        };

        $cuponesMap = [];
        $base = [];
        foreach ($cupones as $cu) {
            $cuponesMap[(int) $cu['cupon_id']] = $cu;
            if ((int) ($cu['borrado'] ?? 0) === 1) {
                continue;
            }
            $em = (string) ($cu['emitido_en'] ?? '');
            if ($em < $desdeTs || $em > $hastaTs) {
                continue;
            }
            $p = $promosMap[(int) ($cu['promocion_id'] ?? 0)] ?? null;
            if ($p === null || !$cumpleFiltro($p)) {
                continue;
            }
            $base[] = [
                'turistas_id'      => (int) $cu['turistas_id'],
                'dia'              => substr($em, 0, 10),
                'canjeado'         => ($cu['estado'] ?? '') === 'CANJEADO' ? 1 : 0,
                'promocion_id'     => (int) $p['promocion_id'],
                'titulo'           => $p['titulo'],
                'categoria_id'     => (int) $p['categoria_id'],
                'categoria_nombre' => $p['categoria_nombre'],
                'localidad_id'     => (int) $p['localidad_id'],
                'localidad_nombre' => $p['localidad_nombre'],
                'comercio_id'      => (int) $p['comercio_id'],
                'comercio_nombre'  => $p['comercio_nombre'],
            ];
        }

        $canjesPeriodo = [];
        foreach ($canjes as $ca) {
            if ((int) ($ca['borrado'] ?? 0) === 1) {
                continue;
            }
            $fc = (string) ($ca['canjeado_en'] ?? '');
            if ($fc < $desdeTs || $fc > $hastaTs) {
                continue;
            }
            $cu = $cuponesMap[(int) ($ca['cupon_id'] ?? 0)] ?? null;
            $p = $cu !== null ? ($promosMap[(int) ($cu['promocion_id'] ?? 0)] ?? null) : null;
            if ($p === null || !$cumpleFiltro($p)) {
                continue;
            }
            $canjesPeriodo[] = substr($fc, 0, 10);
        }

        $promosActivas = 0;
        foreach ($promos as $p) {
            if ($p['publica'] && $cumpleFiltro($p)) {
                $promosActivas++;
            }
        }

        $comerciosActivos = 0;
        foreach ($comercios as $c) {
            if ((int) ($c['borrado'] ?? 0) === 0 && (int) ($c['activo'] ?? 0) === 1 && ($c['estado_autorizacion'] ?? '') === 'AUTORIZADO') {
                if ($comercioId !== null && $comercioId > 0 && (int) $c['comercio_id'] !== $comercioId) {
                    continue;
                }
                if ($categoriaId > 0 && (int) $c['categoria_id'] !== $categoriaId) {
                    continue;
                }
                if ($localidadId > 0 && (int) $c['localidad_id'] !== $localidadId) {
                    continue;
                }
                $comerciosActivos++;
            }
        }

        $turistaIds = array_values(array_unique(array_column($base, 'turistas_id')));
        $visitantes = [];
        if ($turistaIds !== []) {
            $encuestasPorTurista = [];
            foreach ($this->safeCall('sp_encuestas_turisticas_obtener', [0]) as $e) {
                if ((int) ($e['borrado'] ?? 0) === 0) {
                    $encuestasPorTurista[(int) $e['turistas_id']] = $e;
                }
            }
            $edades = $this->indexBy($this->safeCall('sp_rangos_edad_obtener', [0]), 'rango_edad_id');
            $durs   = $this->indexBy($this->safeCall('sp_duraciones_estadia_obtener', [0]), 'duracion_id');
            $mots   = $this->indexBy($this->safeCall('sp_motivos_visita_obtener', [0]), 'motivo_id');
            $comps  = $this->indexBy($this->safeCall('sp_companias_obtener', [0]), 'companias_id');
            $medios = $this->indexBy($this->safeCall('sp_rrss_obtener', [0]), 'rrss_id');
            $provs  = $this->indexBy($this->safeCall('sp_provincias_obtener', [0]), 'provincia_id');
            $paises = $this->indexBy($this->safeCall('sp_paises_obtener', [0]), 'pais_id');

            foreach ($turistaIds as $tid) {
                $e = $encuestasPorTurista[$tid] ?? null;
                $proc = 'Sin responder';
                if (!empty($e['provincias_provincia_id'])) {
                    $proc = $provs[(int) $e['provincias_provincia_id']]['nombre'] ?? 'Sin responder';
                } elseif (!empty($e['pais_procedencia_id'])) {
                    $proc = $paises[(int) $e['pais_procedencia_id']]['nombre'] ?? 'Sin responder';
                }
                $visitantes[] = [
                    'procedencia' => $proc,
                    'rango_edad'  => !empty($e['rango_edad_id']) ? ($edades[(int) $e['rango_edad_id']]['etiqueta'] ?? 'Sin responder') : 'Sin responder',
                    'duracion'    => !empty($e['duracion_id']) ? ($durs[(int) $e['duracion_id']]['etiqueta'] ?? 'Sin responder') : 'Sin responder',
                    'motivo'      => !empty($e['motivos_visita_motivo_id']) ? ($mots[(int) $e['motivos_visita_motivo_id']]['nombre'] ?? 'Sin responder') : 'Sin responder',
                    'compania'    => !empty($e['companias_companias_id']) ? ($comps[(int) $e['companias_companias_id']]['nombre'] ?? 'Sin responder') : 'Sin responder',
                    'medio'       => !empty($e['rrss_rrss_id']) ? ($medios[(int) $e['rrss_rrss_id']]['nombre'] ?? 'Sin responder') : 'Sin responder',
                ];
            }
        }

        $filas = [
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'visitantes', 'cantidad' => count($turistaIds), 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'emitidos', 'cantidad' => count($base), 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'canjeados', 'cantidad' => count($canjesPeriodo), 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'promociones_activas', 'cantidad' => $promosActivas, 'canjeados' => null],
            ['grupo' => 'total', 'id' => null, 'etiqueta' => 'comercios_activos', 'cantidad' => $comerciosActivos, 'canjeados' => null],
        ];

        $dias = [];
        foreach ($base as $b) {
            $dias[$b['dia']]['emitidos'] = ($dias[$b['dia']]['emitidos'] ?? 0) + 1;
            $dias[$b['dia']]['canjeados'] = $dias[$b['dia']]['canjeados'] ?? 0;
        }
        foreach ($canjesPeriodo as $d) {
            $dias[$d]['emitidos'] = $dias[$d]['emitidos'] ?? 0;
            $dias[$d]['canjeados'] = ($dias[$d]['canjeados'] ?? 0) + 1;
        }
        foreach ($dias as $fecha => $cnt) {
            $filas[] = ['grupo' => 'dia', 'id' => null, 'etiqueta' => $fecha, 'cantidad' => $cnt['emitidos'], 'canjeados' => $cnt['canjeados']];
        }

        foreach ([
            'categoria' => ['categoria_id', 'categoria_nombre'],
            'localidad' => ['localidad_id', 'localidad_nombre'],
            'comercio'  => ['comercio_id', 'comercio_nombre'],
            'promocion' => ['promocion_id', 'titulo'],
        ] as $grupo => [$idKey, $labelKey]) {
            $agg = [];
            foreach ($base as $b) {
                $k = (int) $b[$idKey];
                if (!isset($agg[$k])) {
                    $agg[$k] = ['grupo' => $grupo, 'id' => $k, 'etiqueta' => (string) $b[$labelKey], 'cantidad' => 0, 'canjeados' => 0];
                }
                $agg[$k]['cantidad']++;
                $agg[$k]['canjeados'] += (int) $b['canjeado'];
            }
            usort($agg, static fn (array $a, array $b): int => $b['cantidad'] <=> $a['cantidad'] ?: strcmp($a['etiqueta'], $b['etiqueta']));
            array_push($filas, ...$agg);
        }

        foreach (['procedencia', 'rango_edad', 'duracion', 'motivo', 'compania', 'medio'] as $grupo) {
            $agg = [];
            foreach ($visitantes as $v) {
                $lbl = (string) ($v[$grupo] ?? 'Sin responder');
                $agg[$lbl] = ($agg[$lbl] ?? 0) + 1;
            }
            arsort($agg);
            foreach ($agg as $lbl => $cnt) {
                $filas[] = ['grupo' => $grupo, 'id' => null, 'etiqueta' => $lbl, 'cantidad' => $cnt, 'canjeados' => null];
            }
        }

        return $filas;
    }

    // =========================================================================
    // Helpers internos
    // =========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    private function obtenerPromocionesEnriquecidas(int $promocionId, bool $conConteos = false): array
    {
        $raw = $this->safeCall('sp_promociones_obtener', [$promocionId]);
        if ($raw === []) {
            return [];
        }

        $comercios = $this->indexBy($this->safeCall('sp_comercios_obtener', [0]), 'comercio_id');
        $locs      = $this->indexBy($this->safeCall('sp_localidades_obtener', [0]), 'localidad_id');
        $cats      = $this->indexBy($this->safeCall('sp_categorias_comercio_obtener', [0]), 'categoria_id');
        $mods      = $this->indexBy($this->safeCall('sp_modalidades_descuento_obtener', [0]), 'modalidad_id');
        $cirs      = $this->indexBy($this->safeCall('sp_circuitosturisticos_obtener', [0]), 'circuitosturisticos_id');

        $usuarios = $conConteos ? $this->indexBy($this->safeCall('sp_usuarios_obtener', [0]), 'usuario_id') : [];
        $metaUsuarios = $conConteos ? LocalStore::allUsuariosMeta() : [];
        $emitidosPorPromo = [];
        $canjeadosPorPromo = [];
        if ($conConteos) {
            foreach ($this->safeCall('sp_cupones_obtener', [0]) as $cu) {
                if ((int) ($cu['borrado'] ?? 0) === 1) {
                    continue;
                }
                $pid = (int) $cu['promocion_id'];
                $emitidosPorPromo[$pid] = ($emitidosPorPromo[$pid] ?? 0) + 1;
                if (($cu['estado'] ?? '') === 'CANJEADO') {
                    $canjeadosPorPromo[$pid] = ($canjeadosPorPromo[$pid] ?? 0) + 1;
                }
            }
        }

        $hoy = date('Y-m-d');
        $res = [];

        foreach ($raw as $p) {
            if ((int) ($p['borrado'] ?? 0) === 1) {
                continue;
            }
            $pid = (int) ($p['promocion_id'] ?? 0);
            $cid = (int) ($p['comercio_id'] ?? 0);
            $c = $comercios[$cid] ?? null;
            if ($c === null) {
                continue;
            }
            $locId = (int) ($c['localidad_id'] ?? 0);
            $loc = $locs[$locId] ?? [];
            $catId = (int) ($p['categoria_id'] ?? 0);
            $modId = (int) ($p['modalidad_id'] ?? 0);
            $mod = $mods[$modId] ?? [];

            $cirId = !empty($p['circuitosturisticos_id'])
                ? (int) $p['circuitosturisticos_id']
                : (!empty($loc['circuitosturisticos_id']) ? (int) $loc['circuitosturisticos_id'] : null);

            $modTipo = (string) ($mod['tipo'] ?? '');
            $modNombre = (string) ($mod['nombre'] ?? '');
            $pers = trim((string) ($p['modalidad_personalizada'] ?? ''));
            $descuentoVisual = ($modTipo === 'PERSONALIZADO' && $pers !== '')
                ? $pers
                : str_replace('x', '×', $modNombre);

            $orden = isset($p['orden']) ? (int) $p['orden'] : LocalStore::getPromocionOrden($pid);
            $publica = ($p['estado'] ?? '') === 'PUBLICADA'
                && (int) ($p['activo'] ?? 0) === 1
                && ($c['estado_autorizacion'] ?? '') === 'AUTORIZADO'
                && (int) ($c['activo'] ?? 0) === 1
                && (int) ($c['borrado'] ?? 0) === 0
                && $hoy >= (string) ($p['fecha_inicio'] ?? '')
                && $hoy <= (string) ($p['fecha_fin'] ?? '');

            $creadoPor = (int) ($p['creado_por'] ?? 0);
            $u = $usuarios[$creadoPor] ?? [];

            $res[] = [
                'promocion_id'            => $pid,
                'titulo'                  => $p['titulo'] ?? '',
                'descripcion'             => $p['descripcion'] ?? null,
                'condiciones'             => $p['condiciones'] ?? null,
                'imagen_url'              => $p['imagen_url'] ?? LocalStore::getPromocionImagen($pid),
                'fecha_inicio'            => $p['fecha_inicio'] ?? '',
                'fecha_fin'               => $p['fecha_fin'] ?? '',
                'dias_validos'            => $p['dias_validos'] ?? null,
                'hora_inicio'             => $p['hora_inicio'] ?? null,
                'hora_fin'                => $p['hora_fin'] ?? null,
                'stock_total'             => (int) ($p['stock_total'] ?? 0),
                'stock_disponible'        => (int) ($p['stock_disponible'] ?? 0),
                'estado'                  => $p['estado'] ?? '',
                'orden'                   => $orden,
                'destacada'               => $orden === 0,
                'creado_por'              => $creadoPor,
                'creado_por_nombre'       => $u['nombre'] ?? ($metaUsuarios[(string) $creadoPor]['nombre'] ?? null),
                'creado_por_usuario'      => $u['nombreu'] ?? null,
                'creado_en'               => $p['creado_en'] ?? null,
                'actualizado_en'          => $p['actualizado_en'] ?? null,
                'modalidad_id'            => $modId,
                'modalidad_nombre'        => $modNombre,
                'modalidad_tipo'          => $modTipo,
                'modalidad_valor'         => $mod['valor'] ?? null,
                'modalidad_personalizada' => $p['modalidad_personalizada'] ?? null,
                'descuento_visual'        => $descuentoVisual,
                'categoria_id'            => $catId,
                'categoria_nombre'        => $cats[$catId]['nombre'] ?? '',
                'comercio_id'             => $cid,
                'comercio_nombre'         => $c['nombre'] ?? '',
                'comercio_direccion'      => $c['direccion'] ?? null,
                'comercio_telefono'       => $c['telefono_contacto'] ?? null,
                'comercio_logo_url'       => $c['logo_url'] ?? LocalStore::getComercioLogo($cid),
                'comercio_estado'         => $c['estado_autorizacion'] ?? '',
                'localidad_id'            => $locId,
                'localidad_nombre'        => $loc['nombre'] ?? '',
                'circuito_id'             => $cirId,
                'circuito_nombre'         => $cirId !== null ? ($cirs[$cirId]['nombre'] ?? null) : null,
                'publica'                 => $publica,
                'emitidos'                => $emitidosPorPromo[$pid] ?? 0,
                'canjeados'               => $canjeadosPorPromo[$pid] ?? 0,
            ];
        }

        return $res;
    }

    private function resolverRolId(string $nombreRol): ?int
    {
        foreach ($this->safeCall('sp_roles_obtener', [0]) as $r) {
            if ((int) ($r['borrado'] ?? 0) === 0 && (int) ($r['activo'] ?? 1) === 1 && ($r['nombre'] ?? '') === $nombreRol) {
                return (int) $r['rol_id'];
            }
        }
        return null;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function paginar(array $items, int $limite, int $offset): array
    {
        $total = count($items);
        $slice = array_slice($items, max(0, $offset), max(1, $limite));
        foreach ($slice as &$it) {
            $it['total'] = $total;
        }
        unset($it);
        return $slice;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function indexBy(array $rows, string $key): array
    {
        $map = [];
        foreach ($rows as $r) {
            if (isset($r[$key])) {
                $map[(int) $r[$key]] = $r;
            }
        }
        return $map;
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function safeCall(string $sp, array $params = []): array
    {
        try {
            return $this->sp->call($sp, $params);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function safeCallSingle(string $sp, array $params = []): ?array
    {
        try {
            return $this->sp->callSingle($sp, $params);
        } catch (\Throwable) {
            return null;
        }
    }
}
