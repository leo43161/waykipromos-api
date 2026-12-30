# Catálogo de Endpoints y Matriz de Trazabilidad · API WaykiPromos v1

Especificación oficial y actualizada de los **46 endpoints canónicos** de la API WaykiPromos v1, sus contratos reales de entrada/salida, roles RBAC, controladores en `src/Controllers/` y resolución de datos sobre `huakipromo` (`GRANT EXECUTE` sobre los 127 SPs instalados + `LocalStore`).

---

## 0. Convenciones Globales y Entorno

- **URL Base de Producción:** `https://tucumanturismo.gob.ar/waykipromo/api/v1` (también acepta `/api/v1`)
- **URL Base de Desarrollo Local:** `http://127.0.0.1:3001/v1` (o `/api/v1`)
- **Zona Horaria:** `America/Argentina/Tucuman` (UTC-3). Todas las fechas se devuelven en ISO-8601 (`2026-12-09T10:30:00-03:00`).
- **Encabezados HTTP:**
  - `Authorization: Bearer <token>`: obligatorio en todos los endpoints privados.
  - `Content-Type: application/json`: en peticiones con body JSON (`POST`, `PUT`, `PATCH`).
  - `Content-Type: multipart/form-data`: en subida de fotos (`imagen`) y logos (`imagen`).
- **Envelope estándar:**
  - **Éxito (2xx):** `{ "ok": true, "data": ..., "meta": { "pagina": 1, "limite": 20, "total": 0 } }` (`meta` en listados paginados).
  - **Error (4xx / 5xx):** `{ "ok": false, "error": { "codigo": "...", "mensaje": "...", "detalles": null } }`
- **Códigos de Error Canónicos:**
  - `TOKEN_REQUERIDO` (401): falta cabecera `Authorization: Bearer ...`.
  - `SESION_INVALIDA` (401): token inválido, vencido o usuario inactivo/eliminado.
  - `TOKEN_GOOGLE_INVALIDO` (401): token de Google inválido, vencido o emitido para otro `aud` distinto de `GOOGLE_CLIENT_ID`.
  - `CREDENCIALES_INVALIDAS` (401): usuario o contraseña incorrectos.
  - `ROL_NO_AUTORIZADO` (403): rol sin permisos o usuario sin rol asignado.
  - `USUARIO_BLOQUEADO` (403) / `TURISTA_SUSPENDIDO` (403): cuenta bloqueada/suspendida.
  - `SIN_COMERCIO` (403) / `SIN_ACCESO_AL_COMERCIO` (403) / `CUPON_OTRO_COMERCIO` (403).
  - `NO_ENCONTRADO` (404) / `PROMOCION_INEXISTENTE` (404) / `CUPON_INEXISTENTE` (404) / `TURISTA_INEXISTENTE` (404) / `RECURSO_INEXISTENTE` (404).
  - `VALIDACION` (400) / `ENCUESTA_INCOMPLETA` (400).
  - `ENCUESTA_PENDIENTE` (409) / `PROMOCION_NO_DISPONIBLE` (409) / `STOCK_AGOTADO` (409) / `CUPON_YA_CANJEADO` (409) / `CUPON_VENCIDO` (409) / `CUPON_ANULADO` (409) / `COMERCIO_SUSPENDIDO` (409) / `FUERA_DE_DIA` (409) / `FUERA_DE_HORARIO` (409) / `TRANSICION_INVALIDA` (409) / `NO_SE_PUEDE_PUBLICAR` (409) / `PROMOCION_CERRADA` (409) / `PROMOCION_EN_REVISION` (409) / `USUARIO_REPETIDO` (409).
  - `ARCHIVO_MUY_GRANDE` (413) / `FORMATO_NO_SOPORTADO` (415).
  - `DEMASIADOS_INTENTOS` (429): 5 intentos fallidos de login por usuario (o 20 por IP) en 15 minutos.

---

## 1. Matriz de Roles (RBAC)

