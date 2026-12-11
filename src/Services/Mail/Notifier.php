<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Config\Database;
use App\Services\Alcance;
use App\Services\TicketService;
use Throwable;

/**
 * Avisos por correo de los tickets.
 *
 * Los correos se encolan durante la petición y se envían al final, después de
 * entregar la respuesta al navegador (fastcgi_finish_request en PHP-FPM), para
 * que un SMTP lento nunca haga esperar al usuario. Un fallo de envío se
 * registra en el log y jamás interrumpe la operación.
 *
 * Reglas:
 *  - Ticket nuevo      → confirmación al solicitante + aviso a TI.
 *  - Respuesta de TI   → solicitante (las notas internas no se notifican).
 *  - Cambio de estado  → solicitante.
 *  - Respuesta del usuario → agente asignado (o TI si no hay asignado).
 *  - Asignación        → agente asignado.
 */
final class Notifier
{
    /** @var list<array{to: string, subject: string, text: string, html: string}> */
    private static array $queue = [];

    private static bool $registered = false;

    /** Instalación del aviso en curso: decide qué logo lleva el correo (null = el general). */
    private static ?int $instalacion = null;

    public static function ticketCreado(int $ticketId): void
    {
        self::$instalacion = null;
        $t = self::ticket($ticketId);
        if ($t === null) {
            return;
        }
        $url = self::ticketUrl($ticketId);

        self::queue(
            (string) $t['solicitante_email'],
            "[{$t['folio']}] Recibimos tu ticket: {$t['titulo']}",
            'Recibimos tu ticket',
            "Hola {$t['solicitante_nombre']}, registramos tu solicitud. Te avisaremos por este medio cuando TI la atienda.",
            self::resumen($t),
            $url,
            'Ver mi ticket'
        );
        $levantoTi = self::levantoTi($t);
        if (!empty($t['creado_por_email']) && !$levantoTi) {
            // Copia breve a quien lo levantó a nombre del jefe (delegación).
            self::queue(
                (string) $t['creado_por_email'],
                "[{$t['folio']}] Levantaste un ticket a nombre de {$t['solicitante_nombre']}",
                'Ticket registrado',
                "Registramos el ticket que levantaste a nombre de {$t['solicitante_nombre']}. Te avisaremos también a ti de su avance.",
                self::resumen($t),
                $url,
                'Ver ticket'
            );
        }

        $detalle = self::fichaCompleta($t);
        $destinos = self::avisoTicketNuevo($t['instalacion_id'] !== null ? (int) $t['instalacion_id'] : null);
        if ($levantoTi) {
            // Lo registró TI: la ficha completa a todos los agentes y supervisores de la instalación, incluido quien lo levantó.
            $destinos = self::unicos(array_merge($destinos, self::personalDe($t['instalacion_id'] !== null ? (int) $t['instalacion_id'] : null), [(string) $t['creado_por_email']]));
        }
        $omitir = $levantoTi ? [mb_strtolower(Mailer::cleanAddress((string) ($t['solicitante_email'] ?? '')))] : self::interesados($t);
        foreach ($destinos as $email) {
            if (in_array(mb_strtolower($email), $omitir, true)) {
                continue;
            }
            self::queue(
                $email,
                "[{$t['folio']}] Nuevo ticket ({$t['prioridad']}): {$t['titulo']}",
                'Nuevo ticket en la bandeja',
                !empty($t['creado_por_nombre'])
                    ? "{$t['creado_por_nombre']} levantó un ticket a nombre de {$t['solicitante_nombre']} (ficha {$t['solicitante_ficha']})."
                    : "{$t['solicitante_nombre']} (ficha {$t['solicitante_ficha']}) levantó un ticket.",
                $detalle,
                $url,
                'Atender ticket'
            );
        }
    }

    public static function comentario(int $ticketId, int $autorId, string $mensaje, bool $interna): void
    {
        self::$instalacion = null;
        if ($interna) {
            return;
        }
        $t = self::ticket($ticketId);
        if ($t === null) {
            return;
        }
        $url = self::ticketUrl($ticketId);
        $extracto = mb_strlen($mensaje) > 600 ? mb_substr($mensaje, 0, 600) . '…' : $mensaje;

        if (self::esDelLadoDelUsuario($t, $autorId)) {
            // El usuario (o quien levantó por él) respondió: avisar al agente asignado o al equipo TI.
            $destinos = $t['agente_email'] !== null
                ? [(string) $t['agente_email']]
                : self::responsables($t['instalacion_id'] !== null ? (int) $t['instalacion_id'] : null);
            $stmt = Database::getInstance()->prepare('SELECT nombre FROM usuarios WHERE id = ?');
            $stmt->execute([$autorId]);
            $autor = (string) ($stmt->fetchColumn() ?: $t['solicitante_nombre']);
            $quien = $autorId === (int) $t['usuario_solicitante_id'] ? $autor : "{$autor} (a nombre de {$t['solicitante_nombre']})";
            foreach ($destinos as $email) {
                self::queue(
                    $email,
                    "[{$t['folio']}] Respuesta del usuario: {$t['titulo']}",
                    'El usuario respondió',
                    "{$quien} escribió:",
                    ['Mensaje' => $extracto],
                    $url,
                    'Ver ticket'
                );
            }
            return;
        }

        foreach (self::interesados($t) as $email) {
            self::queue(
                $email,
                "[{$t['folio']}] TI respondió a tu ticket",
                'Tienes una respuesta de TI',
                "Sobre el ticket \"{$t['titulo']}\" de {$t['solicitante_nombre']}:",
                ['Mensaje' => $extracto, 'Estado' => (string) $t['estado_nombre']],
                $url,
                'Responder'
            );
        }
    }

