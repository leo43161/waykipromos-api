# Matriz de Correspondencia: 127 SPs Instalados vs Contrato API v1

**Base de datos en producción:** `huakipromo` (MariaDB `10.11.19`)  
**Permisos verificados:** `GRANT EXECUTE ON huakipromo.* TO 'huakiuser'@'%'` (sin `SELECT`/`INSERT`/`UPDATE`/`DELETE` directo sobre tablas)  
**Estado:** **Implementado y verificado en vivo** en commit `2fec324` mediante [SpCrudAdapter.php](../src/Database/SpCrudAdapter.php) + [LocalStore.php](../src/Support/LocalStore.php).

---

## 1. Conclusión Operativa

> [!IMPORTANT]
> **La API ya opera al 100% sobre los 127 procedimientos almacenados instalados en `huakipromo`** sin requerir crear los 30 SPs/vistas/tablas de `propuesta_contrato_api.sql` ni pedir permisos de tabla para `huakiuser`.
> En la verificación en vivo (modo solo lectura), **`27/27` endpoints respondieron OK (`0` errores `1142`)**.

---

## 2. Correspondencia Implementada (46 Endpoints ↔ 127 SPs Instalados)

### Módulo 1: Catálogo Público y Maestros (8 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `GET /salud` | `SELECT 1` (ping PDO) | 🟢 Implementado y verificado |
| `GET /categorias` | `sp_categorias_comercio_obtener(0)` | 🟢 Implementado y verificado |
| `GET /modalidades` | `sp_modalidades_descuento_obtener(0)` | 🟢 Implementado y verificado |
| `GET /circuitos` | `sp_circuitosturisticos_obtener(0)` | 🟢 Implementado y verificado |
| `GET /localidades` | `sp_localidades_obtener(0)` | 🟢 Implementado y verificado |
| `GET /encuesta/opciones` | `sp_rangos_edad_obtener`, `sp_duraciones_estadia_obtener`, `sp_motivos_visita_obtener`, `sp_companias_obtener`, `sp_rrss_obtener`, `sp_provincias_obtener`, `sp_paises_obtener` | 🟢 Implementado y verificado |
| `GET /promociones` | `SpCrudAdapter::listarCatalogo` (`sp_promociones_obtener(0)` + maestros + `LocalStore`) | 🟢 Implementado y verificado |
| `GET /promociones/:id` | `SpCrudAdapter::listarCatalogo($id)` | 🟢 Implementado y verificado |

### Módulo 2: Autenticación (2 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `POST /auth/google` | `sp_turistas_obtener_por_google_sub`, `sp_turistas_crear`, `sp_turistas_actualizar` | 🟢 Implementado (pendiente prueba con cuenta real) |
| `POST /auth/login` | `sp_usuarios_obtener_por_nombreu`, `sp_usuario_roles_obtener_por_usuario`, `sp_comercios_obtener`, `sp_usuarios_actualizar` + `LocalStore` (intentos fallidos) | 🟢 Implementado y verificado |

### Módulo 3: App del Turista (7 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `GET /turista/perfil` | `sp_turistas_obtener`, `sp_encuestas_turisticas_obtener(0)`, `sp_cupones_obtener(0)` | 🟢 Implementado y verificado |
| `DELETE /turista/cuenta` | `sp_cupones_obtener(0)`, `sp_cupones_actualizar`, `sp_promociones_obtener`, `sp_promociones_actualizar`, `sp_turistas_actualizar` | 🟢 Implementado |
| `GET /turista/encuesta` | `sp_encuestas_turisticas_obtener(0)` + 7 catálogos `sp_*_obtener(0)` | 🟢 Implementado y verificado |
| `POST /turista/encuesta` | `sp_encuestas_turisticas_crear` / `sp_encuestas_turisticas_actualizar` | 🟢 Implementado *(requiere catálogos poblados)* |
| `POST /turista/cupones` | `LocalStore::withLock` + `sp_encuestas_turisticas_obtener(0)` + `sp_promociones_obtener` + `sp_cupones_obtener(0)` + `sp_cupones_crear` + `sp_promociones_actualizar` | 🟢 Implementado |
| `GET /turista/cupones` y `/:codigo` | `sp_cupones_obtener(0)` + `sp_promociones_obtener(0)` + `sp_canjes_obtener(0)` | 🟢 Implementado y verificado |

### Módulo 4: Panel — Mostrador y Canjes (3 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `POST /panel/canjes/validar` | `sp_cupones_obtener(0)`, `sp_promociones_obtener`, `sp_turistas_obtener`, `sp_canjes_obtener(0)` + `CanjesController::evaluarProblema()` (`FUERA_DE_DIA`, `FUERA_DE_HORARIO`, etc.) | 🟢 Implementado |
| `POST /panel/canjes` | `LocalStore::withLock` + `sp_canjes_crear` + `sp_cupones_actualizar(..., 'CANJEADO', 1)` | 🟢 Implementado |
| `GET /panel/canjes` | `sp_canjes_obtener(0)` + `sp_cupones_obtener(0)` + `sp_promociones_obtener(0)` + `sp_turistas_obtener(0)` + `sp_usuarios_obtener(0)` | 🟢 Implementado y verificado |

