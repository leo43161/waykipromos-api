# Checklist de Pruebas de Integración Frontend ↔ API WaykiPromos

Guía de verificación y homologación técnica actualizada al **Contrato v1** (`2fec324`) para validar la integración entre **App del Turista**, **Panel del Personal** y `waykipromos-api`.

---

## 📌 Datos de Conexión y Entorno

* **URL Base Local:** `http://127.0.0.1:3001/v1` (o `/api/v1`)
* **URL Base Producción:** `https://tucumanturismo.gob.ar/waykipromo/api/v1`
* **Formato de Respuesta (Envelope):**
  * Éxito (`2xx`): `{ "ok": true, "data": ..., "meta": { "pagina": 1, "limite": 20, "total": 0 } }`
  * Error (`4xx`/`5xx`): `{ "ok": false, "error": { "codigo": "...", "mensaje": "...", "detalles": ... } }`

---

## 📱 BLOQUE 1: App del Turista (Pública y Móvil)

### 1.1 Navegación y Catálogo Público (Sin autenticación)
- [ ] **TC-TUR-01: Listar Catálogos Maestros**
  - **Endpoints:** `GET /categorias`, `GET /modalidades`, `GET /circuitos`, `GET /localidades`
  - **Condición:** Sin cabecera `Authorization`.
  - **Esperado:** HTTP `200`, array con `{ id, nombre }` (en `/modalidades` también `tipo`, `valor`; en `/localidades` también `circuito_id`).
- [ ] **TC-TUR-02: Explorar Catálogo de Promociones**
  - **Endpoint:** `GET /promociones?pagina=1&limite=10`
  - **Filtros opcionales:** `categoria_id`, `localidad_id`, `circuito_id`, `comercio_id`, `modalidad_id`, `q`.
  - **Esperado:** HTTP `200`, `{ ok: true, data: [...], meta: { pagina, limite, total } }`. Cada ítem incluye `descuento_visual`, `comercio`, `cupos_disponibles`, `imagen_url`, `destacada`.
- [ ] **TC-TUR-03: Ficha Detalle de Promoción**
  - **Endpoint:** `GET /promociones/{id}`
  - **Esperado:** HTTP `200`, objeto `PromocionFicha` con `descripcion`, `condiciones`, `comercio` (`direccion`, `telefono`, `logo_url`), `circuito` e `imagen_url`.

### 1.2 Autenticación y Perfil
- [ ] **TC-TUR-04: Login con Google OAuth**
  - **Endpoint:** `POST /auth/google`
  - **Body:** `{ "id_token": "<GOOGLE_ID_TOKEN>" }` (también acepta alias `{ "credential": "..." }`).
  - **Esperado:** HTTP `200`, `{ ok: true, data: { token, turista: { id, email, nombre, apellido, foto_url, rol: "turista" } } }`.
  - **Seguridad:** Token de otra app (`aud` distinto a `GOOGLE_CLIENT_ID`) o inválido responde HTTP `401 TOKEN_GOOGLE_INVALIDO`.
- [ ] **TC-TUR-05: Ver Mi Perfil**
  - **Endpoint:** `GET /turista/perfil`
  - **Cabecera:** `Authorization: Bearer <TOKEN_TURISTA>`
  - **Esperado:** HTTP `200` con `encuesta_respondida` y `cupones: { para_usar, usados, vencidos }`.
- [ ] **TC-TUR-06: Solicitar Baja de Cuenta**
  - **Endpoint:** `DELETE /turista/cuenta`
  - **Esperado:** HTTP `200`, `{ ok: true, data: { mensaje: "Borramos tu cuenta y tus datos personales." } }`.
  - **Verificación posterior:** Reutilizar el token anterior devuelve HTTP `401 SESION_INVALIDA` y restituye cupos de cupones `EMITIDO`.

### 1.3 Observatorio Turístico (Encuestas)
- [ ] **TC-TUR-07: Obtener Opciones de la Encuesta**
  - **Endpoint:** `GET /encuesta/opciones` (público).
  - **Esperado:** HTTP `200` con las 7 listas: `rangos_edad`, `duraciones`, `motivos`, `companias`, `medios`, `provincias`, `paises`.
- [ ] **TC-TUR-08: Completar / Actualizar Encuesta**
  - **Endpoint:** `POST /turista/encuesta`
  - **Body:** `{ "rango_edad_id": 2, "duracion_id": 2, "motivo_id": 1, "compania_id": 2, "medio_id": 1, "provincia_id": 10 }` (o `"pais_id"` en lugar de `"provincia_id"`, exactamente uno).
  - **Esperado:** HTTP `200` con `provincia: { id, nombre }` y `pais: null` (o viceversa; **sin** clave `procedencia`).
