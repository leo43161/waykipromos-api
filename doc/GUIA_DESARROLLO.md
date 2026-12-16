# Guía para Desarrolladores

Flujo estándar para trabajar en `waykipromos-api`, agregar endpoints respetando el Contrato v1 y el modelo `GRANT EXECUTE`-only de `huakipromo`, y ejecutar pruebas.

---

## 1. Configuración del Entorno Local

1. Copiar `.env.example` a `.env` y ajustar credenciales:
   ```bash
   cp .env.example .env
   ```
2. Regenerar autoloader e iniciar servidor local:
   ```bash
   composer dump-autoload
   composer start   # http://127.0.0.1:3001
   ```

---

## 2. Cómo agregar un nuevo Endpoint

### Paso 1: Crear o ampliar el Controlador (`src/Controllers/`)
```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Database\StoredProcedureCaller;

final class EjemploController
{
    public function __construct(
        private ?StoredProcedureCaller $sp = null
    ) {
        $this->sp ??= new StoredProcedureCaller();
    }

    public function listar(Request $request): Response
    {
        $filas = $this->sp->call('sp_categorias_comercio_obtener', [0]);
        return Response::ok($filas);
    }
}
```

### Paso 2: Registrar la Ruta en [ContratoRoutes.php](../src/Routes/ContratoRoutes.php)
Todas las rutas nuevas deben registrarse en `ContratoRoutes.php` **con `JwtAuthMiddleware` y `RoleMiddleware`** explícitos (salvo endpoints explícitamente públicos):

```php
$r->get('/panel/ejemplo', [EjemploController::class, 'listar'], $gestion);
```

> **Importante:** Todas las rutas deben pasar por `ContratoRoutes.php` con `RoleMiddleware` explícito; los archivos legacy (`AdminRoutes.php`, `ComercioRoutes.php`, `TuristaRoutes.php` y sus controladores) fueron eliminados definitivamente.

---

## 3. Reglas de Acceso a Datos (`huakipromo`)

- En producción, `huakiuser` **solo tiene permiso `GRANT EXECUTE`**. Nunca escribir `SELECT`/`INSERT`/`UPDATE` directos como único camino: toda operación de producción debe resolverse vía `StoredProcedureCaller` o [SpCrudAdapter.php](../src/Database/SpCrudAdapter.php) usando los 127 SPs instalados.
- `StoredProcedureCaller` verifica `SchemaInspector::hasProcedure()` antes de invocar `CALL` y expone `callWithOuts()` / `callWithOut()` para leer uno o más parámetros `OUT` de forma segura.
- `LocalStore` (`storage/`) sirve para datos auxiliares sin esquema en MySQL (`login_intentos`, `actividad`, metadata y locks) usando `flock()`.

---

## 4. Pruebas Automatizadas y Smoke Tests

```bash
./vendor/bin/phpunit --display-deprecations --display-warnings
```
- Ejecuta las **52 pruebas (`666` aserciones)** incluyendo:
  - [ContratoApiTest.php](../tests/Feature/ContratoApiTest.php)
  - [SinStoredProceduresContratoTest.php](../tests/Feature/SinStoredProceduresContratoTest.php) (flujo integral en SQLite)
  - [SpCrudAdapterTest.php](../tests/Unit/SpCrudAdapterTest.php) (operación exclusiva sobre los 127 SPs CRUD)
  - [SpSignaturesContractTest.php](../tests/Unit/SpSignaturesContractTest.php) (contrato estático contra las 127 firmas reales de `huakipromo`)
  - [OutParametersResponseTest.php](../tests/Unit/OutParametersResponseTest.php) (`callWithOuts`, `p_id_generado` y alias `p_*`)
  - [TuristaControllerTest.php](../tests/Unit/TuristaControllerTest.php) (`DELETE /v1/turista/cuenta` vía `sp_turistas_eliminar`)
- Para verificar los SPs instalados contra la BD configurada en `.env`:
  ```bash
  composer run test:procedures
  ```
