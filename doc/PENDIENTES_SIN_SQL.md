# Estado Operativo Sin Modificar la Base de Datos (`huakipromo`)

**Actualizado:** 9 de diciembre de 2026 (commit `2fec324`)

Este documento reemplaza el diagnóstico anterior y refleja la situación **real comprobada en vivo** sobre `tucumanturismo.gob.ar:3306 / huakipromo` **sin ejecutar ningún script DDL/ALTER ni crear SPs nuevos**.

---

## 1. Diagnóstico real de `huakipromo`

- **Motor:** MariaDB `10.11.19-cll-lve` · Timezone `-03:00` (Tucumán).
- **Permisos de `huakiuser`:** `GRANT EXECUTE ON huakipromo.*` exclusivamente (sin `SELECT`/`INSERT`/`UPDATE`/`DELETE` directo sobre tablas).
- **Procedimientos almacenados instalados:** **127 SPs CRUD y de listado** (`sp_*_obtener`, `sp_*_crear`, `sp_*_actualizar`, `sp_*_eliminar`, `sp_*_activar`, `sp_*_desactivar`, `sp_usuarios_obtener_por_nombreu`, `sp_usuario_roles_obtener_por_usuario`, `sp_turistas_obtener_por_google_sub`, etc.).
- **No instalados:** los 30 SPs/vista/función de `propuesta_contrato_api.sql`, ni las tablas `actividad` y `login_intentos`, ni columnas `usuarios.nombre/email/ultimo_acceso`, `promociones.imagen_url`, `comercios.logo_url`.

---

## 2. Cómo opera la API hoy (sin tocar la BD)

A partir de `2fec324`, la API detecta automáticamente los SPs instalados ([SchemaInspector.php](../src/Database/SchemaInspector.php)) y opera **al 100% sobre los 127 SPs CRUD ya existentes** mediante [SpCrudAdapter.php](../src/Database/SpCrudAdapter.php) + [LocalStore.php](../src/Support/LocalStore.php):

- **Cero consultas SQL directas sobre tablas** cuando los 127 SPs están disponibles (evita por completo el error `1142 command denied`).
- **`LocalStore` en `storage/`** cubre sin tocar MySQL:
  - Bloqueo de fuerza bruta en login (`storage/security/login_intentos.json`).
  - Auditoría de actividad y exportación CSV (`storage/logs/actividad.jsonl`).
  - Metadata de usuarios (`nombre`, `email`, `ultimo_acceso`) e índices de `imagen_url` / `logo_url` / `orden` (`storage/data/`).
  - Locks exclusivos (`storage/locks/`) para emisión atómica de cupones y confirmación de canjes.
- **Smoke test en vivo contra `huakipromo` (`huakiuser`):** **`27/27` endpoints de lectura en `200 OK`** (y `404` en rutas legacy retiradas).

---

## 3. Únicos pendientes externos para salida a producción

| Pendiente | Responsable | Impacto |
| :--- | :--- | :--- |
| **Poblar los 7 catálogos vacíos en `huakipromo`** (`categorias_comercio`, `modalidades_descuento`, `rangos_edad`, `duraciones_estadia`, `motivos_visita`, `companias`, `rrss`) + sumar `Santa Cruz` en `provincias` | DBA / cPanel | **Bloqueante para `POST`**: mientras tengan `0` filas, MySQL rechaza por Foreign Key (`1452`) el alta de comercios, promociones y encuestas. *(Ya existen `roles` (4), `admin` (`superadmin`), `localidades` (3.840) y `paises` (249)).* |
| **Verificar nulabilidad de 2 columnas** (`promociones.circuitosturisticos_id` y `encuestas_turisticas.provincias_provincia_id`) | DBA | Si siguen `NOT NULL`, no se podrán crear promociones sin circuitos cargados ni guardar encuestas de turistas extranjeros (`provincia_id = null`). |
| **Variables `.env` en cPanel** (`UPLOADS_DIR`, `UPLOADS_URL`, `GOOGLE_CLIENT_ID`, `APP_DEBUG=false`, `CORS_ALLOWED_ORIGINS`) + `display_errors = Off` + permisos de escritura en `storage/` | Infra / cPanel | Necesario para fotos/logos públicos, validación de `aud` de Google y persistencia de `LocalStore`. |
| **Prueba en vivo de `POST /v1/auth/google` y encendido de ambas apps** | Front / QA | Verificar token real de Google con orígenes autorizados en Google Cloud y activar `NEXT_PUBLIC_API_ETAPAS` en turista y panel juntos. |