    /**
     * Correos del lado del usuario: el solicitante y, si lo levantó otra
     * persona a su nombre, también ella.
     *
     * @param array<string, mixed> $t
     * @return list<string>
     */
    private static function interesados(array $t): array
    {
        return self::unicos([
            mb_strtolower(Mailer::cleanAddress((string) ($t['solicitante_email'] ?? ''))),
            mb_strtolower(Mailer::cleanAddress((string) ($t['creado_por_email'] ?? ''))),
        ]);
    }

    /** @param array<string, mixed> $t */
    private static function esDelLadoDelUsuario(array $t, int $autorId): bool
    {
        if ($autorId === (int) $t['usuario_solicitante_id'] || $autorId === (int) ($t['creado_por_id'] ?? 0)) {
            return true;
        }
        $stmt = Database::getInstance()->prepare('SELECT rol FROM usuarios WHERE id = ?');
        $stmt->execute([$autorId]);
        return !\App\Core\Roles::esTi((string) $stmt->fetchColumn());
    }

    public static function ticketActualizado(int $ticketId, int $actorId, bool $cambioEstado, bool $cambioAgente): void
    {
        self::$instalacion = null;
        $t = self::ticket($ticketId);
        if ($t === null) {
            return;
        }
        $url = self::ticketUrl($ticketId);

        foreach ($cambioEstado ? self::interesados($t) : [] as $destino) {
            $cerrado = (int) $t['es_cierre'] === 1;
            self::queue(
                $destino,
                "[{$t['folio']}] " . ($cerrado ? 'Ticket ' . mb_strtolower((string) $t['estado_nombre']) : 'Tu ticket cambió a: ' . $t['estado_nombre']),
                $cerrado ? 'Tu ticket fue ' . mb_strtolower((string) $t['estado_nombre']) : 'Tu ticket cambió de estado',
                "\"{$t['titulo']}\" ahora está en: {$t['estado_nombre']}."
                    . ($cerrado ? ' Si el problema continúa, responde desde el sistema o levanta un ticket nuevo.' : ''),
                ['Atiende' => (string) ($t['agente_nombre'] ?? 'Por asignar')],
                $url,
                'Ver ticket'
            );
        }

        if ($cambioAgente && $t['agente_email'] !== null && (int) $t['agente_asignado_id'] !== $actorId) {
            self::queue(
                (string) $t['agente_email'],
                "[{$t['folio']}] Se te asignó: {$t['titulo']}",
                'Tienes un ticket asignado',
                'Se te asignó el siguiente ticket:',
                self::fichaCompleta($t),
                $url,
                'Atender ticket'
            );
        }
    }

    /** Aviso a los supervisores de la instalación habitual de un trabajador recién verificado. */
    public static function usuarioRegistrado(int $usuarioId): void
    {
        self::$instalacion = null;
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare(
            'SELECT u.ficha, u.nombre, u.email, u.telefono_ext, u.jefe_nombre, u.habitual_ubicacion_fisica_id,
                    u.habitual_nivel_id, u.habitual_ala, uf.instalacion_id
               FROM usuarios u LEFT JOIN ubicaciones_fisicas uf ON uf.id = u.habitual_ubicacion_fisica_id
              WHERE u.id = ?'
        );
        $stmt->execute([$usuarioId]);
        $u = $stmt->fetch();
        if (!$u || $u['instalacion_id'] === null) {
            return;
        }
        $ubicacion = (new \App\Services\UbicacionFisicaService($pdo))->etiqueta(
            (int) $u['habitual_ubicacion_fisica_id'],
            $u['habitual_nivel_id'] !== null ? (int) $u['habitual_nivel_id'] : null,
            $u['habitual_ala']
        );
        foreach (self::responsables((int) $u['instalacion_id']) as $email) {
            self::queue(
                $email,
                "Nuevo registro: {$u['nombre']} (ficha {$u['ficha']})",
                'Un trabajador activó su cuenta',
                "{$u['nombre']} verificó su correo y se registró en una instalación a tu cargo.",
                [
                    'Ficha' => (string) $u['ficha'], 'Correo' => (string) $u['email'],
                    'Extensión' => (string) ($u['telefono_ext'] ?? '—'), 'Jefe' => (string) ($u['jefe_nombre'] ?? '—'),
                    'Ubicación' => $ubicacion,
                ],
                self::baseUrl() . '/ti/usuarios?q=' . rawurlencode((string) $u['ficha']) . '&estado=todos',
                'Ver usuario'
            );
        }
    }

