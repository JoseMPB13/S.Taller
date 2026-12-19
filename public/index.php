<?php
/**
 * Front Controller del Sistema de Gestión de Taller Mecánico
 * Inicializa el cargador de clases (Autoloader) y arranca la aplicación.
 */

// Configuración segura por defecto antes de cargar entorno
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

// Definir constante del directorio raíz de la aplicación
define('ROOT_PATH', dirname(__DIR__));

// Cargar la configuración y variables de entorno antes de definir constantes
require_once ROOT_PATH . '/config/config.php';

// Habilitar visualización de errores únicamente en desarrollo o modo debug explícito
$appEnv = strtolower(trim((string)(getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'production'))));
$appDebugRaw = strtolower(trim((string)(getenv('APP_DEBUG') !== false ? getenv('APP_DEBUG') : ($_ENV['APP_DEBUG'] ?? 'false'))));
$isDebug = ($appEnv === 'development' || $appEnv === 'dev' || in_array($appDebugRaw, ['1', 'true', 'yes', 'on'], true));

if (!defined('APP_ENV')) {
    define('APP_ENV', $appEnv);
}
if (!defined('APP_DEBUG')) {
    define('APP_DEBUG', $isDebug);
}

if ($isDebug) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Manejador global de excepciones para evitar fuga de detalles internos en producción
set_exception_handler(function (\Throwable $exception) use ($isDebug) {
    error_log(sprintf(
        '[%s] Uncaught %s: %s in %s:%d',
        date('Y-m-d H:i:s'),
        get_class($exception),
        $exception->getMessage(),
        $exception->getFile(),
        $exception->getLine()
    ));

    if (!headers_sent()) {
        http_response_code(500);
    }

    $acceptHeader = $_SERVER['HTTP_ACCEPT'] ?? '';
    $isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $wantsJson = $isAjax || strpos($acceptHeader, 'application/json') !== false;

    if ($wantsJson) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        $payload = ['error' => 'Error interno del servidor. Intente nuevamente más tarde.'];
        if ($isDebug) {
            $payload['debug'] = $exception->getMessage();
        }
        echo json_encode($payload);
        exit(1);
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo "<h1>500 - Error interno del servidor</h1>";
    if ($isDebug) {
        echo "<p>" . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . "</p>";
    } else {
        echo "<p>Ocurrió un error inesperado al procesar la solicitud. Intente nuevamente más tarde.</p>";
    }
    exit(1);
});

// Determinar la URL base de forma dinámica y segura
if (getenv('BASE_URL') !== false) {
    $baseUrl = trim(getenv('BASE_URL'), '"\' ');
} elseif (getenv('APACHE_DOCUMENT_ROOT') !== false || file_exists('/.dockerenv')) {
    $baseUrl = '';
} else {
    $baseUrl = '/taller';
}
define('BASE_URL', $baseUrl);

// Registrar spl_autoload_register para el cargador de clases automático (Autoloader)
spl_autoload_register(function ($class) {
    // 1. Mapeo de Namespaces a Directorios Físicos
    // Ejemplo: App\Controllers\HomeController -> ROOT_PATH/app/controllers/HomeController.php
    if (strpos($class, 'App\\') === 0) {
        $relativeClass = substr($class, 4);
        // Desglosamos por subcarpetas (ej: Controllers/HomeController -> app/controllers/HomeController.php)
        $parts = explode('\\', $relativeClass);
        // Buscamos convertir la primera carpeta del namespace a minúsculas
        // (por ejemplo: Controllers -> controllers, Models -> models, Views -> views)
        if (count($parts) > 0) {
            $parts[0] = strtolower($parts[0]);
        }
        $relativePath = implode(DIRECTORY_SEPARATOR, $parts);
        $file = ROOT_PATH . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . $relativePath . '.php';
        
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }

    // 2. Mapeo de Config\ a /config
    if (strpos($class, 'Config\\') === 0) {
        $relativeClass = substr($class, 7);
        $file = ROOT_PATH . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }

    // 3. Fallback: Búsqueda directa en carpetas para compatibilidad sin namespaces
    $directories = [
        ROOT_PATH . '/app/controllers/',
        ROOT_PATH . '/app/models/',
        ROOT_PATH . '/config/'
    ];

    foreach ($directories as $directory) {
        $file = $directory . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
            return;
        }
    }
});

