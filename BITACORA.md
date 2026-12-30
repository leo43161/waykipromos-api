# Bitácora · API

Registro de sesiones de trabajo. Lo más nuevo arriba. Formato: fecha, qué se hizo, decisiones, pendientes.

---

## 2026-12-30 (2) — El encargado no cambia lo que el Ente está revisando

**Hecho** (ajuste del equipo de front, a pedido de Leonardo)
- `PUT /v1/panel/promociones/:id`: si está `PENDIENTE` y edita un `encargado` → `409 PROMOCION_EN_REVISION` (primero la vuelve a `BORRADOR`). El Ente sí puede.
- `POST/DELETE /v1/panel/promociones/:id/imagen`: el `encargado` no toca la foto si está `PENDIENTE` o `PUBLICADA` (antes la foto de una publicada cambiaba sin aprobación).
- Para el Ente y el superadmin no cambia nada. Tests en `SinStoredProceduresContratoTest`; `openapi.yaml` y `ENDPOINTS_Y_TRAZABILIDAD.md` al día.

---

## 2026-12-30 — Moderación de promociones (`BORRADOR` → `PENDIENTE` → `PUBLICADA` exclusivo Ente)

**Hecho**
- **Flujo de aprobación en [PromocionesPanelController.php](src/Controllers/PromocionesPanelController.php) y [SpCrudAdapter.php](src/Database/SpCrudAdapter.php):**
  - Habilitado el estado `PENDIENTE` en la máquina de estados (`BORRADOR` → `PENDIENTE` / `PUBLICADA` / `BAJA`; `PENDIENTE` → `PUBLICADA` / `BORRADOR` / `BAJA`; `PAUSADA` → `PENDIENTE` / `PUBLICADA` / `FINALIZADA` / `BAJA`), aprovechando el valor `'PENDIENTE'` ya existente en el `ENUM` de `huakipromo.promociones.estado`.
  - **Publicación exclusiva del Ente (`admin_ente` / `superadmin`):** si un `encargado` intenta crear una promoción en `PUBLICADA` (`POST /v1/panel/promociones`) o pasarla a `PUBLICADA` (`PATCH /v1/panel/promociones/:id/estado` desde `BORRADOR`, `PENDIENTE` o `PAUSADA`), responde `403 ROL_NO_AUTORIZADO`.
  - **Re-aprobación al editar:** si un `encargado` edita una promoción `PUBLICADA` (`PUT /v1/panel/promociones/:id`), pasa automáticamente a `PENDIENTE` (sale del catálogo público hasta nueva aprobación del Ente).
  - **Priorización en listados:** `PENDIENTE` se ordena primero en `GET /v1/panel/promociones`.
- **Testing y documentación coordinada:** actualizados `tests/Feature/SinStoredProceduresContratoTest.php`, `doc/openapi.yaml`, `doc/ENDPOINTS_Y_TRAZABILIDAD.md`, `doc/GUIA_PRUEBAS_MANUALES_CURL.md`, `doc/AUTENTICACION_Y_JWT.md`, `doc/ARQUITECTURA.md`, `doc/MATRIZ_SP_EXISTENTES_HUAKIPROMO.md`, `doc/README.md`, `database/propuesta_contrato_api.sql`, `README.md`, `CLAUDE.md` y `BITACORA.md`.
- **Depuración de documentación:** eliminados archivos obsoletos/redundantes (`doc/PENDIENTES_SIN_SQL.md`, `doc/AUDITORIA_Y_RESILIENCIA.md`, `doc/CHECKLIST_PRUEBAS_FRONTEND.md`), consolidando factores de producción en `doc/ARQUITECTURA.md`.

---

## 2026-12-16 — Alineación total con los 127 SPs en vivo (`sp_turistas_eliminar`, `p_tyc`, `OUT p_id_generado`, alias `p_*`) y limpieza legacy

