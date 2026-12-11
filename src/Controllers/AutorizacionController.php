<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\ReasignacionService;

/**
 * Página pública (sin sesión) del jefe que autoriza una reasignación de equipo
 * desde el enlace único de su correo. El GET solo muestra (los antivirus del
 * correo abren los enlaces); la respuesta se registra con el POST.
 */
final class AutorizacionController extends Controller
{
    /** GET /reasignacion/{token}?r=si|no */
    public function show(string $token): void
    {
        $r = (new ReasignacionService(Database::getInstance()))->porToken($token);
        $this->view('reasignacion/autorizar', [
            'title'    => 'Autorización de equipo',
            'authUser' => null,
            'r'        => $r,
            'token'    => $token,
            'elegido'  => ($_GET['r'] ?? '') === 'no' ? 'no' : 'si',
        ], $r === null ? 404 : 200, 'layouts/guest');
    }

    /** POST /reasignacion/{token} */
    public function responder(string $token): void
    {
        $this->verifyCsrf();
        $autoriza = ($_POST['respuesta'] ?? '') === 'si';
        try {
            (new ReasignacionService(Database::getInstance()))->responder(
                $token, $autoriza, is_string($_POST['motivo'] ?? null) ? (string) $_POST['motivo'] : '', (string) ($_SERVER['REMOTE_ADDR'] ?? '')
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            redirect('/reasignacion/' . $token . '?r=' . ($autoriza ? 'si' : 'no'));
        }
        $this->view('reasignacion/respondida', ['title' => 'Respuesta registrada', 'authUser' => null, 'autoriza' => $autoriza], 200, 'layouts/guest');
    }
}