| Rol | Ámbito | Acceso |
| :--- | :--- | :--- |
| **Público** | Sin token | Maestros, catálogo público, opciones de encuesta, login y `/salud`. |
| **`turista`** | App del turista | Perfil, eliminación de cuenta, encuesta y cuponera personal. |
| **`empleado`** | Mostrador | Sesión, cambio de clave propia, resumen propio, validar/canjear cupones, listar/exportar sus canjes. |
| **`encargado`** | Comercio propio | Todo lo del empleado + promociones, imágenes/logo, edición de datos de contacto del comercio, equipo de empleados y actividad propia. |
| **`admin_ente`** | Ente de Turismo | Control provincial completo: comercios, promociones, usuarios (`encargado`/`empleado`), visitantes, reportes, actividad y exportaciones CSV. |
| **`superadmin`** | Acceso total | Todas las rutas del personal (nunca entra a rutas exclusivas de `turista`) + administración de cualquier rol. |

---

## 2. Catálogo Público y Maestros (8 Endpoints)

| Método | Endpoint | Controlador | Parámetros y Respuesta |
| :---: | :--- | :--- | :--- |
| `GET` | `/salud` *(alias `/health`, `/status`)* | `HealthController@check` | Ping a `huakipromo`. Devuelve estado del servicio, PHP, hora Tucumán y estado de BD. |
| `GET` | `/categorias` | `MaestrosController@categorias` | Lista `[{ id, nombre }]`. Cache `3600s`. |
| `GET` | `/modalidades` | `MaestrosController@modalidades` | Lista `[{ id, nombre, tipo, valor }]`. Cache `3600s`. |
| `GET` | `/circuitos` | `MaestrosController@circuitos` | Lista `[{ id, nombre }]`. Cache `3600s`. |
| `GET` | `/localidades` | `MaestrosController@localidades` | Query: `provincia_id` (default `1`), `circuito_id`. Devuelve `[{ id, nombre, circuito_id }]`. |
| `GET` | `/encuesta/opciones` | `TuristaEncuestaController@opciones` | Objeto con 7 arrays `{ id, nombre }`: `rangos_edad`, `duraciones`, `motivos`, `companias`, `medios`, `provincias`, `paises`. |
| `GET` | `/promociones` | `CatalogoController@listar` | Query: `categoria_id`, `localidad_id`, `circuito_id`, `comercio_id`, `modalidad_id`, `q`, `pagina`, `limite`. Devuelve promociones públicas con stock > 0 y `meta`. |
| `GET` | `/promociones/:id` | `CatalogoController@ficha` | Ficha completa (`PromocionFicha`) con `descripcion`, `condiciones`, `comercio` (`direccion`, `telefono`, `logo_url`), `circuito`, `imagen_url`. |

---

## 3. Autenticación (2 Endpoints)

| Método | Endpoint | Controlador | Contrato de entrada / salida |
| :---: | :--- | :--- | :--- |
| `POST` | `/auth/google` | `AuthController@googleLogin` | Body: `{ id_token, tyc? }` (acepta alias `credential`, `p_tyc`, `tyc_aceptado_el`). Valida `aud === GOOGLE_CLIENT_ID` (`401 TOKEN_GOOGLE_INVALIDO`). Invoca `sp_turistas_crear` (10 `IN` con `p_tyc` + `OUT p_id_generado`). Devuelve `{ token, p_id_generado, turista: { ..., tyc_aceptado_el } }`. |
| `POST` | `/auth/login` | `LoginController@ingresar` | Body: `{ usuario, password }` (acepta alias `nombreu`/`email`). Rate-limit 5 fallos/15 min (`429 DEMASIADOS_INTENTOS`). Devuelve `{ token, expira_el, usuario }` con `usuario.comercio.motivo_estado`. |

---

## 4. App del Turista (7 Endpoints · rol `turista`)

