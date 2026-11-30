<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;
use App\Libs\CsvReader;
use App\Libs\SimpleXLSX;

/**
 * Lee un Excel (.xlsx) o CSV subido para elegir registros: devuelve los
 * encabezados y las filas (con tope) para que el usuario escoja la columna
 * (serie, ficha, servicio…), filtre y pase lo que quiera a "Seleccionados".
 * El archivo no se guarda: se lee y se descarta.
 */
final class HojaService
{
    public const MAX_FILAS = 5000;
    public const MAX_COLUMNAS = 40;
    public const MAX_BYTES = 10 * 1024 * 1024;

    /**
     * @param array<string, mixed> $upload un elemento de $_FILES
     * @return array{hojas: list<string>, hoja: int, columnas: list<string>, filas: list<list<string>>, total: int, truncado: bool,
     *               sugeridas: array{serie: ?int, ficha: ?int, servicio: ?int}}
     */
    public function leerSubida(array $upload, int $hoja = 0, bool $soloSubidas = true): array
    {
        $nombre = (string) ($upload['name'] ?? 'archivo');
        $tmp = (string) ($upload['tmp_name'] ?? '');
        if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)
            || ($soloSubidas && !is_uploaded_file($tmp))) {
            throw new ValidationException(['No se pudo subir el archivo.']);
        }
        if ((int) filesize($tmp) > self::MAX_BYTES) {
            throw new ValidationException(['El archivo excede 10 MB.']);
        }
        return $this->leer($tmp, $nombre, $hoja);
    }

    /** @return array<string, mixed> ver leerSubida() */
    public function leer(string $ruta, string $nombre, int $hoja = 0): array
    {
        $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        $hojas = [];
        if ($ext === 'csv' || $ext === 'txt') {
            $filas = CsvReader::open($ruta)->readRows();
        } elseif ($ext === 'xlsx') {
            $h = fopen($ruta, 'rb');
            $magic = $h !== false ? (string) fread($h, 4) : '';
            if ($h !== false) {
                fclose($h);
            }
            if ($magic !== "PK\x03\x04") {
                throw new ValidationException(['El archivo no es un libro de Excel válido.']);
            }
            $xlsx = SimpleXLSX::parse($ruta);
            $hojas = array_values(array_map('strval', $xlsx->sheetNames()));
            $hoja = max(0, min($hoja, count($hojas) - 1));
            $filas = $xlsx->readRows($hoja);
        } elseif ($ext === 'xls') {
            throw new ValidationException(['El formato .xls no está soportado: en Excel usa "Guardar como" › "Libro de Excel (.xlsx)".']);
        } else {
            throw new ValidationException(['Sube un archivo .xlsx o .csv.']);
        }

        $columnas = null;
        $datos = [];
        $total = 0;
        foreach ($filas as $fila) {
            $celdas = array_map(static fn (mixed $c): string => trim((string) $c), array_slice((array) $fila, 0, self::MAX_COLUMNAS));
            if (implode('', $celdas) === '') {
                continue;
            }
            if ($columnas === null) {
                $columnas = array_map(static fn (string $c, int $i): string => $c !== '' ? mb_substr($c, 0, 80) : 'Columna ' . ($i + 1), $celdas, array_keys($celdas));
                continue;
            }
            $total++;
            if (count($datos) < self::MAX_FILAS) {
                $datos[] = array_map(static fn (string $c): string => mb_substr($c, 0, 200), array_pad($celdas, count($columnas), ''));
            }
        }
        if ($columnas === null) {
            throw new ValidationException(['El archivo está vacío.']);
        }
        // Columnas de fecha: Excel guarda las fechas como número de serie (p. ej. 46309) → dd-mm-aaaa.
        foreach ($columnas as $i => $c) {
            $n = self::compactar($c);
            if (!str_contains($n, 'fecha') && !str_contains($n, 'date')) {
                continue;
            }
            foreach ($datos as $k => $fila) {
                $datos[$k][$i] = self::fechaExcel($fila[$i]);
            }
        }
        return [
            'hojas' => $hojas, 'hoja' => $hoja, 'columnas' => $columnas, 'filas' => $datos,
            'total' => $total, 'truncado' => $total > self::MAX_FILAS,
            'sugeridas' => [
                'serie'    => self::buscar($columnas, ['serie', 'noserie', 'numerodeserie', 'numserie', 'series', 'sn', 'serial']),
                'ficha'    => self::buscar($columnas, ['ficha', 'nficha', 'noficha', 'numerodeficha', 'fichausuario', 'usuario']),
                'servicio' => self::buscar($columnas, ['servicio', 'servicios', 'lote', 'tipodeservicio', 'campana', 'proyecto']),
            ],
        ];
    }

    /** @param list<string> $columnas */
    private static function buscar(array $columnas, array $nombres): ?int
    {
        foreach ($columnas as $i => $c) {
            if (in_array(self::compactar($c), $nombres, true)) {
                return $i;
            }
        }
        foreach ($columnas as $i => $c) {
            foreach ($nombres as $n) {
                if (strlen($n) >= 5 && str_contains(self::compactar($c), $n)) {
                    return $i;
                }
            }
        }
        return null;
    }

    /** Serial de Excel (días desde 1899-12-30) → dd-mm-aaaa [hh:mm]; cualquier otro valor se deja igual. */
    public static function fechaExcel(string $v): string
    {
        if (preg_match('/^\d{4,5}(\.\d+)?$/', $v) !== 1 || (float) $v < 20000 || (float) $v > 80000) {
            return $v;
        }
        $f = SimpleXLSX::excelSerialToDateTime((float) $v);
        $ts = strtotime($f);
        if ($ts === false) {
            return $v;
        }
        return date(str_contains($v, '.') && date('H:i', $ts) !== '00:00' ? 'd-m-Y H:i' : 'd-m-Y', $ts);
    }

    /** Minúsculas, sin acentos ni signos: "Número de Serie" → "numerodeserie". */
    public static function compactar(string $s): string
    {
        $s = mb_strtolower($s);
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return (string) preg_replace('/[^a-z0-9]/', '', $s);
    }
}
