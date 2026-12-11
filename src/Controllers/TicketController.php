<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Roles;
use App\Config\Database;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\Alcance;
use App\Services\ArchivoService;
use App\Services\Catalog;
use App\Services\GarantiaService;
use App\Services\Mail\Notifier;
use App\Services\TicketService;
use App\Services\UbicacionFisicaService;

/**
 * Portal del trabajador: mis tickets, nuevo ticket, detalle y comentarios.
 * El detalle también lo usa TI (con panel de gestión y notas internas).
 */
final class TicketController extends Controller
{
    private const PER_PAGE = 15;

    private const FORM_FIELDS = [
        'tipo_ticket', 'prioridad', 'titulo', 'descripcion', 'equipo_id',
        'componente_afectado', 'hostname_reportado',
        'reportada_instalacion_id', 'reportada_ubicacion_fisica_id', 'reportada_nivel_id', 'reportada_ala', 'reportada_referencia',
        'para_usuario_id', 'categoria_id', 'equipos_series', 'tarea_asignacion_id',
        'correo_trabajador', 'ext_trabajador', 'recibe_correos',
    ];

    public function index(): void
    {
        $this->requireLogin();
        $user = Auth::user();
        $pdo = Database::getInstance();

        $filtro = (string) ($_GET['estado'] ?? 'abiertos');
        if (!in_array($filtro, ['abiertos', 'cerrados', 'todos'], true)) {
            $filtro = 'abiertos';
        }

        // Los míos y los de quienes me autorizaron a levantar tickets por ellos.
        [$deleg, $pDeleg] = \App\Services\DelegacionService::filtroSql((int) $user['id']);
        $where = "(t.usuario_solicitante_id = ? OR {$deleg})";
        $params = [(int) $user['id'], ...$pDeleg];
        if ($filtro !== 'todos') {
            $where .= ' AND es.es_cierre = ' . ($filtro === 'cerrados' ? '1' : '0');
        }

        $count = $pdo->prepare("SELECT COUNT(*) FROM tickets t JOIN estados es ON es.id = t.estado_id WHERE {$where}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        [$page, $pages, $offset] = self::paginate($total);

        $stmt = $pdo->prepare(
            "SELECT t.id, t.folio, t.titulo, t.tipo_ticket, t.prioridad, t.creado_en, t.actualizado_en,
                    t.discrepancia_ubicacion, t.componente_afectado,
                    es.nombre AS estado_nombre, es.color_hex AS estado_color,
                    e.serie, a.nombre AS agente_nombre, t.usuario_solicitante_id, s.nombre AS solicitante_nombre
               FROM tickets t
               JOIN usuarios s ON s.id = t.usuario_solicitante_id
               JOIN estados es ON es.id = t.estado_id
               LEFT JOIN equipos e ON e.id = t.equipo_id
               LEFT JOIN usuarios a ON a.id = t.agente_asignado_id
              WHERE {$where}
              ORDER BY t.actualizado_en DESC, t.id DESC
              LIMIT " . self::PER_PAGE . " OFFSET {$offset}"
        );
        $stmt->execute($params);

        $this->view('tickets/index', [
            'title'   => 'Mis tickets',
            'tickets' => $stmt->fetchAll(),
            'filtro'  => $filtro,
            'page'    => $page,
            'pages'   => $pages,
            'total'   => $total,
        ]);
    }

    public function create(): void
    {
        $this->requireLogin();
        $user = Auth::user();
        $pdo = Database::getInstance();
        $service = new TicketService($pdo);

        // ¿Para quién? Yo, un jefe que me autorizó (delegación) o, si superviso,
        // un trabajador de mis instalaciones (por ficha).
        $jefes = (new \App\Services\DelegacionService($pdo))->jefesDe((int) $user['id']);
        $supervisa = Auth::hasRole(Roles::TI);
        $para = null;
        $paraId = (int) ($_GET['para'] ?? 0);
        $ficha = strtoupper(trim((string) ($_GET['ficha'] ?? '')));
        if ($supervisa && $ficha !== '' && $paraId === 0) {
            $stmt = $pdo->prepare('SELECT id FROM usuarios WHERE ficha = ?');
            $stmt->execute([$ficha]);
            $paraId = (int) $stmt->fetchColumn();
            if ($paraId === 0 && \App\Services\AltaTrabajadorService::disponible($pdo)) {
                // Primero se avisa (pudo escribirla mal) y se ofrece registrarla.
                redirect('/tickets/nuevo?no_existe=' . rawurlencode($ficha));
            }
            if ($paraId === 0 || $paraId === (int) $user['id']) {
                Session::flash('danger', $paraId === 0 ? "No existe un trabajador con la ficha {$ficha}." : 'Esa es tu propia ficha.');
                redirect('/tickets/nuevo');
            }
        }
        foreach ($jefes as $j) {
            if ($j['id'] === $paraId) {
                $para = $j;
            }
        }
        if ($para === null && $paraId > 0 && $paraId !== (int) $user['id'] && $supervisa) {
            if (!(new \App\Services\Alcance($pdo))->puedeLevantarPara($user, $paraId)) {
                Session::flash('danger', 'Ese trabajador no existe o está inactivo.');
                redirect('/tickets/nuevo');
            }
            $stmt = $pdo->prepare('SELECT id, nombre, ficha FROM usuarios WHERE id = ?');
            $stmt->execute([$paraId]);
            $r = $stmt->fetch();
            $para = ['id' => (int) $r['id'], 'nombre' => (string) $r['nombre'], 'ficha' => (string) $r['ficha'], 'supervision' => true];
        }
        $solicitanteId = $para['id'] ?? (int) $user['id'];
        $equipos = $service->equiposDeUsuario($solicitanteId);
        $fisicas = new UbicacionFisicaService($pdo);
        $stmt = $pdo->prepare(
            'SELECT habitual_ubicacion_fisica_id AS ubicacion_fisica_id, habitual_nivel_id AS nivel_id, habitual_ala AS ala
               FROM usuarios WHERE id = ?'
        );
        $stmt->execute([$solicitanteId]);
        $habitual = ($stmt->fetch() ?: []) + ['referencia' => ''];

        $instalacionGeca = [];
        foreach ($equipos as $eq) {
            $instalacionGeca[(int) $eq['id']] = $fisicas->instalacionDeInmuebleGeca($eq['g_inmueble'] ?? null);
        }

        $categorias = new \App\Services\CategoriaService($pdo);
        $noExiste = $supervisa ? strtoupper(trim((string) ($_GET['no_existe'] ?? ''))) : '';
        if (preg_match('/^[\p{L}\p{N}._-]{1,20}$/u', $noExiste) !== 1) {
            $noExiste = '';
        }
        $this->view('tickets/create', [
            'title'       => 'Nuevo ticket',
            'fichaNoExiste' => $noExiste,
            'categorias'  => $categorias->todas(true),
            // Tipos de TI: solo en el ticket propio de un agente (no a nombre de otro).
            'misTareas'   => Auth::hasRole(Roles::TI) && $para === null && modulo('tareas')
                ? (new \App\Services\TareaService($pdo))->abiertasDe((int) $user['id']) : [],
            'tiposTi'     => Auth::hasRole(Roles::TI) && $para === null && $categorias->disponible()
                ? array_intersect_key(Catalog::TIPOS, array_flip(Catalog::TIPOS_TI)) : [],
            'equipos'     => $equipos,
            'catalogo'    => $fisicas->catalogo(),
            'hayCatalogo' => $fisicas->hayCatalogo(),
            'habitual'    => $habitual,
            'instalacionGeca' => $instalacionGeca,
            'jefes'       => $jefes,
            'supervisa'   => $supervisa,
            'para'        => $para,
            'contacto'    => $para !== null && Auth::hasRole(Roles::TI) ? $service->contactoDe((int) $para['id']) : null,
            'tipos'       => array_intersect_key(Catalog::TIPOS, array_flip(array_diff(Catalog::TIPOS_USUARIO,
                \App\Services\ReasignacionService::disponible(Database::getInstance()) ? [] : ['reasignacion']))),
            'prioridades' => Auth::hasRole(Roles::TI)
                ? Catalog::PRIORIDADES
                : array_intersect_key(Catalog::PRIORIDADES, array_flip(Catalog::PRIORIDADES_USUARIO)),
        ]);
    }

    public function store(): void
    {
        $this->requireLogin();
        $this->verifyCsrf();

        $input = [];
        foreach (self::FORM_FIELDS as $f) {
            $input[$f] = $this->input($f);
        }
        $input['descripcion'] = is_string($_POST['descripcion'] ?? null) ? (string) $_POST['descripcion'] : '';
        $input['equipos_series'] = is_string($_POST['equipos_series'] ?? null) ? (string) $_POST['equipos_series'] : '';
        $input['equipos'] = is_array($_POST['equipos'] ?? null) ? array_values(array_filter($_POST['equipos'], 'is_string')) : [];

        $archivos = self::archivosTicket();
        $guardados = [];
        try {
            $guardados = $archivos->guardarVarios(self::subidas('adjuntos'), 'adjuntos', 5);
            $result = (new TicketService(Database::getInstance()))->create(Auth::user(), $input, $guardados);
        } catch (ValidationException $e) {
            $archivos->descartar($guardados);
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            $this->rememberInput(self::FORM_FIELDS);
            $para = (int) $input['para_usuario_id'];
            redirect('/tickets/nuevo' . ($para > 0 ? '?para=' . $para : ''));
        }

        Notifier::ticketCreado($result['id']);
        $formato = (new \App\Services\FormatoService(Database::getInstance()))->activo($result['id']);
        if ($formato !== null) {
            Notifier::formatoTurno((int) $formato['id']);
            Session::flash('success', "Ticket {$result['folio']} creado. Firma la autorización de formateo para continuar.");
            redirect('/formatos/' . (int) $formato['id']);
        }
        if ((int) $input['para_usuario_id'] > 0 && (int) $input['para_usuario_id'] !== (int) Auth::id()) {
            Session::flash('info', 'El ticket quedó a nombre del trabajador, indicando que tú lo levantaste; a los dos les llegarán los avisos.');
        }
        if (($result['tarea_completa'] ?? null) !== null) {
            Notifier::tareaCompleta((int) $result['tarea_completa']);
            Session::flash('info', 'Con este ticket llegaste al 100 % de tu tarea; avisamos a tu supervisor.');
        }
        if ($result['asignado_a'] !== null) {
            Notifier::ticketActualizado($result['id'], 0, false, true);   // aviso al agente asignado automáticamente
        }
        Session::flash('success', "Ticket {$result['folio']} creado. Te avisaremos por aquí cuando TI lo atienda.");
        if ($result['discrepancia']) {
            Session::flash('warning', "La ubicación que indicaste no coincide con la del resguardo GECA. Ya actualizamos la ubicación real del equipo y TI dará seguimiento al cambio de resguardo ({$result['vinculado']}).");
        }
        redirect('/tickets/' . $result['id']);
    }

    /** GET /tickets/{id}/editar: TI (agente o supervisor) corrige todos los datos del ticket. */
    public function edit(int $id): void
    {
        $this->requireRole(Roles::TI);
        $pdo = Database::getInstance();
        $svc = new TicketService($pdo);
        $t = $svc->find($id);
        if (!self::acceso(Auth::user(), $t)[1]) {
            throw new HttpException(404, 'El ticket solicitado no existe.');
        }
        // Si se cambió la ficha en el formulario (?ficha=), se muestran los equipos de ese trabajador.
        $ficha = strtoupper(trim((string) ($_GET['ficha'] ?? $t['solicitante_ficha'])));
        $st = $pdo->prepare('SELECT id, ficha, nombre FROM usuarios WHERE ficha = ? AND activo = 1');
        $st->execute([$ficha]);
        $trab = $st->fetch() ?: ['id' => $t['usuario_solicitante_id'], 'ficha' => $t['solicitante_ficha'], 'nombre' => $t['solicitante_nombre']];
        $this->view('tickets/editar', [
            'title'    => 'Editar ' . $t['folio'],
            'ticket'   => $t,
            'trab'     => $trab,
            'equipos'  => $svc->equiposDeUsuario((int) $trab['id']),
            'contacto' => $svc->contactoDe((int) $trab['id']),
            'catalogo' => (new UbicacionFisicaService($pdo))->catalogo(),
        ]);
    }

    /** POST /tickets/{id}/editar */
    public function updateDatos(int $id): void
    {
        $this->requireRole(Roles::TI);
        $this->verifyCsrf();
        $svc = new TicketService(Database::getInstance());
        $t = $svc->find($id);
        if (!self::acceso(Auth::user(), $t)[1]) {
            throw new HttpException(404, 'El ticket solicitado no existe.');
        }
        $in = [];
        foreach (['titulo', 'tipo_ticket', 'ficha', 'equipo_id', 'componente_afectado', 'canal', 'reporta_nombre', 'reporta_ext',
                  'correo_trabajador', 'ext_trabajador', 'recibe_correos', 'reportada_instalacion_id', 'reportada_ubicacion_fisica_id', 'reportada_nivel_id', 'reportada_ala', 'reportada_referencia'] as $k) {
            $in[$k] = $this->input($k);
        }
        $in['descripcion'] = is_string($_POST['descripcion'] ?? null) ? (string) $_POST['descripcion'] : '';
        try {
            $n = $svc->editarDatos($t, Auth::user(), $in);
            Session::flash($n > 0 ? 'success' : 'info', $n > 0 ? 'Datos del ticket corregidos; quedó en el seguimiento.' : 'No hubo cambios.');
        } catch (ValidationException $e) {
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            redirect('/tickets/' . $id . '/editar?ficha=' . rawurlencode($in['ficha']));
        }
        redirect('/tickets/' . $id);
    }

    /**
     * Panel de gestión: instalaciones activas (las del usuario primero) y, por
     * cada una, sus agentes y supervisores (sin cuentas de prueba). Uno mismo
     * vale en todas; quien lo tiene ahora, en la instalación actual del ticket.
     *
     * @param array<string, mixed> $ticket
     * @return array{0: list<array{id: int, nombre: string, mia: bool}>, 1: list<array{id: int, nombre: string, insts: string}>, 2: int}
     */
    private static function asignablesDe(array $ticket): array
    {
        $pdo = Database::getInstance();
        $user = Auth::user();
        $alcance = new \App\Services\Alcance($pdo);
        $insts = (new \App\Services\MesaService($pdo))->instalacionesMesa($user);
        $actualInst = $ticket['instalacion_id'] !== null ? (int) $ticket['instalacion_id'] : 0;
        // Por omisión: la instalación del ticket; si no tiene, la del usuario.
        $elegida = $actualInst;
        if ($elegida === 0) {
            $mias = $alcance->instalacionesDe((int) $user['id']);
            $elegida = $mias !== [] ? (int) $mias[0] : 0;
        }
        $por = [];
        $nombres = [];
        foreach ($insts as $i) {
            foreach ($alcance->asignablesEn($i['id']) as $m) {
                $nombres[$m['id']] = $m['nombre'];
                $por[$m['id']][] = (string) $i['id'];
            }
        }
        $yo = (int) $user['id'];
        $nombres[$yo] = (string) $user['nombre'];
        $por[$yo] = ['*'];
        $actual = (int) ($ticket['agente_asignado_id'] ?? 0);
        if ($actual > 0 && !isset($nombres[$actual])) {
            $nombres[$actual] = (string) ($ticket['agente_nombre'] ?? 'Asignado actual');
            $por[$actual] = [(string) $actualInst];
        }
        $lista = [];
        foreach ($nombres as $id => $n) {
            $lista[] = ['id' => (int) $id, 'nombre' => $n, 'insts' => implode(' ', $por[$id])];
        }
        usort($lista, static fn (array $a, array $b): int => strcmp($a['nombre'], $b['nombre']));
        return [$insts, $lista, $elegida];
    }

    public function show(int $id): void
    {
        $this->requireLogin();
        $user = Auth::user();
        $service = new TicketService(Database::getInstance());

        $ticket = $service->find($id);
        [$puedeVer, $esTi] = self::acceso($user, $ticket);
        // 404 (no 403) para no revelar que el folio existe.
        if (!$puedeVer) {
            throw new HttpException(404, 'El ticket solicitado no existe.');
        }

        [$instGestion, $agentes, $instElegida] = $esTi ? self::asignablesDe($ticket) : [[], [], 0];
        $reasig = null;
        if ($ticket['tipo_ticket'] === 'reasignacion' && \App\Services\ReasignacionService::disponible(Database::getInstance())) {
            $rs = new \App\Services\ReasignacionService(Database::getInstance());
            $reasig = $rs->deTicket($id);
            if ($reasig !== null) {
                $jefeFicha = (string) ($reasig['jefe_ficha'] ?: ($ticket['solicitante_jefe_ficha'] ?? ''));
                $st = Database::getInstance()->prepare('SELECT email FROM usuarios WHERE ficha = ?');
                $st->execute([$jefeFicha]);
                $reasig += [
                    'es_supervisor' => $esTi && $rs->esSupervisorDe($user, $reasig),
                    'puede_atender' => $esTi && $rs->puedeAtender($user, $reasig),
                    'agentes'       => $esTi ? $rs->agentesPara($reasig, $user) : [],
                    'jefe_sugerido' => ['ficha' => $jefeFicha, 'email' => (string) ($reasig['jefe_email'] ?: $st->fetchColumn())],
                    'forms'         => $rs->formsUrl(),
                ];
            }
        }
        $this->view('tickets/show', [
            'title'        => $ticket['folio'],
            'reasig'       => $reasig,
            'instGestion'  => $instGestion,
            'instElegida'  => $instElegida,
            'ticket'       => $ticket,
            'comentarios'  => $service->comentarios($id, $esTi),
            'adjuntos'     => $service->archivosDe($id, $esTi),
            'garantias'    => $ticket['equipo_id'] !== null
                ? (new GarantiaService(Database::getInstance()))->activasDeEquipo((int) $ticket['equipo_id'])
                : [],
            'esTi'         => $esTi,
            'sla'          => $esTi ? (new \App\Services\SlaService(Database::getInstance()))->estado($ticket) : null,
            'estados'      => $esTi ? Catalog::estados() : [],
            'departamentos' => $esTi ? Catalog::departamentos() : [],
            'agentes'      => $agentes,
            'categorias'   => (new \App\Services\CategoriaService(Database::getInstance()))->todas(),
            'equiposTi'    => $service->equiposDelTicket($id),
            'formatos'     => modulo('formatos') ? (new \App\Services\FormatoService(Database::getInstance()))->deTicket($id) : [],
            'plantillas'   => $esTi && modulo('plantillas') ? (new \App\Services\PlantillaService(Database::getInstance()))->todas(true) : null,
            // Sugerencia en vivo (disponibilidad de hoy) mientras no haya agente.
            'candidatos'   => $esTi && $ticket['agente_asignado_id'] === null && (int) $ticket['es_cierre'] === 0
                ? array_slice((new \App\Services\AsignadorService(Database::getInstance()))->candidatos($id), 0, 3)
                : [],
        ]);
    }

    public function comment(int $id): void
    {
        $this->requireLogin();
        $this->verifyCsrf();
        $user = Auth::user();
        $service = new TicketService(Database::getInstance());

        $ticket = $service->find($id);
        [$puedeVer, $esTi] = self::acceso($user, $ticket);
        if (!$puedeVer) {
            throw new HttpException(404, 'El ticket solicitado no existe.');
        }

        $mensaje = is_string($_POST['mensaje'] ?? null) ? (string) $_POST['mensaje'] : '';
        $archivos = self::archivosTicket();
        $guardados = [];
        try {
            $interna = $esTi && !empty($_POST['es_nota_interna']);
            $guardados = $archivos->guardarVarios(self::subidas('adjuntos'), 'adjuntos', 5);
            $service->addComment($ticket, $user, $mensaje, $interna, $guardados);
            Notifier::comentario($id, (int) $user['id'], trim($mensaje), $interna);
            Session::flash('success', !empty($_POST['es_nota_interna']) && $esTi ? 'Nota interna agregada.' : 'Comentario enviado.');
        } catch (ValidationException $e) {
            $archivos->descartar($guardados);
            foreach ($e->errors() as $error) {
                Session::flash('danger', $error);
            }
            $this->rememberInput(['mensaje']);
        }
        redirect('/tickets/' . $id . '#comentarios');
    }

    /** GET /tickets/archivo/{id}: solo quien puede ver el ticket; los de notas internas, solo TI que lo gestiona. */
    public function archivo(int $id): void
    {
        $this->requireLogin();
        $service = new TicketService(Database::getInstance());
        $a = $service->archivo($id);
        $ticket = $a !== null ? $service->find((int) $a['ticket_id']) : null;
        [$puedeVer, $esTi] = self::acceso(Auth::user(), $ticket);
        if ($a === null || !$puedeVer || ((int) $a['interno'] === 1 && !$esTi)) {
            throw new HttpException(404, 'El archivo no existe.');
        }
        self::archivosTicket()->enviar($a);
    }

    private static function archivosTicket(): ArchivoService
    {
        return new ArchivoService(STORAGE_PATH . '/tickets');
    }

    /**
     * [puede verlo, lo gestiona como TI]. El personal de TI solo gestiona
     * tickets de su alcance (instalación, asignados o sin instalación); fuera
     * de él, si es el solicitante, lo ve como cualquier trabajador.
     *
     * @param array<string, mixed>      $user
     * @param array<string, mixed>|null $ticket
     * @return array{0: bool, 1: bool}
     */
    public static function acceso(array $user, ?array $ticket): array
    {
        if ($ticket === null) {
            return [false, false];
        }
        $alcance = new Alcance(Database::getInstance());
        $comoTi = Roles::esTi($user['rol'] ?? null)
            && $alcance->puedeVerTicket($user, ['usuario_solicitante_id' => 0] + $ticket);
        return [
            $comoTi || $alcance->puedeVerTicket($user, $ticket)
                || (new \App\Services\DelegacionService(Database::getInstance()))->puedeVerTicket($user, $ticket),
            $comoTi,
        ];
    }

    /** @return array{0: int, 1: int, 2: int} página, total de páginas, offset */
    public static function paginate(int $total, int $perPage = self::PER_PAGE): array
    {
        $pages = max(1, (int) ceil($total / $perPage));
        $page = (int) ($_GET['p'] ?? 1);
        $page = min(max(1, $page), $pages);
        return [$page, $pages, ($page - 1) * $perPage];
    }
}
