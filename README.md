# API WaykiPromos (PHP 8.4+ / 8.5 - Clean Architecture)

> Backend REST for Frontend (BFF) para la plataforma de beneficios y promociones turísticas **Wayki Promo** del **Ente Autárquico Tucumán Turismo**.  
> Implementada en PHP puro sin frameworks pesados y conectada a `huakipromo` (MariaDB 10.11) mediante procedimientos almacenados (`CALL sp_*`, compatible con permisos `GRANT EXECUTE`-only de `huakiuser`).

---

## Características Principales

* **Clean Architecture & PSR-Compliant (PHP 8.4+ / 8.5 Puro)**:
  * Arranque ligero sin overhead de frameworks.
  * Modelos inmutables `Request` / `Response`, contenedor DI (`Container`) y pipeline de middlewares (`CorsMiddleware`, `FileLoggerMiddleware`, `ErrorHandlerMiddleware`, `RateLimiterMiddleware`, `JwtAuthMiddleware`, `RoleMiddleware`).
  * Compatible con PHP 8.5 sin avisos `Deprecated` (`\Pdo\Mysql::ATTR_INIT_COMMAND`).
* **Autenticación Dual & RBAC en Vivo**:
  * **Turistas (`POST /v1/auth/google`)**: verificación de Google ID Token validando firma, vencimiento y audiencia (`aud === GOOGLE_CLIENT_ID`), con código de rechazo `401 TOKEN_GOOGLE_INVALIDO`.
  * **Personal (`POST /v1/auth/login`)**: acceso con `usuario` y `password`, límite de 5 intentos fallidos cada 15 minutos (`429 DEMASIADOS_INTENTOS`) y JWT de 12 h.
  * **Control de roles en tiempo real (`RoleMiddleware`)**: `turista`, `empleado`, `encargado`, `admin_ente`, `superadmin` (fail-closed: si un usuario no tiene rol activo asignado se rechaza con `403 ROL_NO_AUTORIZADO`). Suspensiones y bloqueos rigen al instante.
* **Operación 100% vía Stored Procedures (`GRANT EXECUTE`-only)**:
  * [SchemaInspector.php](src/Database/SchemaInspector.php) detecta las rutinas disponibles en la base conectada.
  * Si existen los SPs extendidos del contrato los utiliza; en producción actual (127 SPs CRUD instalados en `huakipromo` sin acceso directo a tablas) opera automáticamente mediante [SpCrudAdapter.php](src/Database/SpCrudAdapter.php) + [LocalStore.php](src/Support/LocalStore.php) sin ejecutar ningún `SELECT`/`INSERT`/`UPDATE` directo sobre tablas.
* **Contrato de Respuesta Canónico**:
  * **Éxito (2xx)**: `{ "ok": true, "data": ..., "meta": ... }`
  * **Error (4xx / 5xx)**: `{ "ok": false, "error": { "codigo": "...", "mensaje": "...", "detalles": ... } }`

---

## Estructura del Proyecto

```text
waykipromos-api/
├── bin/
│   └── test-procedures.php           # Smoke test CLI de SPs en huakipromo
├── doc/                              # Documentación técnica y contrato v1
│   ├── README.md                     # Índice de documentación
│   ├── openapi.yaml                  # Especificación OpenAPI 3.0.3 (/openapi.yaml y /docs)
│   ├── ENDPOINTS_Y_TRAZABILIDAD.md   # Especificación de los 46 endpoints canónicos
│   ├── MATRIZ_SP_EXISTENTES_HUAKIPROMO.md
│   ├── AUTENTICACION_Y_JWT.md
│   ├── ARQUITECTURA.md
│   ├── GUIA_PRUEBAS_MANUALES_CURL.md
│   └── GUIA_DESARROLLO.md
├── public/
│   ├── .htaccess                     # Enrutamiento Apache y cabeceras
│   ├── index.php                     # Punto de entrada HTTP, .env y pipeline
│   ├── scanner/index.html            # WebApp de mostrador (lector QR y canje)
│   └── validador/index.html          # Alias de WebApp de mostrador
├── src/
│   ├── Config/Env.php                # Carga de .env (soporta ubicación fuera de public_html)
│   ├── Controllers/                  # Controladores del Contrato v1 + ScannerController
│   ├── Core/                         # Container DI, Request/Response, Pipeline, Router
│   ├── Database/
│   │   ├── Database.php              # Singleton PDO utf8mb4 + timezone -03:00
│   │   ├── SchemaInspector.php       # Detección en vivo de rutinas/columnas disponibles
│   │   ├── StoredProcedureCaller.php # Ejecución parametrizada de CALL sp_* (IN / OUT)
│   │   ├── SpCrudAdapter.php         # Adaptador 100% sobre los 127 SPs CRUD de huakipromo
│   │   └── PromocionQuery.php        # Constructor PDO (fallback para tests SQLite)
│   ├── Domain/Exceptions/            # Excepciones HTTP canónicas (400..500)
│   ├── Middleware/                   # CORS, Logger, ErrorHandler, RateLimiter, JWT, Role
│   ├── Routes/
│   │   ├── ApiRoutes.php             # Registro bajo /v1 y /api/v1 (sin rutas legacy inseguras)
│   │   ├── ContratoRoutes.php        # Los 46 endpoints oficiales del Contrato v1
│   │   └── AuthRoutes.php            # Utilidades /auth/perfil, /auth/me, /auth/logout
│   ├── Services/                     # GoogleAuthService y JwtService (HS256)
│   └── Support/                      # Acceso, Actividad, Codigo, Formato, LocalStore
├── storage/                          # Runtime local (cache, logs, security, data, locks)
├── tests/                            # Suite PHPUnit (contrato, SPs y flujo integral)
├── .env.example
├── composer.json
└── phpunit.xml
```