**Hecho**
- **`DELETE /v1/turista/cuenta` (`b1d3d55`):** simplificado para invocar exclusivamente `CALL sp_turistas_eliminar(p_turistas_id)` con el `turistas_id` del JWT; retirado `SpCrudAdapter::anonimizarTurista()` y fallback SQL directo.
- **Relevamiento en vivo de los 127 SPs de `huakipromo`:** detectado cambio reciente en `sp_turistas_crear` (`2026-12-16 13:11:37`, nuevo parámetro `IN p_tyc datetime`, ahora 10 `IN` + 1 `OUT`) y confirmado en vivo que `sp_turistas_obtener_por_google_sub`, `sp_usuarios_obtener_por_nombreu` y `sp_usuario_roles_obtener_por_usuario` conservan su parámetro `IN`.
- **Soporte de `p_tyc` (`6a5a0ad`):** `AuthController::googleLogin()` detecta `p_tyc` vía `SchemaInspector`, acepta `tyc` / `p_tyc` / `tyc_aceptado_el` opcional (default timestamp actual) y expone `tyc_aceptado_el` en login y `GET /v1/turista/perfil`.
- **Parámetros `OUT` y alias `p_*` (`0e10ff6`, `6a5a0ad`):**
  - Nuevo `StoredProcedureCaller::callWithOuts()` (soporta múltiples `OUT`, drena rowsets antes de `SELECT @var` y `callWithOut()` delega en él).
  - Los 7 endpoints `POST` de creación devuelven `"p_id_generado"` en `data` junto a `id`/`canje_id`/`turista.id` (incluyendo ahora `id` en cupón y encuesta) y aceptan alias `p_*` en el body de forma 100% aditiva.
- **Limpieza de código muerto (`6a5a0ad`):** eliminados los 5 controladores legacy (`AdminController`, `ComercioPromocionesController`, `CuponesController`, `EncuestasController`, `OfertasController`) y las 3 rutas legacy no registradas (`AdminRoutes`, `ComercioRoutes`, `TuristaRoutes`).
- **Testing y documentación:** suite PHPUnit ampliada a **`52/52` tests (`666` aserciones)** incluyendo `SpSignaturesContractTest` (validación automática contra las 127 firmas reales de `huakipromo`) y `OutParametersResponseTest`; actualizados `README.md`, `BITACORA.md`, `doc/openapi.yaml` y toda la carpeta `doc/`.

**Pendientes (lado DBA / `huakipromo`)**
- Agregar `IN p_cuit VARCHAR(11)` a `sp_comercios_actualizar` (la API ya lo detecta automáticamente).
- Confirmar comportamiento interno de `sp_turistas_eliminar` frente a FKs (`1451`), cupones `EMITIDO` y re-registro con Google.
- Opcional (rendimiento/atomicidad): agregar los 5 SPs recomendados (`sp_cupones_obtener_por_codigo`, `sp_cupones_listar_por_turista`, `sp_cupones_emitir`, `sp_canjes_confirmar`, `sp_canjes_listar_por_comercio`).

---

## 2026-12-15 — Soporte de `cuit` en tabla `comercios` y `sp_comercios_crear`

**Hecho**
- Inspección de esquema en vivo sobre `huakipromo`: detectada la nueva columna `comercios.cuit VARCHAR(11) NOT NULL` y la actualización de `sp_comercios_crear` a **9 parámetros `IN` + 1 `OUT`** (`p_cuit` en posición `#9`).
- `SchemaInspector::procedureHasParameter()` para detectar parámetros declarados en `information_schema.PARAMETERS` por procedimiento (permite compatibilidad automática con `sp_comercios_crear` de 9 `IN` y con `sp_comercios_actualizar` cuando sume `p_cuit`).
- `SpCrudAdapter`, `ComerciosController` y `ReportesController` actualizados: validación y normalización de `cuit` (11 dígitos numéricos), alta vía `sp_comercios_crear`, búsqueda por CUIT en `?q=`, exposición en JSON y columna `CUIT` en CSV (`/panel/exportar/comercios`).
- Suite PHPUnit ampliada a `40/40` tests (`369` aserciones) y documentación (`doc/openapi.yaml`, `ENDPOINTS_Y_TRAZABILIDAD.md`, `MATRIZ_SP_EXISTENTES_HUAKIPROMO.md`, `CHECKLIST_PRUEBAS_FRONTEND.md`, `GUIA_PRUEBAS_MANUALES_CURL.md`) actualizada.

