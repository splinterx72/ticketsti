<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Roles;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\Alcance;
use App\Services\ArchivoService;
use App\Services\ReasignacionService;
use App\Services\TicketService;

/**
 * Etapas del ticket "Reasignación de equipo" que hace TI desde el ticket:
 * el supervisor pide la autorización al jefe; el agente envía el formulario,
 * verifica con evidencia y registra la captura en el GECA.
 */
final class ReasignacionController extends Controller
{
    /** POST /tickets/{id}/reasignacion/jefe */
    public function jefe(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $this->ticket($id);
        $this->hacer($id, fn (ReasignacionService $s) => $s->solicitarJefe($id, Auth::user(), [
            'serie' => (string) $this->input('serie'), 'jefe_ficha' => (string) $this->input('jefe_ficha'),
            'jefe_email' => (string) $this->input('jefe_email'), 'agente_id' => (int) $this->input('agente_id'),
            'motivo' => is_string($_POST['motivo'] ?? null) ? (string) $_POST['motivo'] : '',
        ]), 'Solicitud de autorización enviada al jefe.', ['serie', 'jefe_ficha', 'jefe_email', 'agente_id']);
    }

    /** POST /tickets/{id}/reasignacion/formulario */
    public function formulario(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $this->ticket($id);
        $this->hacer($id, fn (ReasignacionService $s) => $s->enviarFormulario($id, Auth::user()), 'Formulario enviado al usuario.');
    }

    /** POST /tickets/{id}/reasignacion/verificar (evidencia obligatoria) */
    public function verificar(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $this->ticket($id);
        $archivos = new ArchivoService(STORAGE_PATH . '/tickets');
        $guardados = [];
        try {
            $guardados = $archivos->guardarVarios(self::subidas('evidencia'), 'adjuntos', 5);
            (new ReasignacionService(Database::getInstance()))->verificar($id, Auth::user(), (string) ($_POST['nota'] ?? ''), $guardados);
            Session::flash('success', 'Evidencia verificada.');
        } catch (ValidationException $e) {
            $archivos->descartar($guardados);
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
        }
        redirect('/tickets/' . $id . '#reasignacion');
    }

    /** POST /tickets/{id}/reasignacion/geca */
    public function geca(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $this->ticket($id);
        $this->hacer($id, fn (ReasignacionService $s) => $s->capturarGeca($id, Auth::user(), (string) $this->input('folio_geca')),
            'Captura en el GECA registrada. El ticket se cerrará cuando el usuario acepte el resguardo y llegue la carga del GECA.');
    }

    /** @param list<string> $recordar */
    private function hacer(int $id, callable $accion, string $ok, array $recordar = []): never
    {
        try {
            $accion(new ReasignacionService(Database::getInstance()));
            Session::flash('success', $ok);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            if ($recordar !== []) {
                $this->rememberInput($recordar);
            }
        }
        redirect('/tickets/' . $id . '#reasignacion');
    }

    /** El ticket debe existir y estar en el alcance de quien actúa. */
    private function ticket(int $id): void
    {
        $t = (new TicketService(Database::getInstance()))->find($id);
        if ($t === null || !(new Alcance(Database::getInstance()))->puedeVerTicket(Auth::user(), $t)) {
            throw new HttpException(404, 'El ticket solicitado no existe.');
        }
    }
}
