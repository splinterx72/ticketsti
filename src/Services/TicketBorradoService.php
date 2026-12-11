<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;
use PDO;
use Throwable;

/**
 * Borrado masivo de tickets (solo Admin TI): por rango de fechas de creación
 * o todos, opcionalmente solo los cerrados. Se borran con su seguimiento,
 * adjuntos (también del disco) y equipos ligados; formatos, tareas y correos
 * enviados quedan sin ticket. Los turnos de la Mesa se recalculan.
 */
final class TicketBorradoService
{
    public const CONFIRMACION = 'BORRAR';
    private const LOTE = 500;

    public function __construct(private readonly PDO $pdo, private readonly ?string $carpetaAdjuntos = null)
    {
    }

    /**
     * @param array<string, string> $in modo (rango|todos), desde, hasta (aaaa-mm-dd), solo_cerrados (1)
     * @return array{where: string, params: list<string>, texto: string}
     */
    public function filtro(array $in): array
    {
        $modo = ($in['modo'] ?? 'rango') === 'todos' ? 'todos' : 'rango';
        $where = '1 = 1';
        $params = [];
        $texto = 'todos los tickets';
        if ($modo === 'rango') {
            $desde = self::fecha($in['desde'] ?? '');
            $hasta = self::fecha($in['hasta'] ?? '');
            if ($desde === null || $hasta === null) {
                throw new ValidationException(['Indica las fechas "desde" y "hasta".']);
            }
            if ($desde > $hasta) {
                throw new ValidationException(['La fecha "desde" no puede ser posterior a "hasta".']);
            }
            $where = 't.creado_en >= ? AND t.creado_en < DATE_ADD(?, INTERVAL 1 DAY)';
            $params = [$desde, $hasta];
            $texto = 'los tickets creados del ' . fecha_mx($desde, false) . ' al ' . fecha_mx($hasta, false);
        }
        if (($in['solo_cerrados'] ?? '') === '1') {
            $where .= ' AND EXISTS (SELECT 1 FROM estados es WHERE es.id = t.estado_id AND es.es_cierre = 1)';
            $texto .= ' (solo cerrados)';
        }
        return ['where' => $where, 'params' => $params, 'texto' => $texto];
    }

    /** @param array<string, string> $in */
    public function contar(array $in): int
    {
        $f = $this->filtro($in);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM tickets t WHERE ' . $f['where']);
        $st->execute($f['params']);
        return (int) $st->fetchColumn();
    }

    /**
     * @param array<string, string> $in además: password y confirmacion
     * @param array<string, mixed> $actor
     * @return int tickets borrados
     */
    public function borrar(array $in, array $actor): int
    {
        if (($actor['rol'] ?? '') !== 'admin_ti') {
            throw new ValidationException(['Solo el Admin TI puede borrar tickets.']);
        }
        $f = $this->filtro($in);
        $errors = [];
        if (mb_strtoupper(trim((string) ($in['confirmacion'] ?? ''))) !== self::CONFIRMACION) {
            $errors[] = 'Escribe ' . self::CONFIRMACION . ' para confirmar.';
        }
        $st = $this->pdo->prepare('SELECT password_hash FROM usuarios WHERE id = ?');
        $st->execute([(int) $actor['id']]);
        $hash = $st->fetchColumn();
        if (!is_string($hash) || $hash === '' || !password_verify((string) ($in['password'] ?? ''), $hash)) {
            $errors[] = 'La contraseña no es correcta.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $st = $this->pdo->prepare('SELECT t.id FROM tickets t WHERE ' . $f['where'] . ' ORDER BY t.id');
        $st->execute($f['params']);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return 0;
        }

        $rutas = [];
        $this->pdo->beginTransaction();
        try {
            foreach (array_chunk($ids, self::LOTE) as $lote) {
                $lista = implode(',', $lote);
                $rutas = array_merge($rutas, $this->pdo->query("SELECT ruta FROM ticket_archivos WHERE ticket_id IN ({$lista})")->fetchAll(PDO::FETCH_COLUMN));
                $this->pdo->exec("DELETE FROM tickets WHERE id IN ({$lista})");
            }
            $this->recalcularTurnos();
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        // Los archivos se borran ya confirmada la base.
        $archivos = new ArchivoService($this->carpetaAdjuntos ?? STORAGE_PATH . '/tickets');
        foreach ($rutas as $ruta) {
            $abs = $archivos->rutaAbsoluta((string) $ruta);
            if ($abs !== null) {
                @unlink($abs);
            }
        }
        error_log(sprintf('[Tickets] %s (ficha %s) borró %d ticket(s): %s.', (string) ($actor['nombre'] ?? ''), (string) ($actor['ficha'] ?? ''), count($ids), $f['texto']));
        return count($ids);
    }

    /** Turnos de la Mesa: sin tickets del día se reinician; si quedan, siguen del último. */
    private function recalcularTurnos(): void
    {
        if (!(new MesaService($this->pdo))->disponible()) {
            return;
        }
        $this->pdo->exec(
            'DELETE m FROM mesa_turnos m
              WHERE NOT EXISTS (SELECT 1 FROM tickets t WHERE t.instalacion_id = m.instalacion_id AND t.turno_fecha = m.fecha)'
        );
        $this->pdo->exec(
            'UPDATE mesa_turnos m
                SET m.ultimo = (SELECT COALESCE(MAX(t.turno_num), 0) FROM tickets t WHERE t.instalacion_id = m.instalacion_id AND t.turno_fecha = m.fecha)'
        );
    }

    private static function fecha(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $v;
        }
        return null;
    }
}
