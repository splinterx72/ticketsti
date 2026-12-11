<?php

declare(strict_types=1);

/**
 * Front Controller — Mesa de Ayuda TI / Control de Resguardos GECA
 *
 * Todas las peticiones amigables llegan aquí gracias al .htaccess.
 */

use App\Config\Database;
use App\Controllers\MesaController;
use App\Controllers\ReasignacionController;
use App\Controllers\AutorizacionController;
use App\Controllers\ContratoController;
use App\Controllers\ImportarController;
use App\Controllers\ResguardoController;
use App\Controllers\CategoriaController;
use App\Controllers\AdminLocalController;
use App\Controllers\AuthController;
use App\Controllers\AvisoController;
use App\Controllers\ZonaController;
use App\Controllers\SlaController;
use App\Controllers\BitLockerController;
use App\Controllers\CuentaController;
use App\Controllers\DashboardController;
use App\Controllers\EquipoController;
use App\Controllers\GarantiaController;
use App\Controllers\ModuloController;
use App\Controllers\CorreoController;
use App\Controllers\PlantillaController;
use App\Controllers\DelegacionController;
use App\Controllers\FormatoController;
use App\Controllers\FormatoAdminController;
use App\Controllers\DiagnosticoController;
use App\Controllers\TicketBorradoController;
use App\Controllers\VersionController;
use App\Controllers\GecaController;
use App\Controllers\InstallController;
use App\Controllers\InstalacionController;
use App\Controllers\InstallerController;
use App\Controllers\InventarioController;
use App\Controllers\RegistroController;
use App\Controllers\SupervisorController;
use App\Controllers\ReporteController;
use App\Controllers\TicketController;
use App\Controllers\TareaController;
use App\Controllers\TiController;
use App\Controllers\UsuarioController;
use App\Controllers\VerificacionController;
use App\Core\Autoloader;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Router;
use App\Core\Session;
use App\Core\View;

// Solo desarrollo local (php -S localhost:8080 index.php): sirve /assets tal cual.
if (PHP_SAPI === 'cli-server') {
    $staticPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (str_starts_with($staticPath, '/assets/') && is_file(__DIR__ . $staticPath)) {
        return false;
    }
}

define('ROOT_PATH', __DIR__);
define('STORAGE_PATH', ROOT_PATH . '/storage');

// --- Versión mínima de PHP ---------------------------------------------------
if (PHP_VERSION_ID < 80300) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Se requiere PHP 8.3 o superior. Selecciónalo en cPanel > "MultiPHP Manager".';
    exit;
}

// --- Configuración ------------------------------------------------------------
// Sin config/config.php el sistema entra en MODO INSTALACIÓN: solo responde el
// asistente /instalacion y se usan los valores por defecto de config.example.php.
$configFile = ROOT_PATH . '/config/config.php';
$installMode = !is_file($configFile);
/** @var array<string, mixed> $config */
$config = require ($installMode ? ROOT_PATH . '/config/config.example.php' : $configFile);
if ($installMode) {
    $config['app']['env'] = 'production';
    $config['session']['secure'] = null;
}
$GLOBALS['__app_config'] = $config;
$GLOBALS['__install_mode'] = $installMode;

$isProduction = ($config['app']['env'] ?? 'production') === 'production';
$timezone = (string) ($config['app']['timezone'] ?? 'America/Mexico_City');

date_default_timezone_set($timezone);
mb_internal_encoding('UTF-8');

// --- Errores: nunca al navegador en producción --------------------------------
error_reporting(E_ALL);
ini_set('display_errors', $isProduction ? '0' : '1');
ini_set('log_errors', '1');
if (is_dir(STORAGE_PATH . '/logs') && is_writable(STORAGE_PATH . '/logs')) {
    ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');
}
header_remove('X-Powered-By');

// --- Autoload sin Composer ----------------------------------------------------
require ROOT_PATH . '/src/Core/Autoloader.php';
Autoloader::register('App', ROOT_PATH . '/src');
require ROOT_PATH . '/src/Core/helpers.php';

// --- Servicios base -----------------------------------------------------------
if (!$installMode) {
    Database::configure((array) ($config['db'] ?? []), $timezone);
}
Session::start((array) ($config['session'] ?? []), STORAGE_PATH . '/sessions');
View::setPath(ROOT_PATH . '/src/Views');

// --- Rutas --------------------------------------------------------------------
$router = new Router();

