# Auditoría de Rendimiento, Resiliencia y Concurrencia · WaykiPromos API

**Actualizado:** 9 de diciembre de 2026 (commit `2fec324`)

Consolidado técnico sobre arquitectura, resiliencia, seguridad y factores a monitorear en producción (`huakipromo`, MariaDB 10.11, PHP 8.5).

---

## 1. Características Principales

* **Arquitectura BFF en PHP 8.4+ / 8.5 puro** sin overhead de frameworks (~10 ms de arranque, < 20 MB por worker).
* **Pipeline de Middlewares (`public/index.php`):**
  $$\text{Request} \longrightarrow \text{CorsMiddleware} \longrightarrow \text{FileLoggerMiddleware} \longrightarrow \text{ErrorHandlerMiddleware} \longrightarrow \text{RateLimiterMiddleware} \longrightarrow \text{Router (JWT + Role)} \longrightarrow \text{Controller}$$
* **Autenticación y Seguridad:**
  * Turistas con Google OAuth validando `aud === GOOGLE_CLIENT_ID` (`401 TOKEN_GOOGLE_INVALIDO`).
  * Personal con rate-limit de 5 fallos/15 min (`429 DEMASIADOS_INTENTOS`), JWT 12 h y fail-closed sin rol.
  * `RoleMiddleware` valida estado vivo en cada petición; rutas legacy sin control de rol retiradas.
* **Persistencia 100% vía Stored Procedures (`GRANT EXECUTE`-only):** `SchemaInspector` + `SpCrudAdapter` sobre los 127 SPs instalados en `huakipromo`, evitando errores `1142` y spam en logs.
* **CORS Configurable:** `CorsMiddleware` y `public/index.php` restringen orígenes mediante `CORS_ALLOWED_ORIGINS` en producción.
* **Errores Fatales Blindados:** con `APP_DEBUG=false` nunca se exponen `file`, `line` ni mensajes internos al cliente (se registran solo en `error_log`).

---

## 2. Puntos Fuertes

| Punto Fuerte | Beneficio |
| :--- | :--- |
| **Aislamiento Share-Nothing** | Cada petición HTTP corre en su worker Apache y libera la conexión PDO al finalizar. |
| **Conexión Lazy a MySQL** | Peticiones `OPTIONS`, errores de validación/JWT y rutas inexistentes no abren conexión a BD. |
| **Cero SQL directo en producción** | Respeta el principio de mínimo privilegio (`GRANT EXECUTE` de `huakiuser`) y evita inyección SQL (`ATTR_EMULATE_PREPARES => false`). |
| **Logging preciso de HTTP 4xx** | `FileLoggerMiddleware` registra los códigos reales (`400`, `401`, `403`, `404`, `409`, `429`) en vez de marcarlos como `500`. |
| **Cero avisos PHP 8.5** | Uso de `\Pdo\Mysql::ATTR_INIT_COMMAND` (`0` deprecaciones en PHP 8.5.12). |
| **Rate Limiting + Resiliencia 503** | `RateLimiterMiddleware` (configurable vía `RATE_LIMIT_MAX_REQUESTS`, recomendado `300` en cPanel) y captura de saturación MySQL (`1203`/`1040`) devolviendo `503` con `Retry-After: 3`. |
| **Locks de concurrencia en disco** | `LocalStore::withLock()` serializa emisión de cupones y confirmación de canjes evitando doble canje o stock negativo. |

---

## 3. Factores a Monitorear en Producción

| Factor | Contexto | Mitigación / Acción |
| :--- | :--- | :--- |
| **Límite `max_user_connections` en cPanel** | Hosting compartido suele limitar conexiones simultáneas por usuario MySQL. | Caché HTTP de 1 h en catálogos (`Cache-Control: public, max-age=3600`) + respuesta `503` resiliente. |
| **Agregación en memoria de `SpCrudAdapter`** | Los 127 SPs CRUD no tienen paginación ni reportes agregados en SQL; `SpCrudAdapter` compone en PHP. | Óptimo para volumen inicial/medio. Si el volumen crece a decenas de miles de cupones/canjes, instalar `sp_reportes`, `sp_promociones_catalogo` y `sp_canjes_listar` en MySQL — `SchemaInspector` los adoptará automáticamente sin cambiar código PHP. |
| **Persistencia en `storage/` (`LocalStore`)** | `login_intentos`, `actividad`, metadata de usuarios e índices de media viven en el disco del hosting. | Confirmar permisos de escritura en `storage/` y `UPLOADS_DIR`, y no borrar `storage/` en deploys. En un escenario futuro multi-nodo, migrar esas tablas a MySQL. |
| **Latencia saliente a Google OAuth** | `GoogleAuthService` consulta `oauth2.googleapis.com/tokeninfo` con timeout de 5 s. | Solo ocurre en el login inicial; durante los 30 días siguientes se valida el JWT local sin red externa. |