| Método | Endpoint | Controlador | Contrato |
| :---: | :--- | :--- | :--- |
| `GET` | `/turista/perfil` | `TuristaController@perfil` | `{ id, nombre, apellido, nombre_completo, email, foto_url, creado_el, tyc_aceptado_el, encuesta_respondida, cupones: { para_usar, usados, vencidos } }`. |
| `DELETE` | `/turista/cuenta` | `TuristaController@borrarCuenta` | Elimina la cuenta del turista autenticado invocando únicamente `sp_turistas_eliminar(p_turistas_id)`. |
| `GET` | `/turista/encuesta` | `TuristaEncuestaController@ver` | Devuelve `null` si no respondió, o `{ id, respondida_el, rango_edad, duracion, motivo, compania, medio, provincia, pais }` (con `null` en `provincia` o `pais` según corresponda). |
| `POST` | `/turista/encuesta` | `TuristaEncuestaController@guardar` | Body: `{ rango_edad_id, duracion_id, motivo_id, compania_id, medio_id, provincia_id?, pais_id? }` (también acepta alias `p_*` del SP; exactamente uno entre `provincia_id` y `pais_id`). Devuelve el mismo objeto con `id` y `p_id_generado`. |
| `GET` | `/turista/cupones` | `TuristaCuponesController@listar` | Listado de cupones del turista con `id` y `codigo` (`VENCIDO` calculado dinámicamente al leer). |
| `POST` | `/turista/cupones` | `TuristaCuponesController@emitir` | Body: `{ promocion_id }` (alias `p_promocion_id`). Exige encuesta previa (`409 ENCUESTA_PENDIENTE`). Devuelve `201` si emite nuevo cupón o `200` si ya lo tenía (idempotente), incluyendo `id` y `p_id_generado`. |
| `GET` | `/turista/cupones/:codigo` | `TuristaCuponesController@ver` | Detalle de un cupón del turista autenticado. |

---

## 5. Panel: Sesión y Resumen (3 Endpoints · personal)

| Método | Endpoint | Rol Mínimo | Controlador | Contrato |
| :---: | :--- | :---: | :--- | :--- |
| `GET` | `/panel/sesion` | `empleado` | `LoginController@sesion` | `{ id, usuario, nombre, email, rol, comercio: { id, nombre, estado, motivo_estado } \| null, ultimo_acceso }`. |
| `PUT` | `/panel/password` | `empleado` | `LoginController@cambiarPassword` | Body: `{ actual, nueva }` (`nueva` mínimo 10 caracteres). Error actual incorrecta: `400 PASSWORD_ACTUAL_INCORRECTA`. |
| `GET` | `/panel/resumen` | `empleado` | `ReportesController@resumen` | Empleado: `{ rol, canjes_hoy, ultimos_canjes }`. Encargado/Ente: `{ rol, periodo, totales, serie, promociones_top, categorias, actividad }`. |

---

## 6. Panel: Canje en Mostrador (3 Endpoints)

| Método | Endpoint | Rol Mínimo | Controlador | Contrato |
| :---: | :--- | :---: | :--- | :--- |
| `POST` | `/panel/canjes/validar` | `empleado` | `CanjesController@validar` | Body: `{ codigo }` (o `qr_hash`). Solo valida sin canjear. Devuelve `{ cupon, promocion: { ..., imagen_url }, turista }` o error `403/404/409` con detalle. |
| `POST` | `/panel/canjes` | `empleado` | `CanjesController@confirmar` | Body: `{ codigo, observaciones? }`. Canje atómico (lock + `sp_canjes_crear` + `sp_cupones_actualizar`). Devuelve `201` con `{ canje_id, canjeado_el, cupon, promocion: { ..., imagen_url }, turista }`. |
| `GET` | `/panel/canjes` | `empleado` | `CanjesController@listar` | Query: `comercio_id`, `usuario_id`, `promocion_id`, `desde`, `hasta`, `pagina`, `limite`. El empleado ve solo sus propios canjes. |

---

## 7. Panel: Promociones e Imágenes (7 Endpoints · `encargado` / `admin_ente`)

