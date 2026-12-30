# Guía de Pruebas Manuales con cURL · API WaykiPromos (v1)

Comandos `curl` alineados al **Contrato v1** (`2fec324`) para validar de punta a punta cada flujo contra la API local (`http://127.0.0.1:3001/v1`) o producción (`https://tucumanturismo.gob.ar/waykipromo/api/v1`).

---

## ⚙️ Preparación

```bash
BASE_URL="http://127.0.0.1:3001/v1"
# Producción:
# BASE_URL="https://tucumanturismo.gob.ar/waykipromo/api/v1"
```

---

## 🌐 1. Diagnóstico y Catálogos Públicos (Sin Token)

```bash
curl -s "$BASE_URL/salud" | jq
curl -s "$BASE_URL/categorias" | jq
curl -s "$BASE_URL/modalidades" | jq
curl -s "$BASE_URL/circuitos" | jq
curl -s "$BASE_URL/localidades" | jq
curl -s "$BASE_URL/encuesta/opciones" | jq

# Catálogo público paginado y con filtros
curl -s "$BASE_URL/promociones?pagina=1&limite=10" | jq
curl -s "$BASE_URL/promociones?categoria_id=2&q=empanadas" | jq
curl -s "$BASE_URL/promociones/1" | jq
```

---

## 📱 2. Flujo del Turista

### 2.1 Ingreso con Google (`aud` debe coincidir con `GOOGLE_CLIENT_ID`)
```bash
RESP_AUTH=$(curl -s -X POST "$BASE_URL/auth/google" \
  -H "Content-Type: application/json" \
  -d '{"id_token": "GOOGLE_ID_TOKEN_REAL"}')

echo "$RESP_AUTH" | jq
TOKEN_TURISTA=$(echo "$RESP_AUTH" | jq -r '.data.token // empty')
```

### 2.2 Perfil y Encuesta (`provincia` y `pais`)
```bash
curl -s "$BASE_URL/turista/perfil" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq

# Turista argentino (mandar provincia_id y omitir pais_id; para extranjero, solo pais_id)
curl -s -X POST "$BASE_URL/turista/encuesta" \
  -H "Authorization: Bearer $TOKEN_TURISTA" \
  -H "Content-Type: application/json" \
  -d '{
    "rango_edad_id": 2,
    "duracion_id": 2,
    "motivo_id": 1,
    "compania_id": 2,
    "medio_id": 1,
    "provincia_id": 10
  }' | jq

curl -s "$BASE_URL/turista/encuesta" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq
```

### 2.3 Emisión, Cuponera y Baja
```bash
RESP_CUPON=$(curl -s -X POST "$BASE_URL/turista/cupones" \
  -H "Authorization: Bearer $TOKEN_TURISTA" \
  -H "Content-Type: application/json" \
  -d '{"promocion_id": 1}')

echo "$RESP_CUPON" | jq
CODIGO_CUPON=$(echo "$RESP_CUPON" | jq -r '.data.codigo // empty')

curl -s "$BASE_URL/turista/cupones" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq

curl -s "$BASE_URL/turista/cupones/$CODIGO_CUPON" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq

# Eliminación de cuenta del turista (invoca únicamente sp_turistas_eliminar)
curl -s -X DELETE "$BASE_URL/turista/cuenta" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq
```

---

## 🏢 3. Flujo Mostrador: Validación y Canje

```bash
RESP_LOGIN=$(curl -s -X POST "$BASE_URL/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"usuario": "encargado1", "password": "LA_CLAVE"}')

echo "$RESP_LOGIN" | jq
TOKEN_COMERCIO=$(echo "$RESP_LOGIN" | jq -r '.data.token // empty')

# Sesión activa (incluye comercio.motivo_estado)
curl -s "$BASE_URL/panel/sesion" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq

# Cambiar contraseña propia (actual / nueva >= 10 chars)
curl -s -X PUT "$BASE_URL/panel/password" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d '{"actual": "LA_CLAVE", "nueva": "NuevaClaveSegura2026!"}' | jq

# Pre-validación en mostrador (incluye promocion.imagen_url)
curl -s -X POST "$BASE_URL/panel/canjes/validar" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d "{\"codigo\": \"$CODIGO_CUPON\"}" | jq

# Confirmación atómica (HTTP 201)
curl -s -X POST "$BASE_URL/panel/canjes" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d "{\"codigo\": \"$CODIGO_CUPON\", \"observaciones\": \"Mesa 4\"}" | jq

# Intento de doble canje -> esperado HTTP 409 CUPON_YA_CANJEADO
curl -i -s -X POST "$BASE_URL/panel/canjes" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d "{\"codigo\": \"$CODIGO_CUPON\"}"

# Historial de canjes
curl -s "$BASE_URL/panel/canjes?pagina=1&limite=20" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq
```