// Enrutamiento simple (Front Controller Routing)
$url = isset($_GET['url']) ? rtrim($_GET['url'], '/') : 'dashboard';
$urlParts = explode('/', $url);

$currentRoute = strtolower($urlParts[0] ?? 'dashboard');

// 1. Inicializar sesión de forma segura
\App\Helpers\AuthHelper::initSession();

// 2. Control de Acceso (Middleware Global): Solo la ruta 'login' es pública
$publicRoutes = ['login'];
if (!in_array($currentRoute, $publicRoutes)) {
    \App\Helpers\AuthHelper::requireLogin();
}

// 3. Determinar el controlador
$controllerName = 'Usuarios';
if (!empty($urlParts[0])) {
    $controllerName = ucfirst($urlParts[0]);
}

// Mapear el nombre a la clase del controlador
if ($controllerName === 'Login' || $controllerName === 'Logout' || $controllerName === 'Auth') {
    $controllerClass = 'App\\Controllers\\AuthController';
    // Forzar la acción según la URL amigable
    if (strtolower($controllerName) === 'login') {
        $action = 'login';
    } elseif (strtolower($controllerName) === 'logout') {
        $action = 'logout';
    } else {
        $action = isset($urlParts[1]) && !empty($urlParts[1]) ? $urlParts[1] : 'login';
    }
} else {
    if ($controllerName === 'Dashboard') {
        $controllerClass = 'App\\Controllers\\DashboardController';
    } elseif ($controllerName === 'Usuarios' || $controllerName === 'Users' || $controllerName === 'Usuario') {
        $controllerClass = 'App\\Controllers\\UserController';
    } elseif ($controllerName === 'Clientes' || $controllerName === 'Clients' || $controllerName === 'Cliente') {
        $controllerClass = 'App\\Controllers\\ClientController';
    } elseif ($controllerName === 'Autos' || $controllerName === 'Cars' || $controllerName === 'Car' || $controllerName === 'Auto') {
        $controllerClass = 'App\\Controllers\\CarController';
    } elseif ($controllerName === 'Trabajadores' || $controllerName === 'Workers' || $controllerName === 'Worker' || $controllerName === 'Trabajador') {
        $controllerClass = 'App\\Controllers\\WorkerController';
    } elseif ($controllerName === 'Inventario' || $controllerName === 'Inventory') {
        $controllerClass = 'App\\Controllers\\InventoryController';
    } elseif ($controllerName === 'Servicios' || $controllerName === 'Services' || $controllerName === 'Servicio' || $controllerName === 'Service') {
        $controllerClass = 'App\\Controllers\\ServiceController';
    } elseif ($controllerName === 'Ordenes' || $controllerName === 'Ot' || $controllerName === 'Workorders') {
        $controllerClass = 'App\\Controllers\\WorkOrderController';
    } else {
        $controllerClass = 'App\\Controllers\\' . $controllerName . 'Controller';
    }
    
    // Determinar la acción (método)
    $action = 'index';
    if (isset($urlParts[1]) && !empty($urlParts[1])) {
        $action = $urlParts[1];
    }
}

// Parámetros adicionales
$params = array_slice($urlParts, 2);

// Instanciar y ejecutar
if (class_exists($controllerClass)) {
    $controllerInstance = new $controllerClass();
    if (method_exists($controllerInstance, $action)) {
        call_user_func_array([$controllerInstance, $action], $params);
    } else {
        http_response_code(404);
        echo "<h1>404 - Acción no encontrada</h1>";
        if ($isDebug) {
            $safeAction = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
            $safeClass = htmlspecialchars($controllerClass, ENT_QUOTES, 'UTF-8');
            echo "<p>La acción '{$safeAction}' no existe en el controlador '{$safeClass}'.</p>";
        } else {
            echo "<p>El recurso solicitado no se encuentra disponible.</p>";
        }
    }
} else {
    http_response_code(404);
    echo "<h1>404 - Recurso no encontrado</h1>";
    if ($isDebug) {
        $safeClass = htmlspecialchars($controllerClass, ENT_QUOTES, 'UTF-8');
        echo "<p>El controlador '{$safeClass}' no se encuentra en el sistema.</p>";
    } else {
        echo "<p>El recurso solicitado no se encuentra disponible.</p>";
    }
}