- [ ] **TC-TUR-09: Consultar Mis Respuestas**
  - **Endpoint:** `GET /turista/encuesta`
  - **Esperado:** HTTP `200`, `data: null` si no respondió, o el objeto con `provincia` y `pais`.

### 1.4 Cuponera y Emisión
- [ ] **TC-TUR-10: Emitir / Guardar Cupón**
  - **Endpoint:** `POST /turista/cupones`
  - **Body:** `{ "promocion_id": 1 }`
  - **Esperado:**
    - Sin encuesta previa: HTTP `409 ENCUESTA_PENDIENTE`.
    - Primera emisión: HTTP `201` con `{ codigo: "W...", estado: "EMITIDO", promocion: { ... } }`.
    - Segunda emisión de la misma promoción (idempotente): HTTP `200` devolviendo el mismo código ya emitido.
- [ ] **TC-TUR-11: Listar Mis Cupones Guardados**
  - **Endpoint:** `GET /turista/cupones`
  - **Esperado:** HTTP `200` con lista ordenada de cupones activos, canjeados y vencidos.
- [ ] **TC-TUR-12: Ver Cupón / Generar QR**
  - **Endpoint:** `GET /turista/cupones/{codigo}`
  - **Esperado:** HTTP `200` con el cupón (`codigo` de 7 caracteres sin guiones ni espacios).

---

## 🏢 BLOQUE 2: Panel del Personal (Comercios y Ente)

### 2.1 Sesión y Seguridad
- [ ] **TC-PAN-01: Ingreso al Panel con Contraseña**
  - **Endpoint:** `POST /auth/login`
  - **Body:** `{ "usuario": "admin", "password": "..." }` (también acepta alias `nombreu`/`email`).
  - **Esperado:** HTTP `200` con `{ token, expira_el, usuario: { id, usuario, nombre, email, rol, comercio: { id, nombre, estado, motivo_estado } | null, ultimo_acceso } }`.
  - **Fuerza bruta:** Al 6.º intento tras 5 fallos en 15 min responde HTTP `429 DEMASIADOS_INTENTOS`.
- [ ] **TC-PAN-02: Validar Sesión Activa**
  - **Endpoint:** `GET /panel/sesion`
  - **Esperado:** HTTP `200` con datos del usuario y `comercio.motivo_estado` (con el motivo si el comercio fue suspendido, `null` si está autorizado).
- [ ] **TC-PAN-03: Cambiar Contraseña Propia**
  - **Endpoint:** `PUT /panel/password`
  - **Body:** `{ "actual": "...", "nueva": "..." }` (`nueva` ≥ 10 caracteres).
  - **Esperado:** HTTP `200` `{ ok: true, data: { mensaje: "Cambiaste tu contraseña." } }`. Actual incorrecta: HTTP `400 PASSWORD_ACTUAL_INCORRECTA`.

### 2.2 Mostrador / Canje de Cupones (Rol: `empleado` / `encargado`)
- [ ] **TC-CAN-01: Pre-validación de Cupón (Lectura QR)**
  - **Endpoint:** `POST /panel/canjes/validar`
  - **Body:** `{ "codigo": "W9BDSXB" }` (acepta minúsculas, espacios o guiones).
  - **Esperado (Cupón Válido):** HTTP `200` con `{ cupon, promocion: { id, titulo, descuento_visual, condiciones, dias_validos, horario, imagen_url }, turista }`.
- [ ] **TC-CAN-02: Pre-validación de Errores Típicos**
  - **Cupón Inexistente:** HTTP `404 CUPON_INEXISTENTE`.
  - **Cupón de Otro Comercio:** HTTP `403 CUPON_OTRO_COMERCIO`.
  - **Cupón Ya Canjeado:** HTTP `409 CUPON_YA_CANJEADO`.
  - **Cupón Vencido / Anulado / Comercio Suspendido / Fuera de Día / Fuera de Horario:** HTTP `409` (`CUPON_VENCIDO`, `CUPON_ANULADO`, `COMERCIO_SUSPENDIDO`, `FUERA_DE_DIA`, `FUERA_DE_HORARIO`).
- [ ] **TC-CAN-03: Confirmación Atómica del Canje**
  - **Endpoint:** `POST /panel/canjes`
  - **Body:** `{ "codigo": "W9BDSXB", "observaciones": "Mesa 4" }`
  - **Esperado:** HTTP `201` con `{ canje_id, canjeado_el, cupon, promocion: { ..., imagen_url }, turista }`.
  - **Anti-fraude:** Reenviar la misma petición devuelve HTTP `409 CUPON_YA_CANJEADO`.
- [ ] **TC-CAN-04: Historial de Canjes en Mostrador**
  - **Endpoint:** `GET /panel/canjes?pagina=1&limite=20`
  - **Esperado:** HTTP `200` paginado (el empleado ve solo sus canjes; encargado ve todo su comercio).

