<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Folio;
use App\Core\Roles;
use App\Core\ValidationException;
use PDO;
use Throwable;

/**
 * Reglas de negocio de tickets (CLAUDE.md, secciones 3.C y 3.D).
 *
 *  - Equipos del usuario ordenados por es_principal DESC.
 *  - Hostname manual con prefijo PM + 3 caracteres.
 *  - Componente afectado (equipo, monitor_1, monitor_2, general).
 *  - Ubicación reportada vs. ubicación GECA: si difiere se actualiza
 *    equipos.ubicacion_real_id, se marca discrepancia_ubicacion = 1 y se
 *    genera (una sola vez por equipo) un ticket "actualizacion_ubicacion"
 *    para Control de Resguardos GECA.
 */
final class TicketService
{
    public const HOSTNAME_PATTERN = '/^PM[A-Z0-9]{3}[A-Z0-9-]{1,25}$/';

    public function __construct(private readonly PDO $pdo)
    {
    }

    // ==================================================================
    //  Consultas
    // ==================================================================

    /**
     * Equipos vigentes o no del usuario, con el principal primero.
     *
     * @return list<array<string, mixed>>
     */
    public function equiposDeUsuario(int $usuarioId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT e.id, e.serie, e.tipo_componente, e.marca, e.modelo, e.perfil, e.es_principal, e.vigente_en_geca,
                    e.real_ubicacion_fisica_id, e.real_nivel_id, e.real_ala,
                    e.serie_monitor1, e.marca_monitor1, e.modelo_monitor1,
                    e.serie_monitor2, e.marca_monitor2, e.modelo_monitor2,
                    e.ubicacion_geca_id, e.ubicacion_real_id,
                    ug.eps AS g_eps, ug.subdireccion AS g_subdireccion, ug.gerencia AS g_gerencia,
                    ug.zona AS g_zona, ug.sector AS g_sector, ug.inmueble AS g_inmueble,
                    ur.eps AS r_eps, ur.subdireccion AS r_subdireccion, ur.gerencia AS r_gerencia,
                    ur.zona AS r_zona, ur.sector AS r_sector, ur.inmueble AS r_inmueble
               FROM equipos e
               LEFT JOIN ubicaciones ug ON ug.id = e.ubicacion_geca_id
               LEFT JOIN ubicaciones ur ON ur.id = e.ubicacion_real_id
              WHERE e.usuario_id = ?
              ORDER BY e.es_principal DESC, e.vigente_en_geca DESC,
                       (e.tipo_componente IS NULL OR e.tipo_componente IN (\'' . implode("', '", GecaSyncService::COMPUTADORAS) . '\')) DESC,
                       e.serie'
        );
        $stmt->execute([$usuarioId]);

        $rows = [];
        $fisicas = new UbicacionFisicaService($this->pdo);
        foreach ($stmt->fetchAll() as $r) {
            $r['ubicacion_geca'] = $r['ubicacion_geca_id'] !== null ? Catalog::etiquetaUbicacion(self::prefixed($r, 'g_')) : null;
            $r['ubicacion_real'] = $r['ubicacion_real_id'] !== null ? Catalog::etiquetaUbicacion(self::prefixed($r, 'r_')) : null;
            $r['ubicacion_fisica'] = $r['real_ubicacion_fisica_id'] !== null
                ? $fisicas->etiqueta((int) $r['real_ubicacion_fisica_id'], $r['real_nivel_id'] !== null ? (int) $r['real_nivel_id'] : null, $r['real_ala'])
                : null;
            $instReal = $r['real_ubicacion_fisica_id'] !== null ? $fisicas->instalacionDeUbicacion((int) $r['real_ubicacion_fisica_id']) : null;
            $instGeca = $fisicas->instalacionDeInmuebleGeca($r['g_inmueble'] ?? null);
            $r['discrepancia'] = $instReal !== null && $instGeca !== null && $instReal !== $instGeca;
            $rows[] = $r;
        }
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        // Categoría solo si ya se importó la migración.
        $conCat = (new CategoriaService($this->pdo))->disponible();
        $catSel = $conCat ? ', cat.nombre AS categoria_nombre, cat.descripcion AS categoria_descripcion' : ', NULL AS categoria_nombre, NULL AS categoria_descripcion';
        $catJoin = $conCat ? ' LEFT JOIN categorias cat ON cat.id = t.categoria_id' : '';
        $recibe = self::recibeCorreosDisponible($this->pdo) ? 's.recibe_correos' : '1';
        $stmt = $this->pdo->prepare(
            'SELECT t.*,
                    s.nombre AS solicitante_nombre, s.ficha AS solicitante_ficha, s.email AS solicitante_email,
                    ' . $recibe . ' AS solicitante_recibe, s.registrado AS solicitante_registrado,
                    s.telefono_ext AS solicitante_ext, s.celular AS solicitante_celular,
                    s.jefe_nombre AS solicitante_jefe, s.jefe_ficha AS solicitante_jefe_ficha,
                    cp.nombre AS creado_por_nombre, cp.email AS creado_por_email, cp.telefono_ext AS creado_por_ext, cp.celular AS creado_por_celular,
                    e.tipo_componente, e.ubicacion_referencia AS geca_referencia,
                    a.nombre AS agente_nombre,
                    d.nombre AS departamento_nombre,
                    es.nombre AS estado_nombre, es.color_hex AS estado_color, es.es_cierre,
                    e.serie, e.marca, e.modelo, e.serie_monitor1, e.marca_monitor1, e.modelo_monitor1,
                    e.serie_monitor2, e.marca_monitor2, e.modelo_monitor2, e.ubicacion_geca_id,
                    ur.eps AS r_eps, ur.subdireccion AS r_subdireccion, ur.gerencia AS r_gerencia,
                    ur.zona AS r_zona, ur.sector AS r_sector, ur.inmueble AS r_inmueble,
                    ug.eps AS g_eps, ug.subdireccion AS g_subdireccion, ug.gerencia AS g_gerencia,
                    ug.zona AS g_zona, ug.sector AS g_sector, ug.inmueble AS g_inmueble,
                    inst.nombre AS instalacion_nombre, ubf.indicaciones' . $catSel . '
               FROM tickets t
               LEFT JOIN instalaciones inst ON inst.id = t.instalacion_id
               LEFT JOIN ubicaciones_fisicas ubf ON ubf.id = t.reportada_ubicacion_fisica_id
               JOIN usuarios s       ON s.id = t.usuario_solicitante_id
               LEFT JOIN usuarios cp ON cp.id = t.creado_por_id
               LEFT JOIN usuarios a  ON a.id = t.agente_asignado_id
               JOIN departamentos d  ON d.id = t.departamento_id
               JOIN estados es       ON es.id = t.estado_id
               LEFT JOIN equipos e   ON e.id = t.equipo_id
               LEFT JOIN ubicaciones ur ON ur.id = t.ubicacion_reportada_id
               LEFT JOIN ubicaciones ug ON ug.id = e.ubicacion_geca_id' . $catJoin . '
              WHERE t.id = ?'
        );
        $stmt->execute([$id]);
        $t = $stmt->fetch();
        if (!$t) {
            return null;
        }
        $t['ubicacion_reportada'] = $t['ubicacion_reportada_id'] !== null ? Catalog::etiquetaUbicacion(self::prefixed($t, 'r_')) : null;
        $t['ubicacion_geca'] = $t['ubicacion_geca_id'] !== null ? Catalog::etiquetaUbicacion(self::prefixed($t, 'g_')) : null;
        $t['ubicacion_fisica'] = $t['reportada_ubicacion_fisica_id'] !== null
            ? (new UbicacionFisicaService($this->pdo))->etiqueta(
                (int) $t['reportada_ubicacion_fisica_id'],
                $t['reportada_nivel_id'] !== null ? (int) $t['reportada_nivel_id'] : null,
                $t['reportada_ala']
            )
            : null;
        $t['indicaciones'] = $t['indicaciones'] !== null && trim((string) $t['indicaciones']) !== '' ? (string) $t['indicaciones'] : null;
        return $t;
    }

    /** @return list<array<string, mixed>> */
    public function comentarios(int $ticketId, bool $incluirInternas): array
    {
        $sql = 'SELECT c.id, c.mensaje, c.es_nota_interna, c.creado_en, c.usuario_id,
                       u.nombre AS autor, u.rol AS autor_rol
                  FROM comentarios c
                  JOIN usuarios u ON u.id = c.usuario_id
                 WHERE c.ticket_id = ?' . ($incluirInternas ? '' : ' AND c.es_nota_interna = 0') . '
                 ORDER BY c.creado_en, c.id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$ticketId]);
        return $stmt->fetchAll();
    }

    // ==================================================================
    //  Alta de ticket
    // ==================================================================

    /**
     * @param array<string, mixed>  $user  usuario autenticado
     * @param array<string, string> $in    datos del formulario
     * @return array{id: int, folio: string, discrepancia: bool, vinculado: ?string}
     */
    public function create(array $user, array $in, array $archivos = []): array
    {
        $esTi = Roles::esTi($user['rol']);
        $errors = [];

        // A nombre de otra persona: delegación (la secretaria levanta por su jefe) o
        // supervisión (el supervisor, por un trabajador de sus instalaciones).
        $userId = (int) $user['id'];
        $creadoPor = null;
        $para = (int) ($in['para_usuario_id'] ?? 0);
        // Mesa de Tickets: TI levanta a nombre de cualquier trabajador (teléfono, presencial…).
        $mesa = $esTi && ($in['mesa'] ?? '') === '1';
        $mesaSvc = new MesaService($this->pdo);
        $mesaInst = null;
        if ($mesa) {
            if ($para <= 0) {
                throw new ValidationException(['Busca y elige al trabajador que reporta.']);
            }
            $st = $this->pdo->prepare('SELECT activo FROM usuarios WHERE id = ?');
            $st->execute([$para]);
            if ((int) $st->fetchColumn() !== 1) {
                throw new ValidationException(['El trabajador no existe o está inactivo.']);
            }
            $mesaInst = (int) ($in['mesa_instalacion_id'] ?? 0);
            // Cualquier agente o supervisor levanta en cualquier instalación activa.
            if (!$mesaSvc->instalacionActiva($mesaInst)) {
                throw new ValidationException(['Elige la instalación donde se levanta el ticket.']);
            }
        }
        if ($para > 0 && $para !== $userId) {
            if (!$mesa && !(new DelegacionService($this->pdo))->puedeLevantarPor($userId, $para)
                && !(new Alcance($this->pdo))->puedeLevantarPara($user, $para)) {
                throw new ValidationException(['No estás autorizado para levantar tickets a nombre de esa persona.']);
            }
            $creadoPor = $userId;
            $userId = $para;
        }

        $categorias = new CategoriaService($this->pdo);
        $tipo = $in['tipo_ticket'] ?? '';
        $tiposTi = $esTi && $creadoPor === null && $categorias->disponible();
        $esTipoTi = in_array($tipo, Catalog::TIPOS_TI, true);
        if (!in_array($tipo, Catalog::TIPOS_USUARIO, true) && !($tiposTi && $esTipoTi)) {
            $errors[] = 'Selecciona el tipo de ticket.';
        }
        if ($tipo === 'reasignacion' && !ReasignacionService::disponible($this->pdo)) {
            $errors[] = 'Falta importar la migración 2026-12-11_reasignacion.sql para usar Reasignación de equipo.';
        }
        $categoriaId = null;
        if ($categorias->disponible()) {
            try {
                $categoriaId = $categorias->validar((int) ($in['categoria_id'] ?? 0));
            } catch (ValidationException $e) {
                $errors = array_merge($errors, $e->errors());
            }
        }
        // Tickets de TI: varios equipos (lista y/o series pegadas).
        $equiposTi = [];
        if ($tiposTi && $esTipoTi) {
            try {
                $equiposTi = $this->resolverEquipos((array) ($in['equipos'] ?? []), (string) ($in['equipos_series'] ?? ''));
            } catch (ValidationException $e) {
                $errors = array_merge($errors, $e->errors());
            }
        }
        $prioridad = $in['prioridad'] ?? 'media';
        $permitidas = $esTi ? array_keys(Catalog::PRIORIDADES) : Catalog::PRIORIDADES_USUARIO;
        if (!in_array($prioridad, $permitidas, true)) {
            $errors[] = 'Selecciona una prioridad válida.';
        }

        $titulo = self::cleanLine($in['titulo'] ?? '');
        if (mb_strlen($titulo) < 5 || mb_strlen($titulo) > 180) {
            $errors[] = 'El título debe tener entre 5 y 180 caracteres.';
        }
        $descripcion = self::cleanText($in['descripcion'] ?? '');
        if (mb_strlen($descripcion) < 10 || mb_strlen($descripcion) > 5000) {
            $errors[] = 'Describe el problema con al menos 10 caracteres (máximo 5000).';
        }

        // Equipo (debe pertenecer al usuario) y componente. En los tickets de TI
        // los equipos van en la lista de varios.
        $equipo = null;
        $equipoId = $esTipoTi ? 0 : (int) ($in['equipo_id'] ?? 0);
        if ($equipoId > 0) {
            foreach ($this->equiposDeUsuario($userId) as $eq) {
                if ((int) $eq['id'] === $equipoId) {
                    $equipo = $eq;
                    break;
                }
            }
            if ($equipo === null) {
                $errors[] = $creadoPor === null
                    ? 'El equipo seleccionado no está asignado a tu ficha.'
                    : 'El equipo seleccionado no está asignado a la ficha de esa persona.';
            }
        }

        if ($tipo === 'formateo' && $equipo === null) {
            $errors[] = 'Para solicitar un formateo elige el equipo que se va a formatear.';
        }

        $componente = $in['componente_afectado'] ?? 'general';
        if ($equipo === null) {
            $componente = 'general';
        } else {
            $validos = ['equipo', 'general'];
            if (!empty($equipo['serie_monitor1'])) {
                $validos[] = 'monitor_1';
            }
            if (!empty($equipo['serie_monitor2'])) {
                $validos[] = 'monitor_2';
            }
            if (!in_array($componente, $validos, true)) {
                $errors[] = 'El componente seleccionado no corresponde a ese equipo.';
            }
        }

        $hostname = strtoupper((string) preg_replace('/\s+/', '', $in['hostname_reportado'] ?? ''));
        if ($hostname !== '' && preg_match(self::HOSTNAME_PATTERN, $hostname) !== 1) {
            $errors[] = 'El hostname debe iniciar con "PM" + 3 caracteres y la serie (ej. PMPPP' . ($equipo['serie'] ?? '5CG1234XYZ') . '), máximo 30 caracteres.';
        }

        // Ubicación física reportada (spec 7.1 / 8.1): obligatoria cuando ya
        // existe catálogo; mientras esté vacío, el ticket entra sin instalación.
        $fisica = null;
        $ubicaciones = new UbicacionFisicaService($this->pdo);
        $capturada = (int) ($in['reportada_ubicacion_fisica_id'] ?? 0) > 0;
        // En los tickets de TI la ubicación es opcional: el trabajo puede abarcar varios edificios.
        // En la Mesa también es opcional (quien llama no siempre sabe dónde está); la instalación es la de la mesa.
        if ($capturada || ($ubicaciones->hayCatalogo() && !$esTipoTi && !$mesa)) {
            try {
                $fisica = $ubicaciones->validar($in, 'reportada');
                if ($mesa && $fisica['instalacion_id'] !== $mesaInst) {
                    $errors[] = 'La ubicación debe ser de la instalación donde estás atendiendo.';
                }
            } catch (ValidationException $e) {
                $errors = array_merge($errors, $e->errors());
            }
        }
        $canal = $mesa ? (string) ($in['canal'] ?? '') : 'portal';
        if ($mesa && !array_key_exists($canal, MesaService::CANALES)) {
            $errors[] = 'Indica por dónde llegó el reporte (teléfono, presencial, correo o Teams).';
        }
        $reportaNombre = $mesa ? self::cleanLine((string) ($in['reporta_nombre'] ?? '')) : '';
        $reportaExt = $mesa ? self::cleanLine((string) ($in['reporta_ext'] ?? '')) : '';
        if (mb_strlen($reportaNombre) > 150 || mb_strlen($reportaExt) > 30) {
            $errors[] = 'El nombre o la extensión de quien reporta son demasiado largos.';
        }
        // A quién se asigna desde la Mesa: fila (nadie), yo, u otro agente de TI.
        $asignar = $mesa ? (string) ($in['asignar'] ?? 'fila') : 'fila';
        $asignarA = null;
        if ($asignar === 'yo') {
            $asignarA = (int) $user['id'];
        } elseif (ctype_digit($asignar) && (int) $asignar > 0) {
            foreach ((new Alcance($this->pdo))->asignables($mesaInst, $user) as $ag) {
                if ($ag['id'] === (int) $asignar) {
                    $asignarA = $ag['id'];
                }
            }
            if ($asignarA === null) {
                $errors[] = 'Solo puedes asignar el ticket a personal de TI de esa instalación o a ti.';
            }
        }

        // Contacto del trabajador cuando TI levanta a su nombre (Mesa o Nuevo ticket).
        $contactoTi = $esTi && $creadoPor !== null;
        if ($contactoTi) {
            $errors = array_merge($errors, $this->erroresCorreo($userId, (string) ($in['correo_trabajador'] ?? '')));
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        // Regla D por instalación: inmueble GECA del equipo → instalación física.
        $instalacionGeca = $equipo !== null ? $ubicaciones->instalacionDeInmuebleGeca($equipo['g_inmueble'] ?? null) : null;
        $discrepancia = $equipo !== null && $fisica !== null && $instalacionGeca !== null
            && $instalacionGeca !== $fisica['instalacion_id'];

        $this->pdo->beginTransaction();
        try {
            [$id, $folio] = $this->insertTicket([
                'tipo_ticket'            => $tipo,
                'titulo'                 => $titulo,
                'descripcion'            => $descripcion,
                'prioridad'              => $prioridad,
                'usuario_solicitante_id' => $userId,
                'creado_por_id'          => $creadoPor,
                'categoria_id'           => $categoriaId,
                'departamento_id'        => Catalog::departamentoParaTipo($tipo),
                'estado_id'              => Catalog::estadoIdPorNombre(Catalog::ESTADO_INICIAL),
                'equipo_id'              => $equipo !== null ? (int) $equipo['id'] : null,
                'componente_afectado'    => $componente,
                'hostname_reportado'     => $hostname !== '' ? $hostname : null,
                'discrepancia_ubicacion' => $discrepancia ? 1 : 0,
            ] + self::camposFisicos($fisica));
            $vinculado = null;
            $instTicket = $fisica['instalacion_id'] ?? $mesaInst;
            if ($mesa && $fisica === null && $mesaInst !== null) {
                $this->pdo->prepare('UPDATE tickets SET instalacion_id = ? WHERE id = ?')->execute([$mesaInst, $id]);
            }
            // Turno del día por instalación (KM45-DIC-10-007) para la fila de la Mesa.
            if ($mesaSvc->disponible()) {
                $turno = $instTicket !== null && !$esTipoTi ? $mesaSvc->siguienteTurno((int) $instTicket) : null;
                $this->pdo->prepare(
                    'UPDATE tickets SET turno = ?, turno_fecha = ?, turno_num = ?, canal = ?, reporta_nombre = ?, reporta_ext = ? WHERE id = ?'
                )->execute([
                    $turno['turno'] ?? null, $turno['fecha'] ?? null, $turno['num'] ?? null, $esTipoTi ? null : $canal,
                    $reportaNombre !== '' ? $reportaNombre : null, $reportaExt !== '' ? $reportaExt : null, $id,
                ]);
            }
            if ($contactoTi) {
                $this->actualizarContacto($userId, (string) ($in['correo_trabajador'] ?? ''), (string) ($in['ext_trabajador'] ?? ''),
                    isset($in['recibe_correos']) && $in['recibe_correos'] !== '' ? $in['recibe_correos'] === '1' : null);
            }
            if ($equipo !== null && $fisica !== null) {
                // La ubicación física real del equipo siempre refleja el último reporte.
                $this->pdo->prepare(
                    'UPDATE equipos SET real_ubicacion_fisica_id = ?, real_nivel_id = ?, real_ala = ? WHERE id = ?'
                )->execute([$fisica['ubicacion_fisica_id'], $fisica['nivel_id'], $fisica['ala'], (int) $equipo['id']]);
                if ($discrepancia) {
                    $vinculado = $this->registrarDiscrepancia($equipo, $userId, $folio, $fisica);
                }
            }

            $this->guardarAdjuntos($id, null, $userId, false, $archivos);
            if ($tipo === 'formateo') {
                (new FormatoService($this->pdo))->emitir($id, $user);
            }
            if ($tipo === 'reasignacion') {
                (new ReasignacionService($this->pdo))->crearParaTicket($id, $userId, $descripcion);
            }
            if ($esTipoTi) {
                // Ticket propio de TI: queda asignado a quien lo levanta, con sus equipos.
                $ins = $this->pdo->prepare('INSERT INTO ticket_equipos (ticket_id, equipo_id) VALUES (?, ?)');
                foreach ($equiposTi as $eid) {
                    $ins->execute([$id, $eid]);
                }
                $this->pdo->prepare('UPDATE tickets SET agente_asignado_id = ?, atendido_en = CURRENT_TIMESTAMP WHERE id = ?')->execute([$userId, $id]);
                $asignadoA = null;
                $tareaCompleta = $this->sumarATarea((int) ($in['tarea_asignacion_id'] ?? 0), $user, $id, $folio, $titulo, $equiposTi);
            } elseif ($mesa) {
                // Mesa: queda en la fila por turno, o asignado a quien lo atiende ya.
                $asignadoA = null;
                if ($asignarA !== null) {
                    $this->pdo->prepare('UPDATE tickets SET agente_asignado_id = ?, estado_id = ?, atendido_en = CURRENT_TIMESTAMP WHERE id = ?')
                        ->execute([$asignarA, Catalog::estadoIdPorNombre(Catalog::ESTADO_EN_PROCESO), $id]);
                    $asignadoA = $asignarA !== (int) $user['id'] ? $asignarA : null;
                }
            } else {
                $asignadoA = (new AsignadorService($this->pdo))->alCrear($id);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'id' => $id, 'folio' => $folio, 'discrepancia' => $discrepancia, 'vinculado' => $vinculado, 'asignado_a' => $asignadoA,
            'tarea_completa' => $tareaCompleta ?? null,
        ];
    }

    /**
     * Genera el ticket "actualizacion_ubicacion" para Resguardos, o agrega
     * una nota al que ya esté abierto para ese equipo (evita duplicados).
     *
     * @param array<string, mixed> $equipo
     * @param array{instalacion_id: int, ubicacion_fisica_id: int, nivel_id: int, ala: string, referencia: ?string} $fisica
     */
    private function registrarDiscrepancia(array $equipo, int $userId, string $folioOrigen, array $fisica): string
    {
        $etiquetaReal = (new UbicacionFisicaService($this->pdo))
            ->etiqueta($fisica['ubicacion_fisica_id'], $fisica['nivel_id'], $fisica['ala']);
        $etiquetaGeca = (string) ($equipo['ubicacion_geca'] ?? 'sin ubicación en GECA');
        $cierre = Catalog::estadosCierreIds();

        $sql = "SELECT id, folio FROM tickets
                 WHERE equipo_id = ? AND tipo_ticket = 'actualizacion_ubicacion'";
        $params = [(int) $equipo['id']];
        if ($cierre !== []) {
            $sql .= ' AND estado_id NOT IN (' . implode(',', array_fill(0, count($cierre), '?')) . ')';
            $params = array_merge($params, $cierre);
        }
        $sql .= ' ORDER BY id DESC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $abierto = $stmt->fetch();

        if ($abierto) {
            $this->insertComment(
                (int) $abierto['id'],
                $userId,
                "[Sistema] El ticket {$folioOrigen} volvió a reportar el equipo {$equipo['serie']} en: {$etiquetaReal}.",
                true
            );
            return (string) $abierto['folio'];
        }

        [, $folio] = $this->insertTicket([
            'tipo_ticket'            => 'actualizacion_ubicacion',
            'titulo'                 => mb_substr("Actualizar resguardo GECA — serie {$equipo['serie']}", 0, 180),
            'descripcion'            => "Generado automáticamente desde el ticket {$folioOrigen}.\n\n"
                . "Equipo: {$equipo['serie']} " . trim(($equipo['marca'] ?? '') . ' ' . ($equipo['modelo'] ?? '')) . "\n"
                . "Ubicación en GECA: {$etiquetaGeca}\n"
                . "Ubicación física reportada: {$etiquetaReal}\n\n"
                . 'Tramitar el cambio de resguardo en GECA para que coincida con la ubicación física.',
            'prioridad'              => 'media',
            'usuario_solicitante_id' => $userId,
            'departamento_id'        => Catalog::departamentoParaTipo('actualizacion_ubicacion'),
            'estado_id'              => Catalog::estadoIdPorNombre(Catalog::ESTADO_INICIAL),
            'equipo_id'              => (int) $equipo['id'],
            'componente_afectado'    => 'equipo',
            'hostname_reportado'     => null,
            'discrepancia_ubicacion' => 1,
        ] + self::camposFisicos($fisica));
        return $folio;
    }

    /** @param array<string, mixed> $d */
    /** @return array{0: int, 1: string} id y folio */
    private function insertTicket(array $d): array
    {
        // Folio temporal único; se reemplaza por TK-AAAA-NNNNNN aleatorio.
        $stmt = $this->pdo->prepare(
            'INSERT INTO tickets (folio, tipo_ticket, titulo, descripcion, prioridad, usuario_solicitante_id, creado_por_id,
                                  departamento_id, estado_id, equipo_id, componente_afectado, hostname_reportado,
                                  discrepancia_ubicacion, instalacion_id, reportada_ubicacion_fisica_id,
                                  reportada_nivel_id, reportada_ala, referencia'
            . (isset($d['categoria_id']) ? ', categoria_id' : '') . ')
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?' . (isset($d['categoria_id']) ? ', ?' : '') . ')'
        );
        $stmt->execute([
            'TMP-' . bin2hex(random_bytes(8)),
            $d['tipo_ticket'], $d['titulo'], $d['descripcion'], $d['prioridad'], $d['usuario_solicitante_id'], $d['creado_por_id'] ?? null,
            $d['departamento_id'], $d['estado_id'], $d['equipo_id'], $d['componente_afectado'], $d['hostname_reportado'],
            $d['discrepancia_ubicacion'], $d['instalacion_id'], $d['reportada_ubicacion_fisica_id'],
            $d['reportada_nivel_id'], $d['reportada_ala'], $d['referencia'],
            ...(isset($d['categoria_id']) ? [$d['categoria_id']] : []),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        return [$id, Folio::asignar($this->pdo, 'tickets', 'TK', $id)];
    }

    /**
     * @param array{instalacion_id: int, ubicacion_fisica_id: int, nivel_id: int, ala: string, referencia: ?string}|null $fisica
     * @return array<string, mixed>
     */
    private static function camposFisicos(?array $fisica): array
    {
        return [
            'instalacion_id'                => $fisica['instalacion_id'] ?? null,
            'reportada_ubicacion_fisica_id' => $fisica['ubicacion_fisica_id'] ?? null,
            'reportada_nivel_id'            => $fisica['nivel_id'] ?? null,
            'reportada_ala'                 => $fisica['ala'] ?? null,
            'referencia'                    => $fisica['referencia'] ?? null,
        ];
    }


    // ==================================================================
    //  Seguimiento
    // ==================================================================

    /**
     * Comentario del solicitante o de TI.
     *
     * @param array<string, mixed> $ticket
     * @param array<string, mixed> $user
     */
    public function addComment(array $ticket, array $user, string $mensaje, bool $interna, array $archivos = []): void
    {
        $esTi = Roles::esTi($user['rol']);
        $mensaje = self::cleanText($mensaje);
        $errors = [];
        if (mb_strlen($mensaje) < 2 || mb_strlen($mensaje) > 5000) {
            $errors[] = 'El comentario debe tener entre 2 y 5000 caracteres.';
        }
        if (!$esTi && (int) $ticket['es_cierre'] === 1) {
            $errors[] = 'Este ticket ya está cerrado. Si el problema continúa, crea un ticket nuevo.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $this->pdo->beginTransaction();
        try {
            $comentarioId = $this->insertComment((int) $ticket['id'], (int) $user['id'], $mensaje, $esTi && $interna);
            $this->guardarAdjuntos((int) $ticket['id'], $comentarioId, (int) $user['id'], $esTi && $interna, $archivos);

            // Si TI esperaba respuesta del usuario, el ticket vuelve a "En proceso".
            $esperaId = Catalog::estadoIdPorNombre(Catalog::ESTADO_ESPERA_USUARIO);
            if (!$esTi && (int) $ticket['estado_id'] === $esperaId
                && mb_strtolower((string) $ticket['estado_nombre']) === mb_strtolower(Catalog::ESTADO_ESPERA_USUARIO)) {
                $nuevo = Catalog::estadoIdPorNombre(Catalog::ESTADO_EN_PROCESO);
                $this->pdo->prepare('UPDATE tickets SET estado_id = ? WHERE id = ?')->execute([$nuevo, (int) $ticket['id']]);
                $this->insertComment((int) $ticket['id'], (int) $user['id'], '[Sistema] El usuario respondió; estado: En espera de usuario → En proceso.', false);
            } else {
                // Actualiza actualizado_en para que suba en la bandeja; la primera
                // respuesta de TI (que no sea el propio solicitante) cuenta como atención.
                $atiende = $esTi && (int) $user['id'] !== (int) $ticket['usuario_solicitante_id'];
                $this->pdo->prepare(
                    'UPDATE tickets SET actualizado_en = CURRENT_TIMESTAMP'
                    . ($atiende ? ', atendido_en = COALESCE(atendido_en, CURRENT_TIMESTAMP)' : '') . ' WHERE id = ?'
                )->execute([(int) $ticket['id']]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Gestión por TI: estado, prioridad, departamento y agente asignado.
     * Cada cambio queda en la bitácora del ticket, visible para el solicitante.
     *
     * @param array<string, mixed>  $ticket
     * @param array<string, mixed>  $agente
     * @param array<string, string> $in
     * @return int número de cambios aplicados
     */
    public function manage(array $ticket, array $agente, array $in): int
    {
        $errors = [];

        $estadoId = (int) ($in['estado_id'] ?? 0);
        $estado = Catalog::estado($estadoId);
        if ($estado === null) {
            $errors[] = 'Estado inválido.';
        }
        $prioridad = $in['prioridad'] ?? '';
        if (!array_key_exists($prioridad, Catalog::PRIORIDADES)) {
            $errors[] = 'Prioridad inválida.';
        }
        $deptoId = (int) ($in['departamento_id'] ?? 0);
        $depto = null;
        foreach (Catalog::departamentos() as $d) {
            if ($d['id'] === $deptoId) {
                $depto = $d;
            }
        }
        if ($depto === null) {
            $errors[] = 'Departamento inválido.';
        }
        // Pasar el ticket a otra instalación (activa).
        $instActual = $ticket['instalacion_id'] !== null ? (int) $ticket['instalacion_id'] : null;
        $instTicket = $instActual;
        $instNombre = null;
        if (isset($in['instalacion_id']) && (string) $in['instalacion_id'] !== '' && (int) $in['instalacion_id'] !== (int) $instActual) {
            $st = $this->pdo->prepare('SELECT nombre FROM instalaciones WHERE id = ? AND activo = 1');
            $st->execute([(int) $in['instalacion_id']]);
            $instNombre = $st->fetchColumn();
            if ($instNombre === false) {
                $errors[] = 'La instalación elegida no existe o está inactiva.';
                $instNombre = null;
            } else {
                $instTicket = (int) $in['instalacion_id'];
            }
        }
        $agenteId = (int) ($in['agente_asignado_id'] ?? 0);
        $agenteNuevo = null;
        if ($agenteId > 0) {
            // Solo a agentes o supervisores de la instalación del ticket o a uno mismo.
            foreach ((new Alcance($this->pdo))->asignables($instTicket, $agente) as $a) {
                if ($a['id'] === $agenteId) {
                    $agenteNuevo = $a;
                }
            }
            if ($agenteNuevo === null && $instTicket === $instActual && $agenteId === (int) ($ticket['agente_asignado_id'] ?? 0)) {
                $agenteNuevo = ['id' => $agenteId, 'nombre' => (string) ($ticket['agente_nombre'] ?? '')];
            }
            if ($agenteNuevo === null) {
                $errors[] = 'Solo puedes asignar el ticket a un agente o supervisor de su instalación o a ti.';
            }
        }
        // Categoría: TI la corrige si quien levantó el ticket eligió otra.
        $categoriaId = isset($ticket['categoria_id']) ? (int) $ticket['categoria_id'] : 0;
        $categoriaNueva = null;
        $categorias = new CategoriaService($this->pdo);
        if (array_key_exists('categoria_id', $in) && (string) $in['categoria_id'] !== '' && $categorias->disponible()
            && (int) $in['categoria_id'] !== $categoriaId) {
            $categoriaNueva = $categorias->find((int) $in['categoria_id']);
            if ($categoriaNueva === null) {
                $errors[] = 'Categoría inválida.';
            }
        }
        // Folio externo (GLPI o Zammad): llega después; TI lo captura cuando lo tenga.
        $remedy = (string) ($ticket['folio_remedy'] ?? '');
        $conSistema = self::folioSistemaDisponible($this->pdo);
        $sistemaActual = $conSistema ? (string) ($ticket['folio_sistema'] ?? '') : '';
        $sistema = $sistemaActual;
        if (array_key_exists('folio_remedy', $in)) {
            $remedy = mb_strtoupper(trim((string) $in['folio_remedy']));
            if ($remedy !== '' && preg_match('/^[A-Z0-9-]{3,40}$/', $remedy) !== 1) {
                $errors[] = 'El folio solo admite letras, números y guiones (máximo 40).';
            }
        }
        if ($conSistema) {
            if (array_key_exists('folio_sistema', $in)) {
                $sistema = strtolower(trim((string) $in['folio_sistema']));
            }
            if ($remedy === '') {
                $sistema = '';
            } elseif ($sistema !== '' && !isset(self::SISTEMAS_FOLIO[$sistema])) {
                $errors[] = 'Sistema del folio inválido.';
            } elseif ($sistema === '' && $remedy !== (string) ($ticket['folio_remedy'] ?? '')) {
                // Un folio anterior (de Remedy) puede quedarse sin sistema; uno nuevo no.
                $errors[] = 'Elige si el folio es de GLPI o de Zammad.';
            }
        }
        if ($errors === [] && (int) $estado['es_cierre'] === 1 && (int) $ticket['es_cierre'] === 0) {
            $bloqueo = (new FormatoService($this->pdo))->bloqueoCierre((int) $ticket['id']);
            if ($bloqueo !== null) {
                $errors[] = $bloqueo;
            } elseif ($remedy === '' && (new Mail\CorreoAjustes($this->pdo))->exigeFolioRemedy($instTicket)) {
                $errors[] = 'Captura el folio de GLPI o Zammad antes de cerrar el ticket (esta instalación lo exige).';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $cambios = [];
        if ($remedy !== (string) ($ticket['folio_remedy'] ?? '') || $sistema !== $sistemaActual) {
            $cambios[] = 'folio ' . (self::nombreSistemaFolio($sistema) !== '' ? self::nombreSistemaFolio($sistema) . ': ' : ': ') . ($remedy !== '' ? $remedy : 'sin folio');
        }
        if ($estadoId !== (int) $ticket['estado_id']) {
            $cambios[] = "estado: {$ticket['estado_nombre']} → {$estado['nombre']}";
        }
        if ($prioridad !== $ticket['prioridad']) {
            $cambios[] = 'prioridad: ' . Catalog::PRIORIDADES[$ticket['prioridad']] . ' → ' . Catalog::PRIORIDADES[$prioridad];
        }
        if ($deptoId !== (int) $ticket['departamento_id']) {
            $cambios[] = "departamento: {$ticket['departamento_nombre']} → {$depto['nombre']}";
        }
        if ($categoriaNueva !== null) {
            $cambios[] = 'categoría: ' . ($ticket['categoria_nombre'] ?? 'sin categoría') . ' → ' . $categoriaNueva['nombre'];
        }
        if ($instNombre !== null) {
            $cambios[] = 'instalación: ' . ($ticket['instalacion_nombre'] ?? 'sin instalación') . ' → ' . $instNombre;
        }
        if ($agenteId !== (int) ($ticket['agente_asignado_id'] ?? 0)) {
            $cambios[] = 'asignado: ' . ($ticket['agente_nombre'] ?? 'nadie') . ' → ' . ($agenteNuevo['nombre'] ?? 'nadie');
        }
        if ($cambios === []) {
            return 0;
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE tickets
                    SET estado_id = ?, prioridad = ?, departamento_id = ?, agente_asignado_id = ?, folio_remedy = ?,
                        cerrado_en = CASE WHEN ? = 1 THEN COALESCE(cerrado_en, CURRENT_TIMESTAMP) ELSE NULL END,
                        atendido_en = COALESCE(atendido_en, CURRENT_TIMESTAMP)
                  WHERE id = ?'
            );
            $stmt->execute([$estadoId, $prioridad, $deptoId, $agenteId > 0 ? $agenteId : null, $remedy !== '' ? $remedy : null, $estado['es_cierre'], (int) $ticket['id']]);
            if ($instNombre !== null) {
                // La ubicación física era de la instalación anterior; la referencia se conserva.
                $this->pdo->prepare(
                    'UPDATE tickets SET instalacion_id = ?, reportada_ubicacion_fisica_id = NULL, reportada_nivel_id = NULL, reportada_ala = NULL WHERE id = ?'
                )->execute([$instTicket, (int) $ticket['id']]);
            }
            if ($conSistema && $sistema !== $sistemaActual) {
                $this->pdo->prepare('UPDATE tickets SET folio_sistema = ? WHERE id = ?')->execute([$sistema !== '' ? $sistema : null, (int) $ticket['id']]);
            }
            if ($categoriaNueva !== null) {
                $this->pdo->prepare('UPDATE tickets SET categoria_id = ? WHERE id = ?')->execute([$categoriaNueva['id'], (int) $ticket['id']]);
            }
            // Visible para el solicitante: así sigue el avance de su ticket.
            $this->insertComment((int) $ticket['id'], (int) $agente['id'], '[Sistema] ' . ucfirst(implode('; ', $cambios)) . '.', false);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return count($cambios);
    }

    // ==================================================================
    //  Utilidades
    // ==================================================================

    /**
     * Ticket de TI ligado a una tarea del agente: agrega un reporte a su hoja
     * con los equipos (o sus usuarios distintos) como cantidad atendida.
     *
     * @param array<string, mixed> $user
     * @param list<int> $equipos
     * @return int|null asignación que llegó al 100 % con este reporte (para avisar)
     */
    private function sumarATarea(int $asignacionId, array $user, int $ticketId, string $folio, string $titulo, array $equipos): ?int
    {
        if ($asignacionId <= 0) {
            return null;
        }
        $tareas = new TareaService($this->pdo);
        $a = $tareas->asignacion($asignacionId);
        if ($a === null) {
            throw new ValidationException(['La tarea elegida no existe.']);
        }
        $cantidad = 0;
        if (($a['meta_unidad'] ?? null) === 'equipos') {
            $cantidad = count($equipos);
        } elseif (($a['meta_unidad'] ?? null) === 'usuarios' && $equipos !== []) {
            $stmt = $this->pdo->query('SELECT COUNT(DISTINCT usuario_id) FROM equipos WHERE usuario_id IS NOT NULL AND id IN (' . implode(',', array_map('intval', $equipos)) . ')');
            $cantidad = (int) $stmt->fetchColumn();
        }
        // Si la tarea tiene lista de equipos, los del ticket que estén en ella quedan intervenidos.
        if ($equipos !== [] && $tareas->conLista() && (int) $a['agente_id'] === (int) $user['id']) {
            $this->pdo->prepare(
                'UPDATE tarea_equipos SET asignacion_id = ?, atendido_por = ?, atendido_en = NOW(), ticket_id = ?
                  WHERE tarea_id = ? AND atendido_en IS NULL AND equipo_id IN (' . implode(',', array_map('intval', $equipos)) . ')'
            )->execute([$asignacionId, (int) $user['id'], $ticketId, (int) $a['tarea_id']]);
        }
        $r = $tareas->reportar($asignacionId, $user, "Ticket {$folio}: {$titulo}" . ($equipos !== [] ? ' (' . count($equipos) . (count($equipos) === 1 ? ' equipo)' : ' equipos)') : ''), $cantidad, [], $ticketId);
        return $r['completa'] ? $asignacionId : null;
    }

    /**
     * Corregir los datos de un ticket (agente o supervisor de TI): título,
     * descripción, tipo, trabajador (por ficha), equipo y componente,
     * ubicación, canal y quién reporta. Cada cambio queda en la bitácora
     * (visible para el solicitante).
     *
     * @param array<string, mixed> $ticket fila de find()
     * @param array<string, mixed> $actor
     * @param array<string, string> $in
     * @return int número de cambios
     */
    public function editarDatos(array $ticket, array $actor, array $in): int
    {
        $errors = [];
        $titulo = self::cleanLine($in['titulo'] ?? '');
        if (mb_strlen($titulo) < 5 || mb_strlen($titulo) > 180) {
            $errors[] = 'El título debe tener entre 5 y 180 caracteres.';
        }
        $descripcion = self::cleanText($in['descripcion'] ?? '');
        if (mb_strlen($descripcion) < 10 || mb_strlen($descripcion) > 5000) {
            $errors[] = 'La descripción debe tener entre 10 y 5000 caracteres.';
        }
        // Tipo: los de TI y los automáticos no cambian; el formateo tampoco (lleva su formato).
        $tipo = (string) $ticket['tipo_ticket'];
        $editableTipo = in_array($tipo, ['incidencia', 'solicitud', 'garantia'], true);
        if ($editableTipo && ($in['tipo_ticket'] ?? '') !== '' && $in['tipo_ticket'] !== $tipo) {
            if (!in_array($in['tipo_ticket'], ['incidencia', 'solicitud', 'garantia'], true)) {
                $errors[] = 'Tipo inválido.';
            } else {
                $tipo = (string) $in['tipo_ticket'];
            }
        }
        // Trabajador (por ficha).
        $solicitanteId = (int) $ticket['usuario_solicitante_id'];
        $ficha = strtoupper(trim((string) ($in['ficha'] ?? '')));
        if ($ficha !== '' && $ficha !== strtoupper((string) $ticket['solicitante_ficha'])) {
            $st = $this->pdo->prepare('SELECT id FROM usuarios WHERE ficha = ? AND activo = 1');
            $st->execute([$ficha]);
            $nuevo = $st->fetchColumn();
            if ($nuevo === false) {
                $errors[] = "No existe un trabajador activo con la ficha {$ficha}.";
            } else {
                $solicitanteId = (int) $nuevo;
            }
        }
        // Equipo: del trabajador (o ninguno) y componente.
        $equipoId = (int) ($in['equipo_id'] ?? 0);
        $equipo = null;
        if ($equipoId > 0) {
            foreach ($this->equiposDeUsuario($solicitanteId) as $eq) {
                if ((int) $eq['id'] === $equipoId) {
                    $equipo = $eq;
                }
            }
            if ($equipo === null && $equipoId !== (int) ($ticket['equipo_id'] ?? 0)) {
                $errors[] = 'El equipo elegido no está a nombre de ese trabajador.';
            } elseif ($equipo === null) {
                $equipo = ['id' => $equipoId, 'serie_monitor1' => $ticket['serie_monitor1'], 'serie_monitor2' => $ticket['serie_monitor2']];
            }
        }
        $componente = $equipo === null ? 'general' : (string) ($in['componente_afectado'] ?? 'equipo');
        if ($equipo !== null) {
            $validos = ['equipo', 'general'];
            if (!empty($equipo['serie_monitor1'])) {
                $validos[] = 'monitor_1';
            }
            if (!empty($equipo['serie_monitor2'])) {
                $validos[] = 'monitor_2';
            }
            if (!in_array($componente, $validos, true)) {
                $errors[] = 'El componente no corresponde a ese equipo.';
            }
        }
        // Ubicación física (opcional).
        $fisica = null;
        if ((int) ($in['reportada_ubicacion_fisica_id'] ?? 0) > 0) {
            try {
                $fisica = (new UbicacionFisicaService($this->pdo))->validar($in, 'reportada');
            } catch (ValidationException $e) {
                $errors = array_merge($errors, $e->errors());
            }
        }
        $canal = (string) ($in['canal'] ?? ($ticket['canal'] ?? ''));
        if ($canal !== '' && !array_key_exists($canal, MesaService::CANALES)) {
            $errors[] = 'Canal inválido.';
        }
        $reportaNombre = self::cleanLine((string) ($in['reporta_nombre'] ?? ''));
        $reportaExt = self::cleanLine((string) ($in['reporta_ext'] ?? ''));
        if (mb_strlen($reportaNombre) > 150 || mb_strlen($reportaExt) > 30) {
            $errors[] = 'El nombre o la extensión de quien reporta son demasiado largos.';
        }
        // Contacto del trabajador (correo, extensión y si recibe correos).
        $correo = mb_strtolower(trim((string) ($in['correo_trabajador'] ?? '')));
        $errors = array_merge($errors, $this->erroresCorreo($solicitanteId, $correo));
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $contacto = $this->contactoDe($solicitanteId);
        $extNueva = self::cleanLine((string) ($in['ext_trabajador'] ?? ''));
        $recibeNuevo = isset($in['recibe_correos']) && $in['recibe_correos'] !== '' ? $in['recibe_correos'] === '1' : null;
        $contactoCambia = ($correo !== '' && $correo !== mb_strtolower($contacto['email']) && (!$contacto['registrado'] || $contacto['email'] === ''))
            || ($extNueva !== '' && $extNueva !== $contacto['telefono_ext'])
            || ($recibeNuevo !== null && $recibeNuevo !== $contacto['recibe'] && self::recibeCorreosDisponible($this->pdo));

        $cambios = [];
        if ($contactoCambia) {
            $cambios[] = 'contacto del trabajador' . ($recibeNuevo !== null && $recibeNuevo !== $contacto['recibe'] ? ($recibeNuevo ? ' (sí recibe correos)' : ' (no recibe correos)') : '');
        }
        if ($titulo !== $ticket['titulo']) {
            $cambios[] = 'título';
        }
        if ($descripcion !== self::cleanText((string) $ticket['descripcion'])) {
            $cambios[] = 'descripción';
        }
        if ($tipo !== $ticket['tipo_ticket']) {
            $cambios[] = 'tipo: ' . tipo_label((string) $ticket['tipo_ticket']) . ' → ' . tipo_label($tipo);
        }
        if ($solicitanteId !== (int) $ticket['usuario_solicitante_id']) {
            $cambios[] = 'trabajador: ' . $ticket['solicitante_ficha'] . ' → ' . $ficha;
        }
        $equipoNuevo = $equipo !== null ? (int) $equipo['id'] : null;
        if ($equipoNuevo !== ($ticket['equipo_id'] !== null ? (int) $ticket['equipo_id'] : null) || $componente !== $ticket['componente_afectado']) {
            $cambios[] = 'equipo/componente';
        }
        $ubicacionCambia = $fisica !== null && (
            $fisica['ubicacion_fisica_id'] !== (int) ($ticket['reportada_ubicacion_fisica_id'] ?? 0)
            || $fisica['nivel_id'] !== (int) ($ticket['reportada_nivel_id'] ?? 0)
            || $fisica['ala'] !== (string) ($ticket['reportada_ala'] ?? '')
            || ($fisica['referencia'] ?? null) !== ($ticket['referencia'] ?? null)
        );
        if ($ubicacionCambia) {
            $cambios[] = 'ubicación';
        }
        if ($canal !== (string) ($ticket['canal'] ?? '') || $reportaNombre !== (string) ($ticket['reporta_nombre'] ?? '') || $reportaExt !== (string) ($ticket['reporta_ext'] ?? '')) {
            $cambios[] = 'canal / quién reporta';
        }
        if ($cambios === []) {
            return 0;
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE tickets SET titulo = ?, descripcion = ?, tipo_ticket = ?, usuario_solicitante_id = ?, equipo_id = ?, componente_afectado = ?
                  WHERE id = ?'
            )->execute([$titulo, $descripcion, $tipo, $solicitanteId, $equipoNuevo, $componente, (int) $ticket['id']]);
            if ($tipo !== $ticket['tipo_ticket']) {
                $this->pdo->prepare('UPDATE tickets SET departamento_id = ? WHERE id = ?')->execute([Catalog::departamentoParaTipo($tipo), (int) $ticket['id']]);
            }
            if ($ubicacionCambia) {
                $this->pdo->prepare(
                    'UPDATE tickets SET instalacion_id = ?, reportada_ubicacion_fisica_id = ?, reportada_nivel_id = ?, reportada_ala = ?, referencia = ? WHERE id = ?'
                )->execute([$fisica['instalacion_id'], $fisica['ubicacion_fisica_id'], $fisica['nivel_id'], $fisica['ala'], $fisica['referencia'], (int) $ticket['id']]);
            }
            if ((new MesaService($this->pdo))->disponible()) {
                $this->pdo->prepare('UPDATE tickets SET canal = ?, reporta_nombre = ?, reporta_ext = ? WHERE id = ?')
                    ->execute([$canal !== '' ? $canal : null, $reportaNombre !== '' ? $reportaNombre : null, $reportaExt !== '' ? $reportaExt : null, (int) $ticket['id']]);
            }
            if ($contactoCambia) {
                $this->actualizarContacto($solicitanteId, $correo, $extNueva, $recibeNuevo);
            }
            $this->insertComment((int) $ticket['id'], (int) $actor['id'], '[Sistema] Datos corregidos por ' . $actor['nombre'] . ': ' . implode('; ', $cambios) . '.', false);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return count($cambios);
    }

    /**
     * Mesa de Tickets: guarda el correo y la extensión que dicta el trabajador
     * (el correo solo si es válido y nadie más lo usa; si no, se ignora).
     */
    /** ¿Ya existe la columna usuarios.recibe_correos (migración 2026-12-10)? */
    /** Sistemas externos del folio del ticket. */
    public const SISTEMAS_FOLIO = ['glpi' => 'GLPI', 'zammad' => 'Zammad'];

    /** ¿Ya existe tickets.folio_sistema (migración 2026-12-11)? */
    public static function folioSistemaDisponible(PDO $pdo): bool
    {
        static $hay = null;
        return $hay ??= (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets' AND COLUMN_NAME = 'folio_sistema'"
        )->fetchColumn() === 1;
    }

    /** "GLPI", "Zammad" o "" (folios anteriores sin sistema). */
    public static function nombreSistemaFolio(?string $sistema): string
    {
        return self::SISTEMAS_FOLIO[(string) $sistema] ?? '';
    }

    public static function recibeCorreosDisponible(PDO $pdo): bool
    {
        static $hay = null;
        return $hay ??= (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'recibe_correos'"
        )->fetchColumn() === 1;
    }

    /**
     * Contacto del trabajador para los formularios de TI.
     *
     * @return array{email: string, telefono_ext: string, registrado: bool, recibe: bool}
     */
    public function contactoDe(int $usuarioId): array
    {
        $recibe = self::recibeCorreosDisponible($this->pdo) ? 'recibe_correos' : '1';
        $st = $this->pdo->prepare("SELECT email, telefono_ext, registrado, {$recibe} AS recibe FROM usuarios WHERE id = ?");
        $st->execute([$usuarioId]);
        $r = $st->fetch() ?: [];
        return [
            'email' => (string) ($r['email'] ?? ''), 'telefono_ext' => (string) ($r['telefono_ext'] ?? ''),
            'registrado' => (int) ($r['registrado'] ?? 0) === 1, 'recibe' => (int) ($r['recibe'] ?? 1) === 1,
        ];
    }

    /**
     * Revisa el correo que TI captura para el trabajador.
     *
     * @return list<string>
     */
    public function erroresCorreo(int $usuarioId, string $correo): array
    {
        $correo = mb_strtolower(trim($correo));
        if ($correo === '') {
            return [];
        }
        if (filter_var($correo, FILTER_VALIDATE_EMAIL) === false || mb_strlen($correo) > 150) {
            return ['El correo del trabajador no es válido.'];
        }
        $st = $this->pdo->prepare('SELECT ficha FROM usuarios WHERE email = ? AND id <> ?');
        $st->execute([$correo, $usuarioId]);
        $otra = $st->fetchColumn();
        return $otra !== false ? ["Ese correo ya lo tiene registrado la ficha {$otra}."] : [];
    }

    /**
     * Guarda correo, extensión y si recibe correos del trabajador. El correo de
     * una cuenta ya activada no se toca (lo cambia el trabajador en Mi cuenta).
     */
    public function actualizarContacto(int $usuarioId, string $correo, string $ext, ?bool $recibe): void
    {
        $correo = mb_strtolower(trim($correo));
        if ($correo !== '' && $this->erroresCorreo($usuarioId, $correo) === []) {
            $this->pdo->prepare('UPDATE usuarios SET email = ? WHERE id = ? AND (registrado = 0 OR email IS NULL OR email = \'\')')
                ->execute([$correo, $usuarioId]);
        }
        $ext = self::cleanLine($ext);
        if ($ext !== '' && mb_strlen($ext) <= 30) {
            $this->pdo->prepare('UPDATE usuarios SET telefono_ext = ? WHERE id = ?')->execute([$ext, $usuarioId]);
        }
        if ($recibe !== null && self::recibeCorreosDisponible($this->pdo)) {
            $this->pdo->prepare('UPDATE usuarios SET recibe_correos = ? WHERE id = ?')->execute([$recibe ? 1 : 0, $usuarioId]);
        }
    }

    /** Máximo de equipos en un ticket de TI. */
    public const MAX_EQUIPOS = 500;

    /**
     * Ids de equipos elegidos de la lista y/o series pegadas (una por línea, o
     * separadas por coma, punto y coma o espacio). Serie desconocida = error.
     *
     * @param list<mixed> $ids
     * @return list<int>
     */
    public function resolverEquipos(array $ids, string $series): array
    {
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, 'is_scalar')), static fn (int $i): bool => $i > 0)));
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT id FROM equipos WHERE id IN ({$in})");
            $stmt->execute($ids);
            $out = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        }
        $lista = array_values(array_unique(array_filter(array_map(
            static fn (string $s): string => strtoupper(trim($s)),
            preg_split('/[\s,;]+/u', $series) ?: []
        ), static fn (string $s): bool => $s !== '')));
        if ($lista !== []) {
            $buscar = $this->pdo->prepare('SELECT id FROM equipos WHERE serie = ?');
            $faltan = [];
            foreach ($lista as $serie) {
                $buscar->execute([$serie]);
                $eid = $buscar->fetchColumn();
                if ($eid === false) {
                    $faltan[] = $serie;
                } else {
                    $out[] = (int) $eid;
                }
            }
            if ($faltan !== []) {
                throw new ValidationException(['Estas series no existen en el inventario: ' . implode(', ', array_slice($faltan, 0, 20)) . (count($faltan) > 20 ? '…' : '') . '.']);
            }
        }
        $out = array_values(array_unique($out));
        if (count($out) > self::MAX_EQUIPOS) {
            throw new ValidationException(['Un ticket admite hasta ' . self::MAX_EQUIPOS . ' equipos.']);
        }
        return $out;
    }

    /** @return list<array<string, mixed>> equipos de un ticket de TI con su resguardante */
    public function equiposDelTicket(int $ticketId): array
    {
        if (!(new CategoriaService($this->pdo))->disponible()) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT e.id, e.serie, e.marca, e.modelo, e.tipo_componente, e.vigente_en_geca, u.ficha, u.nombre AS usuario_nombre
               FROM ticket_equipos te JOIN equipos e ON e.id = te.equipo_id LEFT JOIN usuarios u ON u.id = e.usuario_id
              WHERE te.ticket_id = ? ORDER BY e.serie'
        );
        $stmt->execute([$ticketId]);
        return $stmt->fetchAll();
    }

    /**
     * Búsqueda de equipos para agregarlos a un ticket de TI: serie, monitor o
     * ficha/nombre del resguardante.
     *
     * @return list<array{id: int, serie: string, texto: string}>
     */
    public function buscarEquipos(string $q, int $limite = 15): array
    {
        $q = mb_substr(trim($q), 0, 60);
        if (mb_strlen($q) < 3) {
            return [];
        }
        $like = addcslashes($q, '%_\\') . '%';
        $stmt = $this->pdo->prepare(
            'SELECT e.id, e.serie, e.marca, e.modelo, e.tipo_componente, u.ficha, u.nombre
               FROM equipos e LEFT JOIN usuarios u ON u.id = e.usuario_id
              WHERE e.serie LIKE ? OR e.serie_monitor1 LIKE ? OR e.serie_monitor2 LIKE ? OR u.ficha = ? OR u.nombre LIKE ?
              ORDER BY e.vigente_en_geca DESC, e.serie LIMIT ' . max(1, min(50, $limite))
        );
        $stmt->execute([$like, $like, $like, $q, '%' . addcslashes($q, '%_\\') . '%']);
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'serie' => (string) $r['serie'],
            'texto' => trim(($r['tipo_componente'] ? $r['tipo_componente'] . ' · ' : '') . $r['serie'] . ' — ' . trim(($r['marca'] ?? '') . ' ' . ($r['modelo'] ?? ''))
                . ($r['ficha'] ? ' · ' . $r['ficha'] . ' ' . $r['nombre'] : ' · sin resguardante')),
        ], $stmt->fetchAll());
    }

    private function insertComment(int $ticketId, int $userId, string $mensaje, bool $interna): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO comentarios (ticket_id, usuario_id, mensaje, es_nota_interna) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$ticketId, $userId, $mensaje, $interna ? 1 : 0]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<array{ruta: string, nombre_original: string, mime: string, tamano: int}> $archivos ya guardados por ArchivoService
     */
    private function guardarAdjuntos(int $ticketId, ?int $comentarioId, int $userId, bool $interno, array $archivos): void
    {
        if (count($archivos) > 5) {
            throw new ValidationException(['Máximo 5 archivos por envío.']);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO ticket_archivos (ticket_id, comentario_id, ruta, nombre_original, mime, tamano, interno, subido_por)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($archivos as $a) {
            $stmt->execute([$ticketId, $comentarioId, $a['ruta'], $a['nombre_original'], $a['mime'], (int) $a['tamano'], $interno ? 1 : 0, $userId]);
        }
    }

    /** @return list<array<string, mixed>> adjuntos del ticket (sin los de notas internas si $incluirInternos = false) */
    public function archivosDe(int $ticketId, bool $incluirInternos): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, ticket_id, comentario_id, ruta, nombre_original, mime, tamano, interno, creado_en
               FROM ticket_archivos WHERE ticket_id = ?' . ($incluirInternos ? '' : ' AND interno = 0') . ' ORDER BY id'
        );
        $stmt->execute([$ticketId]);
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function archivo(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ticket_archivos WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function prefixed(array $row, string $prefix): array
    {
        $out = [];
        foreach (['eps', 'subdireccion', 'gerencia', 'zona', 'sector', 'inmueble'] as $f) {
            $out[$f] = $row[$prefix . $f] ?? '';
        }
        return $out;
    }

    private static function cleanLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /** Conserva saltos de línea, elimina caracteres de control y espacios sobrantes. */
    private static function cleanText(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[^\P{C}\n\t]/u', '', $value);
        $value = (string) preg_replace("/\n{3,}/", "\n\n", $value);
        return trim($value);
    }

    /**
     * Historial de tickets de un equipo, limitado a lo que el usuario puede ver
     * (el inventario es visible para todo TI; los tickets, por instalación).
     *
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    public function historialEquipo(int $equipoId, array $user): array
    {
        [$filtro, $params] = (new Alcance($this->pdo))->filtroTicketsSql($user, 't');
        $stmt = $this->pdo->prepare(
            "SELECT t.id, t.folio, t.titulo, t.tipo_ticket, t.prioridad, t.componente_afectado, t.creado_en,
                    es.nombre AS estado_nombre, es.color_hex AS estado_color, s.nombre AS solicitante_nombre
               FROM tickets t
               JOIN estados es ON es.id = t.estado_id
               JOIN usuarios s ON s.id = t.usuario_solicitante_id
              WHERE t.equipo_id = ? AND {$filtro}
              ORDER BY t.id DESC"
        );
        $stmt->execute(array_merge([$equipoId], $params));
        return $stmt->fetchAll();
    }
}
