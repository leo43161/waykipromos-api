# Arquitectura y Diseño del Sistema

## 1. Principios de Diseño

1. **Cero Dependencias de Framework en Producción:** PHP 8.4+ / 8.5 puro con arranque en ~10 ms y memoria < 20 MB.
2. **Modelos Inmutables (PSR-7 Inspired):** `Request` y `Response` en `src/Core/Http/`.
3. **Pipeline Onion de Middlewares (PSR-15):** definido en [public/index.php](../public/index.php):
   $$\text{Request} \longrightarrow \text{CorsMiddleware} \longrightarrow \text{FileLoggerMiddleware} \longrightarrow \text{ErrorHandlerMiddleware} \longrightarrow \text{RateLimiterMiddleware} \longrightarrow \text{Router (JWT + Role)} \longrightarrow \text{Controller}$$
   Ubicar `FileLoggerMiddleware` antes de `ErrorHandlerMiddleware` garantiza que los errores HTTP `4xx` se registren con su código real y no como `500`.
4. **Acceso a Datos Compatible con `GRANT EXECUTE`-only:** en `huakipromo`, el usuario `huakiuser` solo posee `GRANT EXECUTE` sobre Stored Procedures. La capa de persistencia detecta automáticamente qué rutinas existen ([SchemaInspector.php](../src/Database/SchemaInspector.php)) y resuelve en cascada:
   - **Nivel 1:** SPs extendidos del contrato (si existieran instalados).
   - **Nivel 2 (producción actual):** [SpCrudAdapter.php](../src/Database/SpCrudAdapter.php) sobre los **127 SPs CRUD instalados** + [LocalStore.php](../src/Support/LocalStore.php) en `storage/`.
   - **Nivel 3 (tests SQLite sin SPs):** fallback PDO parametrizado ([PromocionQuery.php](../src/Database/PromocionQuery.php)).

---

## 2. Diagrama de Ciclo de Vida de la Petición

```mermaid
flowchart TD
    Cliente["App Turista / Panel / Scanner"] -->|HTTP Request| PublicIndex["public/index.php"]

    subgraph Core["Pipeline de Middlewares"]
        PublicIndex --> Cors["CorsMiddleware (CORS_ALLOWED_ORIGINS)"]
        Cors --> Logger["FileLoggerMiddleware (logs 2xx/4xx/5xx)"]
        Logger --> ErrorHandler["ErrorHandlerMiddleware (4xx/503/500)"]
        ErrorHandler --> RateLimit["RateLimiterMiddleware"]
        RateLimit --> Router["Router (prefijos /v1 y /api/v1)"]
    end

    subgraph Routing["Rutas Registradas (src/Routes/)"]
        Router --> ApiRoutes["ApiRoutes"]
        ApiRoutes --> ContratoRoutes["ContratoRoutes (46 endpoints oficiales)"]
        ApiRoutes --> AuthRoutes["AuthRoutes (/auth/perfil, /me, /logout)"]
        ApiRoutes --> Scanner["ScannerController (/scanner, /validador)"]
    end

    subgraph Security["Autenticación y Controladores"]
        ContratoRoutes --> JwtAuth["JwtAuthMiddleware"]
        JwtAuth --> RoleMw["RoleMiddleware (estado vivo en BD)"]
        RoleMw --> Controller["Controlador (DI autowiring)"]
    end

    subgraph Data["Persistencia (sin SQL directo en producción)"]
        Controller --> Inspector["SchemaInspector + StoredProcedureCaller"]
        Inspector --> SpCrud["SpCrudAdapter (127 SPs CRUD)"]
        SpCrud -->|CALL sp_*| MySQL[("huakipromo · MariaDB 10.11")]
        SpCrud --> Local["LocalStore (storage/ con flock)"]
    end
```

---

## 3. Contrato de Respuesta Canónico (Envelope)

### Éxito (`200 OK`, `201 Created`):
```json
{
  "ok": true,
  "data": { ... },
  "meta": {
    "pagina": 1,
    "limite": 20,
    "total": 10
  }
}
```

### Error (`400`, `401`, `403`, `404`, `409`, `413`, `415`, `429`, `500`, `503`):
```json
{
  "ok": false,
  "error": {
    "codigo": "NO_ENCONTRADO",
    "mensaje": "No existe esa promoción.",
    "detalles": null
  }
}
```

En producción (`APP_DEBUG=false`), los errores fatales de PHP o de inicialización se registran completos en `error_log` pero **nunca** exponen `file`, `line` ni mensajes internos al cliente.

---

## 4. Contenedor DI y Enrutador

- **`Container` (`src/Core/Container/Container.php`):** autowiring por Reflection para controladores y servicios, con soporte de overrides para mocks en pruebas unitarias.
- **`Router` (`src/Core/Router/Router.php`):** grupos prefijados (`/v1`, `/api/v1`), middlewares por ruta y extracción de parámetros dinámicos (`:id`, `:codigo`, `:recurso`).
- **Seguridad de rutas:** los controladores y archivos de rutas legacy (`AdminRoutes`, `ComercioRoutes`, `TuristaRoutes`, `AdminController`, `ComercioPromocionesController`, `CuponesController`, `EncuestasController`, `OfertasController`) fueron eliminados por carecer de `RoleMiddleware` y mantener firmas SP obsoletas.
- **Parámetros `OUT`:** [StoredProcedureCaller.php](../src/Database/StoredProcedureCaller.php) provee `callWithOuts()` (y `callWithOut()`) con drenaje seguro de múltiples rowsets antes de consultar `@p_id_generado` y cualquier `OUT` adicional.

---

## 5. Resiliencia y Factores a Monitorear en Producción

| Factor | Contexto | Mitigación |
| :--- | :--- | :--- |
| **Límite `max_user_connections` en cPanel** | Hosting compartido limita conexiones simultáneas por usuario MySQL. | Conexión lazy a PDO, caché HTTP de 1 h en catálogos (`Cache-Control: public, max-age=3600`) y captura de errores MySQL `1203`/`1040` devolviendo `503` con `Retry-After: 3`. |
| **Concurrencia en cupones y canjes** | Evitar doble canje o stock negativo en peticiones simultáneas. | `LocalStore::withLock()` serializa emisión y confirmación con `flock()`. |
| **Agregación en memoria (`SpCrudAdapter`)** | Los 127 SPs CRUD no incluyen reportes agregados ni paginación SQL. | Óptimo para volumen inicial/medio; si escala a decenas de miles de registros, instalar `sp_reportes`, `sp_promociones_catalogo` y `sp_canjes_listar` (`SchemaInspector` los adopta sin cambios PHP). |
| **Persistencia en `storage/` (`LocalStore`)** | `login_intentos`, `actividad`, metadata de usuarios e índices de media viven en disco. | Mantener permisos de escritura en `storage/` y `UPLOADS_DIR`, y no borrar `storage/` en deploys. |
| **Latencia saliente a Google OAuth** | `GoogleAuthService` consulta `oauth2.googleapis.com/tokeninfo` (timeout 5 s). | Solo ocurre en el login inicial; durante los 30 días siguientes el JWT se valida localmente sin red externa. |