---

## Catálogo de Endpoints del Contrato v1 (46 endpoints)

Todos los endpoints del contrato están disponibles bajo **`/v1`** y **`/api/v1`** (producción: `https://tucumanturismo.gob.ar/waykipromo/api/v1`).  
Ver el detalle completo de parámetros, DTOs y códigos de error en [doc/ENDPOINTS_Y_TRAZABILIDAD.md](doc/ENDPOINTS_Y_TRAZABILIDAD.md).

### Públicos y Maestros (sin token)
| Método | Endpoint | Descripción |
| :---: | :--- | :--- |
| `GET` | `/v1/salud` *(alias `/health`, `/status`)* | Estado del servicio y ping a `huakipromo` |
| `GET` | `/openapi.yaml` *(también `/v1/openapi.yaml`)* | Especificación oficial OpenAPI 3.0.3 (`application/yaml`) |
| `GET` | `/docs` *(también `/v1/docs`)* | Documentación interactiva Swagger UI |
| `GET` | `/v1/categorias` | Categorías de comercios |
| `GET` | `/v1/modalidades` | Modalidades de descuento (`2x1`, `10%`, `Personalizado`, etc.) |
| `GET` | `/v1/circuitos` | Circuitos turísticos de Tucumán |
| `GET` | `/v1/localidades` | Localidades filtrables por `provincia_id` y `circuito_id` |
| `GET` | `/v1/encuesta/opciones` | Listas maestras de la encuesta (edades, duraciones, motivos, compañías, medios, provincias, países) |
| `GET` | `/v1/promociones` | Catálogo público vigente con filtros (`categoria_id`, `localidad_id`, `circuito_id`, `comercio_id`, `modalidad_id`, `q`, `pagina`, `limite`) |
| `GET` | `/v1/promociones/:id` | Ficha detallada de una promoción pública |
| `POST` | `/v1/auth/google` | Login del turista con Google ID Token (`id_token`, opcional `tyc`/`p_tyc`); devuelve `p_id_generado` y `turista.tyc_aceptado_el` |
| `POST` | `/v1/auth/login` | Login del personal (`usuario`, `password`) con límite de 5 intentos |
| `GET` | `/scanner` *(alias `/validador`, `/mostrador`)* | WebApp de mostrador para lectura QR y canje |

### App del Turista (rol `turista`)
| Método | Endpoint | Descripción |
| :---: | :--- | :--- |
| `GET` | `/v1/turista/perfil` | Datos del turista, estado de encuesta y conteo de cupones |
| `DELETE` | `/v1/turista/cuenta` | Elimina la cuenta del turista autenticado vía `sp_turistas_eliminar(p_turistas_id)` |
| `GET` | `/v1/turista/encuesta` | Respuestas guardadas (`provincia` y `pais`, `null` en el que no aplica) |
| `POST` | `/v1/turista/encuesta` | Guarda o actualiza la encuesta del turista |
| `GET` | `/v1/turista/cupones` | Cuponera personal del turista |
| `POST` | `/v1/turista/cupones` | Emite cupón atómicamente (`W` + 6 caracteres, idempotente si ya lo tenía) |
| `GET` | `/v1/turista/cupones/:codigo` | Ficha de cupón puntual |

