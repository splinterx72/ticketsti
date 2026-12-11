<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Roles;
use PDO;

/**
 * "¿Qué instalaciones le tocan a este usuario hoy?"
 *
 * La responsabilidad es por instalación (spec 7.3):
 *  - admin_ti: todas.
 *  - coordinador: las instalaciones de sus zonas vigentes, más las que tenga
 *    como supervisor o agente.
 *  - supervisor: sus instalaciones vigentes (titular o suplencia) más las que
 *    tenga como agente.
 *  - agente_ti: sus asignaciones vigentes (base y préstamo).
 * Una asignación está vigente si (desde IS NULL OR desde <= fecha) y
 * (hasta IS NULL OR hasta >= fecha); el día "hasta" cuenta completo.
 */
final class Alcance
{
    /** @var array<string, list<int>> */
    private array $cache = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    private const VIGENTE = '(x.desde IS NULL OR x.desde <= :f) AND (x.hasta IS NULL OR x.hasta >= :f2)';

    /** @return list<int> */
    public function instalacionesDe(int $usuarioId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $key = $usuarioId . '|' . $fecha;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $stmt = $this->pdo->prepare('SELECT rol FROM usuarios WHERE id = ?');
        $stmt->execute([$usuarioId]);
        $rol = (string) $stmt->fetchColumn();

        if ($rol === 'admin_ti') {
            $ids = $this->pdo->query('SELECT id FROM instalaciones WHERE activo = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $sql = 'SELECT x.instalacion_id FROM agente_instalaciones x WHERE x.agente_id = :u AND ' . self::VIGENTE;
            if ($rol === 'supervisor' || $rol === 'coordinador') {
                $sql .= ' UNION SELECT s.instalacion_id FROM supervisor_instalaciones s WHERE s.supervisor_id = :u2'
                    . ' AND (s.desde IS NULL OR s.desde <= :f3) AND (s.hasta IS NULL OR s.hasta >= :f4)';
            }
            $stmt = $this->pdo->prepare($sql);
            $params = ['u' => $usuarioId, 'f' => $fecha, 'f2' => $fecha];
            if ($rol === 'supervisor' || $rol === 'coordinador') {
                $params += ['u2' => $usuarioId, 'f3' => $fecha, 'f4' => $fecha];
            }
            $stmt->execute($params);
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if ($rol === 'coordinador') {
                $ids = array_merge($ids, (new ZonaService($this->pdo))->instalacionesDeCoordinador($usuarioId, $fecha));
            }
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $this->cache[$key] = $ids;
    }

    /** @return list<int> instalaciones base vigentes (sin préstamos) */
    public function instalacionesBase(int $agenteId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT x.instalacion_id FROM agente_instalaciones x
              WHERE x.agente_id = :u AND x.tipo = 'base' AND " . self::VIGENTE . ' ORDER BY x.instalacion_id'
        );
        $stmt->execute(['u' => $agenteId, 'f' => $fecha, 'f2' => $fecha]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array{id: int, nombre: string, email: ?string}> */
    public function supervisoresDe(int $instalacionId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT u.id, u.nombre, u.email
               FROM supervisor_instalaciones x JOIN usuarios u ON u.id = x.supervisor_id
              WHERE x.instalacion_id = :i AND u.activo = 1 AND ' . self::VIGENTE . '
              ORDER BY u.nombre'
        );
        $stmt->execute(['i' => $instalacionId, 'f' => $fecha, 'f2' => $fecha]);
        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'nombre' => (string) $r['nombre'], 'email' => $r['email']],
            $stmt->fetchAll()
        );
    }

