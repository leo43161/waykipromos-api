# Autenticación y Seguridad JWT

La API Wayki Promo implementa un modelo de **Autenticación Dual** convergente en un **Bearer Token JWT (`HS256`)** emitido por [JwtService.php](../src/Services/JwtService.php):

1. **Turistas (`POST /v1/auth/google`):** acceso federado con **Google OAuth 2.0**.
2. **Personal de Comercios y Ente (`POST /v1/auth/login`):** credenciales locales (`usuario` + `password` con BCrypt/Argon2).

---

## 1. Autenticación de Turistas con Google OAuth

En [GoogleAuthService.php](../src/Services/GoogleAuthService.php) y [AuthController.php](../src/Controllers/AuthController.php):

1. Valida el `id_token` (o alias `credential`) contra `https://oauth2.googleapis.com/tokeninfo`.
2. Comprueba firma, vigencia, presencia de `sub` y que **`$claims['aud'] === GOOGLE_CLIENT_ID`**. Si el token fue emitido para otra aplicación o es inválido, rechaza con **`401 TOKEN_GOOGLE_INVALIDO`**.
3. Busca o crea el turista vía `sp_turistas_obtener_por_google_sub`, `sp_turistas_crear` (10 `IN` incluyendo `p_tyc` detectado automáticamente + `OUT p_id_generado`) / `sp_turistas_actualizar`. Si la cuenta figura con `activo = 0` (y `borrado = 0`), rechaza con `403 TURISTA_SUSPENDIDO`. Acepta opcionalmente `tyc` / `p_tyc` en el body (default timestamp actual) y devuelve `p_id_generado` y `turista.tyc_aceptado_el`.
4. Emite JWT con vigencia de **30 días** (`rol: "turista"`, `turistas_id`).

---

## 2. Autenticación del Personal del Panel

En [LoginController.php](../src/Controllers/LoginController.php) (registrado en `/v1/auth/login`, `/api/v1/auth/login` y `/auth/login`):

1. **Control anti fuerza bruta:** limita a **5 intentos fallidos por usuario** o **20 por IP** en una ventana de **15 minutos** (`429 DEMASIADOS_INTENTOS`), respaldado por `sp_login_intentos_*` o `LocalStore` (`storage/security/login_intentos.json`).
2. Verifica contraseña con `password_verify()` (comparación en tiempo constante usando hash falso cuando el usuario no existe) y `estado === 'ACTIVO'` (`403 USUARIO_BLOQUEADO`).
3. Obtiene rol real y datos del comercio (`sp_usuarios_sesion` o `SpCrudAdapter` vía `sp_usuarios_obtener` + `sp_usuario_roles_obtener_por_usuario` + `sp_comercios_obtener`), incluyendo **`comercio.motivo_estado`**.
4. **Fail-closed:** si el usuario no tiene rol activo asignado, rechaza con **`403 ROL_NO_AUTORIZADO`**.
5. Emite JWT con vigencia de **12 horas** (`usuario_id`, `rol`, `comercio_id`).

---

## 3. Middlewares de Autenticación y Roles en Vivo

### `JwtAuthMiddleware` ([JwtAuthMiddleware.php](../src/Middleware/JwtAuthMiddleware.php))
1. Extrae `Authorization: Bearer <token>`. Si falta → **`401 TOKEN_REQUERIDO`**.
2. Valida firma `HS256` con `JWT_SECRET` (mínimo 32 caracteres) y expiración `exp`. Si falla → **`401 SESION_INVALIDA`**.
3. Inyecta el payload en `$request->withAttribute('user', $user)`.

### `RoleMiddleware` ([RoleMiddleware.php](../src/Middleware/RoleMiddleware.php))
Se ejecuta en todas las rutas protegidas de [ContratoRoutes.php](../src/Routes/ContratoRoutes.php) y **revalida el estado en vivo en la base de datos** en cada request (suspensiones y bloqueos aplican al instante):
- **Turista:** consulta `sp_turistas_obtener` → `borrado = 1` devuelve `401 SESION_INVALIDA`; `activo = 0` devuelve `403 TURISTA_SUSPENDIDO`.
- **Personal:** consulta rol, `estado` y `comercio_id` actuales vía `LoginController::obtenerSesionUsuario()` (`sp_usuarios_sesion` o `SpCrudAdapter`) → si no está `ACTIVO` o perdió su rol, devuelve `401 SESION_INVALIDA`.
- **Autorización:** `superadmin` accede a todas las rutas del personal, pero **nunca** a rutas exclusivas de `turista`. Si el rol no coincide → **`403 ROL_NO_AUTORIZADO`**.

---

## 4. Matriz RBAC del Contrato v1

| Funcionalidad | Público | `turista` | `empleado` | `encargado` | `admin_ente` | `superadmin` |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| Catálogo `/promociones`, maestros y `/encuesta/opciones` | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Perfil, encuesta, cupones y baja (`/turista/*`) | ❌ | ✅ | ❌ | ❌ | ❌ | ❌ |
| Sesión, cambio de clave y resumen (`/panel/sesion`, `/password`, `/resumen`) | ❌ | ❌ | ✅ | ✅ | ✅ | ✅ |
| Validar y confirmar canjes (`/panel/canjes/validar`, `POST /panel/canjes`) | ❌ | ❌ | ✅ | ✅ | ❌ | ✅ |
| Historial y CSV de canjes (`GET /panel/canjes`, `/panel/exportar/canjes`) | ❌ | ❌ | ✅ *(propios)* | ✅ *(comercio)* | ✅ *(todos)* | ✅ |
| Promociones, imágenes, logo y editar comercio propio | ❌ | ❌ | ❌ | ✅ *(comercio; sin publicar)* | ✅ *(todos; publica)* | ✅ |
| Equipo de usuarios (`/panel/usuarios*`) | ❌ | ❌ | ❌ | ✅ *(empleados)* | ✅ *(encargados/emp.)* | ✅ *(todos)* |
| Alta/listado/estado de comercios, visitantes y reportes | ❌ | ❌ | ❌ | ❌ | ✅ | ✅ |
| Actividad (`/panel/actividad`) | ❌ | ❌ | ❌ | ✅ *(comercio)* | ✅ *(todos)* | ✅ |