| Método | Endpoint | Controlador | Contrato |
| :---: | :--- | :--- | :--- |
| `GET` | `/panel/promociones` | `PromocionesPanelController@listar` | Query: `comercio_id`, `estado`, `categoria_id`, `q`, `pagina`, `limite`. Sin `estado` omite `BAJA`. |
| `GET` | `/panel/promociones/:id` | `PromocionesPanelController@ver` | Ficha completa con `emitidos`, `canjeados`, `modalidad`, `creado_por`. |
| `POST` | `/panel/promociones` | `PromocionesPanelController@crear` | Body: `{ comercio_id?, titulo, descripcion?, condiciones?, modalidad_id, modalidad_personalizada?, fecha_desde, fecha_hasta, dias_validos?, horario?: { desde, hasta }, cupos_totales, categoria_id?, destacada?, estado? }`. El `encargado` solo puede crear en `BORRADOR` (default) o `PENDIENTE`; intentar `PUBLICADA` devuelve `403 ROL_NO_AUTORIZADO`. |
| `PUT` | `/panel/promociones/:id` | `PromocionesPanelController@editar` | Edita oferta (rechaza si `FINALIZADA`/`BAJA` con `409 PROMOCION_CERRADA` o si `cupos_totales < emitidos`). Si un `encargado` edita una promo `PUBLICADA`, pasa automáticamente a `PENDIENTE` para nueva aprobación del Ente; si está `PENDIENTE`, responde `409 PROMOCION_EN_REVISION` (primero la vuelve a `BORRADOR`). |
| `PATCH` | `/panel/promociones/:id/estado` | `PromocionesPanelController@cambiarEstado` | Body: `{ estado, motivo? }`. Estados válidos: `BORRADOR`, `PENDIENTE`, `PUBLICADA`, `PAUSADA`, `FINALIZADA`, `BAJA`. Transiciones: `BORRADOR` → `PENDIENTE`/`PUBLICADA`/`BAJA`, `PENDIENTE` → `PUBLICADA`/`BORRADOR`/`BAJA`, `PAUSADA` → `PENDIENTE`/`PUBLICADA`/`FINALIZADA`/`BAJA`. **Solo el Ente (`admin_ente`/`superadmin`) puede pasar a `PUBLICADA`** (`403 ROL_NO_AUTORIZADO` para `encargado`). |
| `POST` | `/panel/promociones/:id/imagen` | `ImagenesController@subirPromocion` | Multipart campo `imagen` (JPG/PNG/WebP, máx. 2 MB, redimensionada a WebP ≤ 1200 px). Devuelve `{ imagen_url }`. |
| `DELETE` | `/panel/promociones/:id/imagen` | `ImagenesController@borrarPromocion` | Elimina imagen y devuelve `{ imagen_url: null }`. |

---

## 8. Panel: Comercios y Logos (7 Endpoints)

| Método | Endpoint | Rol Mínimo | Controlador | Contrato |
| :---: | :--- | :---: | :--- | :--- |
| `GET` | `/panel/comercios` | `admin_ente` | `ComerciosController@listar` | Query: `q` (busca por nombre, dirección, localidad, email o `cuit`), `estado`, `categoria_id`, `localidad_id`, `pagina`, `limite`. Incluye `cuit`, `numeros` y `motivo_estado`. |
| `GET` | `/panel/comercios/:id` | `encargado` | `ComerciosController@ver` | El encargado solo accede a su propio comercio (`404` en otros). Incluye `cuit`. |
| `POST` | `/panel/comercios` | `admin_ente` | `ComerciosController@crear` | Body: `{ nombre, cuit, categoria_id, direccion, localidad_id, email_contacto?, telefono_contacto? }` (`cuit` obligatorio: 11 dígitos, se normalizan guiones/espacios). Se da de alta como `AUTORIZADO`. |
| `PUT` | `/panel/comercios/:id` | `encargado` | `ComerciosController@editar` | El encargado solo puede editar `direccion`, `email_contacto` y `telefono_contacto`; el Ente edita todos los campos (nota: persistir cambio de `cuit` vía SP requiere `p_cuit` en `sp_comercios_actualizar`). |
| `PATCH` | `/panel/comercios/:id/estado` | `admin_ente` | `ComerciosController@cambiarEstado` | Body: `{ estado: "AUTORIZADO" \| "SUSPENDIDO", motivo? }` (`motivo` obligatorio ≥ 5 chars al suspender). |
| `POST` | `/panel/comercios/:id/logo` | `encargado` | `ImagenesController@subirLogo` | Multipart campo `imagen`. Devuelve `{ logo_url }`. |
| `DELETE` | `/panel/comercios/:id/logo` | `encargado` | `ImagenesController@borrarLogo` | Elimina logo y devuelve `{ logo_url: null }`. |

---

## 9. Panel: Usuarios / Equipo (5 Endpoints · `encargado` / `admin_ente`)