// Asistente de instalación (se auto-bloquea en cuanto existe config/config.php).
$router->get('/instalacion', [InstallerController::class, 'requirements']);
$router->post('/instalacion/clave', [InstallerController::class, 'verifyKey']);
$router->get('/instalacion/base-datos', [InstallerController::class, 'database']);
$router->post('/instalacion/base-datos', [InstallerController::class, 'saveDatabase']);
$router->get('/instalacion/sitio', [InstallerController::class, 'site']);
$router->post('/instalacion/sitio', [InstallerController::class, 'saveSite']);
$router->get('/instalacion/administrador', [InstallerController::class, 'admin']);
$router->post('/instalacion/administrador', [InstallerController::class, 'saveAdmin']);
$router->get('/instalacion/confirmar', [InstallerController::class, 'confirm']);
$router->post('/instalacion/ejecutar', [InstallerController::class, 'run']);
$router->get('/instalacion/finalizado', [InstallerController::class, 'finished']);
$router->post('/instalacion/config', [InstallerController::class, 'downloadConfig']);

if (!$installMode) {
    $router->get('/', [DashboardController::class, 'index']);

    $router->get('/login', [AuthController::class, 'showLogin']);
    $router->post('/login', [AuthController::class, 'login']);
    $router->post('/logout', [AuthController::class, 'logout']);

    // Alta del primer admin cuando config.php se creó a mano (sin asistente).
    $router->get('/instalar', [InstallController::class, 'show']);
    $router->post('/instalar', [InstallController::class, 'store']);

    // Auto-registro por ficha.
    $router->get('/registro', [RegistroController::class, 'showFicha']);
    $router->post('/registro', [RegistroController::class, 'lookupFicha']);
    $router->get('/registro/completar', [RegistroController::class, 'showCompletar']);
    $router->post('/registro/completar', [RegistroController::class, 'completar']);

    // Contraseña de admin local (pantalla de bloqueo).
    $router->get('/admin-local', [AdminLocalController::class, 'show']);
    $router->post('/admin-local', [AdminLocalController::class, 'store']);

    // Verificación del correo de la empresa.
    $router->get('/verificar-correo', [VerificacionController::class, 'show']);
    $router->post('/verificar-correo', [VerificacionController::class, 'send']);
    $router->get('/verificar/{token}', [VerificacionController::class, 'confirm']);
    // Autorización del jefe para una reasignación de equipo (enlace del correo, sin sesión).
    $router->get('/reasignacion/{token}', [AutorizacionController::class, 'show']);
    $router->post('/reasignacion/{token}', [AutorizacionController::class, 'responder']);
    $router->post('/verificar/{token}', [VerificacionController::class, 'verify']);

    // Portal del trabajador.
    $router->get('/tickets', [TicketController::class, 'index']);
    $router->get('/tickets/nuevo', [TicketController::class, 'create']);
    $router->post('/tickets', [TicketController::class, 'store']);
    $router->get('/tickets/{id}', [TicketController::class, 'show']);
    $router->post('/tickets/{id}/comentarios', [TicketController::class, 'comment']);
    $router->post('/equipos/{id}/principal', [EquipoController::class, 'setPrincipal']);

    // Tareas del supervisor a sus agentes.
    $router->get('/tareas', [TareaController::class, 'index']);
    $router->get('/tareas/nueva', [TareaController::class, 'create']);
    $router->post('/tareas/nueva', [TareaController::class, 'store']);
    $router->get('/tareas/{id}', [TareaController::class, 'show']);
    $router->get('/tareas/{id}/editar', [TareaController::class, 'edit']);
    $router->post('/tareas/{id}/editar', [TareaController::class, 'update']);
    $router->get('/tareas/archivo/{id}', [TareaController::class, 'archivo']);
    $router->post('/tareas/asignacion/{id}/iniciar', [TareaController::class, 'iniciar']);
    $router->post('/tareas/asignacion/{id}/entregar', [TareaController::class, 'entregar']);
    $router->post('/tareas/asignacion/{id}/reportar', [TareaController::class, 'reportar']);
    $router->post('/tareas/asignacion/{id}/intervenir', [TareaController::class, 'intervenir']);
    $router->post('/tareas/asignacion/{id}/aceptar', [TareaController::class, 'aceptar']);
    $router->post('/tareas/asignacion/{id}/devolver', [TareaController::class, 'devolver']);

    // Bandeja de TI.
    $router->get('/ti/tickets', [TiController::class, 'inbox']);
    $router->get('/ti/tickets/borrar', [TicketBorradoController::class, 'index']);
    $router->post('/ti/tickets/borrar', [TicketBorradoController::class, 'borrar']);
    $router->post('/tickets/{id}/gestion', [TiController::class, 'manage']);
    $router->post('/tickets/{id}/tomar', [TiController::class, 'take']);
    $router->post('/tickets/{id}/asignar-sugerido', [TiController::class, 'assignSuggested']);
    $router->post('/tickets/{id}/formato', [FormatoController::class, 'emitir']);
    $router->get('/formatos/verificar', [FormatoController::class, 'verificar']);
    $router->get('/formatos/{id}', [FormatoController::class, 'show']);
    $router->get('/formatos/{id}/imprimir', [FormatoController::class, 'imprimir']);
    $router->post('/formatos/{id}/firmar', [FormatoController::class, 'firmar']);
    $router->post('/formatos/{id}/autografa', [FormatoController::class, 'autografa']);
    $router->get('/formatos/{id}/escaneo', [FormatoController::class, 'escaneo']);
    $router->post('/formatos/{id}/cancelar', [FormatoController::class, 'cancelar']);
    $router->post('/formatos/{id}/inventario', [FormatoController::class, 'inventario']);
    $router->get('/ti/equipos/buscar', [TiController::class, 'buscarEquipos']);
    $router->post('/importar/hoja', [ImportarController::class, 'hoja']);
    $router->get('/mesa', [MesaController::class, 'index']);
    $router->post('/mesa', [MesaController::class, 'store']);
    $router->post('/mesa/trabajador', [MesaController::class, 'registrarTrabajador']);
    $router->post('/tickets/{id}/reasignacion/jefe', [ReasignacionController::class, 'jefe']);
    $router->post('/tickets/{id}/reasignacion/formulario', [ReasignacionController::class, 'formulario']);
    $router->post('/tickets/{id}/reasignacion/verificar', [ReasignacionController::class, 'verificar']);
    $router->post('/tickets/{id}/reasignacion/geca', [ReasignacionController::class, 'geca']);
    $router->post('/mesa/siguiente', [MesaController::class, 'siguiente']);
    $router->post('/mesa/{id}/tomar', [MesaController::class, 'tomar']);
    $router->post('/mesa/{id}/cerrar', [MesaController::class, 'cerrar']);
    $router->get('/tickets/{id}/editar', [TicketController::class, 'edit']);
    $router->post('/tickets/{id}/editar', [TicketController::class, 'updateDatos']);
    $router->post('/ti/mi-estado', [TiController::class, 'myStatus']);

    // Mi cuenta.
    $router->get('/cuenta', [CuentaController::class, 'show']);
    $router->post('/cuenta/delegaciones', [DelegacionController::class, 'storeMine']);
    $router->post('/delegaciones/{id}/quitar', [DelegacionController::class, 'destroy']);
    $router->post('/ti/usuarios/{id}/delegaciones', [DelegacionController::class, 'storeFor']);
    $router->post('/cuenta', [CuentaController::class, 'update']);
    $router->post('/cuenta/password', [CuentaController::class, 'password']);
    $router->post('/cuenta/nombre', [CuentaController::class, 'nombre']);

    // Inventario y garantías (TI).
    $router->get('/ti/equipos', [InventarioController::class, 'index']);
    $router->get('/ti/equipos/{id}', [InventarioController::class, 'show']);
    $router->get('/garantias', [GarantiaController::class, 'mine']);
    $router->get('/ti/garantias', [GarantiaController::class, 'index']);
    $router->get('/ti/garantias/nueva', [GarantiaController::class, 'create']);
    $router->post('/ti/garantias', [GarantiaController::class, 'store']);
    $router->get('/ti/garantias/{id}/editar', [GarantiaController::class, 'edit']);
    $router->post('/ti/garantias/{id}', [GarantiaController::class, 'update']);
    $router->post('/ti/garantias/{id}/eliminar', [GarantiaController::class, 'destroy']);

    // Reportes y tablero de agentes (TI).
    $router->get('/ti/reportes', [ReporteController::class, 'index']);
    $router->get('/ti/reportes/exportar', [ReporteController::class, 'export']);

    // Administración de usuarios (admin_ti).
    $router->get('/ti/usuarios', [UsuarioController::class, 'index']);
    $router->get('/ti/usuarios/nueva', [UsuarioController::class, 'create']);
    $router->post('/ti/usuarios/nueva', [UsuarioController::class, 'store']);
    $router->get('/ti/usuarios/{id}', [UsuarioController::class, 'show']);
    $router->post('/ti/usuarios/{id}/tipo', [UsuarioController::class, 'changeType']);
    $router->post('/ti/usuarios/{id}/nombre', [UsuarioController::class, 'changeName']);
    $router->post('/ti/usuarios/correo-prueba', [UsuarioController::class, 'testMail']);
    $router->post('/ti/usuarios/{id}', [UsuarioController::class, 'update']);
    $router->post('/ti/usuarios/{id}/restablecer', [UsuarioController::class, 'resetPassword']);
    $router->post('/ti/usuarios/{id}/verificar-correo', [UsuarioController::class, 'verifyEmail']);

    // Instalaciones, plantilla y equivalencias GECA (admin_ti).
    $router->get('/ti/instalaciones', [InstalacionController::class, 'index']);
    $router->post('/ti/instalaciones', [InstalacionController::class, 'store']);
    $router->post('/ti/instalaciones/plantilla', [InstalacionController::class, 'plantilla']);
    $router->post('/ti/instalaciones/geca', [InstalacionController::class, 'geca']);
    $router->get('/ti/instalaciones/{id}', [InstalacionController::class, 'show']);
    $router->post('/ti/instalaciones/{id}', [InstalacionController::class, 'update']);
    $router->post('/ti/instalaciones/{id}/eliminar', [InstalacionController::class, 'destroy']);
    $router->post('/ti/instalaciones/{id}/supervisores', [InstalacionController::class, 'addSupervisor']);
    $router->post('/ti/instalaciones/asignacion/{id}/quitar', [InstalacionController::class, 'removeSupervisor']);
    $router->get('/ti/plantillas', [PlantillaController::class, 'index']);
    $router->get('/ti/plantillas/nueva', [PlantillaController::class, 'create']);
    $router->post('/ti/plantillas', [PlantillaController::class, 'store']);
    $router->post('/ti/plantillas/enviar', [PlantillaController::class, 'send']);
    $router->get('/ti/plantillas/{id}/editar', [PlantillaController::class, 'edit']);
    $router->post('/ti/plantillas/{id}', [PlantillaController::class, 'update']);
    $router->post('/ti/plantillas/{id}/eliminar', [PlantillaController::class, 'destroy']);
    $router->get('/ti/correo', [CorreoController::class, 'index']);
    $router->post('/ti/correo', [CorreoController::class, 'save']);
    $router->post('/ti/correo/reasignacion', [CorreoController::class, 'formsReasignacion']);
    $router->get('/ti/correo/logo', [CorreoController::class, 'verLogo']);
    $router->post('/ti/correo/logo', [CorreoController::class, 'logo']);
    $router->post('/ti/correo/logo/borrar', [CorreoController::class, 'quitarLogo']);
    $router->get('/ti/diagnostico', [DiagnosticoController::class, 'index']);
    $router->get('/ti/versiones', [VersionController::class, 'index']);
    $router->get('/ti/formatos', [FormatoAdminController::class, 'index']);
    $router->post('/ti/formatos/anio', [FormatoAdminController::class, 'nuevoAnio']);
    $router->get('/ti/formatos/{id}/editar', [FormatoAdminController::class, 'edit']);
    $router->post('/ti/formatos/{id}', [FormatoAdminController::class, 'update']);
    $router->get('/ti/modulos', [ModuloController::class, 'index']);
    $router->post('/ti/modulos', [ModuloController::class, 'save']);
    $router->get('/contratos', [ContratoController::class, 'index']);
    $router->post('/contratos', [ContratoController::class, 'store']);
    $router->post('/contratos/textos', [ContratoController::class, 'textos']);
    $router->get('/contratos/documento/{id}', [ContratoController::class, 'documento']);
    $router->get('/contratos/{id}', [ContratoController::class, 'show']);
    $router->post('/contratos/{id}', [ContratoController::class, 'update']);
    $router->post('/contratos/{id}/equipos', [ContratoController::class, 'equipos']);
    $router->post('/contratos/{id}/accion', [ContratoController::class, 'accion']);
    $router->post('/contratos/{id}/renovar', [ContratoController::class, 'renovar']);
    $router->get('/resguardo', [ResguardoController::class, 'index']);
    $router->get('/resguardo/disponibles', [ResguardoController::class, 'disponibles']);
    $router->get('/resguardo/recibir', [ResguardoController::class, 'recibir']);
    $router->post('/resguardo/recibir', [ResguardoController::class, 'store']);
    $router->get('/resguardo/{id}', [ResguardoController::class, 'show']);
    $router->get('/resguardo/{id}/acta', [ResguardoController::class, 'acta']);
    $router->post('/resguardo/equipo/{id}/estado', [ResguardoController::class, 'estado']);
    $router->post('/resguardo/equipo/{id}/asignar', [ResguardoController::class, 'asignar']);
    $router->get('/ti/categorias', [CategoriaController::class, 'index']);
    $router->post('/ti/categorias', [CategoriaController::class, 'store']);
    $router->post('/ti/categorias/{id}', [CategoriaController::class, 'update']);
    $router->get('/ti/sla', [SlaController::class, 'index']);
    $router->post('/ti/sla', [SlaController::class, 'save']);
    $router->get('/ti/zonas', [ZonaController::class, 'index']);
    $router->post('/ti/zonas', [ZonaController::class, 'store']);
    $router->post('/ti/zonas/instalaciones', [ZonaController::class, 'instalaciones']);
    $router->post('/ti/zonas/{id}', [ZonaController::class, 'update']);
    $router->post('/ti/zonas/{id}/coordinadores', [ZonaController::class, 'addCoordinador']);
    $router->post('/ti/zonas/coordinador/{id}/quitar', [ZonaController::class, 'removeCoordinador']);

    // Supervisión (supervisor y admin_ti).
    $router->get('/supervisor', [SupervisorController::class, 'panel']);
    $router->get('/supervisor/geca-ubicaciones', [SupervisorController::class, 'gecaCsv']);
    $router->get('/supervisor/ubicaciones', [SupervisorController::class, 'ubicaciones']);
    $router->post('/supervisor/ubicaciones', [SupervisorController::class, 'storeUbicacion']);
    $router->get('/supervisor/ubicaciones/{id}/editar', [SupervisorController::class, 'editUbicacion']);
    $router->post('/supervisor/ubicaciones/{id}', [SupervisorController::class, 'updateUbicacion']);
    $router->post('/supervisor/ubicaciones/{id}/eliminar', [SupervisorController::class, 'destroyUbicacion']);
    $router->post('/supervisor/inmuebles', [SupervisorController::class, 'storeInmueble']);
    $router->get('/supervisor/avisos', [AvisoController::class, 'index']);
    $router->get('/supervisor/avisos/nuevo', [AvisoController::class, 'create']);
    $router->post('/supervisor/avisos', [AvisoController::class, 'store']);
    $router->get('/supervisor/avisos/{id}/editar', [AvisoController::class, 'edit']);
    $router->post('/supervisor/avisos/{id}', [AvisoController::class, 'update']);
    $router->post('/supervisor/avisos/{id}/finalizar', [AvisoController::class, 'finish']);
    $router->get('/avisos/{id}/imagen', [AvisoController::class, 'imagen']);
    $router->get('/tickets/archivo/{id}', [TicketController::class, 'archivo']);
    $router->get('/bitlocker', [BitLockerController::class, 'index']);
    $router->get('/equipos/{id}/bitlocker', [BitLockerController::class, 'show']);
    $router->post('/equipos/{id}/bitlocker', [BitLockerController::class, 'store']);
    $router->post('/bitlocker/{id}/mostrar', [BitLockerController::class, 'reveal']);
    $router->post('/avisos/{id}/leido', [AvisoController::class, 'leido']);
    $router->get('/supervisor/avisos/{id}/lectura', [AvisoController::class, 'lectura']);
    $router->get('/supervisor/agentes', [SupervisorController::class, 'agentes']);
    $router->post('/supervisor/agentes', [SupervisorController::class, 'storeAgente']);
    $router->post('/supervisor/prestamos', [SupervisorController::class, 'storePrestamo']);
    $router->post('/supervisor/asignacion/{id}/quitar', [SupervisorController::class, 'removeAsignacion']);
    $router->post('/supervisor/cobertura', [SupervisorController::class, 'saveCobertura']);
    $router->post('/supervisor/pausas', [SupervisorController::class, 'storePausa']);
    $router->post('/supervisor/pausas/{id}/reanudar', [SupervisorController::class, 'reanudarPausa']);
    $router->post('/supervisor/agentes/{id}/disponibilidad', [SupervisorController::class, 'saveDisponibilidad']);
    $router->post('/supervisor/instalaciones/{id}/asignacion', [SupervisorController::class, 'saveModoAsignacion']);
    $router->post('/supervisor/instalaciones/{id}/remedy', [SupervisorController::class, 'saveRemedy']);
    $router->get('/supervisor/supervisores', [SupervisorController::class, 'supervisores']);
    $router->post('/supervisor/supervisores', [SupervisorController::class, 'storeSupervisor']);
    $router->post('/supervisor/supervisores/{id}/quitar', [SupervisorController::class, 'removeSupervisor']);

    $router->get('/geca', [GecaController::class, 'index']);
    $router->post('/geca/cargar', [GecaController::class, 'upload']);
    $router->get('/geca/cargas/{id}', [GecaController::class, 'show']);
    $router->get('/geca/plantilla', [GecaController::class, 'template']);
}

