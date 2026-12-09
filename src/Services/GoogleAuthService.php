<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Domain\Exceptions\UnauthorizedException;
use Throwable;

class GoogleAuthService
{
    /**
     * Verifies a Google ID token and returns its verified claims.
     *
     * @param string $idToken
     * @return array<string, mixed>
     * @throws UnauthorizedException
     */
    public function verifyIdToken(string $idToken): array
    {
        if (trim($idToken) === '') {
            throw new UnauthorizedException('Token de Google ausente', 'GOOGLE_TOKEN_REQUERIDO');
        }

        // Endpoint oficial de validación de tokens de Google OAuth
        $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken);

        try {
            $response = $this->fetchTokenInfo($url);
            if ($response === false) {
                throw new UnauthorizedException('Error de comunicación con los servidores de autenticación de Google', 'GOOGLE_SERVICE_ERROR');
            }

            $claims = json_decode($response, true);
            if (!is_array($claims) || isset($claims['error_description']) || !isset($claims['sub'])) {
                $msg = $claims['error_description'] ?? 'Token de Google inválido o caducado';
                throw new UnauthorizedException($msg, 'TOKEN_GOOGLE_INVALIDO');
            }

            // El token tiene que ser de Wayki Promo: tokeninfo valida firma y vencimiento, no para qué app se emitió.
            $clientId = trim((string) Env::get('GOOGLE_CLIENT_ID', ''));
            if ($clientId === '' || ($claims['aud'] ?? '') !== $clientId) {
                throw new UnauthorizedException('Ese ingreso de Google no es de Wayki Promo.', 'TOKEN_GOOGLE_INVALIDO');
            }

            return $claims;
        } catch (UnauthorizedException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new UnauthorizedException('Fallo al validar credencial de Google: ' . $e->getMessage(), 'GOOGLE_VALIDACION_FALLIDA', null, $e);
        }
    }

    protected function fetchTokenInfo(string $url): string|false
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]);

        return @file_get_contents($url, false, $context);
    }
}
