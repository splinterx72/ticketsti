<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Versión instalada (src/Config/version.php) e historial de versiones que ha
 * visto el servidor (tabla ajustes, clave app.versiones, JSON). Para no
 * consultar la base en cada petición, la última versión registrada se guarda
 * en storage/version-registrada.txt.
 */
final class VersionService
{
    private const CLAVE = 'app.versiones';

    public function __construct(private readonly PDO $pdo, private readonly ?string $marca = null)
    {
    }

    /** @return array{version: string, fecha: string} */
    public static function actual(): array
    {
        $v = is_file(ROOT_PATH . '/src/Config/version.php') ? require ROOT_PATH . '/src/Config/version.php' : [];
        return ['version' => (string) ($v['version'] ?? 'desconocida'), 'fecha' => (string) ($v['fecha'] ?? '')];
    }

    /** @return array<string, array{fecha: string, cambios: list<string>, sql?: string}> */
    public static function notas(): array
    {
        $n = is_file(ROOT_PATH . '/src/Config/versiones.php') ? require ROOT_PATH . '/src/Config/versiones.php' : [];
        $n = is_array($n) ? $n : [];
        uksort($n, static fn (string $a, string $b): int => strnatcmp($b, $a));
        return $n;
    }

    private function marca(): string
    {
        return $this->marca ?? STORAGE_PATH . '/version-registrada.txt';
    }

    /** Si la versión del código cambió desde la última vez, la agrega al historial. */
    public function registrarSiCambio(?string $version = null): void
    {
        $version ??= self::actual()['version'];
        if (is_file($this->marca()) && trim((string) @file_get_contents($this->marca())) === $version) {
            return;
        }
        $this->registrar($version);
        @file_put_contents($this->marca(), $version);
    }

    public function registrar(string $version): void
    {
        $historial = $this->historial();
        foreach ($historial as $h) {
            if ($h['version'] === $version) {
                return;
            }
        }
        $historial[] = ['version' => $version, 'detectada_en' => date('Y-m-d H:i:s')];
        $this->pdo->prepare(
            'INSERT INTO ajustes (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)'
        )->execute([self::CLAVE, json_encode($historial, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return list<array{version: string, detectada_en: string}> la más antigua primero */
    public function historial(): array
    {
        try {
            $st = $this->pdo->prepare('SELECT valor FROM ajustes WHERE clave = ?');
            $st->execute([self::CLAVE]);
            $v = json_decode((string) ($st->fetchColumn() ?: '[]'), true);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach (is_array($v) ? $v : [] as $h) {
            if (is_array($h) && isset($h['version'], $h['detectada_en'])) {
                $out[] = ['version' => (string) $h['version'], 'detectada_en' => (string) $h['detectada_en']];
            }
        }
        return $out;
    }
}
