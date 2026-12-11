<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Roles;
use App\Core\ValidationException;
use PDO;

/**
 * Mesa de Tickets: TI (agentes y supervisores) levanta los tickets que llegan
 * por teléfono, presencial, correo o Teams, y los atiende por orden de llegada.
 *
 * - Turno del día por instalación: CLAVE-MES-DÍA-NNN (p. ej. KM45-DIC-10-007);
 *   el consecutivo vuelve a 1 cada día (`mesa_turnos`, atómico).
 * - Fila: en espera por prioridad crítica primero, luego los de días
 *   anteriores y luego por turno. "Tomar siguiente" toma el primero; tomar
 *   otro se permite, pero queda marcado "fuera de turno" en la bitácora.
 */
final class MesaService
{
    public const CANALES = [
        'telefono'   => 'Teléfono',
        'presencial' => 'Presencial',
        'correo'     => 'Correo',
        'teams'      => 'Teams',
        'portal'     => 'Portal',
    ];

    public const MESES = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];

    private static ?bool $tablas = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** ¿Ya se importó la migración de la Mesa de Tickets? */
    public function disponible(): bool
    {
        if (self::$tablas === null) {
            self::$tablas = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mesa_turnos'"
            )->fetchColumn() === 1;
        }
        return self::$tablas;
    }

    /**
     * Clave corta de la instalación: la capturada o, si no hay, la que sale
     * del nombre (palabras en mayúsculas + números: "Zona Industrial KM 4.5" → KM45).
     */
    public static function claveDe(string $nombre, ?string $capturada): string
    {
        $c = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $capturada));
        if ($c !== '') {
            return substr($c, 0, 10);
        }
        $siglas = '';
        $numeros = '';
        foreach (preg_split('/\s+/u', trim($nombre)) ?: [] as $p) {
            if (preg_match('/\d/', $p) === 1) {
                $numeros .= (string) preg_replace('/\D/', '', $p);
            } elseif (preg_match('/^[A-ZÁÉÍÓÚÑ]{2,}$/u', $p) === 1) {
                $siglas .= $p;
            }
        }
        $c = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $siglas . $numeros));
        if ($c === '') {
            $c = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $nombre), 0, 4));
        }
        return substr($c !== '' ? $c : 'INST', 0, 10);
    }

    /**
     * Siguiente turno del día en la instalación (consecutivo atómico).
     *
     * @return array{turno: string, fecha: string, num: int}
     */
    public function siguienteTurno(int $instalacionId): array
    {
        $fecha = date('Y-m-d');
        $this->pdo->prepare(
            'INSERT INTO mesa_turnos (instalacion_id, fecha, ultimo) VALUES (?, ?, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE ultimo = LAST_INSERT_ID(ultimo + 1)'
        )->execute([$instalacionId, $fecha]);
        $num = (int) $this->pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
        $st = $this->pdo->prepare('SELECT nombre, clave FROM instalaciones WHERE id = ?');
        $st->execute([$instalacionId]);
        $i = $st->fetch() ?: ['nombre' => '', 'clave' => null];
        $turno = sprintf('%s-%s-%s-%03d', self::claveDe((string) $i['nombre'], $i['clave']), self::MESES[(int) date('n') - 1], date('d'), $num);
        return ['turno' => $turno, 'fecha' => $fecha, 'num' => $num];
    }

    /** @return list<array{id: int, nombre: string, clave: string}> instalaciones donde la persona atiende */
    public function instalacionesDe(array $user): array
    {
        $alcance = new Alcance($this->pdo);
        $ids = $alcance->instalacionesDe((int) $user['id']);
        if (in_array($user['rol'] ?? '', Roles::SUPERVISION, true)) {
            $ids = array_values(array_unique(array_merge($ids, $alcance->instalacionesSupervisadas((int) $user['id']))));
        }
        if ($ids === []) {
            return [];
        }
        $rows = $this->pdo->query(
            'SELECT id, nombre, clave FROM instalaciones WHERE activo = 1 AND id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY nombre'
        )->fetchAll();
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'nombre' => (string) $r['nombre'], 'clave' => self::claveDe((string) $r['nombre'], $r['clave']),
        ], $rows);
    }

    /**
     * Instalaciones para la Mesa: cualquier agente o supervisor levanta tickets
     * en cualquier instalación activa; las suyas van primero (mia = true).
     *
     * @return list<array{id: int, nombre: string, clave: string, mia: bool}>
     */
    public function instalacionesMesa(array $user): array
    {
        $mias = array_column($this->instalacionesDe($user), 'id');
        $rows = $this->pdo->query('SELECT id, nombre, clave FROM instalaciones WHERE activo = 1 ORDER BY nombre')->fetchAll();
        $lista = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'nombre' => (string) $r['nombre'], 'clave' => self::claveDe((string) $r['nombre'], $r['clave']),
            'mia' => in_array((int) $r['id'], $mias, true),
        ], $rows);
        usort($lista, static fn (array $a, array $b): int => [$b['mia'], $a['nombre']] <=> [$a['mia'], $b['nombre']]);
        return $lista;
    }

    /**
     * Instalaciones cuya fila ve la persona: las suyas (agente o supervisión);
     * el Admin TI, todas.
     *
     * @return list<array{id: int, nombre: string, clave: string, mia: bool}>
     */
    public function instalacionesFila(array $user): array
    {
        $todas = $this->instalacionesMesa($user);
        if (($user['rol'] ?? '') === 'admin_ti') {
            return $todas;
        }
        return array_values(array_filter($todas, static fn (array $i): bool => $i['mia']));
    }

    /** ¿Existe y está activa la instalación? */
    public function instalacionActiva(int $id): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM instalaciones WHERE id = ? AND activo = 1');
        $st->execute([$id]);
        return (int) $st->fetchColumn() === 1;
    }

    /**
     * Fila de la instalación: en espera (orden de atención), en atención y cerrados hoy.
     *
     * @return array{espera: list<array<string, mixed>>, atencion: list<array<string, mixed>>, cerrados: list<array<string, mixed>>}
     */
    public function fila(int $instalacionId): array
    {
        $base = "SELECT t.id, t.folio, t.turno, t.turno_fecha, t.turno_num, t.titulo, t.prioridad, t.tipo_ticket, t.canal, t.creado_en,
                        t.atendido_en, t.cerrado_en, t.fuera_de_turno, t.agente_asignado_id, t.folio_remedy,
                        s.ficha, s.nombre AS solicitante, s.telefono_ext, a.nombre AS agente, es.nombre AS estado, es.color_hex
                   FROM tickets t
                   JOIN usuarios s ON s.id = t.usuario_solicitante_id
                   JOIN estados es ON es.id = t.estado_id
                   LEFT JOIN usuarios a ON a.id = t.agente_asignado_id
                  WHERE t.instalacion_id = ? AND t.tipo_ticket NOT IN ('" . implode("', '", Catalog::TIPOS_TI) . "', 'actualizacion_ubicacion')";
        $orden = " ORDER BY (t.prioridad = 'critica') DESC, (t.turno_fecha IS NULL OR t.turno_fecha < CURDATE()) DESC,
                            COALESCE(t.turno_fecha, DATE(t.creado_en)), COALESCE(t.turno_num, 0), t.id";
        $espera = $this->pdo->prepare($base . ' AND es.es_cierre = 0 AND t.agente_asignado_id IS NULL' . $orden);
        $espera->execute([$instalacionId]);
        $atencion = $this->pdo->prepare($base . ' AND es.es_cierre = 0 AND t.agente_asignado_id IS NOT NULL' . $orden);
        $atencion->execute([$instalacionId]);
        $cerrados = $this->pdo->prepare($base . ' AND es.es_cierre = 1 AND DATE(t.cerrado_en) = CURDATE() ORDER BY t.cerrado_en DESC');
        $cerrados->execute([$instalacionId]);
        return ['espera' => $espera->fetchAll(), 'atencion' => $atencion->fetchAll(), 'cerrados' => $cerrados->fetchAll()];
    }

    /**
     * Toma un ticket de la fila. Si no es el siguiente en orden, se permite
     * pero queda "fuera de turno" en el ticket y en su bitácora.
     *
     * @param array<string, mixed> $user
     * @return array{folio: string, fuera_de_turno: bool, siguiente: ?string}
     */
    public function tomar(int $ticketId, array $user): array
    {
        $st = $this->pdo->prepare('SELECT t.*, es.es_cierre FROM tickets t JOIN estados es ON es.id = t.estado_id WHERE t.id = ?');
        $st->execute([$ticketId]);
        $t = $st->fetch();
        if (!$t || (int) $t['es_cierre'] === 1) {
            throw new ValidationException(['El ticket ya no está abierto.']);
        }
        if ($t['agente_asignado_id'] !== null) {
            throw new ValidationException(['El ticket ya lo está atendiendo alguien; recarga la página.']);
        }
        $primero = $t['instalacion_id'] !== null ? ($this->fila((int) $t['instalacion_id'])['espera'][0] ?? null) : null;
        $fuera = $primero !== null && (int) $primero['id'] !== $ticketId;
        $enProceso = Catalog::estadoIdPorNombre(Catalog::ESTADO_EN_PROCESO);
        $upd = $this->pdo->prepare(
            'UPDATE tickets SET agente_asignado_id = ?, estado_id = ?, atendido_en = COALESCE(atendido_en, CURRENT_TIMESTAMP),
                    fuera_de_turno = ? WHERE id = ? AND agente_asignado_id IS NULL'
        );
        $upd->execute([(int) $user['id'], $enProceso, $fuera ? 1 : 0, $ticketId]);
        if ($upd->rowCount() !== 1) {
            throw new ValidationException(['Otro compañero lo tomó primero; recarga la página.']);
        }
        $nota = '[Sistema] Tomado por ' . $user['nombre'] . ' (en proceso)'
            . ($fuera ? ' — fuera de turno: el siguiente en la fila era ' . ($primero['turno'] ?: $primero['folio']) . '.' : '.');
        $this->pdo->prepare('INSERT INTO comentarios (ticket_id, usuario_id, mensaje, es_nota_interna) VALUES (?, ?, ?, 0)')
            ->execute([$ticketId, (int) $user['id'], $nota]);
        return ['folio' => (string) $t['folio'], 'fuera_de_turno' => $fuera, 'siguiente' => $fuera ? (string) ($primero['turno'] ?: $primero['folio']) : null];
    }

    /**
     * Tickets abiertos que la persona levantó a nombre de otros (en cualquier instalación).
     *
     * @return list<array<string, mixed>>
     */
    public function levantadosPor(int $usuarioId): array
    {
        $st = $this->pdo->prepare(
            'SELECT t.id, t.folio, t.turno, t.titulo, s.nombre AS solicitante, i.nombre AS instalacion, a.nombre AS agente, es.nombre AS estado
               FROM tickets t
               JOIN usuarios s ON s.id = t.usuario_solicitante_id
               JOIN estados es ON es.id = t.estado_id
               LEFT JOIN usuarios a ON a.id = t.agente_asignado_id
               LEFT JOIN instalaciones i ON i.id = t.instalacion_id
              WHERE t.creado_por_id = ? AND es.es_cierre = 0
              ORDER BY t.creado_en DESC LIMIT 50'
        );
        $st->execute([$usuarioId]);
        return $st->fetchAll();
    }

    /** Id del siguiente en la fila de la instalación (o null). */
    public function siguiente(int $instalacionId): ?int
    {
        $p = $this->fila($instalacionId)['espera'][0] ?? null;
        return $p !== null ? (int) $p['id'] : null;
    }

    /**
     * Trabajadores (con o sin cuenta activada) por ficha exacta o por nombre.
     *
     * @return list<array<string, mixed>>
     */
    public function buscarTrabajadores(string $q): array
    {
        $q = trim(mb_substr($q, 0, 60));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $st = $this->pdo->prepare(
            "SELECT u.id, u.ficha, u.nombre, u.telefono_ext, u.email, u.registrado,
                    (SELECT COUNT(*) FROM equipos e WHERE e.usuario_id = u.id AND e.vigente_en_geca = 1) AS equipos
               FROM usuarios u
              WHERE u.activo = 1 AND (u.ficha = ? OR u.nombre LIKE ? OR u.telefono_ext = ?)
              ORDER BY (u.ficha = ?) DESC, u.nombre LIMIT 20"
        );
        $st->execute([strtoupper($q), '%' . addcslashes($q, '%_\\') . '%', $q, strtoupper($q)]);
        return $st->fetchAll();
    }
}
