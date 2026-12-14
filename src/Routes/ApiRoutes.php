<?php

declare(strict_types=1);

namespace App\Routes;

use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\LoginController;
use App\Controllers\OpenApiController;
use App\Controllers\ScannerController;
use App\Core\Router\Router;
use App\Middleware\JwtAuthMiddleware;

class ApiRoutes
{
    /**
     * Registers all application routes into the Router.
     */
    public static function register(Router $router): void
    {
        // 1. Healthcheck, Documentación OpenAPI y Raíz (Público)
        foreach (['/', '/health', '/salud', '/status', '/api', '/api/health', '/api/salud'] as $uri) {
            $router->get($uri, [HealthController::class, 'check']);
        }
        $router->get('/openapi.yaml', [OpenApiController::class, 'spec']);
        $router->get('/docs', [OpenApiController::class, 'ui']);

        // 2. WebApp Lector QR & Validador de Mostrador (Público)
        foreach (['/scanner', '/validador', '/mostrador', '/canje-qr'] as $scannerUri) {
            $router->get($scannerUri, [ScannerController::class, 'index']);
        }

        // 3. Rutas directas de autenticación en raíz (respetando contrato y rate-limit)
        $router->post('/auth/google', [AuthController::class, 'googleLogin']);
        $router->post('/auth/login', [LoginController::class, 'ingresar']);
        $router->get('/auth/perfil', [AuthController::class, 'profile'], [JwtAuthMiddleware::class]);
        $router->get('/auth/me', [AuthController::class, 'profile'], [JwtAuthMiddleware::class]);
        $router->post('/auth/logout', [AuthController::class, 'logout']);

        // 4. Módulos bajo prefijo unificado /v1 y /api/v1
        foreach (['/v1', '/api/v1'] as $prefix) {
            $router->group($prefix, function (Router $groupRouter): void {
                foreach (['/salud', '/health', '/status'] as $healthUri) {
                    $groupRouter->get($healthUri, [HealthController::class, 'check']);
                }
                $groupRouter->get('/openapi.yaml', [OpenApiController::class, 'spec']);
                $groupRouter->get('/docs', [OpenApiController::class, 'ui']);

                // Acceso a la webapp de scanner bajo prefijo de versión
                foreach (['/scanner', '/validador', '/mostrador'] as $scannerUri) {
                    $groupRouter->get($scannerUri, [ScannerController::class, 'index']);
                }

                // Contrato Oficial de la API v1 (46 endpoints canónicos)
                ContratoRoutes::register($groupRouter);

                // Utilidades de sesión (/auth/perfil, /auth/me, /auth/logout);
                // /auth/google y /auth/login ya quedaron resueltas arriba por ContratoRoutes.
                AuthRoutes::register($groupRouter);

                // Rutas legacy retiradas por seguridad (sin control de rol):
                // TuristaRoutes, ComercioRoutes y AdminRoutes no se registran.
            });
        }
    }
}
