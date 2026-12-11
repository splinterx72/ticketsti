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
use App\Services\AltaTrabajadorService;
use App\Services\Catalog;
use App\Services\CategoriaService;
use App\Services\Mail\CorreoAjustes;
use App\Services\Mail\Notifier;
use App\Services\MesaService;
use App\Services\TicketService;
use App\Services\UbicacionFisicaService;

/**
 * Mesa de Tickets (agentes y supervisores): captura de lo que llega por
 * teléfono, presencial, correo o Teams, y fila del día por orden de llegada.
 */
final class MesaController extends Controller
{
    /** GET /mesa?inst=&q=&u= */
    public function index(): void
    {
        $this->requireRole(Roles::TI);
        $pdo = Database::getInstance();
        $mesa = new MesaService($pdo);
        if (!$mesa->disponible()) {
            throw new HttpException(503, 'Falta importar la migración 2026-12-09_mesa_tickets.sql. El Admin TI puede verla en Gestión › Diagnóstico.');
        }
        $user = Auth::user();
        $destinos = $mesa->instalacionesMesa($user);
        $instalaciones = $mesa->instalacionesFila($user);
        $ids = array_column($instalaciones, 'id');
        $sel = (int) ($_GET['inst'] ?? Session::get('mesa_inst', 0));
        if (!in_array($sel, $ids, true)) {
            $sel = (int) ($ids[0] ?? 0);
        }
        Session::set('mesa_inst', $sel);

        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60);
        $trabajador = null;
        $equipos = [];
        $uid = (int) ($_GET['u'] ?? 0);
        if ($uid > 0) {
            $alta = AltaTrabajadorService::disponible($pdo) ? 'alta_ti_en' : 'NULL AS alta_ti_en';
            $st = $pdo->prepare("SELECT id, ficha, nombre, jefe_nombre, telefono_ext, celular, email, registrado, {$alta} FROM usuarios WHERE id = ? AND activo = 1");
            $st->execute([$uid]);
            $trabajador = $st->fetch() ?: null;
            $equipos = $trabajador ? (new TicketService($pdo))->equiposDeUsuario($uid) : [];
        }
        $fisicas = new UbicacionFisicaService($pdo);
        $this->view('mesa/index', [
            'title'         => 'Mesa de Tickets',
            'instalaciones' => $instalaciones,
            'destinos'      => $destinos,
            'sel'           => $sel,
            'q'             => $q,
            'resultados'    => $q !== '' && $trabajador === null ? $mesa->buscarTrabajadores($q) : [],
            'trabajador'    => $trabajador,
            'equipos'       => $equipos,
            'catalogo'      => $fisicas->catalogo(),
            'categorias'    => (new CategoriaService($pdo))->todas(true),
            'asignables'    => $this->asignablesPorInstalacion($destinos),
            'contacto'      => $trabajador ? (new TicketService($pdo))->contactoDe((int) $trabajador['id']) : ['email' => '', 'telefono_ext' => '', 'registrado' => false, 'recibe' => true],
            'levantados'    => $mesa->levantadosPor((int) $user['id']),
            'exigeRemedy'   => $sel > 0 && (new CorreoAjustes($pdo))->exigeFolioRemedy($sel),
            'altaDisponible' => AltaTrabajadorService::disponible($pdo),
            'fila'          => $sel > 0 ? $mesa->fila($sel) : ['espera' => [], 'atencion' => [], 'cerrados' => []],
        ]);
    }

    /**
     * Agentes y supervisores a los que se puede asignar, con las instalaciones
     * donde atienden (sin cuentas de prueba).
     *
     * @param list<array{id: int}> $destinos
     * @return list<array{id: int, nombre: string, insts: string}>
     */
    private function asignablesPorInstalacion(array $destinos): array
    {
        $alcance = new Alcance(Database::getInstance());
        $out = [];
        $por = [];
        foreach ($destinos as $d) {
            foreach ($alcance->asignablesEn($d['id']) as $m) {
                $out[$m['id']] = $m;
                $por[$m['id']][] = $d['id'];
            }
        }
        $lista = [];
        foreach ($out as $id => $m) {
            $lista[] = $m + ['insts' => implode(' ', $por[$id])];
        }
        usort($lista, static fn (array $a, array $b): int => strcmp($a['nombre'], $b['nombre']));
        return $lista;
    }

    /** POST /mesa: levanta el ticket a nombre del trabajador. */
    public function store(): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $in = ['mesa' => '1'];
        foreach (['para_usuario_id', 'mesa_instalacion_id', 'canal', 'reporta_nombre', 'reporta_ext', 'asignar', 'correo_trabajador',
                  'ext_trabajador', 'recibe_correos', 'tipo_ticket', 'prioridad', 'titulo', 'categoria_id', 'equipo_id', 'componente_afectado', 'hostname_reportado',
                  'reportada_instalacion_id', 'reportada_ubicacion_fisica_id', 'reportada_nivel_id', 'reportada_ala', 'reportada_referencia'] as $k) {
            $in[$k] = $this->input($k);
        }
        $in['descripcion'] = is_string($_POST['descripcion'] ?? null) ? (string) $_POST['descripcion'] : '';
        try {
            $r = (new TicketService(Database::getInstance()))->create(Auth::user(), $in);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            $this->rememberInput(array_keys($in + ['descripcion' => '']));
            redirect('/mesa?u=' . (int) $in['para_usuario_id']);
        }
        Notifier::ticketCreado($r['id']);
        if ($r['asignado_a'] !== null) {
            Notifier::ticketActualizado($r['id'], 0, false, true);
        }
        $turno = (string) Database::getInstance()->query('SELECT turno FROM tickets WHERE id = ' . (int) $r['id'])->fetchColumn();
        Session::flash('success', "Ticket {$r['folio']} levantado" . ($turno !== '' ? " · turno {$turno}" : '') . '.');
        $mias = array_column((new MesaService(Database::getInstance()))->instalacionesFila(Auth::user()), 'id');
        if (!in_array((int) $in['mesa_instalacion_id'], $mias, true)) {
            Session::flash('info', 'El ticket quedó en la fila de esa instalación; aquí solo ves la fila de las tuyas.');
            redirect('/mesa');
        }
        redirect('/mesa?inst=' . (int) $in['mesa_instalacion_id']);
    }

    /** POST /mesa/trabajador: alta rápida de quien no viene en el GECA. */
    public function registrarTrabajador(): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $keys = ['alta_ficha', 'alta_nombre', 'alta_jefe', 'alta_ext', 'alta_email', 'alta_recibe'];
        $in = [];
        foreach ($keys as $k) {
            $in[$k] = (string) $this->input($k);
        }
        $inst = (int) $this->input('inst');
        try {
            $r = (new AltaTrabajadorService(Database::getInstance()))->registrar([
                'ficha' => $in['alta_ficha'], 'nombre' => $in['alta_nombre'], 'jefe_nombre' => $in['alta_jefe'],
                'telefono_ext' => $in['alta_ext'], 'email' => $in['alta_email'], 'recibe_correos' => $in['alta_recibe'] === '' ? '0' : '1',
            ], Auth::user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            $this->rememberInput($keys);
            redirect('/mesa?inst=' . $inst . '&alta=1#captura');
        }
        Session::flash('success', "Trabajador registrado con la ficha {$r['ficha']}. Ya puedes levantarle el ticket.");
        redirect('/mesa?inst=' . $inst . '&u=' . $r['id'] . '#captura');
    }

    /** POST /mesa/{id}/tomar: toma cualquier ticket de la fila (fuera de turno queda registrado). */
    public function tomar(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $this->tomarYSeguir($id);
    }

    /** POST /mesa/siguiente: toma el siguiente de la fila de la instalación. */
    public function siguiente(): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $inst = (int) $this->input('inst');
        $mesa = new MesaService(Database::getInstance());
        if (!in_array($inst, array_column($mesa->instalacionesFila(Auth::user()), 'id'), true)) {
            throw new HttpException(404, 'La instalación no existe o no es tuya.');
        }
        $id = $mesa->siguiente($inst);
        if ($id === null) {
            Session::flash('info', 'No hay tickets en espera.');
            redirect('/mesa?inst=' . $inst);
        }
        $this->tomarYSeguir($id);
    }

    /** POST /mesa/{id}/cerrar: cierra rápido con la solución (visible para el trabajador). */
    public function cerrar(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $svc = new TicketService(Database::getInstance());
        $t = $svc->find($id);
        if (!TicketController::acceso(Auth::user(), $t)[1]) {
            throw new HttpException(404, 'El ticket no existe.');
        }
        $solucion = is_string($_POST['solucion'] ?? null) ? trim((string) $_POST['solucion']) : '';
        try {
            if (mb_strlen($solucion) < 5) {
                throw new ValidationException(['Escribe la solución (mínimo 5 caracteres).']);
            }
            $resuelto = Catalog::estadoIdPorNombre('Resuelto');
            $folio = $this->input('folio_remedy') !== '' ? ['folio_sistema' => $this->input('folio_sistema')] : [];
            $svc->manage($t, Auth::user(), $folio + [
                'estado_id' => (string) $resuelto, 'prioridad' => (string) $t['prioridad'], 'departamento_id' => (string) $t['departamento_id'],
                'agente_asignado_id' => (string) ($t['agente_asignado_id'] ?? Auth::id()), 'folio_remedy' => $this->input('folio_remedy') !== '' ? $this->input('folio_remedy') : (string) ($t['folio_remedy'] ?? ''),
            ]);
            $svc->addComment($svc->find($id), Auth::user(), 'Solución: ' . $solucion, false);
            Notifier::ticketActualizado($id, (int) Auth::id(), true, false);
            Session::flash('success', "Ticket {$t['folio']} resuelto.");
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
        }
        redirect('/mesa?inst=' . (int) ($t['instalacion_id'] ?? 0) . '#mios');
    }

    private function tomarYSeguir(int $id): never
    {
        $svc = new TicketService(Database::getInstance());
        $t = $svc->find($id);
        // Se toman solo tickets de las instalaciones propias (la fila que se ve).
        if (!TicketController::acceso(Auth::user(), $t)[1]) {
            throw new HttpException(404, 'El ticket no existe.');
        }
        try {
            $r = (new MesaService(Database::getInstance()))->tomar($id, Auth::user());
            Notifier::ticketActualizado($id, (int) Auth::id(), true, false);
            Session::flash($r['fuera_de_turno'] ? 'warning' : 'success', "Tomaste el ticket {$r['folio']}"
                . ($r['fuera_de_turno'] ? " fuera de turno (el siguiente era {$r['siguiente']}); quedó registrado." : '.'));
            redirect('/tickets/' . $id);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            redirect('/mesa?inst=' . (int) ($t['instalacion_id'] ?? 0));
        }
    }
}