### 2.3 Gestión Comercial (Rol: `encargado` / `admin_ente`)
- [ ] **TC-GES-01: Resumen de Indicadores (Dashboard)** — `GET /panel/resumen`
- [ ] **TC-GES-02: Crear Promoción** — `POST /panel/promociones` → HTTP `201` (como `encargado`: `BORRADOR` o `PENDIENTE`; intentar `PUBLICADA` devuelve `403 ROL_NO_AUTORIZADO`).
- [ ] **TC-GES-03: Editar Promoción** — `PUT /panel/promociones/{id}` → HTTP `200` (si el `encargado` edita una `PUBLICADA`, vuelve automáticamente a `PENDIENTE`).
- [ ] **TC-GES-04: Cambiar Estado y Aprobación** — `PATCH /panel/promociones/{id}/estado`: `encargado` cierra borrador con `BORRADOR` → `PENDIENTE` (no puede publicar: `403 ROL_NO_AUTORIZADO`); el Ente aprueba `PENDIENTE` → `PUBLICADA` o devuelve a `BORRADOR` con `motivo`.
- [ ] **TC-GES-05: Foto de Promoción** — `POST /panel/promociones/{id}/imagen` (multipart `imagen`) y `DELETE /panel/promociones/{id}/imagen`.
- [ ] **TC-GES-06: Gestión de Equipo** — `GET /panel/usuarios`, `POST /panel/usuarios` (HTTP `201`, devuelve `password_temporal` si no se envía `password`), `PUT /panel/usuarios/{id}`, `PATCH /panel/usuarios/{id}/estado`, `POST /panel/usuarios/{id}/password`.

---

## 🏛️ BLOQUE 3: Administración Ente Turismo (Rol: `admin_ente` / `superadmin`)

- [ ] **TC-ADM-01: Padrón de Comercios** — `GET/POST /panel/comercios` (`cuit` obligatorio de 11 dígitos al crear, normaliza guiones; `?q=` filtra también por `cuit`), `GET/PUT /panel/comercios/{id}`, `PATCH /panel/comercios/{id}/estado` (`AUTORIZADO` | `SUSPENDIDO` con `motivo` ≥ 5 chars), `POST/DELETE /panel/comercios/{id}/logo`.
- [ ] **TC-ADM-02: Padrón de Visitantes** — `GET /panel/visitantes`, `GET /panel/visitantes/{id}`.
- [ ] **TC-ADM-03: Reportes Provinciales** — `GET /panel/reportes?desde=YYYY-MM-DD&hasta=YYYY-MM-DD`.
- [ ] **TC-ADM-04: Actividad** — `GET /panel/actividad`.
- [ ] **TC-ADM-05: Exportación CSV** — `GET /panel/exportar/{recurso}` (`canjes`, `promociones`, `actividad`, `visitantes`, `comercios`, `reportes`) → HTTP `200` `text/csv; charset=utf-8`.
- [ ] **TC-SEG-01: Rutas legacy retiradas** — `GET /v1/admin/usuarios` y `GET /v1/comercio/promociones` devuelven HTTP `404`.

---

## 🚦 Tabla Resumen de Códigos de Error para UI

| Código Error | HTTP | Significado para el Frontend |
| :--- | :---: | :--- |
| `VALIDACION` / `ENCUESTA_INCOMPLETA` | 400 | Errores de formulario; mostrar mensajes en `detalles`. |
| `TOKEN_REQUERIDO` / `SESION_INVALIDA` | 401 | Sin sesión o token vencido/revocado; redirigir al login. |
| `TOKEN_GOOGLE_INVALIDO` | 401 | ID token de Google inválido o emitido para otro cliente. |
| `CREDENCIALES_INVALIDAS` | 401 | Usuario o contraseña incorrectos. |
| `ROL_NO_AUTORIZADO` / `SIN_COMERCIO` / `CUPON_OTRO_COMERCIO` | 403 | Sin permisos o recurso fuera de ámbito. |
| `NO_ENCONTRADO` / `CUPON_INEXISTENTE` / `PROMOCION_INEXISTENTE` | 404 | Recurso o código inexistente. |
| `ENCUESTA_PENDIENTE` | 409 | Pedir completar encuesta antes de emitir el primer cupón. |
| `CUPON_YA_CANJEADO` / `CUPON_VENCIDO` / `CUPON_ANULADO` / `STOCK_AGOTADO` / `COMERCIO_SUSPENDIDO` / `FUERA_DE_DIA` / `FUERA_DE_HORARIO` | 409 | Conflicto de negocio en emisión o canje (leer `error.detalles` cuando corresponda). |
| `USUARIO_REPETIDO` / `REGISTRO_DUPLICADO` | 409 | Nombre de usuario o registro ya existente. |
| `DEMASIADOS_INTENTOS` | 429 | Bloqueo temporal de 15 min por intentos fallidos de login. |