// --- Despacho con manejo centralizado de errores ------------------------------
try {
    View::share('appName', (string) ($config['app']['name'] ?? 'Mesa de Ayuda TI'));
    View::share('flash', Session::pullFlash());
    $old = Session::get('_old', []);
    Session::remove('_old');
    View::share('old', is_array($old) ? $old : []);
    View::share('csrfToken', Csrf::token());

    // En modo instalación cualquier otra ruta lleva al asistente.
    $currentPath = Router::currentPath((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    if ($installMode && !str_starts_with($currentPath, '/instalacion')) {
        redirect('/instalacion');
    }

    // Apache rechazó la petición (p. ej. 413 por tamaño o 403 de ModSecurity) y la
    // reenvió como GET a su página de error: explica la causa en vez de un 405.
    $redirectStatus = (int) ($_SERVER['REDIRECT_STATUS'] ?? 200);
    if ($redirectStatus === 413) {
        throw new HttpException(413, 'Lo que enviaste es demasiado grande para el servidor. Intenta de nuevo; si se repite, avisa al Admin TI.');
    }
    if ($redirectStatus === 403) {
        throw new HttpException(403, 'El servidor rechazó la solicitud. Intenta de nuevo; si se repite, avisa al Admin TI.');
    }

    $router->dispatch((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'));

    // Respaldo de la Tarea Cron: la primera petición del día revisa los recordatorios.
    if (!$installMode) {
        try {
            (new \App\Services\Recordatorios(Database::getInstance()))->ejecutarSiPendiente();
            (new \App\Services\SlaService(Database::getInstance()))->escalarSiPendiente();
        } catch (Throwable $e) {
            error_log('[Recordatorios] ' . $e->getMessage());
        }
        try {
            (new \App\Services\VersionService(Database::getInstance()))->registrarSiCambio();
        } catch (Throwable $e) {
            error_log('[Versiones] ' . $e->getMessage());
        }
    }
} catch (HttpException $e) {
    renderError($e->status(), $e->getMessage());
} catch (Throwable $e) {
    error_log(sprintf('[%s] %s en %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    // Tabla o columna inexistente: casi siempre falta importar una migración.
    $faltaMigracion = $e instanceof PDOException && in_array((string) $e->getCode(), ['42S02', '42S22'], true);
    renderError(500, $faltaMigracion
        ? 'La base de datos no está actualizada: falta importar una migración. El Admin TI puede ver cuál en Gestión › Diagnóstico.'
        : ($isProduction ? 'Ocurrió un error inesperado. Intenta de nuevo más tarde.' : $e->getMessage()));
}

function renderError(int $status, string $message): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');

    $titles = [
        400 => 'Solicitud inválida',
        403 => 'Acceso denegado',
        404 => 'Página no encontrada',
        405 => 'Método no permitido',
        503 => 'Falta actualizar',
        413 => 'Solicitud demasiado grande',
        500 => 'Error del servidor',
    ];

    try {
        // Evita consultar la BD si el error fue de conexión o no hay instalación.
        $user = ($status === 500 || !empty($GLOBALS['__install_mode'])) ? null : Auth::user();
    } catch (Throwable) {
        $user = null;
    }

    try {
        echo View::render('errors/error', [
            'status'  => $status,
            'title'   => $titles[$status] ?? 'Error',
            'message' => $message,
            'authUser' => $user,
        ]);
    } catch (Throwable) {
        echo '<h1>' . $status . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    }
}
