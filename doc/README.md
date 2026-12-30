# Documentación Técnica: API WaykiPromos

Backend REST for Frontend (BFF) desarrollado para la plataforma de beneficios turísticos **Wayki Promo** del **Ente Autárquico Tucumán Turismo**.  
Implementado en **PHP 8.4+ / 8.5 Puro**, bajo principios de **Clean Architecture**, cero dependencias pesadas de frameworks en producción y operación **100% mediante Stored Procedures (`CALL sp_*`)** compatible con permisos `GRANT EXECUTE`-only en `huakipromo`.

---

## Índice de Contenidos

| Documento | Descripción |
| :--- | :--- |
| 📄 [OpenAPI 3.0.3 (`openapi.yaml`)](openapi.yaml) | Especificación OpenAPI 3.0.3 completa, servida también en `GET /openapi.yaml` y Swagger UI en `GET /docs`. |
| 📋 [Endpoints y Trazabilidad](ENDPOINTS_Y_TRAZABILIDAD.md) | Especificación actualizada de los **46 endpoints canónicos (Contrato v1)**, parámetros, DTOs, roles RBAC y códigos de error. |
| 🗄️ [Matriz SPs huakipromo](MATRIZ_SP_EXISTENTES_HUAKIPROMO.md) | Mapeo de los 127 procedimientos almacenados CRUD instalados en `huakipromo` (`GRANT EXECUTE`-only) + `LocalStore`. |
| 🏗️ [Arquitectura y Resiliencia](ARQUITECTURA.md) | Diseño, ciclo de vida de la petición, DI/Router, envelope y factores a monitorear en producción. |
| 🔐 [Autenticación y Seguridad JWT](AUTENTICACION_Y_JWT.md) | Validación Google OAuth (`aud === GOOGLE_CLIENT_ID`), login del personal, JWT HS256 y matriz RBAC en vivo. |
| 🧪 [Guía de Pruebas Manuales (cURL)](GUIA_PRUEBAS_MANUALES_CURL.md) | Comandos cURL para validar todos los flujos contra local o producción. |
| 🛠️ [Guía para Desarrolladores](GUIA_DESARROLLO.md) | Configuración local, cómo agregar endpoints y ejecución de PHPUnit. |

---

## Resumen del Stack Tecnológico

* **Lenguaje:** PHP 8.4+ / PHP 8.5 (`declare(strict_types=1)`, `0` deprecaciones en PHP 8.5).
* **Contrato de API:** 46 endpoints canónicos bajo `/v1` y `/api/v1` (rutas legacy retiradas).
* **Middlewares:** `CorsMiddleware` (con `CORS_ALLOWED_ORIGINS`), `FileLoggerMiddleware` (registra códigos `4xx` reales), `ErrorHandlerMiddleware`, `RateLimiterMiddleware`, `JwtAuthMiddleware` y `RoleMiddleware` (en vivo, fail-closed).
* **Persistencia:** `huakipromo` (MariaDB 10.11, **127 SPs** instalados bajo `GRANT EXECUTE`) vía `SpCrudAdapter` + `LocalStore` (`storage/`).
* **Testing:** PHPUnit 13.4 con contrato automático contra las 127 cabeceras de `huakipromo` y pruebas de flujo integral en verde.
