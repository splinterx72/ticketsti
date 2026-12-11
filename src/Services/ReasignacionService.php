<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Roles;
use App\Core\ValidationException;
use App\Services\Mail\Mailer;
use App\Services\Mail\Notifier;
use PDO;
use Throwable;

/**
 * Ticket "Reasignación de equipo": el trabajador (o TI a su nombre) pide un
 * equipo; el SUPERVISOR de la instalación elige el equipo, asigna al agente y
 * pide la autorización al jefe por correo con botones (enlace único, sin
 * sesión); al autorizar, el AGENTE manda el formulario (Microsoft Forms) al
 * usuario, verifica con evidencia obligatoria y captura en el GECA. La carga
 * semanal cierra el ticket cuando trae el equipo a nombre del nuevo usuario
 * con fecha de aceptación.
 *
 * Etapas: solicitado → esperando_jefe → autorizado | rechazado →
 * formulario_enviado → verificado → capturado_geca → aceptado_geca.
 */
final class ReasignacionService
{
    public const ETAPAS = [
        'solicitado'         => 'Solicitado',
        'esperando_jefe'     => 'Esperando autorización del jefe',
        'autorizado'         => 'Autorizado',
        'rechazado'          => 'No autorizado',
        'formulario_enviado' => 'Formulario enviado al usuario',
        'verificado'         => 'Verificado',
        'capturado_geca'     => 'Capturado en GECA',
        'aceptado_geca'      => 'Aceptado en GECA',
    ];

    /** Pasos que se muestran en la barra (rechazado ocupa el lugar de autorizado). */
    public const PASOS = ['solicitado', 'esperando_jefe', 'autorizado', 'formulario_enviado', 'verificado', 'capturado_geca', 'aceptado_geca'];

    public const FORMS_POR_OMISION = 'https://forms.office.com/r/FmcKvCby7D';
    private const AJUSTE_FORMS = 'reasignacion.forms_url';
    private const VIGENCIA_DIAS = 7;
    /** Recordatorio al jefe cada 2 días; con el segundo se avisa al supervisor. */
    private const DIAS_RECORDATORIO = 2;
    private const MAX_RECORDATORIOS = 2;

    private static ?bool $disponible = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function disponible(PDO $pdo): bool
    {
        return self::$disponible ??= (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reasignaciones'"
        )->fetchColumn() > 0;
    }

    /** Solo para pruebas. */
    public static function reiniciar(): void
    {
        self::$disponible = null;
    }

    // ------------------------------------------------------------------ datos

    /** Al crear el ticket: la reasignación nace en "solicitado". */
    public function crearParaTicket(int $ticketId, int $nuevoUsuarioId, string $motivo): void
    {
        $this->pdo->prepare('INSERT INTO reasignaciones (ticket_id, nuevo_usuario_id, motivo) VALUES (?, ?, ?)')
            ->execute([$ticketId, $nuevoUsuarioId, mb_substr($motivo, 0, 5000)]);
    }