    /**
     * Recordatorio de la contraseña de admin local (spec 7.5).
     *
     * @param array<string, mixed> $u
     * @param list<string>         $responsables
     */
    /**
     * Escalamiento por tiempo de atención vencido.
     *
     * @param array<string, mixed> $t
     * @param list<string> $destinos
     */
    public static function escalamientoSla(array $t, string $tipo, array $destinos): void
    {
        self::$instalacion = isset($t['instalacion_id']) && $t['instalacion_id'] !== null ? (int) $t['instalacion_id'] : null;
        $que = $tipo === 'respuesta' ? 'sin primera atención' : 'sin resolver';
        $datos = [
            'Folio'       => (string) $t['folio'],
            'Prioridad'   => ucfirst((string) $t['prioridad']),
            'Instalación' => (string) ($t['instalacion'] ?? 'Sin instalación'),
            'Agente'      => (string) ($t['agente'] ?? 'Sin asignar'),
            'Creado'      => date('d-m-Y H:i', (int) strtotime((string) $t['creado_en'])),
        ];
        foreach (self::unicos($destinos) as $email) {
            self::queue(
                $email,
                "[{$t['folio']}] Tiempo de atención vencido: {$que}",
                'Ticket fuera de tiempo',
                "El ticket {$t['folio']} ({$t['titulo']}) sigue {$que} y ya superó el tiempo de " . ($tipo === 'respuesta' ? 'respuesta' : 'resolución') . ' de su prioridad.',
                $datos,
                self::baseUrl() . '/tickets/' . (int) $t['id'],
                'Ver el ticket'
            );
        }
    }

    public static function adminLocal(array $u, int $dias, string $vence, array $responsables): void
    {
        self::$instalacion = null;
        $cuando = match (true) {
            $dias < 0  => 'venció hace ' . abs($dias) . ' día' . (abs($dias) === 1 ? '' : 's'),
            $dias === 0 => 'vence HOY',
            default    => "vence en {$dias} día" . ($dias === 1 ? '' : 's'),
        };
        $bloqueado = $dias <= \App\Services\AdminLocalService::DIAS_BLOQUEO;
        $url = self::baseUrl() . '/admin-local';
        $datos = ['Vencimiento' => date('d-m-Y', (int) strtotime($vence))];

        self::queue(
            (string) $u['email'],
            ($bloqueado ? 'URGENTE: ' : '') . "Tu contraseña de admin local {$cuando}",
            $bloqueado ? 'Tu acceso está bloqueado' : 'Cambia tu contraseña de admin local',
            $bloqueado
                ? "Tu contraseña de admin local {$cuando}. Cámbiala ya: si se vence, reactivarla puede tardar meses. Tu acceso al sistema seguirá bloqueado hasta que registres el cambio."
                : "Tu contraseña de admin local {$cuando}. Cámbiala antes de que falten 5 días; a partir de ahí tu acceso al sistema se bloquea hasta registrar el cambio.",
            $datos,
            $url,
            'Registrar el cambio'
        );
        foreach (self::unicos($responsables) as $email) {
            if (strcasecmp($email, (string) $u['email']) === 0) {
                continue;
            }
            self::queue(
                $email,
                ($bloqueado ? 'URGENTE: ' : '') . "Contraseña de admin local de {$u['nombre']}: {$cuando}",
                'Seguimiento de contraseña de admin local',
                "La contraseña de admin local de {$u['nombre']} {$cuando}." . ($bloqueado ? ' Su acceso al sistema está bloqueado hasta que registre el cambio.' : ''),
                $datos,
                self::baseUrl() . '/supervisor',
                'Ver semáforo'
            );
        }
    }

    // ------------------------------------------------------------------
    //  Tareas del supervisor (spec 7.6)
    // ------------------------------------------------------------------

    /** @param list<int>|null $soloAgentes al modificar la tarea: solo a los agentes agregados */
    public static function tareaAsignada(int $tareaId, ?array $soloAgentes = null): void
    {
        self::$instalacion = null;
        $t = (new \App\Services\TareaService(Database::getInstance()))->detalle($tareaId);
        if ($t === null) {
            return;
        }
        $datos = [
            'Folio' => (string) $t['folio'], 'Entrega' => date('d-m-Y H:i', (int) strtotime((string) $t['entrega_en'])),
            'Prioridad' => ucfirst((string) $t['prioridad']), 'Asigna' => (string) ($t['supervisor_nombre'] ?? ''),
        ];
        if ($t['evidencias'] !== []) {
            $datos['Evidencias'] = implode('; ', array_map(static fn (array $e): string => $e['descripcion'], $t['evidencias']));
        }
        foreach ($t['asignaciones'] as $a) {
            if ($soloAgentes !== null && !in_array((int) $a['agente_id'], $soloAgentes, true)) {
                continue;
            }
            self::queue(
                (string) $a['agente_email'],
                "[{$t['folio']}] Nueva tarea: {$t['titulo']}",
                'Tienes una tarea nueva',
                (string) $t['instrucciones'],
                $datos,
                self::baseUrl() . '/tareas/' . $tareaId,
                'Ver tarea'
            );
        }
    }

    public static function tareaEntregada(int $asignacionId): void
    {
        self::$instalacion = null;
        $a = self::asignacionTarea($asignacionId);
        if ($a === null) {
            return;
        }
        self::queue(
            (string) $a['supervisor_email'],
            "[{$a['folio']}] {$a['agente_nombre']} entregó: {$a['titulo']}",
            'Entrega lista para revisar',
            "{$a['agente_nombre']} entregó la tarea. Revísala para aceptarla o devolverla.",
            ['Comentario' => (string) ($a['comentario_entrega'] ?? '—')],
            self::baseUrl() . '/tareas/' . (int) $a['tarea_id'],
            'Revisar entrega'
        );
    }

