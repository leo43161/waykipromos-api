# Checklist de Pruebas de Integración Frontend ↔ API WaykiPromos

Este documento sirve como **guía de verificación y homologación técnica** para probar la integración entre las aplicaciones frontend (**App del Turista** y **Panel del Personal**) y la API REST (`waykipromos-api`).

---

## 📌 Datos de Conexión y Entorno

* **URL Base Local:** `http://localhost:8000/v1` (o `http://localhost:8000/api/v1`)
* **URL Base Producción:** `https://tucumanturismo.gob.ar/waykipromo/api/v1`
* **Formato de Envoltorio (Envelope):**
  * Éxito (2xx): `{ "ok": true, "data": { ... }, "meta": { ... } }`
  * Error (4xx/5xx): `{ "ok": false, "error": { "codigo": "...", "mensaje": "...", "detalles": ... } }`

---

## 📱 BLOQUE 1: App del Turista (Pública y Móvil)

### 1.1 Navegación y Catálogo Público (Sin autenticación)
- [ ] **TC-TUR-01: Listar Catálogos Maestros**
  - **Endpoint:** `GET /categorias`, `GET /modalidades`, `GET /circuitos`, `GET /localidades`
  - **Condición:** Sin cabecera `Authorization`.
  - **Esperado:** HTTP 200, array de elementos con `{ id, nombre }`.
- [ ] **TC-TUR-02: Explorar Catálogo de Promociones**
  - **Endpoint:** `GET /promociones?pagina=1&limite=10`
  - **Filtros opcionales:** `?categoria_id=...&circuito_id=...&q=...`
  - **Esperado:** HTTP 200, `{ ok: true, data: [ ... ], meta: { pagina, limite, total } }`. Cada item contiene `descuento_visual`, `comercio`, `cupos_disponibles`, etc.
- [ ] **TC-TUR-03: Ficha Detalle de Promoción**
  - **Endpoint:** `GET /promociones/{id}`
  - **Esperado:** HTTP 200, objeto `PromocionFicha` con `descripcion`, `condiciones`, dirección del comercio, teléfono y circuito.

### 1.2 Autenticación y Perfil
- [ ] **TC-TUR-04: Login con Google OAuth**
  - **Endpoint:** `POST /auth/google`
  - **Body:** `{ "credential": "<GOOGLE_ID_TOKEN>" }` (o `{ "id_token": "..." }`)
  - **Esperado:** HTTP 200, `{ ok: true, data: { token, usuario: { id, email, nombre, rol: "turista" } } }`.
- [ ] **TC-TUR-05: Ver Mi Perfil**
  - **Endpoint:** `GET /turista/perfil`
  - **Cabecera:** `Authorization: Bearer <TOKEN_TURISTA>`
  - **Esperado:** HTTP 200 con datos del turista autenticado.
- [ ] **TC-TUR-06: Solicitar Baja de Cuenta**
  - **Endpoint:** `DELETE /turista/cuenta`
  - **Esperado:** HTTP 200, `{ ok: true, data: { mensaje: "Tu cuenta fue eliminada." } }`.
  - **Verificación posterior:** Intentar usar el token anterior debe devolver HTTP 401 `SESION_INVALIDA`.

### 1.3 Observatorio Turístico (Encuestas)
- [ ] **TC-TUR-07: Obtener Opciones de la Encuesta**
  - **Endpoint:** `GET /encuesta/opciones` (Público)
  - **Esperado:** Opciones de rango de edad, origen (residentes, provincias argentinas, países), motivo de viaje y medio de transporte.
- [ ] **TC-TUR-08: Completar / Actualizar Encuesta**
  - **Endpoint:** `POST /turista/encuesta`
  - **Body:** Datos demográficos del visitante y estadía.
  - **Esperado:** HTTP 200 `{ ok: true }`.
- [ ] **TC-TUR-09: Consultar Mis Respuestas**
  - **Endpoint:** `GET /turista/encuesta`
  - **Esperado:** HTTP 200 con las respuestas guardadas previamente.