**Pendientes (fuera del código PHP)**
- Agregar `IN p_cuit VARCHAR(11)` a `sp_comercios_actualizar` en `huakipromo` para habilitar la edición de `cuit` desde `PUT /v1/panel/comercios/:id` bajo permisos `EXECUTE`-only (la API ya lo detectará automáticamente).

---

## 2026-12-09 — Contrato v1, seguridad (3.1–3.5), operación 100% sobre 127 SPs (`GRANT EXECUTE`-only) y documentación

**Hecho**
- **Cumplimiento del contrato y seguridad (`4bb319e`):**
  - Validación de `aud === GOOGLE_CLIENT_ID` en `GoogleAuthService` con código `401 TOKEN_GOOGLE_INVALIDO`.
  - Encuesta (`GET`/`POST /v1/turista/encuesta`) devuelve `provincia` y `pais` (reemplazando `procedencia`).
  - Sesión (`POST /v1/auth/login` y `GET /v1/panel/sesion`) incluye `comercio.motivo_estado`, corrige código muerto y aplica política fail-closed si el usuario no tiene rol asignado.
  - Canjes (`POST /v1/panel/canjes/validar` y `POST /v1/panel/canjes`) devuelven `promocion.imagen_url` completa.
  - Retiro de rutas legacy sin `RoleMiddleware` (`AdminRoutes`, `ComercioRoutes`, `TuristaRoutes`) y enrutamiento de `/auth/login` raíz a `LoginController::ingresar`.
  - Corrección de excepción inexistente `InternalErrorException` → `InternalServerErrorException` en `AuthController`.
  - Hardening PHP 8.5 (`\Pdo\Mysql::ATTR_INIT_COMMAND`), `FileLoggerMiddleware` registrando 4xx reales, ocultamiento de `file`/`line` con `APP_DEBUG=false` y soporte de `CORS_ALLOWED_ORIGINS`.
- **Diagnóstico en vivo de `huakipromo` y adaptador `SpCrudAdapter` (`2fec324`):**
  - Comprobado en vivo que `huakiuser` posee únicamente `GRANT EXECUTE ON huakipromo.*` y que existen **127 SPs CRUD** instalados (sin permisos de tabla ni los 30 SPs de `propuesta_contrato_api.sql`).
  - Implementado `SchemaInspector`, `SpCrudAdapter` y `LocalStore` (`storage/` con `flock`) para operar los 46 endpoints sin ninguna consulta SQL directa sobre tablas y sin modificar la BD.
  - Suite ampliada a `37/37` tests PHPUnit (`325` aserciones, `0` deprecaciones en PHP 8.5) + smoke test en vivo `27/27 OK` contra `huakipromo`.
- **Documentación completa actualizada (`456ce3c` + cierre):** `README.md`, `.env.example`, `CLAUDE.md`, `BITACORA.md` y toda la carpeta `doc/`.

**Decisiones**
- No modificar la base de datos desde la API; respetar `GRANT EXECUTE`-only y operar mediante los 127 SPs instalados + `LocalStore`.

**Pendientes (fuera del código PHP)**
- Poblar los 7 catálogos vacíos en `huakipromo` (`categorias_comercio`, `modalidades_descuento`, `rangos_edad`, `duraciones_estadia`, `motivos_visita`, `companias`, `rrss`) + sumar `Santa Cruz` en `provincias`.
- Confirmar variables `.env` en cPanel (`UPLOADS_DIR`, `UPLOADS_URL`, `GOOGLE_CLIENT_ID`, `APP_DEBUG=false`, `CORS_ALLOWED_ORIGINS`), `display_errors = Off` y permisos de escritura en `storage/`.
- Probar `POST /v1/auth/google` en vivo con cuenta real tras habilitar orígenes en Google Cloud.