    public static function tareaRevisada(int $asignacionId): void
    {
        self::$instalacion = null;
        $a = self::asignacionTarea($asignacionId);
        if ($a === null) {
            return;
        }
        $aceptada = $a['estado'] === 'aceptada';
        self::queue(
            (string) $a['agente_email'],
            "[{$a['folio']}] " . ($aceptada ? 'Tarea aceptada' : 'Tarea devuelta para corregir') . ": {$a['titulo']}",
            $aceptada ? 'Tu entrega fue aceptada' : 'Tu entrega fue devuelta',
            $aceptada ? 'El supervisor aceptó tu entrega. ¡Gracias!' : 'El supervisor pidió correcciones:',
            ['Comentario' => (string) ($a['comentario_revision'] ?? '—')],
            self::baseUrl() . '/tareas/' . (int) $a['tarea_id'],
            'Ver tarea'
        );
    }

    /** @param array<string, mixed> $row fila de TareaService::vencenManana() */
    public static function tareaPorVencer(array $row): void
    {
        self::$instalacion = null;
        self::queue(
            (string) $row['email'],
            "[{$row['folio']}] La tarea vence mañana: {$row['titulo']}",
            'Tu tarea vence mañana',
            "La entrega de \"{$row['titulo']}\" vence el " . date('d-m-Y H:i', (int) strtotime((string) $row['entrega_en'])) . '.',
            [],
            self::baseUrl() . '/tareas/' . (int) $row['tarea_id'],
            'Ver tarea'
        );
    }

    /** @return array<string, mixed>|null */
    /** El agente llegó al 100 % de su meta: avisa al supervisor que está lista para cierre. */
    public static function tareaCompleta(int $asignacionId): void
    {
        self::$instalacion = null;
        $a = self::asignacionTarea($asignacionId);
        if ($a === null) {
            return;
        }
        self::queue(
            (string) $a['supervisor_email'],
            "[{$a['folio']}] {$a['agente_nombre']} llegó al 100 %: {$a['titulo']}",
            'Tarea al 100 %',
            "{$a['agente_nombre']} completó la meta de la tarea. Está lista para su cierre.",
            [],
            self::baseUrl() . '/tareas/' . (int) $a['tarea_id'],
            'Ver avance'
        );
    }

