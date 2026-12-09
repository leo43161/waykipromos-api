# Guía de Pruebas Manuales con cURL · API WaykiPromos (v1)

Esta guía contiene la secuencia lógica y los comandos `curl` listos para copiar y pegar en la terminal para **probar manualmente y validar de punta a punta cada caso de uso** contra la API local (`http://localhost:8000/v1`) o producción.

---

## ⚙️ Preparación de Variables de Prueba

Podés definir estas variables en tu terminal para facilitar las pruebas consecutivas:

```bash
BASE_URL="http://localhost:8000/v1"
```

---

## 🌐 1. Diagnóstico y Catálogos Públicos (Sin Token)

### 1.1 Estado del servicio y base de datos
```bash
curl -s -X GET "$BASE_URL/salud" | jq
```
* **Esperado:** HTTP 200, `{ "ok": true, "data": { "estado": "operativo", "base_de_datos": { "estado": "conectada" } } }`.

### 1.2 Maestros y Selectores
```bash
curl -s -X GET "$BASE_URL/categorias" | jq
curl -s -X GET "$BASE_URL/modalidades" | jq
curl -s -X GET "$BASE_URL/circuitos" | jq
curl -s -X GET "$BASE_URL/localidades" | jq
curl -s -X GET "$BASE_URL/encuesta/opciones" | jq
```
* **Esperado:** HTTP 200 con arrays de elementos `{ id, nombre }` listos para selectores y chips de filtro.

### 1.3 Catálogo Público de Promociones
```bash
# Listado general paginado
curl -s -X GET "$BASE_URL/promociones?pagina=1&limite=10" | jq

# Filtros por categoría y búsqueda
curl -s -X GET "$BASE_URL/promociones?categoria_id=2&q=cena" | jq

# Ficha técnica de una promoción
curl -s -X GET "$BASE_URL/promociones/1" | jq
```
* **Esperado:** `{ "ok": true, "data": [ ... ], "meta": { "pagina": 1, "limite": 10, "total": ... } }`.

---

## 📱 2. Flujo Completo del Turista

### 2.1 Ingreso con Google (Simulado / Real)
```bash
# Obtenemos el token JWT del turista
RESP_AUTH=$(curl -s -X POST "$BASE_URL/auth/google" \
  -H "Content-Type: application/json" \
  -d '{"credential": "TOKEN_GOOGLE_OAUTH_MOCK"}')

echo "$RESP_AUTH" | jq
TOKEN_TURISTA=$(echo "$RESP_AUTH" | jq -r '.data.token // empty')
```

### 2.2 Consultar Mi Perfil
```bash
curl -s -X GET "$BASE_URL/turista/perfil" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq
```

### 2.3 Completar Encuesta Turística
```bash
# Guardar respuestas
curl -s -X POST "$BASE_URL/turista/encuesta" \
  -H "Authorization: Bearer $TOKEN_TURISTA" \
  -H "Content-Type: application/json" \
  -d '{
    "rango_edad_id": 2,
    "origen_tipo": "nacional",
    "provincia_id": 24,
    "motivo_visita_id": 1,
    "duracion_estadia_id": 2,
    "compania_id": 3
  }' | jq

# Consultar mis respuestas
curl -s -X GET "$BASE_URL/turista/encuesta" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq
```

### 2.4 Emisión y Guardado de Cupón
```bash
RESP_CUPON=$(curl -s -X POST "$BASE_URL/turista/cupones" \
  -H "Authorization: Bearer $TOKEN_TURISTA" \
  -H "Content-Type: application/json" \
  -d '{"promocion_id": 1}')

echo "$RESP_CUPON" | jq
CODIGO_CUPON=$(echo "$RESP_CUPON" | jq -r '.data.codigo // empty')
```
* **Esperado:** Genera un código tipo `W9BDSXB` (7 caracteres alfanuméricos seguros).

### 2.5 Listar Mis Cupones y Ver Detalle
```bash
# Billetera de cupones
curl -s -X GET "$BASE_URL/turista/cupones" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq

# Ficha del cupón individual (usado para dibujar el QR)
curl -s -X GET "$BASE_URL/turista/cupones/$CODIGO_CUPON" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq
```

### 2.6 Solicitar Baja de Cuenta
```bash
curl -s -X DELETE "$BASE_URL/turista/cuenta" \
  -H "Authorization: Bearer $TOKEN_TURISTA" | jq
```

---

