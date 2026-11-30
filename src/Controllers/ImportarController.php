<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Roles;
use App\Core\ValidationException;
use App\Services\HojaService;

/**
 * POST /importar/hoja: lee un Excel o CSV y devuelve columnas y filas (JSON)
 * para el selector de registros (tareas, Equipos x Contrato). No guarda nada.
 */
final class ImportarController extends Controller
{
    public function hoja(): void
    {
        $this->requireRole(Roles::TI);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            http_response_code(400);
            echo json_encode(['error' => 'El archivo excede el tamaño máximo permitido por el servidor.'], JSON_UNESCAPED_UNICODE);
            return;
        }
        $this->verifyCsrf();
        $subidas = self::subidas('archivo');
        try {
            if ($subidas === []) {
                throw new ValidationException(['Elige un archivo .xlsx o .csv.']);
            }
            $datos = (new HojaService())->leerSubida($subidas[0], (int) ($_POST['hoja'] ?? 0));
            echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (ValidationException $e) {
            http_response_code(400);
            echo json_encode(['error' => implode(' ', $e->errors())], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[Importar] ' . $e->getMessage());
            http_response_code(400);
            echo json_encode(['error' => 'No se pudo leer el archivo. Revisa que sea un .xlsx o .csv válido.'], JSON_UNESCAPED_UNICODE);
        }
    }
}
