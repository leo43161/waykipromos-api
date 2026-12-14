<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Domain\Exceptions\NotFoundException;

final class OpenApiController
{
    /**
     * GET /openapi.yaml (y /v1/openapi.yaml, /api/v1/openapi.yaml)
     * Entrega la especificación OpenAPI 3.0.3 oficial del Contrato v1.
     */
    public function spec(Request $request): Response
    {
        $path = $this->resolveSpecPath();
        if ($path === null) {
            throw new NotFoundException('Especificación OpenAPI no disponible en el servidor.', 'NO_ENCONTRADO');
        }

        $yaml = (string) file_get_contents($path);

        return new Response(200, $yaml, [
            'Content-Type'        => 'application/yaml; charset=utf-8',
            'Content-Disposition' => 'inline; filename="openapi.yaml"',
            'Cache-Control'       => 'public, max-age=300',
        ]);
    }

    /**
     * GET /docs (y /v1/docs, /api/v1/docs)
     * Interfaz interactiva Swagger UI conectada al endpoint /openapi.yaml.
     */
    public function ui(Request $request): Response
    {
        $html = <<<'HTML'
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>API WaykiPromos · Documentación OpenAPI</title>
  <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css" />
  <style>
    body { margin: 0; background: #fafafa; }
    .topbar { display: none !important; }
  </style>
</head>
<body>
  <div id="swagger-ui"></div>
  <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js" crossorigin></script>
  <script>
    (function () {
      var specUrl = window.location.pathname.replace(/\/docs\/?$/, '/openapi.yaml');
      if (specUrl === window.location.pathname) {
        specUrl = 'openapi.yaml';
      }
      window.ui = SwaggerUIBundle({
        url: specUrl,
        dom_id: '#swagger-ui',
        deepLinking: true,
        persistAuthorization: true,
        docExpansion: 'list',
        filter: true
      });
    })();
  </script>
</body>
</html>
HTML;

        return new Response(200, $html, [
            'Content-Type'  => 'text/html; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    private function resolveSpecPath(): ?string
    {
        $root = dirname(__DIR__, 2);
        $candidates = [
            $root . '/doc/openapi.yaml',
            $root . '/public/openapi.yaml',
            $root . '/openapi.yaml',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
