<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Core\Auth;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\Mail\CorreoAjustes;
use App\Services\Mail\LogoCorreo;

/**
 * Gestión › Correo y Remedy (solo Admin TI): correo de la mesa institucional,
 * copias fijas de cada ticket nuevo y vista de qué instalaciones envían a Remedy.
 */
final class CorreoController extends Controller
{
    public function index(): void
    {
        $this->requireRole(['admin_ti']);
        $pdo = Database::getInstance();
        $ajustes = new CorreoAjustes($pdo);
        $this->view('correo/index', [
            'title'         => 'Correo y Remedy',
            'remedy'        => $ajustes->remedy(),
            'copias'        => $ajustes->copias(),
            'driver'        => (string) config('mail.driver', 'off'),
            'logos'         => new LogoCorreo(),
            'formsReasignacion' => \App\Services\ReasignacionService::disponible($pdo) ? (new \App\Services\ReasignacionService($pdo))->formsUrl() : null,
            'instalaciones' => $pdo->query(
                'SELECT i.id, i.nombre, i.remedy_activo, z.nombre AS zona FROM instalaciones i LEFT JOIN zonas z ON z.id = i.zona_id WHERE i.activo = 1 ORDER BY z.nombre, i.nombre'
            )->fetchAll(),
        ]);
    }

    /** POST /ti/correo/reasignacion: enlace del formulario (Microsoft Forms) de la reasignación de equipo. */
    public function formsReasignacion(): void
    {
        $this->requireRole(['admin_ti']);
        $this->verifyCsrf();
        try {
            (new \App\Services\ReasignacionService(Database::getInstance()))->guardarFormsUrl((string) ($_POST['forms_url'] ?? ''), (int) Auth::id());
            Session::flash('success', 'Enlace del formulario guardado.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
        }
        redirect('/ti/correo#forms');
    }

    public function save(): void
    {
        $this->requireRole(['admin_ti']);
        $this->verifyCsrf();
        try {
            (new CorreoAjustes(Database::getInstance()))->guardar($this->input('remedy'), (string) ($_POST['copias'] ?? ''), (int) Auth::id());
            Session::flash('success', 'Correo de Remedy y copias guardados.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
        }
        redirect('/ti/correo');
    }

    /** Instalación del formulario (vacío = logo general); debe existir. */
    private function instDelLogo(): ?int
    {
        $v = $this->input('inst') !== '' ? $this->input('inst') : (string) ($_GET['inst'] ?? '');
        if ($v === '' || (int) $v <= 0) {
            return null;
        }
        $st = Database::getInstance()->prepare('SELECT id FROM instalaciones WHERE id = ?');
        $st->execute([(int) $v]);
        $id = $st->fetchColumn();
        if ($id === false) {
            throw new \App\Core\HttpException(404, 'La instalación no existe.');
        }
        return (int) $id;
    }

    /** POST /ti/correo/logo */
    public function logo(): void
    {
        $this->requireRole(['admin_ti']);
        $this->verifyCsrf();
        $inst = $this->instDelLogo();
        try {
            (new LogoCorreo())->guardar(is_array($_FILES['logo'] ?? null) ? $_FILES['logo'] : [], $inst);
            Session::flash('success', 'Logo guardado. Los próximos correos ya lo llevan.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
        }
        redirect('/ti/correo#logos');
    }

    /** POST /ti/correo/logo/borrar */
    public function quitarLogo(): void
    {
        $this->requireRole(['admin_ti']);
        $this->verifyCsrf();
        (new LogoCorreo())->borrar($this->instDelLogo());
        Session::flash('success', 'Logo quitado.');
        redirect('/ti/correo#logos');
    }

    /** GET /ti/correo/logo?inst=: vista previa. */
    public function verLogo(): void
    {
        $this->requireRole(['admin_ti']);
        $ruta = (new LogoCorreo())->ruta($this->instDelLogo());
        if ($ruta === null) {
            throw new \App\Core\HttpException(404, 'No hay logo.');
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . (string) filesize($ruta));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        readfile($ruta);
        exit;
    }
}
