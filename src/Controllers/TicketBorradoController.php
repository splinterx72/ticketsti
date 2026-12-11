<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Core\Auth;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\TicketBorradoService;

/** Gestión › Borrar tickets (solo Admin TI): por rango de fechas o todos. */
final class TicketBorradoController extends Controller
{
    private const CAMPOS = ['modo', 'desde', 'hasta', 'solo_cerrados'];

    /** GET /ti/tickets/borrar: formulario y, si se pidió, cuántos se borrarían. */
    public function index(): void
    {
        $this->requireRole(['admin_ti']);
        $svc = new TicketBorradoService(Database::getInstance());
        $f = ['modo' => 'rango', 'desde' => '', 'hasta' => '', 'solo_cerrados' => ''];
        foreach (self::CAMPOS as $k) {
            if (isset($_GET[$k]) && is_string($_GET[$k])) {
                $f[$k] = trim($_GET[$k]);
            }
        }
        $conteo = null;
        $texto = '';
        if (isset($_GET['contar'])) {
            try {
                $conteo = $svc->contar($f);
                $texto = $svc->filtro($f)['texto'];
            } catch (ValidationException $e) {
                foreach ($e->errors() as $error) {
                    Session::flash('danger', $error);
                }
                redirect('/ti/tickets/borrar');
            }
        }
        $this->view('tickets/borrar', [
            'title'  => 'Borrar tickets',
            'f'      => $f,
            'conteo' => $conteo,
            'texto'  => $texto,
            'total'  => (int) Database::getInstance()->query('SELECT COUNT(*) FROM tickets')->fetchColumn(),
        ]);
    }

    /** POST /ti/tickets/borrar */
    public function borrar(): void
    {
        $this->requireRole(['admin_ti']);
        $this->verifyCsrf();
        $in = [];
        foreach ([...self::CAMPOS, 'password', 'confirmacion'] as $k) {
            $in[$k] = $this->input($k);
        }
        $svc = new TicketBorradoService(Database::getInstance());
        try {
            $n = $svc->borrar($in, Auth::user());
            Session::flash($n > 0 ? 'success' : 'info', $n > 0 ? "Se borraron {$n} ticket(s)." : 'No había tickets que borrar con ese filtro.');
            redirect('/ti/tickets/borrar');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
        }
        $q = http_build_query(['modo' => $in['modo'], 'desde' => $in['desde'], 'hasta' => $in['hasta'], 'solo_cerrados' => $in['solo_cerrados'], 'contar' => 1]);
        redirect('/ti/tickets/borrar?' . $q);
    }
}