    /**
     * Agentes (y supervisores que operan como agentes) con asignación vigente
     * en alguna instalación del supervisor. "prestado" = llegó por préstamo.
     *
     * @return list<array{id: int, nombre: string, email: ?string, prestado: bool}>
     */
    public function agentesDe(int $supervisorId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $instalaciones = $this->instalacionesSupervisadas($supervisorId, $fecha);
        if ($instalaciones === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($instalaciones), '?'));
        // El coordinador también ve a los supervisores de sus instalaciones.
        $supervisores = '';
        $params = [...$instalaciones, $supervisorId, $fecha, $fecha];
        $stmt = $this->pdo->prepare('SELECT rol FROM usuarios WHERE id = ?');
        $stmt->execute([$supervisorId]);
        if ($stmt->fetchColumn() === 'coordinador') {
            $supervisores = " UNION ALL SELECT x.supervisor_id, 0 FROM supervisor_instalaciones x
                               WHERE x.instalacion_id IN ({$in}) AND x.supervisor_id <> ?
                                 AND (x.desde IS NULL OR x.desde <= ?) AND (x.hasta IS NULL OR x.hasta >= ?)";
            $params = array_merge($params, $instalaciones, [$supervisorId, $fecha, $fecha]);
        }
        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.nombre, u.email, MIN(a.prestamo) AS solo_prestamo
               FROM (SELECT x.agente_id AS uid, (x.tipo = 'prestamo') AS prestamo FROM agente_instalaciones x
                      WHERE x.instalacion_id IN ({$in}) AND x.agente_id <> ?
                        AND (x.desde IS NULL OR x.desde <= ?) AND (x.hasta IS NULL OR x.hasta >= ?){$supervisores}) a
               JOIN usuarios u ON u.id = a.uid
              WHERE u.activo = 1
              GROUP BY u.id, u.nombre, u.email
              ORDER BY u.nombre"
        );
        $stmt->execute($params);
        return array_map(
            static fn (array $r): array => [
                'id' => (int) $r['id'], 'nombre' => (string) $r['nombre'], 'email' => $r['email'],
                'prestado' => (int) $r['solo_prestamo'] === 1,
            ],
            $stmt->fetchAll()
        );
    }

    /**
     * ¿El supervisor (coordinador o Admin TI) puede levantar un ticket a nombre
     * de este trabajador? Sí, si es de una de las instalaciones que supervisa:
     * por su ubicación habitual o por alguno de sus equipos.
     */
    public function puedeLevantarPara(array $actor, int $usuarioId): bool
    {
        // Todo TI (agente, supervisor, coordinador, admin) levanta a nombre de
        // cualquier trabajador activo; lo que ve después sigue siendo por instalación.
        if (!Roles::esTi($actor['rol'] ?? null) || $usuarioId <= 0) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT activo FROM usuarios WHERE id = ?');
        $stmt->execute([$usuarioId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /** Instalaciones donde el usuario es supervisor (admin: todas). @return list<int> */
    public function instalacionesSupervisadas(int $supervisorId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $stmt = $this->pdo->prepare('SELECT rol FROM usuarios WHERE id = ?');
        $stmt->execute([$supervisorId]);
        $rol = $stmt->fetchColumn();
        if ($rol === 'admin_ti') {
            return array_map('intval', $this->pdo->query('SELECT id FROM instalaciones WHERE activo = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        }
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT x.instalacion_id FROM supervisor_instalaciones x
              WHERE x.supervisor_id = :u AND ' . self::VIGENTE . ' ORDER BY x.instalacion_id'
        );
        $stmt->execute(['u' => $supervisorId, 'f' => $fecha, 'f2' => $fecha]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($rol === 'coordinador') {
            $ids = array_values(array_unique(array_merge($ids, (new ZonaService($this->pdo))->instalacionesDeCoordinador($supervisorId, $fecha))));
            sort($ids);
        }
        return $ids;
    }

    /**
     * Personal de TI vigente en la instalación: agentes (base o préstamo),
     * supervisores y coordinadores de su zona. Solo cuentas activas de TI.
     *
     * @return list<array{id: int, nombre: string}>
     */
    public function miembrosDe(int $instalacionId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $key = 'm|' . $instalacionId . '|' . $fecha;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nombre FROM usuarios u
              WHERE u.activo = 1 AND u.registrado = 1 AND u.rol IN (' . Roles::sqlIn(Roles::TI) . ') AND u.id IN (
                    SELECT x.agente_id FROM agente_instalaciones x WHERE x.instalacion_id = :i AND ' . self::VIGENTE . '
                    UNION SELECT y.supervisor_id FROM supervisor_instalaciones y WHERE y.instalacion_id = :i2
                          AND (y.desde IS NULL OR y.desde <= :f3) AND (y.hasta IS NULL OR y.hasta >= :f4))
              ORDER BY u.nombre'
        );
        $stmt->execute(['i' => $instalacionId, 'f' => $fecha, 'f2' => $fecha, 'i2' => $instalacionId, 'f3' => $fecha, 'f4' => $fecha]);
        $lista = [];
        foreach ($stmt->fetchAll() as $r) {
            $lista[(int) $r['id']] = ['id' => (int) $r['id'], 'nombre' => (string) $r['nombre']];
        }
        foreach ((new ZonaService($this->pdo))->coordinadoresDe($instalacionId, $fecha) as $c) {
            $lista[$c['id']] ??= ['id' => $c['id'], 'nombre' => $c['nombre']];
        }
        $lista = array_values($lista);
        usort($lista, static fn (array $a, array $b): int => strcmp($a['nombre'], $b['nombre']));
        return $this->cache[$key] = $lista;
    }

    /**
     * Personal que atiende tickets en la instalación: agentes y supervisores
     * vigentes, activos y sin cuentas de prueba (los coordinadores no).
     *
     * @return list<array{id: int, nombre: string}>
     */
    public function asignablesEn(int $instalacionId, ?string $fecha = null): array
    {
        $fecha ??= date('Y-m-d');
        $key = 'a|' . $instalacionId . '|' . $fecha;
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.nombre FROM usuarios u
              WHERE u.activo = 1 AND u.registrado = 1 AND u.rol IN ('agente_ti', 'supervisor')
                AND COALESCE(u.tipo_cuenta, 'geca') <> 'prueba' AND u.id IN (
                    SELECT x.agente_id FROM agente_instalaciones x WHERE x.instalacion_id = :i AND " . self::VIGENTE . '
                    UNION SELECT y.supervisor_id FROM supervisor_instalaciones y WHERE y.instalacion_id = :i2
                          AND (y.desde IS NULL OR y.desde <= :f3) AND (y.hasta IS NULL OR y.hasta >= :f4))
              ORDER BY u.nombre'
        );
        $stmt->execute(['i' => $instalacionId, 'f' => $fecha, 'f2' => $fecha, 'i2' => $instalacionId, 'f3' => $fecha, 'f4' => $fecha]);
        return $this->cache[$key] = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'nombre' => (string) $r['nombre']], $stmt->fetchAll());
    }

    /**
     * A quién puede asignar el actor un ticket de esa instalación: a los
     * agentes y supervisores de la instalación (sin cuentas de prueba) o a sí
     * mismo. Sin instalación: el personal de sus propias instalaciones.
     *
     * @param array<string, mixed> $actor
     * @return list<array{id: int, nombre: string}>
     */
    public function asignables(?int $instalacionId, array $actor): array
    {
        $uid = (int) $actor['id'];
        $ids = $instalacionId !== null && $instalacionId > 0 ? [$instalacionId] : $this->instalacionesDe($uid);
        $lista = [];
        foreach ($ids as $i) {
            foreach ($this->asignablesEn((int) $i) as $m) {
                $lista[$m['id']] = $m;
            }
        }
        $lista[$uid] ??= ['id' => $uid, 'nombre' => (string) ($actor['nombre'] ?? 'Yo')];
        $lista = array_values($lista);
        usort($lista, static fn (array $a, array $b): int => strcmp($a['nombre'], $b['nombre']));
        return $lista;
    }

    /**
     * Compañeros de TI: quienes comparten alguna instalación vigente con el
     * usuario (incluido él). Sirve para ver los tickets que levantaron.
     *
     * @return list<int>
     */
    public function companerosDe(int $usuarioId): array
    {
        $ids = [$usuarioId => true];
        foreach ($this->instalacionesDe($usuarioId) as $i) {
            foreach ($this->miembrosDe((int) $i) as $m) {
                $ids[$m['id']] = true;
            }
        }
        return array_keys($ids);
    }

    /** @param array<string, mixed> $user */
    public function veTodo(array $user): bool
    {
        return ($user['rol'] ?? '') === 'admin_ti';
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $ticket requiere instalacion_id, agente_asignado_id, usuario_solicitante_id
     */
    public function puedeVerTicket(array $user, array $ticket): bool
    {
        $uid = (int) $user['id'];
        if ((int) ($ticket['usuario_solicitante_id'] ?? 0) === $uid) {
            return true;
        }
        if (!Roles::esTi($user['rol'] ?? null)) {
            return false;
        }
        if ($this->veTodo($user) || (int) ($ticket['agente_asignado_id'] ?? 0) === $uid || (int) ($ticket['creado_por_id'] ?? 0) === $uid) {
            return true;
        }
        // Lo levantó un compañero de mi instalación (aunque sea en otra).
        if ((int) ($ticket['creado_por_id'] ?? 0) > 0 && in_array((int) $ticket['creado_por_id'], $this->companerosDe($uid), true)) {
            return true;
        }
        if ($ticket['instalacion_id'] === null) {
            return true;
        }
        return in_array((int) $ticket['instalacion_id'], $this->instalacionesDe($uid), true);
    }

    /**
     * Fragmento WHERE equivalente a puedeVerTicket() para listados.
     *
     * @param array<string, mixed> $user
     * @return array{0: string, 1: list<mixed>}
     */
    public function filtroTicketsSql(array $user, string $alias = 't'): array
    {
        $a = preg_match('/^[a-z_]+$/', $alias) === 1 ? $alias : 't';
        $uid = (int) $user['id'];
        if (!Roles::esTi($user['rol'] ?? null)) {
            return ["{$a}.usuario_solicitante_id = ?", [$uid]];
        }
        if ($this->veTodo($user)) {
            return ['1 = 1', []];
        }
        $ids = $this->instalacionesDe($uid);
        $comp = $this->companerosDe($uid);
        $cond = ["{$a}.usuario_solicitante_id = ?", "{$a}.agente_asignado_id = ?", "{$a}.instalacion_id IS NULL",
                 "{$a}.creado_por_id IN (" . implode(',', array_fill(0, count($comp), '?')) . ')'];
        $params = array_merge([$uid, $uid], $comp);
        if ($ids !== []) {
            $cond[] = "{$a}.instalacion_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }
        return ['(' . implode(' OR ', $cond) . ')', $params];
    }

    /**
     * Filtro de instalación para reportes, coherente con la bandeja
     * (filtroTicketsSql): el admin ve todo; los demás, sus instalaciones
     * vigentes más los tickets sin instalación. Los ids vienen de la BD
     * (enteros), por eso van en línea con intval().
     *
     * @param list<int> $ids instalaciones vigentes del usuario
     */
    public static function filtroReporteSql(array $ids, bool $veTodo, int $seleccionada, string $alias = 't'): string
    {
        $a = preg_match('/^[a-z_]+$/', $alias) === 1 ? $alias : 't';
        if ($seleccionada > 0 && in_array($seleccionada, $ids, true)) {
            return " AND {$a}.instalacion_id = " . $seleccionada;
        }
        if ($veTodo) {
            return '';
        }
        if ($ids === []) {
            return " AND {$a}.instalacion_id IS NULL";
        }
        return " AND ({$a}.instalacion_id IN (" . implode(',', array_map('intval', $ids)) . ") OR {$a}.instalacion_id IS NULL)";
    }
}
