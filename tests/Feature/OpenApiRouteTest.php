<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Container\Container;
use App\Core\Http\Request;
use App\Core\Middleware\Pipeline;
use App\Core\Router\Router;
use App\Middleware\CorsMiddleware;
use App\Middleware\ErrorHandlerMiddleware;
use App\Routes\ApiRoutes;
use PHPUnit\Framework\TestCase;

final class OpenApiRouteTest extends TestCase
{
    private Pipeline $pipeline;

    protected function setUp(): void
    {
        $container = new Container();
        $router = new Router($container);
        ApiRoutes::register($router);

        $this->pipeline = new Pipeline([
            new CorsMiddleware(),
            new ErrorHandlerMiddleware(),
        ], $router);
    }

    public function testOpenApiYamlEndpointRespondeSpecValidoEnTodasLasRutas(): void
    {
        foreach (['/openapi.yaml', '/v1/openapi.yaml', '/api/v1/openapi.yaml'] as $uri) {
            $res = $this->pipeline->handle(Request::create('GET', $uri));

            $this->assertSame(200, $res->getStatusCode(), "Falló URI: {$uri}");
            $this->assertStringContainsString('application/yaml', $res->getHeader('Content-Type') ?? '');
            $body = $res->getBody();
            $this->assertStringStartsWith('openapi: 3.0.3', $body);
            $this->assertStringContainsString('/auth/google:', $body);
            $this->assertStringContainsString('/panel/canjes/validar:', $body);
            $this->assertStringContainsString('motivo_estado:', $body);
            $this->assertStringContainsString('imagen_url:', $body);
        }
    }

    public function testDocsEndpointEntregaSwaggerUiHtml(): void
    {
        foreach (['/docs', '/v1/docs', '/api/v1/docs'] as $uri) {
            $res = $this->pipeline->handle(Request::create('GET', $uri));

            $this->assertSame(200, $res->getStatusCode(), "Falló URI: {$uri}");
            $this->assertStringContainsString('text/html', $res->getHeader('Content-Type') ?? '');
            $this->assertStringContainsString('SwaggerUIBundle', $res->getBody());
            $this->assertStringContainsString('/openapi.yaml', $res->getBody());
        }
    }
}