### 1.4 Cuponera y Emisión
- [ ] **TC-TUR-10: Emitir / Guardar Cupón**
  - **Endpoint:** `POST /turista/cupones`
  - **Body:** `{ "promocion_id": 900 }`
  - **Esperado:** HTTP 200 `{ ok: true, data: { codigo: "W9BDSXB", estado: "EMITIDO", ... } }`.
  - **Validación de Regla:** Intentar emitir el mismo cupón por segunda vez debe fallar con `REGISTRO_DUPLICADO` o `LIMITE_CUPONES_ALCANZADO`.
- [ ] **TC-TUR-11: Listar Mis Cupones Guardados**
  - **Endpoint:** `GET /turista/cupones`
  - **Esperado:** HTTP 200 con lista de cupones activos, canjeados y vencidos.
- [ ] **TC-TUR-12: Ver Cupón / Generar QR**
  - **Endpoint:** `GET /turista/cupones/{codigo}`
  - **Esperado:** HTTP 200 con el cupón, fechas de vencimiento y datos para dibujar el QR (`codigo` de 7 caracteres sin guiones ni espacios).

---

## 🏢 BLOQUE 2: Panel del Personal (Comercios y Ente)

### 2.1 Sesión y Seguridad
- [ ] **TC-PAN-01: Ingreso al Panel con Contraseña**
  - **Endpoint:** `POST /auth/login`
  - **Body:** `{ "email": "comercio@ejemplo.com", "password": "..." }`
  - **Esperado:** HTTP 200 con JWT de 12 horas, rol (`empleado`, `encargado`, `admin_ente` o `superadmin`) y `comercio_id`.
- [ ] **TC-PAN-02: Validar Sesión Activa**
  - **Endpoint:** `GET /panel/sesion`
  - **Esperado:** HTTP 200 con datos del operador y estado del comercio asociado.
- [ ] **TC-PAN-03: Cambiar Contraseña Propia**
  - **Endpoint:** `PUT /panel/password`
  - **Body:** `{ "password_actual": "...", "password_nueva": "..." }`
  - **Esperado:** HTTP 200.

### 2.2 Mostrador / Canje de Cupones (Rol: `empleado` / `encargado`)
- [ ] **TC-CAN-01: Pre-validación de Cupón (Lectura QR)**
  - **Endpoint:** `POST /panel/canjes/validar`
  - **Body:** `{ "codigo": "W9BDSXB" }` (o minúsculas / con guiones)
  - **Esperado (Cupón Válido):** HTTP 200 `{ ok: true, data: { valido: true, cupon: { ... } } }`.
- [ ] **TC-CAN-02: Pre-validación de Errores Típicos**
  - **Cupón Inexistente:** HTTP 404 `CODIGO_INEXISTENTE`.
  - **Cupón de Otro Comercio:** HTTP 403 o 404 `CUPON_DE_OTRO_COMERCIO`.
  - **Cupón Ya Canjeado:** HTTP 400 `CUPON_YA_CANJEADO`.
  - **Cupón Vencido:** HTTP 400 `CUPON_VENCIDO`.
- [ ] **TC-CAN-03: Confirmación Transaccional del Canje**
  - **Endpoint:** `POST /panel/canjes`
  - **Body:** `{ "codigo": "W9BDSXB" }`
  - **Esperado:** HTTP 200 `{ ok: true, data: { canje_id, fecha, estado: "CANJEADO" } }`.
  - **Anti-fraude:** Enviar la misma petición de inmediato debe fallar con `CUPON_YA_CANJEADO`.
- [ ] **TC-CAN-04: Historial de Canjes en Mostrador**
  - **Endpoint:** `GET /panel/canjes?pagina=1&limite=20`
  - **Esperado:** HTTP 200 con lista de canjes realizados por el comercio.

### 2.3 Gestión Comercial (Rol: `encargado`)
- [ ] **TC-GES-01: Resumen de Indicadores (Dashboard)**
  - **Endpoint:** `GET /panel/resumen`
  - **Esperado:** Métricas de cupones emitidos, canjeados, promociones activas y últimos movimientos.
- [ ] **TC-GES-02: Crear Nueva Promoción**
  - **Endpoint:** `POST /panel/promociones`
  - **Body:** Título, descripción, fechas, cupos, descuento visual.
  - **Esperado:** HTTP 200 (queda en estado `BORRADOR` o `PENDIENTE`).