### Panel de Gestión (roles `empleado`, `encargado`, `admin_ente`, `superadmin`)
| Grupo | Endpoints |
| :--- | :--- |
| **Sesión y resumen** | `GET /v1/panel/sesion` (incluye `comercio.motivo_estado`), `PUT /v1/panel/password` (`actual`, `nueva`), `GET /v1/panel/resumen` |
| **Canjes en mostrador** | `POST /v1/panel/canjes/validar` (incluye `promocion.imagen_url`), `POST /v1/panel/canjes` (`codigo`, `observaciones`), `GET /v1/panel/canjes` |
| **Promociones e imagen** | `GET/POST /v1/panel/promociones`, `GET/PUT /v1/panel/promociones/:id`, `PATCH /v1/panel/promociones/:id/estado` (`BORRADOR` → `PENDIENTE` → `PUBLICADA` exclusivo Ente), `POST/DELETE /v1/panel/promociones/:id/imagen` |
| **Comercios y logo** | `GET/POST /v1/panel/comercios`, `GET/PUT /v1/panel/comercios/:id`, `PATCH /v1/panel/comercios/:id/estado`, `POST/DELETE /v1/panel/comercios/:id/logo` |
| **Usuarios (equipo)** | `GET/POST /v1/panel/usuarios`, `PUT /v1/panel/usuarios/:id`, `PATCH /v1/panel/usuarios/:id/estado`, `POST /v1/panel/usuarios/:id/password` |
| **Ente y exportación** | `GET /v1/panel/visitantes`, `GET /v1/panel/visitantes/:id`, `GET /v1/panel/reportes`, `GET /v1/panel/actividad`, `GET /v1/panel/exportar/:recurso` (`canjes`, `promociones`, `actividad`, `visitantes`, `comercios`, `reportes`) |

> **Nota de compatibilidad SP (`OUT` / `IN`):** Los 7 endpoints `POST` que invocan procedimientos `*_crear` devuelven en `data` el campo aditivo **`p_id_generado`** (junto a `id` / `canje_id` / `turista.id`) y aceptan alias `p_*` en el JSON body sin romper el contrato v1.  
> **Nota de seguridad:** Los controladores y rutas legacy previas al contrato (`/admin/*`, `/comercio/*`, `/ofertas`, `/cupones`, `/mis-cupones`, `/canjes/validar`) fueron eliminados y responden `404`.

---

## WebApp de Mostrador (Lector QR y Validación de Cupones)

Se incluye una **WebApp autónoma (SPA/PWA-ready)** sin pasos de compilación para que el personal de comercios valide y canjee cupones desde celular, tablet o PC:

* **Rutas:** `http://localhost:3001/scanner` o `https://tucumanturismo.gob.ar/waykipromo/api/scanner` (alias `/validador`, `/mostrador`).
* **Funciones:** cámara en vivo con linterna, carga de imagen o código manual de 7 caracteres, pre-validación (`POST /v1/panel/canjes/validar`), confirmación atómica (`POST /v1/panel/canjes`) e historial del turno.

---

## Puesta en Marcha y Despliegue (cPanel)

### 1. Variables de entorno (`.env`)
Copiar `.env.example` a `.env` (en cPanel, ubicarlo **fuera de `public_html`**, por ejemplo `/home/CUENTA/.env.waykipromo`):
```bash
cp .env.example .env
```
Variables requeridas en producción:
- `DB_HOST`, `DB_PORT`, `DB_NAME=huakipromo`, `DB_USER`, `DB_PASSWORD`
- `JWT_SECRET` (mínimo 32 caracteres)
- `GOOGLE_CLIENT_ID` (el mismo de la app del turista)
- `UPLOADS_DIR=/home/CUENTA/public_html/waykipromo/api/uploads`
- `UPLOADS_URL=https://tucumanturismo.gob.ar/waykipromo/api/uploads`
- `APP_ENV=production` y `APP_DEBUG=false`
- `CORS_ALLOWED_ORIGINS=https://tucumanturismo.gob.ar,https://www.tucumanturismo.gob.ar`
- `RATE_LIMIT_MAX_REQUESTS=300`

En cPanel → **MultiPHP INI Editor**, confirmar `display_errors = Off`, y verificar permisos de escritura para PHP en `storage/` y `UPLOADS_DIR`.

### 2. Desarrollo local y pruebas
```bash
composer dump-autoload
composer start        # http://127.0.0.1:3001
./vendor/bin/phpunit  # suite completa en verde
```