---

## 📊 4. Flujo Gestión Comercial (Encargado / Ente)

```bash
curl -s "$BASE_URL/panel/resumen" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq

curl -s "$BASE_URL/panel/promociones" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq

# Alta de promoción como encargado (BORRADOR por defecto; intentar PUBLICADA devuelve 403 ROL_NO_AUTORIZADO)
curl -s -X POST "$BASE_URL/panel/promociones" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d '{
    "titulo": "2x1 en Empanadas Tucumanas",
    "descripcion": "Válido para consumo en salón.",
    "modalidad_id": 1,
    "fecha_desde": "2026-12-01",
    "fecha_hasta": "2026-12-31",
    "cupos_totales": 100,
    "estado": "BORRADOR"
  }' | jq

# Cerrar borrador y enviar a aprobación del Ente (BORRADOR -> PENDIENTE)
curl -s -X PATCH "$BASE_URL/panel/promociones/1/estado" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d '{"estado": "PENDIENTE"}' | jq

# Pausar una promoción ya publicada (para republicar, el encargado la vuelve a enviar a PENDIENTE)
curl -s -X PATCH "$BASE_URL/panel/promociones/1/estado" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d '{"estado": "PAUSADA"}' | jq
```

---

## 🏛️ 5. Flujo Ente de Turismo (`admin_ente` / `superadmin`)

```bash
RESP_ADMIN=$(curl -s -X POST "$BASE_URL/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"usuario": "admin", "password": "LA_CLAVE"}')

TOKEN_ADMIN=$(echo "$RESP_ADMIN" | jq -r '.data.token // empty')

curl -s "$BASE_URL/panel/comercios" -H "Authorization: Bearer $TOKEN_ADMIN" | jq

# Bandeja de promociones pendientes de aprobación y publicación (exclusivo Ente)
curl -s "$BASE_URL/panel/promociones?estado=PENDIENTE" \
  -H "Authorization: Bearer $TOKEN_ADMIN" | jq

curl -s -X PATCH "$BASE_URL/panel/promociones/1/estado" \
  -H "Authorization: Bearer $TOKEN_ADMIN" \
  -H "Content-Type: application/json" \
  -d '{"estado": "PUBLICADA"}' | jq

# (Opcional) Devolver una promoción pendiente a BORRADOR con observaciones
curl -s -X PATCH "$BASE_URL/panel/promociones/1/estado" \
  -H "Authorization: Bearer $TOKEN_ADMIN" \
  -H "Content-Type: application/json" \
  -d '{"estado": "BORRADOR", "motivo": "Completar condiciones de uso"}' | jq

# Alta de comercio (cuit obligatorio: 11 dígitos, guiones opcionales)
curl -s -X POST "$BASE_URL/panel/comercios" \
  -H "Authorization: Bearer $TOKEN_ADMIN" \
  -H "Content-Type: application/json" \
  -d '{
    "nombre": "Bar Histórico Tucumano",
    "cuit": "30-71234567-8",
    "categoria_id": 1,
    "direccion": "Congreso 143",
    "localidad_id": 76,
    "email_contacto": "contacto@barhistorico.com",
    "telefono_contacto": "3814123456"
  }' | jq

curl -s "$BASE_URL/panel/visitantes" -H "Authorization: Bearer $TOKEN_ADMIN" | jq
curl -s "$BASE_URL/panel/reportes?desde=2026-12-01&hasta=2026-12-31" -H "Authorization: Bearer $TOKEN_ADMIN" | jq
curl -s "$BASE_URL/panel/actividad" -H "Authorization: Bearer $TOKEN_ADMIN" | jq

# Exportación CSV (canjes, promociones, actividad, visitantes, comercios, reportes)
curl -s "$BASE_URL/panel/exportar/canjes" \
  -H "Authorization: Bearer $TOKEN_ADMIN" -o canjes_exportados.csv
head -n 10 canjes_exportados.csv
```