| Método | Endpoint | Controlador | Contrato |
| :---: | :--- | :--- | :--- |
| `GET` | `/panel/usuarios` | `UsuariosPanelController@listar` | Query: `comercio_id`, `rol`, `estado`, `q`, `pagina`, `limite`. |
| `POST` | `/panel/usuarios` | `UsuariosPanelController@crear` | Body: `{ usuario, nombre, email?, telefono?, rol, comercio_id?, password? }`. Si omite `password`, genera `password_temporal` (12 chars, devuelta una sola vez). |
| `PUT` | `/panel/usuarios/:id` | `UsuariosPanelController@editar` | Body: `{ nombre?, email?, telefono?, rol? }`. |
| `PATCH` | `/panel/usuarios/:id/estado` | `UsuariosPanelController@cambiarEstado` | Body: `{ estado: "ACTIVO" \| "BLOQUEADO" \| "BAJA" }`. |
| `POST` | `/panel/usuarios/:id/password` | `UsuariosPanelController@nuevaPassword` | Genera y devuelve `{ password_temporal }`. |

---

## 10. Panel: Observatorio, Auditoría y Exportación (5 Endpoints)

| Método | Endpoint | Rol Mínimo | Controlador | Contrato |
| :---: | :--- | :---: | :--- | :--- |
| `GET` | `/panel/visitantes` | `admin_ente` | `VisitantesController@listar` | Query: `q`, `provincia_id`, `pais_id`, `rango_edad_id`, `desde`, `hasta`, `pagina`, `limite`. |
| `GET` | `/panel/visitantes/:id` | `admin_ente` | `VisitantesController@ver` | Ficha demográfica y conteos de cupones del visitante. |
| `GET` | `/panel/reportes` | `admin_ente` | `ReportesController@reportes` | Query: `desde`, `hasta`, `comercio_id`, `categoria_id`, `localidad_id`. Devuelve `{ periodo, totales, serie, grupos }`. |
| `GET` | `/panel/actividad` | `encargado` | `ReportesController@actividad` | Query: `comercio_id`, `usuario_id`, `accion`, `desde`, `hasta`, `pagina`, `limite`. |
| `GET` | `/panel/exportar/:recurso` | `empleado` | `ReportesController@exportar` | Descarga CSV UTF-8 (`;`). Recursos: `canjes` (todos), `promociones`/`actividad` (`encargado`+), `visitantes`/`comercios`/`reportes` (`admin_ente`+). |

---

## 11. Formato de Códigos de Cupón

- Exactamente **7 caracteres alfanuméricos en mayúsculas**, comenzando por `W`.
- Alfabeto sin caracteres ambiguos: `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (excluye `0`, `O`, `1`, `I`).
- Normalización automática en [Codigo.php](../src/Support/Codigo.php): `w9bd-sxb` → `W9BDSXB`.

---

## 12. Parámetros `OUT` y Alias `p_*` en Endpoints de Creación

- Los **7 endpoints `POST`** que invocan SPs `*_crear` (`/auth/google`, `/panel/comercios`, `/panel/promociones`, `/panel/usuarios`, `/panel/canjes`, `/turista/cupones`, `/turista/encuesta`) incluyen en `data` el campo aditivo **`p_id_generado`** (valor del parámetro `OUT` del SP) junto a los identificadores del contrato (`id`, `canje_id`, `turista.id`).
- Todos esos endpoints aceptan de forma aditiva los nombres de parámetros del SP con prefijo `p_*` (ej. `p_titulo`, `p_stock_total`, `p_cuit`, `p_tyc`, `p_promocion_id`, `p_observaciones`) además de los nombres canónicos del contrato v1. Los IDs de sesión (`turistas_id`, `usuario_id`, `creado_por`, `comercio_id`) se resuelven siempre desde el JWT.

---

## 13. Pruebas Automatizadas

- [ContratoApiTest.php](../tests/Feature/ContratoApiTest.php)
- [SinStoredProceduresContratoTest.php](../tests/Feature/SinStoredProceduresContratoTest.php)
- [SpCrudAdapterTest.php](../tests/Unit/SpCrudAdapterTest.php)
- [SpSignaturesContractTest.php](../tests/Unit/SpSignaturesContractTest.php) (valida estáticamente todas las llamadas contra los 127 SPs reales de `huakipromo`)
- [OutParametersResponseTest.php](../tests/Unit/OutParametersResponseTest.php) (`callWithOuts`, `p_id_generado` y alias `p_*`)
- [TuristaControllerTest.php](../tests/Unit/TuristaControllerTest.php) (`DELETE /v1/turista/cuenta` vía `sp_turistas_eliminar`)
- Ejecución: `./vendor/bin/phpunit` (suite completa en verde).
