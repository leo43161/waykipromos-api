# API — backend PHP de Wayki Promo (`waykipromos-api`)

Leé también `README.md` y `doc/ENDPOINTS_Y_TRAZABILIDAD.md` (contrato v1 de 46 endpoints y operación en `huakipromo`).

- **Stack:** PHP 8.4+ / 8.5 puro con Composer (`vendor/autoload.php`, PSR-4 `App\`, sin framework). Todo entra por `public/index.php`.
- **Deploy cPanel (`.github/workflows/deploy.yml`):** `php -l` → `composer install --no-dev` → ZIP con `public/*`, `src/` y `vendor/` → FTP a `/api/` → `deploy/descomprimir.php` (nunca commitear el secreto real).
- **Entorno:** `.env` fuera de `public_html` (`/home/CUENTA/.env.waykipromo`, ignorado en git). En producción configurar `UPLOADS_DIR`, `UPLOADS_URL`, `GOOGLE_CLIENT_ID`, `APP_ENV=production`, `APP_DEBUG=false`, `CORS_ALLOWED_ORIGINS`. En local `composer start` (`http://127.0.0.1:3001`).
- **Base de datos (`huakipromo`):** `huakiuser` tiene únicamente `GRANT EXECUTE` sobre **127 SPs CRUD instalados** (sin `SELECT`/`INSERT`/`UPDATE` directo sobre tablas). La API opera vía `SchemaInspector` + `SpCrudAdapter` + `LocalStore` (`storage/`), y adoptará automáticamente SPs del contrato si se instalan en el futuro.
- **Seguridad:** validación de `aud === GOOGLE_CLIENT_ID` (`401 TOKEN_GOOGLE_INVALIDO`), `RoleMiddleware` en vivo (fail-closed), rate-limit de login, rutas legacy retiradas (`/admin/*`, `/comercio/*` → `404`), y canje/emisión atómicos con `LocalStore::withLock()`.
- **Pruebas:** `./vendor/bin/phpunit` (`37` tests, `325` aserciones, `0` deprecaciones en PHP 8.5).
