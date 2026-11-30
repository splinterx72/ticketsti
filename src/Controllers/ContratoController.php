<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Roles;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\ContratoService;

/**
 * Módulo `contratos` (Equipos x Contrato): contratos, sus equipos, renovación
 * y, al vencer, ubicación, carta de baja, pase de salida y retiro.
 */
final class ContratoController extends Controller
{
    /** GET /contratos */
    public function index(): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $svc = $this->svc();
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
        $this->view('contratos/index', [
            'title'     => 'Equipos x Contrato',
            'q'         => $q,
            'renovados' => !empty($_GET['renovados']),
            'contratos' => $svc->contratos($q, !empty($_GET['renovados'])),
        ]);
    }

    /** POST /contratos */
    public function store(): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $this->verifyCsrf();
        try {
            $id = $this->svc()->guardar(null, $this->campos(), Auth::user());
            Session::flash('success', 'Contrato registrado. Agrega sus equipos.');
            redirect('/contratos/' . $id);
        } catch (ValidationException $e) {
            $this->errores($e);
            $this->rememberInput(['numero', 'empresa', 'descripcion', 'inicio', 'fin']);
            redirect('/contratos');
        }
    }

    /** GET /contratos/{id} */
    public function show(int $id): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $svc = $this->svc();
        $c = $svc->contrato($id);
        if ($c === null) {
            throw new HttpException(404, 'El contrato no existe.');
        }
        $filtros = [
            'etapa' => (string) ($_GET['etapa'] ?? ''), 'instalacion' => (int) ($_GET['inst'] ?? 0),
            'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60),
        ];
        $todos = $svc->equipos($id);
        $this->view('contratos/show', [
            'title'         => $c['numero'],
            'c'             => $c,
            'filtros'       => $filtros,
            'equipos'       => $filtros['etapa'] === '' && $filtros['instalacion'] === 0 && $filtros['q'] === '' ? $todos : $svc->equipos($id, $filtros),
            'conteo'        => array_count_values(array_column($todos, 'etapa_efectiva')),
            'total'         => count($todos),
            'documentos'    => $svc->documentosDe($id),
            'instalaciones' => Database::getInstance()->query('SELECT id, nombre FROM instalaciones WHERE activo = 1 ORDER BY nombre')->fetchAll(),
            'puedeTextos'   => Auth::hasRole(Roles::SUPERVISION),
        ]);
    }

    /** POST /contratos/{id}: editar datos del contrato. */
    public function update(int $id): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $this->verifyCsrf();
        $this->contrato($id);
        try {
            $this->svc()->guardar($id, $this->campos(), Auth::user());
            Session::flash('success', 'Contrato actualizado.');
        } catch (ValidationException $e) {
            $this->errores($e);
        }
        redirect('/contratos/' . $id);
    }

    /** POST /contratos/{id}/equipos: agrega equipos por líneas (a mano o desde Excel). */
    public function equipos(int $id): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $this->verifyCsrf();
        $this->contrato($id);
        try {
            $r = $this->svc()->agregarEquipos($id, is_string($_POST['lineas'] ?? null) ? (string) $_POST['lineas'] : '', Auth::user());
            Session::flash('success', "Se agregaron {$r['agregados']} equipos" . ($r['repetidos'] > 0 ? " ({$r['repetidos']} ya estaban en el contrato)" : '') . '.');
        } catch (ValidationException $e) {
            $this->errores($e);
        }
        redirect('/contratos/' . $id . '#equipos');
    }

    /** POST /contratos/{id}/accion: ubicar, carta, pase, retirar o quitar los equipos marcados. */
    public function accion(int $id): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $this->verifyCsrf();
        $this->contrato($id);
        $accion = $this->input('accion');
        $ids = array_map('intval', preg_split('/[\s,]+/', $this->input('ids')) ?: []);
        try {
            $doc = $this->svc()->accion($id, $accion, $ids, [
                'instalacion_id' => $this->input('instalacion_id'), 'ubicacion' => $this->input('ubicacion'),
            ], Auth::user());
            if ($doc !== null) {
                Session::flash('success', ($accion === 'carta' ? 'Carta de baja' : 'Pase de salida') . ' generado. Imprímelo para firmas.');
                redirect('/contratos/documento/' . $doc);
            }
            Session::flash('success', match ($accion) {
                'ubicar' => 'Ubicación registrada.', 'retirar' => 'Equipos marcados como retirados.', default => 'Equipos quitados del contrato.',
            });
        } catch (ValidationException $e) {
            $this->errores($e);
        }
        redirect('/contratos/' . $id . '#equipos');
    }

    /** POST /contratos/{id}/renovar */
    public function renovar(int $id): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $this->verifyCsrf();
        $this->contrato($id);
        try {
            $nuevo = $this->svc()->renovar($id, $this->campos(), Auth::user());
            Session::flash('success', 'Contrato renovado: los equipos que no se habían retirado pasaron al nuevo contrato.');
            redirect('/contratos/' . $nuevo);
        } catch (ValidationException $e) {
            $this->errores($e);
            redirect('/contratos/' . $id . '#renovar');
        }
    }

    /** GET /contratos/documento/{id}: hoja carta para imprimir (carta de baja o pase de salida). */
    public function documento(int $id): void
    {
        $this->requireModulo('contratos', Roles::TI);
        $d = $this->svc()->documentoPorId($id);
        if ($d === null) {
            throw new HttpException(404, 'El documento no existe.');
        }
        header('Cache-Control: private, no-store');
        $this->view('contratos/documento', ['title' => $d['folio'], 'd' => $d], 200, null);
    }

    /** POST /contratos/textos: texto de la carta de baja y del pase de salida (supervisión). */
    public function textos(): void
    {
        $this->requireModulo('contratos', Roles::SUPERVISION);
        $this->verifyCsrf();
        try {
            foreach (['carta_baja', 'pase_salida'] as $tipo) {
                $this->svc()->guardarTexto($tipo, is_string($_POST[$tipo] ?? null) ? (string) $_POST[$tipo] : '', Auth::user());
            }
            Session::flash('success', 'Textos guardados. Aplican a los documentos nuevos.');
        } catch (ValidationException $e) {
            $this->errores($e);
        }
        $volver = (int) $this->input('contrato');
        redirect($volver > 0 ? '/contratos/' . $volver . '#textos' : '/contratos');
    }

    // ------------------------------------------------------------------

    /** @return array<string, string> */
    private function campos(): array
    {
        $out = [];
        foreach (['numero', 'empresa', 'descripcion', 'inicio', 'fin'] as $k) {
            $out[$k] = $this->input($k);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function contrato(int $id): array
    {
        $c = $this->svc()->contrato($id);
        if ($c === null) {
            throw new HttpException(404, 'El contrato no existe.');
        }
        return $c;
    }

    private function svc(): ContratoService
    {
        $svc = new ContratoService(Database::getInstance());
        if (!$svc->disponible()) {
            throw new HttpException(503, 'Falta importar la migración 2026-12-07_equipos_contrato.sql. El Admin TI puede verla en Gestión › Diagnóstico.');
        }
        return $svc;
    }

    private function errores(ValidationException $e): void
    {
        foreach ($e->errors() as $error) {
            Session::flash('danger', $error);
        }
    }
}
