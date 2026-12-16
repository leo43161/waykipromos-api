<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\TuristaController;
use App\Core\Http\Request;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\UnauthorizedException;
use PHPUnit\Framework\TestCase;

final class TuristaControllerTest extends TestCase
{
    public function testBorrarCuentaInvocaSoloSpTuristasEliminar(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);
        $mockSp->expects($this->once())
            ->method('call')
            ->with('sp_turistas_eliminar', [42])
            ->willReturn([]);

        $mockSp->expects($this->never())->method('callSingle');
        $mockSp->expects($this->never())->method('callWithOut');

        $controller = new TuristaController($mockSp);
        $request = Request::create('DELETE', '/v1/turista/cuenta')
            ->withAttribute('user', ['turistas_id' => 42, 'rol' => 'turista']);

        $response = $controller->borrarCuenta($request);
        $body = json_decode($response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['ok']);
        $this->assertSame('Borramos tu cuenta y tus datos personales.', $body['data']['mensaje']);
    }

    public function testBorrarCuentaRechazaSiNoHayTuristasId(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);
        $mockSp->expects($this->never())->method('call');

        $controller = new TuristaController($mockSp);
        $request = Request::create('DELETE', '/v1/turista/cuenta')
            ->withAttribute('user', ['rol' => 'turista']);

        $this->expectException(UnauthorizedException::class);
        $controller->borrarCuenta($request);
    }
}
