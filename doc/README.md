# Documentación Técnica: API WaykiPromos

Backend REST for Frontend (BFF) desarrollado para la plataforma de beneficios turísticos **Wayki Promo** del **Ente Autárquico Tucumán Turismo**.  
Implementado en **PHP 8.4+ / 8.5 Puro**, bajo principios de **Clean Architecture**, cero dependencias pesadas de frameworks en producción y operación **100% mediante Stored Procedures (`CALL sp_*`)** compatible con permisos `GRANT EXECUTE`-only en `huakipromo`.

---

## Índice de Contenidos

| Documento | Descripción |
| :--- | :--- |
| 📄 [OpenAPI 3.0.3 (`openapi.yaml`)](openapi.yaml) | Especificación OpenAPI 3.0.3 completa, servida también en `GET /openapi.yaml` y Swagger UI en `GET /docs`. |
| 📋 [Endpoints y Trazabilidad](ENDPOINTS_Y_TRAZABILIDAD.md) | Especificación actualizada de los **46 endpoints canónicos (Contrato v1)**, parámetros, DTOs, roles RBAC y códigos de error. |
| 🚦 [Estado Operativo Sin SQL](PENDIENTES_SIN_SQL.md) | Diagnóstico real en vivo de `huakipromo` (`GRANT EXECUTE`, 127 SPs instalados), operación vía `SpCrudAdapter` + `LocalStore` y pendientes de datos/cPanel. |
| 🗄️ [Matriz SPs huakipromo](MATRIZ_SP_EXISTENTES_HUAKIPROMO.md) | Mapeo de los procedimientos almacenados CRUD de la base contra el contrato v1. |
| 🏗️ [Arquitectura y Estructura](ARQUITECTURA.md) | Principios de diseño, ciclo de vida de la petición, Container DI, Router modular y StoredProcedureCaller. |
| 🔐 [Autenticación y Seguridad JWT](AUTENTICACION_Y_JWT.md) | Validación Google OAuth (`aud === GOOGLE_CLIENT_ID`), login del personal, JWT HS256 y `RoleMiddleware` en vivo. |
| ⚡ [Auditoría y Resiliencia](AUDITORIA_Y_RESILIENCIA.md) | Concurrencia, rate-limiting y optimizaciones anti-colapso. |
| 🧪 [Guía de Pruebas Manuales (cURL)](GUIA_PRUEBAS_MANUALES_CURL.md) | Comandos cURL para validar flujos contra el entorno desplegado. |
| 🛠️ [Guía para Desarrolladores](GUIA_DESARROLLO.md) | Cómo crear controladores, registrar rutas y correr PHPUnit. |

---

## Resumen del Stack Tecnológico

* **Lenguaje:** PHP 8.4+ / PHP 8.5 (`declare(strict_types=1)`, `0` deprecaciones en PHP 8.5).
* **Contrato de API:** 46 endpoints canónicos bajo `/v1` y `/api/v1` (rutas legacy sin rol retiradas).
* **Middlewares:** `CorsMiddleware` (con `CORS_ALLOWED_ORIGINS`), `FileLoggerMiddleware` (registra códigos `4xx` reales), `ErrorHandlerMiddleware`, `RateLimiterMiddleware`, `JwtAuthMiddleware` y `RoleMiddleware`.
* **Persistencia:** `huakipromo` (MariaDB 10.11, **127 SPs** instalados bajo `GRANT EXECUTE`) vía `SpCrudAdapter` + `LocalStore` (`storage/`).
* **Testing:** PHPUnit 13.4 con **`52` pruebas y `666` aserciones en verde** (incluyendo contrato automático contra las 127 cabeceras de `huakipromo`), más smoke test en vivo `27/27 OK` en modo solo lectura contra `huakipromo`.