    private static function asignacionTarea(int $asignacionId): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT a.*, t.folio, t.titulo, t.id AS tarea_id, ag.nombre AS agente_nombre, ag.email AS agente_email,
                    s.email AS supervisor_email
               FROM tarea_asignaciones a
               JOIN tareas t ON t.id = a.tarea_id
               JOIN usuarios ag ON ag.id = a.agente_id
               LEFT JOIN usuarios s ON s.id = t.supervisor_id
              WHERE a.id = ?'
        );
        $stmt->execute([$asignacionId]);
        return $stmt->fetch() ?: null;
    }

    /** Enlace de verificación de correo (envío inmediato: el usuario lo espera). */
    public static function enlaceVerificacion(string $email, string $nombre, string $token): ?string
    {
        self::$instalacion = null;
        $mailer = self::mailer();
        if (!$mailer->enabled()) {
            return 'El envío de correos está desactivado; pide a Soporte TI que active tu cuenta.';
        }
        [$text, $html, $inline] = self::render(
            'Confirma tu correo',
            "Hola {$nombre}, abre el siguiente enlace para confirmar tu correo y activar tu cuenta. Vence en 24 horas y solo funciona una vez.",
            ['Correo' => $email],
            self::baseUrl() . '/verificar/' . $token,
            'Confirmar mi correo'
        );
        try {
            $mailer->send($email, 'Confirma tu correo — Mesa de Ayuda TI', $text, $html, $inline);
            return null;
        } catch (Throwable $e) {
            error_log('[Correo] Verificación a ' . $email . ': ' . $e->getMessage());
            return 'No pudimos enviar el correo de verificación. Inténtalo más tarde o avisa a Soporte TI.';
        }
    }

    /**
     * Envío inmediato (página de prueba). Devuelve null si salió bien o el error.
     */
    public static function sendTest(string $to): ?string
    {
        self::$instalacion = null;
        $mailer = self::mailer();
        if (!$mailer->enabled()) {
            return 'El envío de correos está desactivado (mail.driver = off en config/config.php).';
        }
        [$text, $html, $inline] = self::render(
            'Correo de prueba',
            'Si recibiste este mensaje, los avisos por correo de la Mesa de Ayuda TI funcionan correctamente.',
            ['Método' => $mailer->driver(), 'Enviado' => date('d-m-Y H:i')],
            self::baseUrl(),
            'Abrir Mesa de Ayuda'
        );
        try {
            $mailer->send($to, 'Prueba de correo — Mesa de Ayuda TI', $text, $html, $inline);
            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $datos
     */
    private static function queue(string $to, string $subject, string $title, string $intro, array $datos, string $url, string $cta, array $botones = []): void
    {
        if (Mailer::cleanAddress($to) === '' || !self::mailer()->enabled()) {
            return;
        }
        [$text, $html, $inline] = self::render($title, $intro, $datos, $url, $cta, $botones);
        self::$queue[] = ['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html, 'inline' => $inline];

        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** @internal se ejecuta al terminar la petición. */
    public static function flush(): void
    {
        if (self::$queue === []) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }
        ignore_user_abort(true);

        $mailer = self::mailer();
        $sent = [];
        foreach (self::$queue as $msg) {
            $key = strtolower($msg['to']) . '|' . $msg['subject'];
            if (isset($sent[$key])) {
                continue;
            }
            $sent[$key] = true;
            try {
                $mailer->send($msg['to'], $msg['subject'], $msg['text'], $msg['html'], $msg['inline'] ?? []);
            } catch (Throwable $e) {
                error_log('[Correo] No se envió "' . $msg['subject'] . '" a ' . $msg['to'] . ': ' . $e->getMessage());
            }
        }
        self::$queue = [];
    }

    /**
     * Formato con firmas: avisa a quien le toca firmar (usuario → su jefe
     * inmediato → el agente del ticket o los agentes de la instalación).
     */
    public static function formatoTurno(int $formatoId): void
    {
        self::$instalacion = null;
        $pdo = Database::getInstance();
        $svc = new \App\Services\FormatoService($pdo);
        $f = $svc->find($formatoId);
        $turno = $f !== null ? \App\Services\FormatoService::turno($f) : null;
        if ($f === null || $turno === null) {
            return;
        }
        $d = $svc->datos($f);
        $destinos = [];
        if ($turno === 'usuario') {
            $destinos[] = (string) $f['usuario_email'];
        } elseif ($turno === 'responsable') {
            if ((string) $f['jefe_ficha'] !== '') {
                $stmt = $pdo->prepare('SELECT email FROM usuarios WHERE ficha = ? AND activo = 1 AND registrado = 1');
                $stmt->execute([(string) $f['jefe_ficha']]);
                $destinos[] = (string) $stmt->fetchColumn();
            }
        } else {
            $t = $f['ticket_id'] !== null ? self::ticket((int) $f['ticket_id']) : null;
            if ($t !== null && $t['agente_email'] !== null) {
                $destinos[] = (string) $t['agente_email'];
            } elseif ($t !== null && $t['instalacion_id'] !== null) {
                $stmt = $pdo->prepare(
                    'SELECT u.email FROM agente_instalaciones ai JOIN usuarios u ON u.id = ai.agente_id
                      WHERE ai.instalacion_id = ? AND u.activo = 1 AND (ai.desde IS NULL OR ai.desde <= CURDATE()) AND (ai.hasta IS NULL OR ai.hasta >= CURDATE())'
                );
                $stmt->execute([(int) $t['instalacion_id']]);
                $destinos = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
            }
        }
        $titulo = match ($turno) {
            'usuario' => 'Autoriza el formateo de tu equipo',
            'responsable' => 'Autorización de formateo pendiente',
            default => 'Formato autorizado: puedes formatear',
        };
        $intro = match ($turno) {
            'usuario' => 'Antes de formatear tu equipo necesitamos tu firma. Recuerda respaldar tu información (OneDrive, Teams o SharePoint): al formatear se elimina y no se puede recuperar.',
            'responsable' => "{$d['usuario']} (ficha {$d['ficha']}) firmó la autorización para formatear su equipo; como su jefe, falta tu autorización.",
            default => 'El usuario y su responsable ya firmaron. Firma como responsable de TI al realizar el formateo.',
        };
        foreach (self::unicos($destinos) as $email) {
            self::queue(
                $email,
                "[{$f['folio']}] {$titulo}",
                $titulo,
                $intro,
                ['Formato' => (string) $f['titulo'], 'Folio' => (string) $f['folio'], 'Usuario' => "{$d['usuario']} (ficha {$d['ficha']})",
                 'Equipo' => trim("{$d['tipo']} {$d['marca']} {$d['modelo']} · serie {$d['serie']}"), 'Ticket' => (string) ($f['ticket_folio'] ?? '—')],
                self::baseUrl() . '/formatos/' . (int) $f['id'],
                'Abrir y firmar'
            );
        }
    }

    /** Correo escrito por TI (plantillas): asunto y cuerpo tal cual, con enlace al ticket o al sistema. */
    public static function libre(string $to, string $asunto, string $cuerpo, ?int $ticketId = null): void
    {
        self::$instalacion = null;
        if ($ticketId !== null) {
            $st = Database::getInstance()->prepare('SELECT instalacion_id FROM tickets WHERE id = ?');
            $st->execute([$ticketId]);
            $inst = $st->fetchColumn();
            self::$instalacion = $inst !== false && $inst !== null ? (int) $inst : null;
        }
        self::queue(
            $to,
            $asunto,
            $asunto,
            $cuerpo,
            [],
            $ticketId !== null ? self::ticketUrl($ticketId) : self::baseUrl(),
            $ticketId !== null ? 'Ver ticket' : 'Abrir Mesa de Ayuda'
        );
    }

    /**
     * Correo con datos y varios botones (p. ej. "Autorizo" / "No autorizo").
     *
     * @param array<string, string> $datos
     * @param list<array{texto: string, url: string, color?: string}> $botones
     */
    public static function conBotones(string $to, string $asunto, string $titulo, string $intro, array $datos, array $botones, ?int $ticketId = null): void
    {
        self::$instalacion = null;
        if ($ticketId !== null) {
            $st = Database::getInstance()->prepare('SELECT instalacion_id FROM tickets WHERE id = ?');
            $st->execute([$ticketId]);
            $inst = $st->fetchColumn();
            self::$instalacion = $inst !== false && $inst !== null ? (int) $inst : null;
        }
        self::queue($to, $asunto, $titulo, $intro, $datos, self::baseUrl(), '', $botones);
    }

    /**
     * @param array<string, string> $datos
     * @param list<array{texto: string, url: string, color?: string}> $botones
     * @return array{0: string, 1: string, 2: list<array{cid: string, path: string, mime: string}>}
     */
    private static function render(string $title, string $intro, array $datos, string $url, string $cta, array $botones = []): array
    {
        // Sin botones propios: uno solo con $cta → $url.
        $botones = $botones !== [] ? $botones : [['texto' => $cta, 'url' => $url, 'color' => '#0d6efd']];
        $app = (string) config('app.name', 'Mesa de Ayuda TI');

        $text = $title . "\n\n" . $intro . "\n\n";
        foreach ($datos as $k => $v) {
            $text .= $k . ': ' . $v . "\n";
        }
        $text .= "\n";
        foreach ($botones as $b) {
            $text .= $b['texto'] . ': ' . $b['url'] . "\n";
        }
        $text .= "\n— {$app}\nEste es un aviso automático; no respondas a este correo.\n";

        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $rows = '';
        foreach ($datos as $k => $v) {
            $rows .= '<tr><td style="padding:6px 12px 6px 0;color:#6c757d;vertical-align:top;white-space:nowrap">' . $h($k)
                . '</td><td style="padding:6px 0;color:#212529">' . nl2br($h($v)) . '</td></tr>';
        }
        $logo = self::logo();
        $inline = $logo !== null ? [['cid' => LogoCorreo::CID, 'path' => $logo, 'mime' => 'image/png']] : [];
        $html = '<!doctype html><html lang="es"><body style="margin:0;background:#f4f6f9;font-family:Segoe UI,Arial,sans-serif">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f9;padding:24px 12px"><tr><td align="center">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:10px;overflow:hidden">'
            . ($logo !== null ? '<tr><td align="center" style="padding:18px 24px 10px;background:#ffffff"><img src="cid:' . LogoCorreo::CID . '" alt="' . $h($app) . '" width="200" style="display:block;width:200px;max-width:200px;height:auto;border:0"></td></tr>' : '')
            . '<tr><td style="background:#0d6efd;color:#ffffff;padding:16px 24px;font-size:16px;font-weight:600">' . $h($app) . '</td></tr>'
            . '<tr><td style="padding:24px">'
            . '<h1 style="margin:0 0 12px;font-size:20px;color:#212529">' . $h($title) . '</h1>'
            . '<p style="margin:0 0 16px;color:#495057;line-height:1.5">' . nl2br($h($intro)) . '</p>'
            . ($rows !== '' ? '<table role="presentation" cellpadding="0" cellspacing="0" style="font-size:14px;margin-bottom:20px">' . $rows . '</table>' : '')
            . implode(' ', array_map(static fn (array $b): string => '<a href="' . $h($b['url']) . '" style="display:inline-block;background:' . $h($b['color'] ?? '#0d6efd')
                . ';color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:6px;font-weight:600;margin:0 8px 8px 0">' . $h($b['texto']) . '</a>', $botones))
            . '</td></tr>'
            . '<tr><td style="padding:12px 24px;background:#f8f9fa;color:#6c757d;font-size:12px">Aviso automático; no respondas a este correo.</td></tr>'
            . '</table></td></tr></table></body></html>';

        return [$text, $html, $inline];
    }

    /** Logo que aplica al aviso en curso (instalación o general); un fallo nunca impide el correo. */
    private static function logo(): ?string
    {
        try {
            return (new LogoCorreo())->para(self::$instalacion);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private static function ticket(int $id): ?array
    {
        try {
            $t = (new TicketService(Database::getInstance()))->find($id);
            if ($t === null) {
                return null;
            }
            $stmt = Database::getInstance()->prepare('SELECT email FROM usuarios WHERE id = ?');
            $stmt->execute([(int) ($t['agente_asignado_id'] ?? 0)]);
            $agente = $stmt->fetchColumn();
            $t['agente_email'] = $agente !== false ? $agente : null;
            // El trabajador pidió no recibir correos: se conserva para mostrarlo a TI, pero no se le envía nada.
            self::$instalacion = $t['instalacion_id'] !== null ? (int) $t['instalacion_id'] : null;
            $t['solicitante_email_mostrar'] = $t['solicitante_email'] ?? null;
            if ((int) ($t['solicitante_recibe'] ?? 1) === 0) {
                $t['solicitante_email'] = null;
            }
            return $t;
        } catch (Throwable $e) {
            error_log('[Correo] ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Ficha completa para TI y la mesa institucional (Remedy): todo lo necesario
     * para localizar y atender al usuario. Nunca incluye datos de BitLocker.
     *
     * @param array<string, mixed> $t
     * @return array<string, string>
     */
    private static function fichaCompleta(array $t): array
    {
        $pdo = Database::getInstance();
        $sla = (new \App\Services\SlaService($pdo))->estado($t);
        $d = [
            'Folio'      => (string) $t['folio'],
        ];
        if (!empty($t['turno'])) {
            $d['Turno'] = (string) $t['turno'];
        }
        $d += [
            'Asunto'     => (string) $t['titulo'],
            'Tipo'       => tipo_label((string) $t['tipo_ticket']),
            'Prioridad'  => ucfirst((string) $t['prioridad']),
            'Límite de primera atención' => date('d-m-Y H:i', (int) strtotime($sla['vence_respuesta'])),
            'Límite de resolución'       => date('d-m-Y H:i', (int) strtotime($sla['vence_resolucion'])),
            'Descripción' => mb_strlen((string) $t['descripcion']) > 1500 ? mb_substr((string) $t['descripcion'], 0, 1500) . '…' : (string) $t['descripcion'],
            // Solicitante
            'Solicitante' => (string) $t['solicitante_nombre'],
            'Ficha'       => (string) $t['solicitante_ficha'],
            'Correo'      => (string) ($t['solicitante_email_mostrar'] ?? $t['solicitante_email'] ?? '—')
                . ((int) ($t['solicitante_recibe'] ?? 1) === 0 ? ' (pidió no recibir correos)' : ''),
            'Extensión'   => (string) ($t['solicitante_ext'] ?? '—'),
        ];
        if (!empty($t['solicitante_celular'])) {
            $d['Celular'] = (string) $t['solicitante_celular'];
        }
        if (!empty($t['creado_por_nombre'])) {
            $contacto = array_filter([
                !empty($t['creado_por_ext']) ? 'ext. ' . $t['creado_por_ext'] : null,
                !empty($t['creado_por_celular']) ? 'cel. ' . $t['creado_por_celular'] : null,
            ]);
            $d['Levantado por'] = $t['creado_por_nombre'] . ($contacto !== [] ? ' (' . implode(', ', $contacto) . ')' : '');
        }
        if (!empty($t['reporta_nombre']) || !empty($t['reporta_ext'])) {
            $d['Reportó'] = trim((string) ($t['reporta_nombre'] ?? '') . (!empty($t['reporta_ext']) ? ' · ext. ' . $t['reporta_ext'] : ''));
        }
        $d['Jefe'] = !empty($t['solicitante_jefe'])
            ? $t['solicitante_jefe'] . (!empty($t['solicitante_jefe_ficha']) ? ' (ficha ' . $t['solicitante_jefe_ficha'] . ')' : '')
            : '—';
        // Ubicación
        $d['Instalación'] = (string) ($t['instalacion_nombre'] ?? 'Sin instalación');
        $d['Ubicación física'] = (string) ($t['ubicacion_fisica'] ?? 'No indicó ubicación física');
        if (!empty($t['referencia'])) {
            $d['Referencia'] = (string) $t['referencia'];
        }
        if (!empty($t['indicaciones'])) {
            $d['Indicaciones del lugar'] = (string) $t['indicaciones'];
        }
        if (!empty($t['ubicacion_geca'])) {
            $d['Ubicación según GECA'] = (string) $t['ubicacion_geca'] . (!empty($t['geca_referencia']) ? ' · ' . $t['geca_referencia'] : '');
        }
        if ((int) $t['discrepancia_ubicacion'] === 1) {
            $d['Atención'] = 'La ubicación física reportada no coincide con la del GECA.';
        }
        // Equipo
        if ($t['serie'] !== null) {
            $d['Equipo'] = trim(tipo_equipo($t['tipo_componente'] ?? null) . ' ' . $t['serie'] . ' · ' . trim(($t['marca'] ?? '') . ' ' . ($t['modelo'] ?? '')));
            $d['Componente afectado'] = componente_label((string) $t['componente_afectado']);
            $mon = array_filter([$t['serie_monitor1'] ?? null, $t['serie_monitor2'] ?? null]);
            if ($mon !== []) {
                $d['Monitores'] = implode(', ', $mon);
            }
            $gar = (new \App\Services\GarantiaService($pdo))->activasDeEquipo((int) $t['equipo_id']);
            $d['Garantía'] = $gar === [] ? 'Sin garantía vigente'
                : implode('; ', array_map(static fn (array $g): string => $g['proveedor'] . ' (vence ' . date('d-m-Y', (int) strtotime((string) $g['fecha_vencimiento'])) . ')', $gar));
        } else {
            $d['Equipo'] = 'Sin equipo / incidencia general';
        }
        if (!empty($t['hostname_reportado'])) {
            $d['Hostname'] = (string) $t['hostname_reportado'];
        }
        $adj = (int) $pdo->query('SELECT COUNT(*) FROM ticket_archivos WHERE interno = 0 AND ticket_id = ' . (int) $t['id'])->fetchColumn();
        if ($adj > 0) {
            $d['Adjuntos'] = $adj . ' archivo(s) — se ven en el sistema';
        }
        return $d;
    }

    /**
     * @param array<string, mixed> $t
     * @return array<string, string>
     */
    private static function resumen(array $t): array
    {
        $datos = [
            'Folio'     => (string) $t['folio'],
            'Asunto'    => (string) $t['titulo'],
            'Tipo'      => tipo_label((string) $t['tipo_ticket']),
            'Prioridad' => ucfirst((string) $t['prioridad']),
        ];
        if ($t['serie'] !== null) {
            $datos['Equipo'] = $t['serie'] . ' · ' . componente_label((string) $t['componente_afectado']);
        }
        $ubicacion = self::ubicacionTexto($t);
        if ($ubicacion !== '') {
            $datos['Ubicación'] = $ubicacion;
        }
        return $datos;
    }

    /**
     * Correos de los agentes y supervisores vigentes de la instalación (sin
     * cuentas de prueba). Sin instalación: nadie extra (ya va a todo TI).
     *
     * @return list<string>
     */
    private static function personalDe(?int $instalacionId): array
    {
        if ($instalacionId === null) {
            return [];
        }
        $pdo = Database::getInstance();
        $ids = array_column((new Alcance($pdo))->asignablesEn($instalacionId), 'id');
        if ($ids === []) {
            return [];
        }
        $rows = $pdo->query('SELECT email FROM usuarios WHERE email IS NOT NULL AND id IN (' . implode(',', array_map('intval', $ids)) . ')')->fetchAll(\PDO::FETCH_COLUMN);
        return self::unicos(array_map('strval', $rows));
    }

    /** ¿Lo levantó alguien de TI a nombre del trabajador? */
    private static function levantoTi(array $t): bool
    {
        if (empty($t['creado_por_id'])) {
            return false;
        }
        $st = Database::getInstance()->prepare('SELECT rol FROM usuarios WHERE id = ?');
        $st->execute([(int) $t['creado_por_id']]);
        return \App\Core\Roles::esTi((string) $st->fetchColumn());
    }

    /** "Instalación › Edificio › Nivel › Ala" (o la ubicación GECA antigua si no hay física). */
    private static function ubicacionTexto(array $t): string
    {
        // La etiqueta física ya empieza con la instalación.
        if (!empty($t['ubicacion_fisica'])) {
            return (string) $t['ubicacion_fisica'];
        }
        if (!empty($t['instalacion_nombre'])) {
            return (string) $t['instalacion_nombre'];
        }
        return !empty($t['ubicacion_reportada']) ? (string) $t['ubicacion_reportada'] : '';
    }

    /**
     * Ticket nuevo (spec 7.7): supervisores vigentes de la instalación +
     * mesa institucional (Remedy, si la instalación lo tiene encendido) +
     * copias fijas (CorreoAjustes; respaldo en config.php).
     * Sin instalación (catálogo aún vacío): todo el personal de TI.
     *
     * @return list<string>
     */
    private static function avisoTicketNuevo(?int $instalacionId): array
    {
        $destinos = self::responsables($instalacionId);
        $ajustes = new CorreoAjustes(Database::getInstance());
        if ($ajustes->remedyActivo($instalacionId)) {
            $destinos[] = $ajustes->remedy();
        }
        foreach ($ajustes->copias() as $e) {
            $destinos[] = $e;
        }
        return self::unicos($destinos);
    }

    /**
     * Responsables de una instalación: sus supervisores vigentes. Sin
     * instalación, todo el personal de TI activo.
     *
     * @return list<string>
     */
    private static function responsables(?int $instalacionId): array
    {
        if ($instalacionId !== null) {
            $emails = self::unicos(array_map(
                static fn (array $s): string => (string) $s['email'],
                (new Alcance(Database::getInstance()))->supervisoresDe($instalacionId)
            ));
            if ($emails !== []) {
                return $emails;
            }
            // Sin supervisor vigente: el coordinador de la zona; si tampoco hay, el Admin TI.
            $emails = self::unicos(array_map(
                static fn (array $c): string => (string) $c['email'],
                (new \App\Services\ZonaService(Database::getInstance()))->coordinadoresDe($instalacionId)
            ));
            if ($emails !== []) {
                return $emails;
            }
            $rows = Database::getInstance()->query(
                "SELECT email FROM usuarios
                  WHERE rol = 'admin_ti' AND registrado = 1 AND activo = 1 AND email IS NOT NULL"
            )->fetchAll(\PDO::FETCH_COLUMN);
            return self::unicos(array_map('strval', $rows));
        }
        $rows = Database::getInstance()->query(
            "SELECT email FROM usuarios
              WHERE rol IN (" . \App\Core\Roles::sqlIn(\App\Core\Roles::TI) . ") AND registrado = 1 AND activo = 1 AND email IS NOT NULL"
        )->fetchAll(\PDO::FETCH_COLUMN);
        return self::unicos(array_map('strval', $rows));
    }

    /**
     * @param list<string> $emails
     * @return list<string>
     */
    private static function unicos(array $emails): array
    {
        $out = [];
        foreach ($emails as $e) {
            $e = Mailer::cleanAddress($e);
            if ($e !== '') {
                $out[strtolower($e)] = $e;
            }
        }
        return array_values($out);
    }

    /**
     * Mensajes encolados aún no enviados (se envían al terminar la petición).
     *
     * @return list<array{to: string, subject: string, text: string, html: string, inline: list<array{cid: string, path: string, mime: string}>}>
     */
    public static function cola(): array
    {
        return array_map(static fn (array $m): array => ['to' => $m['to'], 'subject' => $m['subject'], 'text' => $m['text'], 'html' => $m['html'], 'inline' => $m['inline'] ?? []], self::$queue);
    }

    /** Descarta la cola sin enviar (uso en pruebas y tras un rollback). */
    public static function reiniciarCola(): void
    {
        self::$queue = [];
    }

    private static function ticketUrl(int $id): string
    {
        return self::baseUrl() . '/tickets/' . $id;
    }

    /** Dirección absoluta de una ruta de la app (para enlaces en correos). */
    public static function url(string $ruta): string
    {
        return self::baseUrl() . '/' . ltrim($ruta, '/');
    }

    private static function baseUrl(): string
    {
        return rtrim((string) config('app.base_url', ''), '/');
    }

    private static function mailer(): Mailer
    {
        return new Mailer((array) config('mail', ['driver' => 'off']));
    }
}