## 🏢 3. Flujo Mostrador: Validación y Canje en Punto de Venta

### 3.1 Ingreso del Operador de Comercio
```bash
RESP_LOGIN=$(curl -s -X POST "$BASE_URL/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"email": "empleado@comercio.com", "password": "password123"}')

echo "$RESP_LOGIN" | jq
TOKEN_COMERCIO=$(echo "$RESP_LOGIN" | jq -r '.data.token // empty')
```

### 3.2 Pre-validación de Cupón (Lectura de QR / Código Manual)
```bash
# Valida si existe, si es del comercio, si está vigente y no canjeado
curl -s -X POST "$BASE_URL/panel/canjes/validar" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d "{\"codigo\": \"$CODIGO_CUPON\"}" | jq
```

### 3.3 Confirmación Transaccional de Canje
```bash
# Canje efectivo
curl -s -X POST "$BASE_URL/panel/canjes" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d "{\"codigo\": \"$CODIGO_CUPON\"}" | jq
```

### 3.4 Prueba de Control Anti-fraude (Intento de Re-canje)
```bash
# Al intentar canjearlo nuevamente de inmediato:
curl -s -X POST "$BASE_URL/panel/canjes" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d "{\"codigo\": \"$CODIGO_CUPON\"}" | jq
```
* **Esperado:** HTTP 400 `{ "ok": false, "error": { "codigo": "CUPON_YA_CANJEADO", "mensaje": "..." } }`.

### 3.5 Historial de Canjes del Comercio
```bash
curl -s -X GET "$BASE_URL/panel/canjes?pagina=1&limite=20" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq
```

---

## 📊 4. Flujo Gestión Comercial (Rol: Encargado)

### 4.1 Resumen / Dashboard del Comercio
```bash
curl -s -X GET "$BASE_URL/panel/resumen" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq
```

### 4.2 Listar Promociones Propias
```bash
curl -s -X GET "$BASE_URL/panel/promociones" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" | jq
```

### 4.3 Crear Nueva Promoción
```bash
curl -s -X POST "$BASE_URL/panel/promociones" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d '{
    "titulo": "2x1 en Empanadas Tucumanas",
    "descripcion": "Válido para consumo en el local de martes a jueves.",
    "categoria_id": 2,
    "modalidad_id": 2,
    "descuento_visual": "2x1",
    "fecha_desde": "2026-11-20",
    "fecha_hasta": "2026-12-31",
    "cupos_totales": 100
  }' | jq
```

### 4.4 Cambiar Estado de Promoción
```bash
curl -s -X PATCH "$BASE_URL/panel/promociones/1/estado" \
  -H "Authorization: Bearer $TOKEN_COMERCIO" \
  -H "Content-Type: application/json" \
  -d '{"estado": "PUBLICADA"}' | jq
```

---

## 🏛️ 5. Flujo Fiscalización Ente de Turismo (Rol: Admin Ente)

```bash
# Login como administrador del Ente
RESP_ADMIN=$(curl -s -X POST "$BASE_URL/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"email": "admin@tucumanturismo.gob.ar", "password": "adminpassword"}')

TOKEN_ADMIN=$(echo "$RESP_ADMIN" | jq -r '.data.token // empty')
```

### 5.1 Padrón de Comercios y Visitantes
```bash
# Listar todos los comercios provinciales
curl -s -X GET "$BASE_URL/panel/comercios" \
  -H "Authorization: Bearer $TOKEN_ADMIN" | jq

# Listar visitantes registrados (Observatorio)
curl -s -X GET "$BASE_URL/panel/visitantes" \
  -H "Authorization: Bearer $TOKEN_ADMIN" | jq
```

### 5.2 Métricas Globales y Reportes
```bash
curl -s -X GET "$BASE_URL/panel/reportes?desde=2026-11-01&hasta=2026-11-30" \
  -H "Authorization: Bearer $TOKEN_ADMIN" | jq
```

### 5.3 Bitácora de Auditoría
```bash
curl -s -X GET "$BASE_URL/panel/actividad" \
  -H "Authorization: Bearer $TOKEN_ADMIN" | jq
```

### 5.4 Exportación a CSV
```bash
# Descarga directa del archivo canjes.csv
curl -s -X GET "$BASE_URL/panel/exportar/canjes" \
  -H "Authorization: Bearer $TOKEN_ADMIN" -o canjes_exportados.csv

head -n 10 canjes_exportados.csv
```