- [ ] **TC-GES-03: Editar Promoción Existente**
  - **Endpoint:** `PUT /panel/promociones/{id}`
  - **Esperado:** HTTP 200 con la promoción actualizada.
- [ ] **TC-GES-04: Ciclo de Estado de Promoción**
  - **Endpoint:** `PATCH /panel/promociones/{id}/estado`
  - **Body:** `{ "estado": "PUBLICADA" | "PAUSADA" | "FINALIZADA" | "BAJA" }`
  - **Esperado:** HTTP 200.
- [ ] **TC-GES-05: Subir / Eliminar Foto de Promoción**
  - **Subida:** `POST /panel/promociones/{id}/imagen` (multipart/form-data con archivo `imagen`).
  - **Eliminación:** `DELETE /panel/promociones/{id}/imagen`.
- [ ] **TC-GES-06: Gestión de Equipo (Empleados)**
  - `GET /panel/usuarios`: Listar personal del comercio.
  - `POST /panel/usuarios`: Dar de alta un empleado nuevo.
  - `PATCH /panel/usuarios/{id}/estado`: Bloquear o activar operador.
  - `POST /panel/usuarios/{id}/password`: Resetear contraseña a un empleado.

---

## 🏛️ BLOQUE 3: Administración Ente Turismo (Rol: `admin_ente` / `superadmin`)

- [ ] **TC-ADM-01: Padrón de Prestadores Turísticos**
  - `GET /panel/comercios`: Listado con filtro por localidad y estado (`AUTORIZADO`, `SUSPENDIDO`).
  - `POST /panel/comercios`: Alta de nuevo comercio.
  - `PATCH /panel/comercios/{id}/estado`: Suspender o habilitar prestador.
  - `POST / DELETE /panel/comercios/{id}/logo`: Subida y baja de logo institucional.
- [ ] **TC-ADM-02: Padrón de Visitantes Registrados**
  - `GET /panel/visitantes`: Listar turistas registrados con total de cupones y último acceso.
  - `GET /panel/visitantes/{id}`: Ficha detallada del turista.
- [ ] **TC-ADM-03: Métricas y Reportes Provinciales**
  - `GET /panel/reportes?desde=YYYY-MM-DD&hasta=YYYY-MM-DD`: Totales provinciales, tasa de canje, desglose por circuito y observatorio de origen.
- [ ] **TC-ADM-04: Auditoría y Registro de Actividad**
  - `GET /panel/actividad`: Bitácora inmutable con usuario, acción (`CUPON_CANJEADO`, `PROMOCION_ESTADO`, etc.), fecha e IP.
- [ ] **TC-ADM-05: Exportación a CSV**
  - `GET /panel/exportar/{recurso}` (`recurso`: `canjes`, `promociones`, `comercios`, `visitantes`).
  - **Esperado:** Respuesta HTTP 200 con cabecera `Content-Type: text/csv` y archivo descargable.

---

## 🚦 Tabla Resumen de Códigos de Error para UI (Frontend)

| Código Error | HTTP | Significado para el Frontend |
| :--- | :---: | :--- |
| `VALIDACION_FALLIDA` | 400 | El formulario tiene errores. Mostrar los mensajes de `detalles`. |
| `TOKEN_REQUERIDO` | 401 | No hay sesión. Redirigir al inicio/login. |
| `SESION_INVALIDA` | 401 | Token expirado o revocado. Limpiar storage y volver a pedir ingreso. |
| `ROL_NO_AUTORIZADO` | 403 | El usuario no tiene permisos para realizar esta acción. |
| `SIN_COMERCIO` | 403 | Operador sin establecimiento vinculado. |
| `NO_ENCONTRADO` | 404 | El recurso no existe o pertenece a otro comercio. |
| `CODIGO_INEXISTENTE` | 404 | El código de cupón escaneado no existe. |
| `CUPON_YA_CANJEADO` | 400 | Alerta de intento de re-canje en mostrador. |
| `CUPON_VENCIDO` | 400 | El cupón superó su fecha límite de uso. |
| `STOCK_AGOTADO` | 400 | No quedan cupos para la promoción seleccionada. |
| `REGISTRO_DUPLICADO` | 409 | Ya existe un registro con esos datos únicos. |
| `DEMASIADOS_INTENTOS`| 429 | Bloqueo temporal por intentos fallidos de login. |
