<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\Request;
use App\Core\Http\Response;

final class ScannerController
{
    /**
     * Entrega la WebApp del lector QR y validador de cupones para el mostrador comercial.
     */
    public function index(Request $request): Response
    {
        $filePath = dirname(__DIR__, 2) . '/public/scanner/index.html';

        if (!file_exists($filePath)) {
            return new Response(404, 'Scanner view not found', ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $html = (string) file_get_contents($filePath);

        return new Response(200, $html, [
            'Content-Type'  => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