    /** @return array<string, mixed>|null */
    public function deTicket(int $ticketId): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' WHERE r.ticket_id = ?');
        $st->execute([$ticketId]);
        return $st->fetch() ?: null;
    }

    /** @return list<array<string, mixed>> reasignaciones de un equipo (historial) */
    public function historialEquipo(int $equipoId): array
    {
        $st = $this->pdo->prepare(self::SELECT . ' WHERE r.equipo_id = ? ORDER BY r.id DESC');
        $st->execute([$equipoId]);
        return $st->fetchAll();
    }

    private const SELECT = 'SELECT r.*, t.folio, t.instalacion_id, t.agente_asignado_id, t.usuario_solicitante_id,
                e.tipo_componente AS equipo_tipo, e.marca AS equipo_marca, e.modelo AS equipo_modelo,
                ua.nombre AS anterior_nombre, ua.ficha AS anterior_ficha,
                un.nombre AS nuevo_nombre, un.ficha AS nuevo_ficha, un.email AS nuevo_email, un.telefono_ext AS nuevo_ext,
                us.nombre AS solicito_nombre, uf.nombre AS formulario_nombre, uv.nombre AS verifico_nombre, uc.nombre AS capturo_nombre,
                ag.nombre AS agente_nombre, ag.email AS agente_email
           FROM reasignaciones r
           JOIN tickets t ON t.id = r.ticket_id
           LEFT JOIN equipos e ON e.id = r.equipo_id
           LEFT JOIN usuarios ua ON ua.id = r.usuario_anterior_id
           JOIN usuarios un ON un.id = r.nuevo_usuario_id
           LEFT JOIN usuarios us ON us.id = r.solicitado_por
           LEFT JOIN usuarios uf ON uf.id = r.formulario_por
           LEFT JOIN usuarios uv ON uv.id = r.verificado_por
           LEFT JOIN usuarios uc ON uc.id = r.capturado_por
           LEFT JOIN usuarios ag ON ag.id = t.agente_asignado_id';

    public function formsUrl(): string
    {
        try {
            $st = $this->pdo->prepare('SELECT valor FROM ajustes WHERE clave = ?');
            $st->execute([self::AJUSTE_FORMS]);
            $v = trim((string) $st->fetchColumn());
        } catch (\PDOException) {
            $v = '';
        }
        return $v !== '' ? $v : self::FORMS_POR_OMISION;
    }

    public function guardarFormsUrl(string $url, int $actorId): void
    {
        $url = trim($url);
        if ($url !== '' && (!preg_match('#^https://#i', $url) || filter_var(strtr($url, ['{' => '', '}' => '']), FILTER_VALIDATE_URL) === false || mb_strlen($url) > 1000)) {
            throw new ValidationException(['El enlace del formulario debe empezar con https://']);
        }
        $this->pdo->prepare(
            'INSERT INTO ajustes (clave, valor, actualizado_por) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor), actualizado_por = VALUES(actualizado_por)'
        )->execute([self::AJUSTE_FORMS, $url, $actorId]);
    }

    // --------------------------------------------------------------- permisos

    /** Solo el supervisor (rol supervisor) de la instalación del ticket. */
    public function esSupervisorDe(array $user, array $r): bool
    {
        if (($user['rol'] ?? '') !== 'supervisor') {
            return false;
        }
        $inst = $r['instalacion_id'] !== null ? (int) $r['instalacion_id'] : null;
        return $inst === null || in_array($inst, (new Alcance($this->pdo))->instalacionesSupervisadas((int) $user['id']), true);
    }

    /** El agente asignado o el supervisor. */
    public function puedeAtender(array $user, array $r): bool
    {
        return (int) ($r['agente_asignado_id'] ?? 0) === (int) $user['id'] && Roles::esTi((string) $user['rol'])
            || $this->esSupervisorDe($user, $r);
    }

    /**
     * Agentes y supervisores de la instalación del ticket (más uno mismo).
     *
     * @return list<array{id: int, nombre: string}>
     */
    public function agentesPara(array $r, array $actor): array
    {
        return (new Alcance($this->pdo))->asignables($r['instalacion_id'] !== null ? (int) $r['instalacion_id'] : null, $actor);
    }

    // ----------------------------------------------------------------- etapas

    /**
     * Supervisor: equipo, jefe y agente; manda la autorización al jefe.
     * También sirve para reenviar (sin respuesta o tras un "No autorizo").
     *
     * @param array{serie?: string, jefe_ficha?: string, jefe_email?: string, agente_id?: int|string, motivo?: string} $in
     */
    public function solicitarJefe(int $ticketId, array $user, array $in): void
    {
        $r = $this->exigir($ticketId);
        if (!$this->esSupervisorDe($user, $r)) {
            throw new ValidationException(['Solo el supervisor de la instalación pide la autorización al jefe.']);
        }
        if (!in_array($r['etapa'], ['solicitado', 'esperando_jefe', 'rechazado'], true)) {
            throw new ValidationException(['La autorización ya se resolvió; no se puede volver a pedir.']);
        }
        $errores = [];
        $serie = mb_strtoupper(trim((string) preg_replace('/\s+/u', '', (string) ($in['serie'] ?? ''))));
        $equipo = null;
        if ($serie === '') {
            $errores[] = 'Captura la serie del equipo que se asignará.';
        } else {
            $st = $this->pdo->prepare('SELECT id, usuario_id, serie FROM equipos WHERE serie = ?');
            $st->execute([$serie]);
            $equipo = $st->fetch() ?: null;
            if ($equipo === null) {
                $errores[] = "La serie {$serie} no está en el inventario (GECA).";
            } elseif ((int) $equipo['usuario_id'] === (int) $r['nuevo_usuario_id']) {
                $errores[] = 'Ese equipo ya está a nombre del usuario que lo solicita.';
            }
        }
        $jefeFicha = mb_strtoupper(trim((string) ($in['jefe_ficha'] ?? '')));
        $jefe = null;
        if ($jefeFicha === '') {
            $errores[] = 'Captura la ficha del jefe que autoriza.';
        } else {
            $st = $this->pdo->prepare('SELECT id, nombre, email FROM usuarios WHERE ficha = ?');
            $st->execute([$jefeFicha]);
            $jefe = $st->fetch() ?: null;
        }
        $jefeNombre = $jefe['nombre'] ?? null;
        if ($jefeNombre === null && $jefeFicha !== '') {
            $st = $this->pdo->prepare('SELECT jefe_nombre FROM usuarios WHERE jefe_ficha = ? AND jefe_nombre IS NOT NULL LIMIT 1');
            $st->execute([$jefeFicha]);
            $jefeNombre = $st->fetchColumn() ?: null;
        }
        $correo = mb_strtolower(trim((string) ($in['jefe_email'] ?? '')));
        if ($correo === '') {
            $correo = mb_strtolower((string) ($jefe['email'] ?? ''));
        }
        if ($correo === '' || filter_var($correo, FILTER_VALIDATE_EMAIL) === false || mb_strlen($correo) > 150) {
            $errores[] = 'Captura un correo válido del jefe.';
        }
        $agenteId = (int) ($in['agente_id'] ?? 0);
        $ids = array_column($this->agentesPara($r, $user), 'id');
        if (!in_array($agenteId, $ids, true)) {
            $errores[] = 'Elige al agente que atenderá la reasignación.';
        }
        $motivo = trim((string) ($in['motivo'] ?? $r['motivo'] ?? ''));
        if (mb_strlen($motivo) < 5) {
            $errores[] = 'Escribe el motivo de la asignación.';
        }
        if ($errores !== []) {
            throw new ValidationException($errores);
        }

        $token = bin2hex(random_bytes(32));
        $reenvio = $r['etapa'] !== 'solicitado';
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "UPDATE reasignaciones SET etapa = 'esperando_jefe', equipo_id = ?, serie = ?, usuario_anterior_id = ?, jefe_id = ?, jefe_ficha = ?,
                        jefe_nombre = ?, jefe_email = ?, motivo = ?, token_hash = ?, token_expira = DATE_ADD(NOW(), INTERVAL " . self::VIGENCIA_DIAS . " DAY),
                        solicitado_jefe_en = NOW(), solicitado_por = ?, recordatorios = 0, respuesta = NULL, respuesta_motivo = NULL,
                        respondido_en = NULL, respondido_ip = NULL
                  WHERE id = ?"
            )->execute([
                (int) $equipo['id'], (string) $equipo['serie'], $equipo['usuario_id'] !== null ? (int) $equipo['usuario_id'] : null,
                $jefe !== null ? (int) $jefe['id'] : null, $jefeFicha, $jefeNombre, $correo, mb_substr($motivo, 0, 5000),
                hash('sha256', $token), (int) $user['id'], (int) $r['id'],
            ]);
            $cambioAgente = (int) ($r['agente_asignado_id'] ?? 0) !== $agenteId;
            $this->pdo->prepare(
                'UPDATE tickets SET agente_asignado_id = ?, estado_id = ?, atendido_en = COALESCE(atendido_en, CURRENT_TIMESTAMP) WHERE id = ?'
            )->execute([$agenteId, Catalog::estadoIdPorNombre(Catalog::ESTADO_ESPERA_USUARIO), $ticketId]);
            $agente = $this->nombre($agenteId);
            $this->bitacora($ticketId, (int) $user['id'], sprintf(
                '[Reasignación] %s autorización a %s (%s) para el equipo %s. Atenderá: %s.',
                $reenvio ? 'Se reenvió la solicitud de' : 'Se pidió', $jefeNombre ?? $jefeFicha, $correo, $equipo['serie'], $agente
            ));
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->correoJefe($ticketId, $token, (int) $user['id']);
        if ($cambioAgente) {
            Notifier::ticketActualizado($ticketId, (int) $user['id'], true, true);
        }
    }

    /**
     * Enlace del jefe: la reasignación vigente que corresponde al token, o null.
     *
     * @return array<string, mixed>|null
     */
    public function porToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $st = $this->pdo->prepare(self::SELECT . ' WHERE r.token_hash = ?');
        $st->execute([hash('sha256', $token)]);
        $r = $st->fetch() ?: null;
        if ($r === null || $r['etapa'] !== 'esperando_jefe' || strtotime((string) $r['token_expira']) < time()) {
            return null;
        }
        return $r;
    }

    /** El jefe responde desde el enlace del correo (sin sesión). */
    public function responder(string $token, bool $autoriza, string $motivo, string $ip): array
    {
        $r = $this->porToken($token);
        if ($r === null) {
            throw new ValidationException(['El enlace ya se usó, venció o fue reemplazado por uno más reciente.']);
        }
        $motivo = trim((string) preg_replace('/\s+/u', ' ', $motivo));
        if (!$autoriza && mb_strlen($motivo) < 5) {
            throw new ValidationException(['Escribe el motivo por el que no autoriza.']);
        }
        $etapa = $autoriza ? 'autorizado' : 'rechazado';
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                "UPDATE reasignaciones SET etapa = ?, respuesta = ?, respuesta_motivo = ?, respondido_en = NOW(), respondido_ip = ?,
                        token_hash = NULL, token_expira = NULL
                  WHERE id = ? AND etapa = 'esperando_jefe'"
            );
            $st->execute([$etapa, $etapa, $motivo !== '' ? mb_substr($motivo, 0, 500) : null, mb_substr($ip, 0, 45), (int) $r['id']]);
            if ($st->rowCount() !== 1) {
                throw new ValidationException(['El enlace ya se usó.']);
            }
            $this->pdo->prepare('UPDATE tickets SET estado_id = ? WHERE id = ?')
                ->execute([Catalog::estadoIdPorNombre(Catalog::ESTADO_EN_PROCESO), (int) $r['ticket_id']]);
            $quien = ($r['jefe_nombre'] ?: $r['jefe_ficha']) . ' (' . $r['jefe_email'] . ')';
            $this->bitacora((int) $r['ticket_id'], (int) ($r['jefe_id'] ?? $r['solicitado_por']), $autoriza
                ? "[Reasignación] {$quien} AUTORIZÓ la asignación del equipo {$r['serie']}." . ($motivo !== '' ? " Comentario: {$motivo}" : '')
                : "[Reasignación] {$quien} NO AUTORIZÓ la asignación del equipo {$r['serie']}. Motivo: {$motivo}");
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        // Aviso al supervisor que la pidió y al agente asignado.
        $titulo = $autoriza ? 'Reasignación AUTORIZADA' : 'Reasignación NO autorizada';
        $texto = $autoriza
            ? "El jefe autorizó la asignación del equipo {$r['serie']} a {$r['nuevo_nombre']}. El agente ya puede enviar el formulario al usuario."
            : "El jefe no autorizó la asignación del equipo {$r['serie']} a {$r['nuevo_nombre']}. Motivo: {$motivo}\n\nEl supervisor puede reenviar la solicitud o cerrar el ticket.";
        foreach ($this->correosEquipo($r) as $correo) {
            Notifier::libre($correo, "[{$r['folio']}] {$titulo}", $texto, (int) $r['ticket_id']);
        }
        return $r;
    }

    /** Agente (o supervisor): manda el formulario al usuario con la plantilla. */
    public function enviarFormulario(int $ticketId, array $user): void
    {
        $r = $this->exigir($ticketId);
        if (!$this->puedeAtender($user, $r)) {
            throw new ValidationException(['Solo el agente asignado o el supervisor envían el formulario.']);
        }
        if (!in_array($r['etapa'], ['autorizado', 'formulario_enviado'], true)) {
            throw new ValidationException(['El formulario se envía cuando el jefe ya autorizó.']);
        }
        $correo = Mailer::cleanAddress((string) $r['nuevo_email']);
        if ($correo === '') {
            throw new ValidationException(['El usuario no tiene correo; captúralo en "Editar ticket" y vuelve a intentarlo.']);
        }
        [$plantillaId, $asunto, $cuerpo] = $this->plantilla('reasignacion_usuario', $r, (int) $user['id']);
        $forms = $this->formsDe($r);
        Notifier::conBotones($correo, $asunto, 'Datos para el resguardo de tu equipo', $cuerpo, $this->datosCorreo($r), [
            ['texto' => 'Llenar formulario', 'url' => $forms, 'color' => '#0b5d73'],
        ], $ticketId);
        $this->registrarCorreo($plantillaId, (int) $r['nuevo_usuario_id'], $correo, $ticketId, $asunto, $cuerpo, (int) $user['id']);
        $this->pdo->prepare("UPDATE reasignaciones SET etapa = 'formulario_enviado', formulario_enviado_en = NOW(), formulario_por = ? WHERE id = ?")
            ->execute([(int) $user['id'], (int) $r['id']]);
    }

    /**
     * Agente: revisó la respuesta del formulario y la autorización; la
     * evidencia es obligatoria (queda como nota interna con sus archivos).
     *
     * @param list<array<string, mixed>> $archivos guardados con ArchivoService
     */
    public function verificar(int $ticketId, array $user, string $nota, array $archivos): void
    {
        $r = $this->exigir($ticketId);
        if (!$this->puedeAtender($user, $r)) {
            throw new ValidationException(['Solo el agente asignado o el supervisor verifican.']);
        }
        if ($r['etapa'] !== 'formulario_enviado') {
            throw new ValidationException(['Primero envía el formulario al usuario.']);
        }
        if ($archivos === []) {
            throw new ValidationException(['Adjunta la evidencia (respuesta del formulario, firma, etc.); es obligatoria.']);
        }
        $nota = trim($nota);
        $ticket = (new TicketService($this->pdo))->find($ticketId);
        (new TicketService($this->pdo))->addComment($ticket, $user, '[Reasignación] Evidencia verificada.' . ($nota !== '' ? "\n" . $nota : ''), true, $archivos);
        $this->pdo->prepare("UPDATE reasignaciones SET etapa = 'verificado', verificado_en = NOW(), verificado_por = ? WHERE id = ?")
            ->execute([(int) $user['id'], (int) $r['id']]);
    }

    /** Agente: capturó la propuesta de resguardo en el GECA. */
    public function capturarGeca(int $ticketId, array $user, string $folio): void
    {
        $r = $this->exigir($ticketId);
        if (!$this->puedeAtender($user, $r)) {
            throw new ValidationException(['Solo el agente asignado o el supervisor registran la captura en el GECA.']);
        }
        if ($r['etapa'] !== 'verificado') {
            throw new ValidationException(['Primero verifica la evidencia.']);
        }
        $folio = trim((string) preg_replace('/\s+/u', ' ', $folio));
        if ($folio === '' || mb_strlen($folio) > 40) {
            throw new ValidationException(['Captura el folio del resguardo en el GECA.']);
        }
        $this->pdo->prepare("UPDATE reasignaciones SET etapa = 'capturado_geca', folio_geca = ?, capturado_en = NOW(), capturado_por = ? WHERE id = ?")
            ->execute([$folio, (int) $user['id'], (int) $r['id']]);
        $this->pdo->prepare('UPDATE tickets SET estado_id = ? WHERE id = ?')
            ->execute([Catalog::estadoIdPorNombre(Catalog::ESTADO_ESPERA_USUARIO), $ticketId]);
        $this->bitacora($ticketId, (int) $user['id'], "[Reasignación] Capturado en el GECA con el folio {$folio}. Falta que {$r['nuevo_nombre']} acepte el resguardo en el GECA; el ticket se cerrará solo con la carga semanal.");
    }

    /**
     * Tras cada carga del GECA: cierra las reasignaciones cuyo equipo ya está a
     * nombre del nuevo usuario con fecha de aceptación.
     */
    public function confirmarConGeca(): int
    {
        if (!self::disponible($this->pdo)) {
            return 0;
        }
        $st = $this->pdo->query(
            "SELECT r.id, r.ticket_id, r.capturado_por, r.folio_geca, e.usuario_fecha_aceptacion, e.serie
               FROM reasignaciones r
               JOIN tickets t ON t.id = r.ticket_id
               JOIN equipos e ON e.id = r.equipo_id
              WHERE r.etapa = 'capturado_geca' AND e.usuario_id = r.nuevo_usuario_id AND e.vigente_en_geca = 1
                AND e.usuario_fecha_aceptacion IS NOT NULL AND e.usuario_fecha_aceptacion >= DATE(t.creado_en)"
        );
        $cerrado = Catalog::estadoIdPorNombre('Cerrado');
        $n = 0;
        foreach ($st->fetchAll() as $x) {
            $this->pdo->prepare("UPDATE reasignaciones SET etapa = 'aceptado_geca', aceptado_en = ? WHERE id = ? AND etapa = 'capturado_geca'")
                ->execute([$x['usuario_fecha_aceptacion'], (int) $x['id']]);
            $this->pdo->prepare('UPDATE tickets SET estado_id = ?, cerrado_en = COALESCE(cerrado_en, CURRENT_TIMESTAMP) WHERE id = ?')
                ->execute([$cerrado, (int) $x['ticket_id']]);
            $this->bitacora((int) $x['ticket_id'], (int) $x['capturado_por'], sprintf(
                '[Reasignación] El GECA ya trae el equipo %s a nombre del nuevo usuario, aceptado el %s. Ticket cerrado.',
                $x['serie'], date('d-m-Y', (int) strtotime((string) $x['usuario_fecha_aceptacion']))
            ));
            Notifier::ticketActualizado((int) $x['ticket_id'], (int) $x['capturado_por'], true, false);
            $n++;
        }
        return $n;
    }

    /**
     * Recordatorio al jefe que no ha respondido (cada 2 días, hasta 2 veces); con
     * el último se avisa también al supervisor. Cada recordatorio lleva un
     * enlace nuevo (el anterior deja de servir).
     */
    public function recordatorios(): int
    {
        if (!self::disponible($this->pdo)) {
            return 0;
        }
        $st = $this->pdo->query(
            "SELECT r.id, r.ticket_id, r.recordatorios, r.solicitado_por FROM reasignaciones r
              WHERE r.etapa = 'esperando_jefe' AND r.recordatorios < " . self::MAX_RECORDATORIOS . '
                AND r.solicitado_jefe_en <= DATE_SUB(NOW(), INTERVAL (r.recordatorios + 1) * ' . self::DIAS_RECORDATORIO . ' DAY)'
        );
        $n = 0;
        foreach ($st->fetchAll() as $x) {
            $token = bin2hex(random_bytes(32));
            $this->pdo->prepare(
                'UPDATE reasignaciones SET recordatorios = recordatorios + 1, token_hash = ?, token_expira = DATE_ADD(NOW(), INTERVAL ' . self::VIGENCIA_DIAS . ' DAY) WHERE id = ?'
            )->execute([hash('sha256', $token), (int) $x['id']]);
            $this->correoJefe((int) $x['ticket_id'], $token, (int) $x['solicitado_por'], true);
            $num = (int) $x['recordatorios'] + 1;
            $this->bitacora((int) $x['ticket_id'], (int) $x['solicitado_por'], "[Reasignación] Recordatorio {$num} al jefe: aún no responde.");
            if ($num >= self::MAX_RECORDATORIOS) {
                $r = $this->exigir((int) $x['ticket_id']);
                $sup = $this->correo((int) $x['solicitado_por']);
                if ($sup !== '') {
                    Notifier::libre($sup, "[{$r['folio']}] El jefe no ha respondido la autorización",
                        "Se le enviaron {$num} recordatorios a {$r['jefe_nombre']} ({$r['jefe_email']}) y no ha respondido. Puedes llamarle o reenviar la solicitud (a él o a otro jefe) desde el ticket.",
                        (int) $x['ticket_id']);
                }
            }
            $n++;
        }
        return $n;
    }

    // ---------------------------------------------------------------- correos

    private function correoJefe(int $ticketId, string $token, int $actorId, bool $recordatorio = false): void
    {
        $r = $this->exigir($ticketId);
        [$plantillaId, $asunto, $cuerpo] = $this->plantilla('reasignacion_jefe', $r, $actorId);
        if ($recordatorio) {
            $asunto = 'Recordatorio: ' . $asunto;
        }
        $base = Notifier::url('/reasignacion/' . $token);
        Notifier::conBotones((string) $r['jefe_email'], $asunto, 'Autorización de asignación de equipo', $cuerpo, $this->datosCorreo($r), [
            ['texto' => 'Autorizo', 'url' => $base . '?r=si', 'color' => '#198754'],
            ['texto' => 'No autorizo', 'url' => $base . '?r=no', 'color' => '#dc3545'],
        ], $ticketId);
        $this->registrarCorreo($plantillaId, $r['jefe_id'] !== null ? (int) $r['jefe_id'] : null, (string) $r['jefe_email'], $ticketId, $asunto, $cuerpo, $actorId);
    }

    /** @return array<string, string> */
    private function datosCorreo(array $r): array
    {
        $equipo = trim(implode(' ', array_filter([(string) $r['equipo_tipo'], (string) $r['equipo_marca'], (string) $r['equipo_modelo']])));
        return array_filter([
            'Folio'              => (string) $r['folio'],
            'Usuario que recibe' => $r['nuevo_nombre'] . ' (ficha ' . $r['nuevo_ficha'] . ')' . ($r['nuevo_ext'] ? ' · ext. ' . $r['nuevo_ext'] : ''),
            'Equipo'             => trim($r['serie'] . ($equipo !== '' ? ' — ' . $equipo : '')),
            'Lo tiene hoy'       => $r['anterior_nombre'] ? $r['anterior_nombre'] . ' (ficha ' . $r['anterior_ficha'] . ')' : 'Sin resguardante',
            'Motivo'             => (string) $r['motivo'],
            'Atiende'            => (string) ($r['agente_nombre'] ?? ''),
        ], static fn (string $v): bool => $v !== '');
    }

    /**
     * Plantilla por clave (editable en Plantillas de correo) ya rellenada; si
     * la borraron, el texto de respaldo.
     *
     * @return array{0: ?int, 1: string, 2: string}
     */
    private function plantilla(string $clave, array $r, int $actorId): array
    {
        $st = $this->pdo->prepare('SELECT id, asunto, cuerpo FROM plantillas_correo WHERE clave = ? AND activa = 1');
        $st->execute([$clave]);
        $p = $st->fetch() ?: ['id' => null, 'asunto' => '[{folio}] Reasignación de equipo', 'cuerpo' => $clave === 'reasignacion_jefe'
            ? "Buen día {jefe}:\n\nSe solicita autorización para asignar el equipo {serie} a {usuario} (ficha {ficha_usuario}).\n\nMotivo: {motivo}"
            : "Buen día {usuario}:\n\nPara completar el resguardo del equipo que se le asignará, llene el formulario:\n\n{formulario}"];
        $vars = [
            '{folio}' => (string) $r['folio'], '{usuario}' => (string) $r['nuevo_nombre'], '{ficha_usuario}' => (string) $r['nuevo_ficha'],
            '{nombre}' => (string) $r['nuevo_nombre'], '{ficha}' => (string) $r['nuevo_ficha'],
            '{jefe}' => (string) ($r['jefe_nombre'] ?: $r['jefe_ficha']), '{serie}' => (string) $r['serie'], '{motivo}' => (string) $r['motivo'],
            '{agente}' => (string) ($r['agente_nombre'] ?? ''), '{supervisor}' => (string) ($r['solicito_nombre'] ?? $this->nombre($actorId)),
            '{formulario}' => $this->formsDe($r), '{fecha}' => date('d-m-Y'),
        ];
        return [$p['id'] !== null ? (int) $p['id'] : null, strtr((string) $p['asunto'], $vars), strtr((string) $p['cuerpo'], $vars)];
    }

    /** Enlace del Forms; admite {ficha} {nombre} {serie} {folio} para el enlace prellenado. */
    private function formsDe(array $r): string
    {
        return strtr($this->formsUrl(), [
            '{ficha}' => rawurlencode((string) $r['nuevo_ficha']), '{nombre}' => rawurlencode((string) $r['nuevo_nombre']),
            '{serie}' => rawurlencode((string) $r['serie']), '{folio}' => rawurlencode((string) $r['folio']),
        ]);
    }

    private function registrarCorreo(?int $plantillaId, ?int $destinatarioId, string $email, int $ticketId, string $asunto, string $cuerpo, int $actorId): void
    {
        $this->pdo->prepare('INSERT INTO correos_enviados (plantilla_id, destinatario_id, email, ticket_id, asunto, enviado_por) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$plantillaId, $destinatarioId, $email, $ticketId, mb_substr($asunto, 0, 180), $actorId]);
        $this->bitacora($ticketId, $actorId, "[Correo enviado] {$asunto}\n\n{$cuerpo}");
    }

    /** @return list<string> supervisor que la pidió (o los de la instalación) y agente asignado */
    private function correosEquipo(array $r): array
    {
        $correos = [];
        if ($r['solicitado_por'] !== null) {
            $correos[] = $this->correo((int) $r['solicitado_por']);
        } elseif ($r['instalacion_id'] !== null) {
            foreach ((new Alcance($this->pdo))->supervisoresDe((int) $r['instalacion_id']) as $s) {
                $correos[] = (string) $s['email'];
            }
        }
        $correos[] = (string) ($r['agente_email'] ?? '');
        return array_values(array_unique(array_filter(array_map([Mailer::class, 'cleanAddress'], $correos))));
    }

    // ---------------------------------------------------------------- apoyo

    /** @return array<string, mixed> */
    private function exigir(int $ticketId): array
    {
        $r = $this->deTicket($ticketId);
        if ($r === null) {
            throw new ValidationException(['Este ticket no es una reasignación de equipo.']);
        }
        return $r;
    }

    private function bitacora(int $ticketId, int $usuarioId, string $texto): void
    {
        $this->pdo->prepare('INSERT INTO comentarios (ticket_id, usuario_id, mensaje, es_nota_interna) VALUES (?, ?, ?, 0)')
            ->execute([$ticketId, $usuarioId, $texto]);
        $this->pdo->prepare('UPDATE tickets SET actualizado_en = CURRENT_TIMESTAMP WHERE id = ?')->execute([$ticketId]);
    }

    private function nombre(int $id): string
    {
        $st = $this->pdo->prepare('SELECT nombre FROM usuarios WHERE id = ?');
        $st->execute([$id]);
        return (string) $st->fetchColumn();
    }

    private function correo(int $id): string
    {
        $st = $this->pdo->prepare('SELECT email FROM usuarios WHERE id = ?');
        $st->execute([$id]);
        return Mailer::cleanAddress((string) $st->fetchColumn());
    }
}
