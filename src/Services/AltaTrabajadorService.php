<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Roles;
use App\Core\ValidationException;
use PDO;
use PDOException;

/**
 * Alta rápida de un trabajador que no viene en el GECA, para levantarle un
 * ticket desde la Mesa. Queda como cuenta GECA sin activar y "pendiente en
 * GECA" (`usuarios.alta_ti_en`); cuando la carga semanal trae su ficha, el
 * UPSERT actualiza nombre y jefe sobre el mismo registro y quita la marca.
 * Sin ficha se le da una provisional EXT-NNNNNN (nunca llegará en el GECA).
 */
final class AltaTrabajadorService
{
    public const PREFIJO_PROVISIONAL = 'EXT-';

    private static ?bool $disponible = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function disponible(PDO $pdo): bool
    {
        return self::$disponible ??= (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'alta_ti_en'"
        )->fetchColumn() > 0;
    }

    /** Solo para pruebas. */
    public static function reiniciar(): void
    {
        self::$disponible = null;
    }

    public static function esProvisional(string $ficha): bool
    {
        return str_starts_with(mb_strtoupper($ficha), self::PREFIJO_PROVISIONAL);
    }

    /**
     * @param array<string, mixed> $in ficha (opcional), nombre, jefe_nombre, telefono_ext, email, recibe_correos
     * @param array<string, mixed> $actor
     * @return array{id: int, ficha: string}
     */
    public function registrar(array $in, array $actor): array
    {
        if (!Roles::esTi((string) ($actor['rol'] ?? ''))) {
            throw new ValidationException(['Solo el personal de TI puede registrar trabajadores.']);
        }
        if (!self::disponible($this->pdo)) {
            throw new ValidationException(['Falta importar la migración 2026-12-11_alta_trabajador.sql (Gestión › Diagnóstico).']);
        }
        $ficha = mb_strtoupper(trim((string) preg_replace('/\s+/u', '', (string) ($in['ficha'] ?? ''))));
        $nombre = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['nombre'] ?? '')));
        $jefe = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['jefe_nombre'] ?? '')));
        $ext = trim((string) ($in['telefono_ext'] ?? ''));
        $correo = mb_strtolower(trim((string) ($in['email'] ?? '')));

        $errores = [];
        if ($ficha !== '' && (mb_strlen($ficha) > 20 || preg_match('/^[\p{L}\p{N}._-]+$/u', $ficha) !== 1)) {
            $errores[] = 'La ficha solo admite letras, números, punto y guion (máx. 20).';
        }
        if ($ficha !== '' && self::esProvisional($ficha)) {
            $errores[] = 'Las fichas que empiezan con ' . self::PREFIJO_PROVISIONAL . ' son provisionales; deja la ficha vacía y se asigna sola.';
        }
        if (mb_strlen($nombre) < 5 || mb_strlen($nombre) > 150) {
            $errores[] = 'Escribe el nombre completo del trabajador.';
        }
        if (mb_strlen($jefe) > 150) {
            $errores[] = 'El nombre del jefe es demasiado largo.';
        }
        if (mb_strlen($ext) > 30) {
            $errores[] = 'La extensión es demasiado larga.';
        }
        if ($ficha !== '') {
            $st = $this->pdo->prepare('SELECT nombre FROM usuarios WHERE ficha = ?');
            $st->execute([$ficha]);
            $ya = $st->fetchColumn();
            if ($ya !== false) {
                $errores[] = "La ficha {$ficha} ya existe ({$ya}); búscala en la Mesa.";
            }
        }
        $errores = array_merge($errores, (new TicketService($this->pdo))->erroresCorreo(0, $correo));
        if ($errores !== []) {
            throw new ValidationException($errores);
        }

        $recibe = $correo !== '' && (string) ($in['recibe_correos'] ?? '1') !== '0' ? 1 : 0;
        $cols = 'ficha, nombre, jefe_nombre, telefono_ext, email, rol, tipo_cuenta, registrado, activo, alta_ti_por, alta_ti_en';
        $vals = '?, ?, ?, ?, ?, \'usuario\', \'geca\', 0, 1, ?, NOW()';
        $params = [$nombre, $jefe !== '' ? $jefe : null, $ext !== '' ? $ext : null, $correo !== '' ? $correo : null, (int) $actor['id']];
        if (TicketService::recibeCorreosDisponible($this->pdo)) {
            $cols .= ', recibe_correos';
            $vals .= ', ?';
            $params[] = $recibe;
        }
        $st = $this->pdo->prepare("INSERT INTO usuarios ({$cols}) VALUES ({$vals})");
        for ($i = 0; $i < 25; $i++) {
            $f = $ficha !== '' ? $ficha : sprintf('%s%06d', self::PREFIJO_PROVISIONAL, random_int(100000, 999999));
            try {
                $st->execute(array_merge([$f], $params));
                $id = (int) $this->pdo->lastInsertId();
                error_log(sprintf('[alta-trabajador] %s (%s) registrado por usuario %d', $f, $nombre, (int) $actor['id']));
                return ['id' => $id, 'ficha' => $f];
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1062 || $ficha !== '') {
                    if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                        throw new ValidationException(["La ficha {$ficha} o el correo ya existen."]);
                    }
                    throw $e;
                }
            }
        }
        throw new \RuntimeException('No se pudo generar una ficha provisional; inténtalo de nuevo.');
    }

    /**
     * Texto del distintivo para un trabajador dado de alta por TI, o null.
     *
     * @param array<string, mixed> $u debe traer ficha y alta_ti_en
     */
    public static function distintivo(array $u): ?string
    {
        if (self::esProvisional((string) ($u['ficha'] ?? ''))) {
            return 'Ficha provisional';
        }
        return !empty($u['alta_ti_en']) ? 'Pendiente en GECA' : null;
    }
}
