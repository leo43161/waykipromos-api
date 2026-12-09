<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Config\Env;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Middleware\MiddlewareInterface;
use App\Core\Middleware\RequestHandlerInterface;

class CorsMiddleware implements MiddlewareInterface
{
    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $requestOrigin = $request->getHeader('origin');
        $allowedOrigin = self::resolveAllowedOrigin($requestOrigin);

        $headers = [
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS, HEAD',
            'Access-Control-Allow-Headers' => '*',
            'Access-Control-Max-Age'       => '86400',
        ];

        if ($allowedOrigin !== null) {
            $headers['Access-Control-Allow-Origin'] = $allowedOrigin;
            if ($allowedOrigin !== '*') {
                $headers['Access-Control-Allow-Credentials'] = 'true';
                $headers['Vary'] = 'Origin';
            }
        }

        if ($request->getMethod() === 'OPTIONS') {
            return Response::empty(204, $headers);
        }

        $response = $handler->handle($request);
        foreach ($headers as $key => $value) {
            $response = $response->withHeader($key, $value);
        }

        return $response;
    }

    /**
     * Si `CORS_ALLOWED_ORIGINS` está configurado (lista separada por comas), solo habilita orígenes autorizados.
     * Si no está configurado o es `*`, mantiene compatibilidad abierta para desarrollo/tests.
     */
    public static function resolveAllowedOrigin(?string $requestOrigin): ?string
    {
        $configured = trim((string) Env::get('CORS_ALLOWED_ORIGINS', ''));
        if ($configured === '' || $configured === '*') {
            return ($requestOrigin !== null && $requestOrigin !== '') ? $requestOrigin : '*';
        }

        if ($requestOrigin === null || $requestOrigin === '') {
            return null;
        }

        $allowed = array_values(array_filter(array_map('trim', explode(',', $configured))));
        foreach ($allowed as $entry) {
            if ($entry === '*' || strcasecmp($entry, $requestOrigin) === 0) {
                return $requestOrigin;
            }
        }

        return null;
    }
}
