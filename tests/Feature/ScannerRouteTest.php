<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Container\Container;
use App\Core\Http\Request;
use App\Core\Router\Router;
use App\Routes\ApiRoutes;
use PHPUnit\Framework\TestCase;

final class ScannerRouteTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $container = new Container();
        $this->router = new Router($container);
        ApiRoutes::register($this->router);
    }

    public function testRutasDeScannerEntreganHtmlValido(): void
    {
        $uris = ['/scanner', '/validador', '/mostrador', '/v1/scanner'];

        foreach ($uris as $uri) {
            $req = Request::create('GET', $uri);
            $res = $this->router->dispatch($req);

            $this->assertSame(200, $res->getStatusCode(), "Fallo en uri: {$uri}");
            $this->assertStringContainsString('text/html', $res->getHeader('Content-Type') ?? '');
            $this->assertStringContainsString('Wayki Promos', $res->getBody());
            $this->assertStringContainsString('id="qr-reader"', $res->getBody());
            $this->assertStringContainsString('Validador de Cupones', $res->getBody());
        }
    }
}