---

## 2026-11-20 — Resiliencia, concurrencia, rate limiting y optimización de I/O

**Hecho**
- Implementación de `RateLimiterMiddleware` (120 req/min por IP, headers estándar `X-RateLimit-*`, respuesta 429 con `Retry-After`).
- Optimización de `FileLoggerMiddleware`: eliminación de `LOCK_EX` para evitar contención de disco en alta concurrencia, rotación diaria de logs (`app-YYYY-MM-DD.log`) y soporte para `LOG_ENABLED=false`.
- Caché HTTP en `MaestrosController`: agregado de cabeceras `Cache-Control: public, max-age=3600` y `ETag` (método `withCache` en `Response.php`) para `/categorias`, `/circuitos`, `/modalidades`, `/localidades`.
- Compresión Gzip activada en `public/.htaccess` (`mod_deflate` para `application/json` y texto).
- Detección resiliente de saturación de MySQL (errores 1203/1040) en `ErrorHandlerMiddleware` respondiendo `503 Service Unavailable` con `Retry-After: 3`.
- Suite de pruebas unitarias ampliada (20/20 tests pasando con 122 aserciones).

---

## 2026-11-18 — Conexión a BD, estructura base y autenticación Google / JWT

**Hecho**
- Se creó la rama `feat/conexion-y-estructura-base`.
- Configuración segura: `public/config.php` (ignorado en git) con credenciales provistas y `public/config.example.php` como plantilla.
- Reglas de seguridad en `public/.htaccess` para bloquear descargas de `config.php`, `config.example.php` y la carpeta `lib/`.
- Módulo `public/lib/db.php`: Conexión MySQL mediante PDO nativo con Singleton, modo de errores con excepciones y diagnóstico `check_db()`.
- Módulo `public/lib/jwt.php`: Implementación nativa de JWT HS256 (RFC 7515) sin librerías externas.
- Módulo `public/lib/response.php`: Helpers estandarizados para respuestas JSON y lectura de payload.
- Módulo `public/lib/auth.php`: Validación nativa de Google ID Token vía HTTPS, soporte para extraer Bearer token y middleware de autorización.
- Endpoints en `public/index.php`:
  - `GET /status` y `GET /salud` con diagnóstico de servicio y estado de base de datos.
  - `POST /auth/google` para validación de tokens de Google y emisión de sesión JWT Wayki.
  - `POST /auth/dev-login` para pruebas en desarrollo.
  - `GET /auth/me` protegido por Bearer token.
- Pruebas unitarias y de integración de endpoints superadas con 100% de éxito.

**Decisiones**
- Toda la lógica reside dentro de `public/` (en `public/lib/`) para ser 100% compatible con el workflow de empaquetado y deploy a cPanel.
- Cero dependencias de terceros ni Composer: se aprovecha PDO y las funciones criptográficas nativas de PHP (`hash_hmac`).

**Pendientes**
- Cargar `GOOGLE_CLIENT_ID` real en `public/config.php` cuando esté disponible.
- Continuar con los endpoints de cupones y canje.

---

## 2026-11-17 — Entorno y deploy

**Hecho**
- Router mínimo en `public/index.php` (`GET /` y `GET /salud`), `.htaccess` con reescritura a `index.php`.
- `.github/workflows/deploy.yml` copiado del turista: `php -l` → ZIP de `public/` → FTP a `/api/` →
  `deploy/descomprimir.php` (subido a mano a `public_html/waykipromo/api/`) lo extrae.

**Decisiones**
- `descomprimir.php` fuera de `public/` para que el ZIP no lo pise.
- El secreto del deploy va solo por cabecera `X-Deploy-Secret`, no en la URL.

**Pendientes**
- Subir `descomprimir.php` con el secreto y cargar los secrets en GitHub.
- Endpoints reales (`TODO(backend)` en `index.php`).
