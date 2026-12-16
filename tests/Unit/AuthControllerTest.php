<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\AuthController;
use App\Core\Http\Request;
use App\Database\StoredProcedureCaller;
use App\Domain\Exceptions\ConflictException;
use App\Domain\Exceptions\ForbiddenException;
use App\Services\GoogleAuthService;
use App\Services\JwtService;
use PHPUnit\Framework\TestCase;

class AuthControllerTest extends TestCase
{
    public function testGoogleLoginCreatesNewTuristaWithTenParametersIncludingTyc(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);
        $mockGoogleAuth = $this->createMock(GoogleAuthService::class);
        $jwt = new JwtService();

        $mockGoogleAuth->method('verifyIdToken')->willReturn([
            'sub'         => 'google_sub_12345',
            'email'       => 'turista@prueba.com',
            'name'        => 'Juan Perez',
            'given_name'  => 'Juan',
            'family_name' => 'Perez',
            'picture'     => 'https://lh3.googleusercontent.com/foto.jpg',
        ]);

        // 1. Simular que no existe en BD
        $mockSp->expects($this->once())
            ->method('callSingle')
            ->with('sp_turistas_obtener_por_google_sub', ['google_sub_12345'])
            ->willReturn(null);

        // 2. Verificar que sp_turistas_crear recibe los 10 parámetros IN vigentes (incluyendo p_tyc)
        $mockSp->expects($this->once())
            ->method('callWithOut')
            ->with(
                'sp_turistas_crear',
                $this->callback(function (array $params) {
                    $this->assertCount(10, $params, 'sp_turistas_crear debe recibir exactamente 10 parámetros IN (con p_tyc)');
                    $this->assertSame('google_sub_12345', $params[0]); // p_google_sub
                    $this->assertSame('turista@prueba.com', $params[1]); // p_email
                    $this->assertSame(1, $params[2]); // p_email_verified
                    $this->assertSame('Juan Perez', $params[3]); // p_nombre_completo
                    $this->assertSame('https://lh3.googleusercontent.com/foto.jpg', $params[4]); // p_foto_url
                    $this->assertSame('Juan', $params[5]); // p_nombre
                    $this->assertSame('Perez', $params[6]); // p_apellido
                    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $params[7]); // p_creado_en
                    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $params[8]); // p_ultimo_acceso
                    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $params[9]); // p_tyc
                    return true;
                })
            )
            ->willReturn('101');

        $controller = new AuthController($mockSp, $jwt, $mockGoogleAuth);
        $request = new Request('POST', '/api/v1/auth/google', [], ['id_token' => 'valid_token']);

        $response = $controller->googleLogin($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertTrue($body['ok']);
        $this->assertSame(101, $body['data']['turista']['id']);
        $this->assertNotEmpty($body['data']['turista']['tyc_aceptado_el']);
        $this->assertNotEmpty($body['data']['token']);
    }

    public function testGoogleLoginExistingTuristaUpdatesLastAccess(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);
        $mockGoogleAuth = $this->createMock(GoogleAuthService::class);
        $jwt = new JwtService();

        $mockGoogleAuth->method('verifyIdToken')->willReturn([
            'sub'         => 'google_sub_existing',
            'email'       => 'turista.existente@prueba.com',
            'name'        => 'Maria Gomez',
            'given_name'  => 'Maria',
            'family_name' => 'Gomez',
            'picture'     => 'https://lh3.googleusercontent.com/foto2.jpg',
        ]);

        // Simular que el turista ya existe
        $mockSp->expects($this->once())
            ->method('callSingle')
            ->with('sp_turistas_obtener_por_google_sub', ['google_sub_existing'])
            ->willReturn(['turistas_id' => 55]);

        // sp_turistas_crear NO debe llamarse
        $mockSp->expects($this->never())->method('callWithOut');

        // sp_turistas_actualizar DEBE llamarse para registrar p_ultimo_acceso
        $mockSp->expects($this->once())
            ->method('call')
            ->with(
                'sp_turistas_actualizar',
                $this->callback(function (array $params) {
                    $this->assertCount(11, $params, 'sp_turistas_actualizar debe recibir 11 parámetros');
                    $this->assertSame(55, $params[0]); // p_turistas_id
                    $this->assertSame('google_sub_existing', $params[1]); // p_google_sub
                    $this->assertSame('turista.existente@prueba.com', $params[2]); // p_email
                    $this->assertSame(1, $params[3]); // p_email_verified
                    $this->assertSame('Maria Gomez', $params[4]); // p_nombre_completo
                    $this->assertSame('https://lh3.googleusercontent.com/foto2.jpg', $params[5]); // p_foto_url
                    $this->assertSame('Maria', $params[6]); // p_nombre
                    $this->assertSame('Gomez', $params[7]); // p_apellido
                    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $params[8]); // p_ultimo_acceso
                    $this->assertSame(1, $params[9]); // p_activo
                    $this->assertSame(0, $params[10]); // p_borrado
                    return true;
                })
            )
            ->willReturn([]);

        $controller = new AuthController($mockSp, $jwt, $mockGoogleAuth);
        $request = new Request('POST', '/api/v1/auth/google', [], ['id_token' => 'valid_token']);

        $response = $controller->googleLogin($request);

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertTrue($body['ok']);
        $this->assertSame(55, $body['data']['turista']['id']);
    }

    public function testGoogleLoginReactivaTuristaBorradoSinDevolver403(): void
    {
        $mockSp = $this->createMock(StoredProcedureCaller::class);
        $mockGoogleAuth = $this->createStub(GoogleAuthService::class);
        $jwt = new JwtService();

        $mockGoogleAuth->method('verifyIdToken')->willReturn([
            'sub'         => 'google_sub_borrado',
            'email'       => 'borrado@prueba.com',
            'name'        => 'Pedro Paz',
            'given_name'  => 'Pedro',
            'family_name' => 'Paz',
            'picture'     => '',
        ]);

        $mockSp->expects($this->once())
            ->method('callSingle')
            ->with('sp_turistas_obtener_por_google_sub', ['google_sub_borrado'])
            ->willReturn(['turistas_id' => 77, 'activo' => 0, 'borrado' => 1]);

        $mockSp->expects($this->once())
            ->method('call')
            ->with(
                'sp_turistas_actualizar',
                $this->callback(static fn (array $p): bool => $p[0] === 77 && $p[9] === 1 && $p[10] === 0)
            )
            ->willReturn([]);

        $controller = new AuthController($mockSp, $jwt, $mockGoogleAuth);
        $response = $controller->googleLogin(new Request('POST', '/api/v1/auth/google', [], ['id_token' => 'ok']));

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertSame(77, $body['data']['turista']['id']);
    }

    public function testGoogleLoginRechazaTuristaSuspendidoNoBorrado(): void
    {
        $mockSp = $this->createStub(StoredProcedureCaller::class);
        $mockGoogleAuth = $this->createStub(GoogleAuthService::class);
        $jwt = new JwtService();

        $mockGoogleAuth->method('verifyIdToken')->willReturn([
            'sub'   => 'google_sub_susp',
            'email' => 'susp@prueba.com',
            'name'  => 'Suspendido',
        ]);

        $mockSp->method('callSingle')
            ->willReturn(['turistas_id' => 88, 'activo' => 0, 'borrado' => 0]);

        $controller = new AuthController($mockSp, $jwt, $mockGoogleAuth);
        $this->expectException(ForbiddenException::class);
        $controller->googleLogin(new Request('POST', '/api/v1/auth/google', [], ['id_token' => 'ok']));
    }

    public function testGoogleLoginReactivaSiSpCrearChocaConTuristaBorrado(): void
    {
        $mockSp = $this->createStub(StoredProcedureCaller::class);
        $mockGoogleAuth = $this->createStub(GoogleAuthService::class);
        $jwt = new JwtService();

        $mockGoogleAuth->method('verifyIdToken')->willReturn([
            'sub'   => 'google_sub_dup_borrado',
            'email' => 'dup@prueba.com',
            'name'  => 'Laura',
        ]);

        $mockSp->method('callSingle')
            ->willReturn(null);

        $mockSp->method('callWithOut')
            ->willThrowException(new ConflictException('Duplicado', 'REGISTRO_DUPLICADO'));

        $updated = false;
        $mockSp->method('call')->willReturnCallback(static function (string $sp, array $params) use (&$updated): array {
            if ($sp === 'sp_turistas_obtener' && $params === [0]) {
                return [
                    ['turistas_id' => 91, 'google_sub' => 'google_sub_dup_borrado', 'borrado' => 1, 'activo' => 0],
                ];
            }
            if ($sp === 'sp_turistas_actualizar' && $params[0] === 91 && $params[9] === 1 && $params[10] === 0) {
                $updated = true;
                return [];
            }
            return [];
        });

        $controller = new AuthController($mockSp, $jwt, $mockGoogleAuth);
        $response = $controller->googleLogin(new Request('POST', '/api/v1/auth/google', [], ['id_token' => 'ok']));

        $this->assertTrue($updated);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        $this->assertSame(91, $body['data']['turista']['id']);
    }
}
