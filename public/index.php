<?php

declare(strict_types=1);

// Verificación y carga del autoloader (soporte dual local y cPanel extraído)
$projectRoot = dirname(__DIR__);
$autoloadCandidates = [
    __DIR__ . '/vendor/autoload.php',
    $projectRoot . '/vendor/autoload.php',
];

$autoloadPath = null;
foreach ($autoloadCandidates as $candidate) {
    if (file_exists($candidate)) {
        $autoloadPath = $candidate;
        break;
    }
}

if ($autoloadPath === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok'    => false,
        'error' => [
            'codigo'  => 'FALTA_AUTOLOADER',
            'mensaje' => 'Falta el autoloader de Composer (vendor/autoload.php). Ejecutar composer dump-autoload.',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

require_once $autoloadPath;

date_default_timezone_set('America/Argentina/Tucuman');

use App\Config\Env;
use App\Core\Container\Container;
use App\Core\Http\Request;
use App\Core\Middleware\Pipeline;
use App\Core\Router\Router;
use App\Middleware\CorsMiddleware;
use App\Middleware\ErrorHandlerMiddleware;
use App\Middleware\FileLoggerMiddleware;
use App\Middleware\RateLimiterMiddleware;
use App\Routes\ApiRoutes;

// 1. Cargar variables de entorno buscando en ubicaciones seguras (Alternativa A: fuera de public_html)
// En cPanel: __DIR__ es /home/<user>/public_html/waykipromo/api
// dirname(__DIR__, 3) es /home/<user>/ (fuera de public_html, 100% blindado contra acceso web)
$cpanelHome = dirname(__DIR__, 3);
$envCandidates = [
    $cpanelHome . '/.env.waykipromo',
    $cpanelHome . '/.env',
    dirname(__DIR__, 2) . '/.env.waykipromo',
    dirname(__DIR__, 2) . '/.env',
    dirname(__DIR__, 1) . '/.env.waykipromo',
    dirname(__DIR__, 1) . '/.env',
    $projectRoot . '/.env',
    __DIR__ . '/.env',
];

foreach ($envCandidates as $candidate) {
    if (file_exists($candidate)) {
        Env::load($candidate);
        break;
    }
}

$isDebug = Env::get('APP_DEBUG', false) === true;
if (!$isDebug) {
    @ini_set('display_errors', '0');
}

// Cabeceras CORS respetando CORS_ALLOWED_ORIGINS (si está configurado)
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? null;
$activeOrigin = CorsMiddleware::resolveAllowedOrigin(is_string($requestOrigin) ? $requestOrigin : null);

if (!headers_sent()) {
    if ($activeOrigin !== null) {
        header("Access-Control-Allow-Origin: {$activeOrigin}");
        if ($activeOrigin !== '*') {
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
        }
    }
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS, HEAD');
    header('Access-Control-Allow-Headers: *');
    header('Access-Control-Max-Age: 86400');
}

// Responder inmediatamente a peticiones preflight OPTIONS
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Captura de errores fatales de bajo nivel
register_shutdown_function(function () use ($activeOrigin, $isDebug): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log(sprintf('[Fatal PHP Error] %s in %s:%d', $error['message'], $error['file'], $error['line']));
        if (!headers_sent()) {
            http_response_code(500);
            if ($activeOrigin !== null && $activeOrigin !== '') {
                header("Access-Control-Allow-Origin: {$activeOrigin}");
                if ($activeOrigin !== '*') {
                    header('Access-Control-Allow-Credentials: true');
                    header('Vary: Origin');
                }
            }
            header('Content-Type: application/json; charset=utf-8');
        }
        $payload = [
            'codigo'  => 'ERROR_FATAL_PHP',
            'mensaje' => $isDebug
                ? 'Error fatal en runtime PHP: ' . $error['message']
                : 'Ocurrió un error interno en el servidor.',
        ];
        if ($isDebug) {
            $payload['detalles'] = [
                'file' => $error['file'],
                'line' => $error['line'],
            ];
        }
        echo json_encode([
            'ok'    => false,
            'error' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

try {
    // 2. Inicializar Contenedor DI
    $container = new Container();

    // 3. Configurar Enrutador y registrar módulos de rutas
    $router = new Router($container);
    ApiRoutes::register($router);

    // 4. Pipeline y Despacho (FileLoggerMiddleware antes de ErrorHandlerMiddleware para registrar códigos 4xx reales)
    $pipeline = new Pipeline([
        new CorsMiddleware(),
        new FileLoggerMiddleware(),
        new ErrorHandlerMiddleware(),
        new RateLimiterMiddleware(),
    ], $router);

    $request = Request::createFromGlobals();
    $response = $pipeline->handle($request);
    $response->send();
} catch (\Throwable $e) {
    error_log(sprintf('[Bootstrap Error] %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));
    if (!headers_sent()) {
        http_response_code(500);
        if ($activeOrigin !== null && $activeOrigin !== '') {
            header("Access-Control-Allow-Origin: {$activeOrigin}");
            if ($activeOrigin !== '*') {
                header('Access-Control-Allow-Credentials: true');
                header('Vary: Origin');
            }
        }
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'ok'    => false,
        'error' => [
            'codigo'  => 'ERROR_INICIALIZACION_API',
            'mensaje' => $isDebug
                ? 'Fallo crítico al inicializar la API: ' . $e->getMessage()
                : 'No se pudo inicializar el servicio en este momento.',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