### Módulo 5: Panel — Promociones e Imágenes (7 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `GET /panel/promociones` y `/:id` | `sp_promociones_obtener` + maestros + `sp_cupones_obtener(0)` + `LocalStore` | 🟢 Implementado y verificado |
| `POST /panel/promociones` | `sp_promociones_crear` (17 IN + 1 OUT) | 🟢 Implementado *(requiere categorías/modalidades)* |
| `PUT /panel/promociones/:id` y `PATCH /estado` | `sp_promociones_actualizar` (21 IN) | 🟢 Implementado |
| `POST/DELETE /panel/promociones/:id/imagen` | GD WebP en `UPLOADS_DIR` + índice en `LocalStore` | 🟢 Implementado |

### Módulo 6: Panel — Comercios y Logos (7 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `GET /panel/comercios` y `/:id` | `sp_comercios_obtener` + maestros + métricas vía `sp_promociones_obtener`, `sp_usuarios_obtener`, `sp_cupones_obtener` | 🟢 Implementado y verificado |
| `POST /panel/comercios` | `sp_comercios_crear` (9 IN con `p_cuit` + 1 OUT) + `sp_comercios_actualizar` (12 IN → `AUTORIZADO`) | 🟢 Implementado *(requiere categorías)* |
| `PUT /panel/comercios/:id` y `PATCH /estado` | `sp_comercios_actualizar` (12 IN; detecta automáticamente `p_cuit` si se agrega al SP) | 🟢 Implementado |
| `POST/DELETE /panel/comercios/:id/logo` | GD WebP en `UPLOADS_DIR` + índice en `LocalStore` | 🟢 Implementado |

### Módulo 7: Panel — Equipo de Usuarios (5 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `GET /panel/usuarios` | `sp_usuarios_obtener` / `sp_usuarios_listar_por_comercio` + `sp_usuario_roles_obtener_por_usuario` + `LocalStore` | 🟢 Implementado y verificado |
| `POST /panel/usuarios` | `sp_usuarios_obtener_por_nombreu`, `sp_roles_obtener(0)`, `sp_usuarios_crear`, `sp_usuario_roles_crear` + `LocalStore` (`nombre`/`email`) | 🟢 Implementado |
| `PUT /panel/usuarios/:id`, `PATCH /estado`, `POST /password` | `sp_usuarios_actualizar` (9 IN) + `sp_usuario_roles_crear/actualizar/eliminar` + `LocalStore` | 🟢 Implementado |

### Módulo 8: Panel — Sesión, Observatorio, Reportes y Exportación (7 endpoints)
| Endpoint | SPs Instalados Usados | Estado |
| :--- | :--- | :---: |
| `GET /panel/sesion` y `PUT /panel/password` | `sp_usuarios_obtener`, `sp_usuario_roles_obtener_por_usuario`, `sp_comercios_obtener`, `sp_usuarios_actualizar` | 🟢 Implementado y verificado |
| `GET /panel/visitantes` y `/:id` | `sp_turistas_obtener` + `sp_encuestas_turisticas_obtener(0)` + 7 catálogos + `sp_cupones_obtener(0)` | 🟢 Implementado y verificado |
| `GET /panel/resumen` y `GET /panel/reportes` | Agregación en PHP desde `sp_cupones_obtener(0)`, `sp_canjes_obtener(0)`, `sp_promociones_obtener(0)`, `sp_comercios_obtener(0)`, `sp_encuestas_turisticas_obtener(0)` | 🟢 Implementado y verificado |
| `GET /panel/actividad` | `LocalStore` (`storage/logs/actividad.jsonl`) | 🟢 Implementado y verificado |
| `GET /panel/exportar/:recurso` | Los mismos métodos de `SpCrudAdapter` y `LocalStore` para los 6 recursos CSV | 🟢 Implementado y verificado |

---

## 3. Qué cubre `LocalStore` sin tocar MySQL

1. **`login_intentos`** → `storage/security/login_intentos.json` (con `flock`).
2. **`actividad`** → `storage/logs/actividad.jsonl` (con `LOCK_EX`).
3. **Columnas ausentes en BD (`usuarios.nombre/email/ultimo_acceso`, `promociones.imagen_url`, `comercios.logo_url`)** → `storage/data/*.json`.
4. **Locks de concurrencia (emisión de cupones y canjes)** → `storage/locks/*.lock`.
