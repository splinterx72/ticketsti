<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Folio;
use App\Core\ValidationException;
use PDO;
use Throwable;

/**
 * Equipos x Contrato: equipos rentados o vendidos por contrato (pueden no
 * estar en el GECA). Mientras el contrato está vigente los equipos están "en
 * uso"; si vence sin renovarse quedan "por ubicar" y siguen: ubicado → carta
 * de baja → pase de salida → retirado. Si la empresa vuelve a rentar se
 * renueva el contrato y los equipos pasan al nuevo.
 */
final class ContratoService
{
    /** Etapas (por_ubicar es la etapa efectiva de un equipo "en_uso" de un contrato vencido). */
    public const ETAPAS = [
        'en_uso'      => ['En uso', 'primary', 'bi-pc-display'],
        'por_ubicar'  => ['Por ubicar', 'warning', 'bi-search'],
        'ubicado'     => ['Ubicado', 'info', 'bi-geo-alt'],
        'carta_baja'  => ['Con carta de baja', 'secondary', 'bi-file-earmark-text'],
        'pase_salida' => ['Con pase de salida', 'dark', 'bi-box-arrow-right'],
        'retirado'    => ['Retirado', 'success', 'bi-check-circle'],
    ];

    public const ESTADOS_CONTRATO = [
        'vigente'    => ['Vigente', 'success'],
        'por_vencer' => ['Por vencer', 'warning'],
        'vencido'    => ['Vencido', 'danger'],
        'renovado'   => ['Renovado', 'secondary'],
    ];

    /** Días antes del fin en que el contrato se marca "por vencer". */
    public const AVISO_DIAS = 30;

    public const TEXTO_CARTA = "Por medio de la presente se hace constar la baja de los equipos que se enlistan, amparados por el contrato {contrato} con {empresa}, cuya vigencia terminó el {fin}. Los equipos quedan a disposición de la empresa para su retiro.";
    public const TEXTO_PASE = "Se autoriza la salida de las instalaciones de los equipos que se enlistan, propiedad de {empresa} y amparados por el contrato {contrato}, para su devolución a la empresa.";

    private static ?bool $tablas = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function disponible(): bool
    {
        if (self::$tablas === null) {
            self::$tablas = (int) $this->pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME IN ('contratos', 'contrato_equipos', 'contrato_documentos')"
            )->fetchColumn() === 3;
        }
        return self::$tablas;
    }

    /** @param array<string, mixed> $c fila de contratos */
    public static function estado(array $c): string
    {
        if (!empty($c['renovado_por_id'])) {
            return 'renovado';
        }
        $hoy = date('Y-m-d');
        if ((string) $c['fin'] < $hoy) {
            return 'vencido';
        }
        return (string) $c['fin'] <= date('Y-m-d', strtotime('+' . self::AVISO_DIAS . ' days')) ? 'por_vencer' : 'vigente';
    }

    /** Etapa efectiva: un equipo "en uso" de un contrato vencido queda "por ubicar". */
    public static function etapa(string $etapa, string $estadoContrato): string
    {
        return $etapa === 'en_uso' && $estadoContrato === 'vencido' ? 'por_ubicar' : $etapa;
    }

    // ------------------------------------------------------------------
    //  Contratos
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> contratos con conteo por etapa */
    public function contratos(string $q = '', bool $conRenovados = false): array
    {
        $where = $conRenovados ? '1 = 1' : 'c.renovado_por_id IS NULL';
        $params = [];
        if ($q !== '') {
            $where .= ' AND (c.numero LIKE ? OR c.empresa LIKE ? OR EXISTS (SELECT 1 FROM contrato_equipos x WHERE x.contrato_id = c.id AND (x.serie = ? OR x.ficha = ?)))';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($params, $like, $like, strtoupper($q), strtoupper($q));
        }
        $st = $this->pdo->prepare(
            "SELECT c.*,
                    COUNT(ce.id) AS equipos,
                    COALESCE(SUM(ce.etapa = 'en_uso'), 0) AS en_uso,
                    COALESCE(SUM(ce.etapa = 'ubicado'), 0) AS ubicado,
                    COALESCE(SUM(ce.etapa = 'carta_baja'), 0) AS carta_baja,
                    COALESCE(SUM(ce.etapa = 'pase_salida'), 0) AS pase_salida,
                    COALESCE(SUM(ce.etapa = 'retirado'), 0) AS retirado
               FROM contratos c LEFT JOIN contrato_equipos ce ON ce.contrato_id = c.id
              WHERE {$where}
              GROUP BY c.id ORDER BY c.fin ASC, c.numero"
        );
        $st->execute($params);
        return array_map(static fn (array $c): array => $c + ['estado' => self::estado($c)], $st->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function contrato(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT c.*, r.numero AS renovado_por_numero FROM contratos c LEFT JOIN contratos r ON r.id = c.renovado_por_id WHERE c.id = ?');
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c) {
            return null;
        }
        $c['estado'] = self::estado($c);
        $ant = $this->pdo->prepare('SELECT id, numero FROM contratos WHERE renovado_por_id = ?');
        $ant->execute([$id]);
        $c['anteriores'] = $ant->fetchAll();
        return $c;
    }

    /**
     * @param array<string, mixed> $in numero, empresa, descripcion, inicio, fin
     * @param array<string, mixed> $actor
     */
    public function guardar(?int $id, array $in, array $actor): int
    {
        [$numero, $empresa, $desc, $inicio, $fin] = $this->validarContrato($in, $id);
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO contratos (numero, empresa, descripcion, inicio, fin, creado_por) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$numero, $empresa, $desc, $inicio, $fin, (int) $actor['id']]);
            return (int) $this->pdo->lastInsertId();
        }
        $this->pdo->prepare('UPDATE contratos SET numero = ?, empresa = ?, descripcion = ?, inicio = ?, fin = ? WHERE id = ?')
            ->execute([$numero, $empresa, $desc, $inicio, $fin, $id]);
        return $id;
    }

    /**
     * La empresa vuelve a rentar: nuevo contrato con los equipos que no se han
     * retirado (regresan a "en uso"). El anterior queda como "renovado".
     *
     * @param array<string, mixed> $in numero, inicio, fin (empresa y descripción se heredan si vienen vacías)
     * @param array<string, mixed> $actor
     */
    public function renovar(int $id, array $in, array $actor): int
    {
        $c = $this->contrato($id);
        if ($c === null) {
            throw new ValidationException(['El contrato no existe.']);
        }
        if ($c['estado'] === 'renovado') {
            throw new ValidationException(['Este contrato ya se renovó con el ' . $c['renovado_por_numero'] . '.']);
        }
        $in['empresa'] = trim((string) ($in['empresa'] ?? '')) !== '' ? $in['empresa'] : $c['empresa'];
        $in['descripcion'] = trim((string) ($in['descripcion'] ?? '')) !== '' ? $in['descripcion'] : $c['descripcion'];
        $this->pdo->beginTransaction();
        try {
            $nuevo = $this->guardar(null, $in, $actor);
            $this->pdo->prepare(
                "UPDATE contrato_equipos SET contrato_id = ?, etapa = 'en_uso', carta_id = NULL, pase_id = NULL, actualizado_por = ?
                  WHERE contrato_id = ? AND etapa <> 'retirado'"
            )->execute([$nuevo, (int) $actor['id'], $id]);
            $this->pdo->prepare('UPDATE contratos SET renovado_por_id = ? WHERE id = ?')->execute([$nuevo, $id]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $nuevo;
    }

    // ------------------------------------------------------------------
    //  Equipos
    // ------------------------------------------------------------------

    /**
     * Agrega equipos por líneas: "serie" o "serie<TAB>ficha<TAB>tipo<TAB>marca<TAB>modelo<TAB>ubicación"
     * (lo que arma el importador de Excel). Si la serie existe en el
     * inventario se completan tipo, marca, modelo y resguardante.
     *
     * @param array<string, mixed> $actor
     * @return array{agregados: int, repetidos: int}
     */
    public function agregarEquipos(int $contratoId, string $texto, array $actor): array
    {
        $c = $this->contrato($contratoId);
        if ($c === null || $c['estado'] === 'renovado') {
            throw new ValidationException(['Agrega los equipos al contrato vigente (el renovado).']);
        }
        $lineas = preg_split('/\r\n|\r|\n/', $texto) ?: [];
        $filas = [];
        foreach ($lineas as $l) {
            if (trim($l) === '') {
                continue;
            }
            $partes = str_contains($l, "\t") ? explode("\t", $l) : [trim($l)];
            $serie = strtoupper(trim((string) ($partes[0] ?? '')));
            if ($serie === '' || isset($filas[$serie])) {
                continue;
            }
            if (mb_strlen($serie) > 60) {
                throw new ValidationException(["La serie {$serie} es demasiado larga."]);
            }
            $filas[$serie] = array_map(static fn (string $p): string => trim($p), array_pad($partes, 6, ''));
        }
        if ($filas === []) {
            throw new ValidationException(['Escribe al menos una serie.']);
        }
        if (count($filas) > 2000) {
            throw new ValidationException(['Agrega hasta 2000 equipos por vez.']);
        }
        $existe = $this->pdo->prepare('SELECT 1 FROM contrato_equipos WHERE contrato_id = ? AND serie = ?');
        $eq = $this->pdo->prepare('SELECT e.id, e.tipo_componente, e.marca, e.modelo, e.usuario_id, u.ficha FROM equipos e LEFT JOIN usuarios u ON u.id = e.usuario_id WHERE e.serie = ?');
        $usr = $this->pdo->prepare('SELECT id FROM usuarios WHERE ficha = ?');
        $ins = $this->pdo->prepare(
            'INSERT INTO contrato_equipos (contrato_id, serie, equipo_id, tipo, marca, modelo, ficha, usuario_id, ubicacion, actualizado_por)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $agregados = 0;
        $repetidos = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($filas as $serie => [, $ficha, $tipo, $marca, $modelo, $ubicacion]) {
                $existe->execute([$contratoId, $serie]);
                if ($existe->fetchColumn()) {
                    $repetidos++;
                    continue;
                }
                $eq->execute([$serie]);
                $inv = $eq->fetch() ?: null;
                $ficha = strtoupper($ficha);
                $usuarioId = null;
                if ($ficha !== '') {
                    $usr->execute([$ficha]);
                    $usuarioId = ($v = $usr->fetchColumn()) !== false ? (int) $v : null;
                } elseif ($inv && $inv['usuario_id'] !== null) {
                    $ficha = (string) $inv['ficha'];
                    $usuarioId = (int) $inv['usuario_id'];
                }
                $corto = static fn (string $v, int $n): ?string => $v !== '' ? mb_substr($v, 0, $n) : null;
                $ins->execute([
                    $contratoId, $serie, $inv['id'] ?? null,
                    $corto($tipo !== '' ? mb_strtoupper($tipo) : (string) ($inv['tipo_componente'] ?? ''), 30),
                    $corto($marca !== '' ? $marca : (string) ($inv['marca'] ?? ''), 60),
                    $corto($modelo !== '' ? $modelo : (string) ($inv['modelo'] ?? ''), 80),
                    $corto($ficha, 20), $usuarioId, $corto($ubicacion, 255), (int) $actor['id'],
                ]);
                $agregados++;
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['agregados' => $agregados, 'repetidos' => $repetidos];
    }

    /**
     * @param array{etapa?: string, instalacion?: int, q?: string} $f
     * @return list<array<string, mixed>>
     */
    public function equipos(int $contratoId, array $f = []): array
    {
        $c = $this->contrato($contratoId);
        if ($c === null) {
            return [];
        }
        $where = ['ce.contrato_id = ?'];
        $params = [$contratoId];
        $etapa = (string) ($f['etapa'] ?? '');
        if ($etapa === 'por_ubicar') {
            $where[] = "ce.etapa = 'en_uso'";
        } elseif ($etapa !== '' && array_key_exists($etapa, self::ETAPAS)) {
            $where[] = 'ce.etapa = ?';
            $params[] = $etapa;
        }
        if ((int) ($f['instalacion'] ?? 0) > 0) {
            $where[] = 'ce.instalacion_id = ?';
            $params[] = (int) $f['instalacion'];
        }
        if (trim((string) ($f['q'] ?? '')) !== '') {
            $like = '%' . addcslashes(trim((string) $f['q']), '%_\\') . '%';
            $where[] = '(ce.serie LIKE ? OR ce.ficha LIKE ? OR u.nombre LIKE ? OR ce.ubicacion LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $st = $this->pdo->prepare(
            'SELECT ce.*, u.nombre AS usuario_nombre, i.nombre AS instalacion, cb.folio AS carta_folio, ps.folio AS pase_folio
               FROM contrato_equipos ce
               LEFT JOIN usuarios u ON u.id = ce.usuario_id
               LEFT JOIN instalaciones i ON i.id = ce.instalacion_id
               LEFT JOIN contrato_documentos cb ON cb.id = ce.carta_id
               LEFT JOIN contrato_documentos ps ON ps.id = ce.pase_id
              WHERE ' . implode(' AND ', $where) . "
              ORDER BY FIELD(ce.etapa, 'en_uso', 'ubicado', 'carta_baja', 'pase_salida', 'retirado'), ce.serie"
        );
        $st->execute($params);
        return array_map(static fn (array $r): array => $r + ['etapa_efectiva' => self::etapa((string) $r['etapa'], $c['estado'])], $st->fetchAll());
    }

    /**
     * Acción sobre varios equipos del contrato.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $in instalacion_id, ubicacion (ubicar)
     * @param array<string, mixed> $actor
     * @return int|null id del documento generado (carta o pase)
     */
    public function accion(int $contratoId, string $accion, array $ids, array $in, array $actor): ?int
    {
        $c = $this->contrato($contratoId);
        if ($c === null) {
            throw new ValidationException(['El contrato no existe.']);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            throw new ValidationException(['Marca al menos un equipo.']);
        }
        $in_ = implode(',', $ids);
        $st = $this->pdo->prepare("SELECT ce.*, u.nombre AS usuario_nombre, i.nombre AS instalacion, i.ciudad
                                     FROM contrato_equipos ce LEFT JOIN usuarios u ON u.id = ce.usuario_id LEFT JOIN instalaciones i ON i.id = ce.instalacion_id
                                    WHERE ce.contrato_id = ? AND ce.id IN ({$in_}) ORDER BY ce.serie");
        $st->execute([$contratoId]);
        $equipos = $st->fetchAll();
        if (count($equipos) !== count($ids)) {
            throw new ValidationException(['Algunos equipos no pertenecen a este contrato; recarga la página.']);
        }
        $uid = (int) $actor['id'];
        $series = static fn (array $lista): string => implode(', ', array_slice(array_column($lista, 'serie'), 0, 10)) . (count($lista) > 10 ? '…' : '');

        switch ($accion) {
            case 'ubicar':
                $inst = (int) ($in['instalacion_id'] ?? 0);
                $ubic = trim(mb_substr((string) ($in['ubicacion'] ?? ''), 0, 255));
                if ($inst <= 0 && $ubic === '') {
                    throw new ValidationException(['Indica la instalación o dónde está el equipo.']);
                }
                $mal = array_filter($equipos, static fn (array $e): bool => !in_array($e['etapa'], ['en_uso', 'ubicado'], true));
                if ($mal !== []) {
                    throw new ValidationException(['Ya tienen carta de baja o pase: ' . $series($mal) . '.']);
                }
                $this->pdo->prepare(
                    "UPDATE contrato_equipos SET instalacion_id = ?, ubicacion = COALESCE(NULLIF(?, ''), ubicacion),
                            etapa = IF(?, 'ubicado', etapa), actualizado_por = ? WHERE contrato_id = ? AND id IN ({$in_})"
                )->execute([$inst > 0 ? $inst : null, $ubic, $c['estado'] === 'vencido' ? 1 : 0, $uid, $contratoId]);
                return null;

            case 'carta':
            case 'pase':
                $tipo = $accion === 'carta' ? 'carta_baja' : 'pase_salida';
                if ($c['estado'] !== 'vencido') {
                    throw new ValidationException(['La carta de baja y el pase de salida son para contratos vencidos.']);
                }
                $mal = array_filter($equipos, static fn (array $e): bool => $accion === 'carta'
                    ? !in_array($e['etapa'], ['en_uso', 'ubicado'], true)
                    : $e['etapa'] !== 'carta_baja');
                if ($mal !== []) {
                    throw new ValidationException([$accion === 'carta'
                        ? 'Estos equipos ya tienen carta de baja o están retirados: ' . $series($mal) . '.'
                        : 'El pase de salida es para equipos con carta de baja: ' . $series($mal) . '.']);
                }
                $docId = $this->documento($c, $tipo, $equipos, $actor);
                $col = $accion === 'carta' ? 'carta_id' : 'pase_id';
                $this->pdo->prepare("UPDATE contrato_equipos SET etapa = ?, {$col} = ?, actualizado_por = ? WHERE contrato_id = ? AND id IN ({$in_})")
                    ->execute([$tipo, $docId, $uid, $contratoId]);
                return $docId;

            case 'retirar':
                $mal = array_filter($equipos, static fn (array $e): bool => $e['etapa'] !== 'pase_salida');
                if ($mal !== []) {
                    throw new ValidationException(['Solo se retiran equipos con pase de salida: ' . $series($mal) . '.']);
                }
                $this->pdo->prepare("UPDATE contrato_equipos SET etapa = 'retirado', retirado_en = NOW(), actualizado_por = ? WHERE contrato_id = ? AND id IN ({$in_})")
                    ->execute([$uid, $contratoId]);
                return null;

            case 'quitar':
                $mal = array_filter($equipos, static fn (array $e): bool => $e['carta_id'] !== null || $e['pase_id'] !== null);
                if ($mal !== []) {
                    throw new ValidationException(['No se quitan equipos con documentos: ' . $series($mal) . '.']);
                }
                $this->pdo->prepare("DELETE FROM contrato_equipos WHERE contrato_id = ? AND id IN ({$in_})")->execute([$contratoId]);
                return null;
        }
        throw new ValidationException(['Acción inválida.']);
    }

    // ------------------------------------------------------------------
    //  Documentos
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $c
     * @param list<array<string, mixed>> $equipos
     * @param array<string, mixed> $actor
     */
    private function documento(array $c, string $tipo, array $equipos, array $actor): int
    {
        $lugar = '';
        foreach ($equipos as $e) {
            if (!empty($e['ciudad'])) {
                $lugar = (string) $e['ciudad'];
                break;
            }
        }
        $datos = [
            'contrato' => (string) $c['numero'], 'empresa' => (string) $c['empresa'], 'fin' => (string) $c['fin'],
            'fecha' => date('Y-m-d'), 'lugar' => $lugar, 'elaboro' => (string) ($actor['nombre'] ?? ''),
            'texto' => $this->texto($tipo),
            'equipos' => array_map(static fn (array $e): array => [
                'serie' => (string) $e['serie'], 'tipo' => (string) ($e['tipo'] ?? ''), 'marca' => (string) ($e['marca'] ?? ''),
                'modelo' => (string) ($e['modelo'] ?? ''), 'ficha' => (string) ($e['ficha'] ?? ''), 'usuario' => (string) ($e['usuario_nombre'] ?? ''),
                'ubicacion' => trim(($e['instalacion'] ?? '') . (($e['instalacion'] ?? '') !== '' && ($e['ubicacion'] ?? '') !== '' ? ' · ' : '') . ($e['ubicacion'] ?? '')),
            ], $equipos),
        ];
        $propia = !$this->pdo->inTransaction();
        if ($propia) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare('INSERT INTO contrato_documentos (folio, contrato_id, tipo, datos, creado_por) VALUES (?, ?, ?, ?, ?)')
                ->execute(['TMP-' . bin2hex(random_bytes(8)), (int) $c['id'], $tipo, json_encode($datos, JSON_UNESCAPED_UNICODE), (int) $actor['id']]);
            $id = (int) $this->pdo->lastInsertId();
            Folio::asignar($this->pdo, 'contrato_documentos', $tipo === 'carta_baja' ? 'CB' : 'PS', $id);
            if ($propia) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($propia) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $id;
    }

    /** @return array<string, mixed>|null documento con sus datos decodificados */
    public function documentoPorId(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT d.*, u.nombre AS creado_por_nombre FROM contrato_documentos d LEFT JOIN usuarios u ON u.id = d.creado_por WHERE d.id = ?');
        $st->execute([$id]);
        $d = $st->fetch();
        if (!$d) {
            return null;
        }
        $d['datos'] = json_decode((string) $d['datos'], true) ?: [];
        return $d;
    }

    /** @return list<array<string, mixed>> */
    public function documentosDe(int $contratoId): array
    {
        $st = $this->pdo->prepare(
            "SELECT d.id, d.folio, d.tipo, d.creado_en, u.nombre AS creado_por_nombre,
                    JSON_LENGTH(JSON_EXTRACT(d.datos, '$.equipos')) AS equipos
               FROM contrato_documentos d LEFT JOIN usuarios u ON u.id = d.creado_por
              WHERE d.contrato_id = ? ORDER BY d.id DESC"
        );
        $st->execute([$contratoId]);
        return $st->fetchAll();
    }

    /** Texto de la carta de baja o del pase de salida (editable; si no, el de omisión). */
    public function texto(string $tipo): string
    {
        $st = $this->pdo->prepare('SELECT valor FROM ajustes WHERE clave = ?');
        $st->execute(['contratos_texto_' . $tipo]);
        $v = $st->fetchColumn();
        return is_string($v) && trim($v) !== '' ? $v : ($tipo === 'carta_baja' ? self::TEXTO_CARTA : self::TEXTO_PASE);
    }

    /** @param array<string, mixed> $actor */
    public function guardarTexto(string $tipo, string $texto, array $actor): void
    {
        if (!in_array($tipo, ['carta_baja', 'pase_salida'], true)) {
            throw new ValidationException(['Documento inválido.']);
        }
        $texto = trim(str_replace(["\r\n", "\r"], "\n", $texto));
        if (mb_strlen($texto) > 4000) {
            throw new ValidationException(['El texto admite hasta 4000 caracteres.']);
        }
        $this->pdo->prepare(
            'INSERT INTO ajustes (clave, valor, actualizado_por) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE valor = VALUES(valor), actualizado_por = VALUES(actualizado_por)'
        )->execute(['contratos_texto_' . $tipo, $texto !== '' ? $texto : null, (int) $actor['id']]);
    }

    /** Texto con sus variables: {contrato} {empresa} {fin} {fecha} {lugar} {cantidad}. */
    public static function rellenar(string $texto, array $datos): string
    {
        return strtr($texto, [
            '{contrato}' => (string) ($datos['contrato'] ?? ''), '{empresa}' => (string) ($datos['empresa'] ?? ''),
            '{fin}' => fecha_mx((string) ($datos['fin'] ?? ''), false), '{fecha}' => fecha_mx((string) ($datos['fecha'] ?? ''), false),
            '{lugar}' => (string) ($datos['lugar'] ?? ''), '{cantidad}' => (string) count((array) ($datos['equipos'] ?? [])),
        ]);
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $in
     * @return array{0: string, 1: string, 2: ?string, 3: ?string, 4: string}
     */
    private function validarContrato(array $in, ?int $id): array
    {
        $numero = strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) ($in['numero'] ?? ''))));
        $empresa = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['empresa'] ?? '')));
        $desc = trim(mb_substr((string) ($in['descripcion'] ?? ''), 0, 500));
        $inicio = self::fecha((string) ($in['inicio'] ?? ''));
        $fin = self::fecha((string) ($in['fin'] ?? ''));
        $errors = [];
        if ($numero === '' || mb_strlen($numero) > 60) {
            $errors[] = 'Escribe el número de contrato (máximo 60 caracteres).';
        } else {
            $dup = $this->pdo->prepare('SELECT 1 FROM contratos WHERE numero = ? AND id <> ?');
            $dup->execute([$numero, $id ?? 0]);
            if ($dup->fetchColumn()) {
                $errors[] = "Ya existe el contrato {$numero}.";
            }
        }
        if (mb_strlen($empresa) < 2 || mb_strlen($empresa) > 150) {
            $errors[] = 'Escribe la empresa (2 a 150 caracteres).';
        }
        if ($fin === null) {
            $errors[] = 'Indica la fecha de fin del contrato.';
        }
        if (trim((string) ($in['inicio'] ?? '')) !== '' && $inicio === null) {
            $errors[] = 'La fecha de inicio no es válida.';
        }
        if ($inicio !== null && $fin !== null && $inicio > $fin) {
            $errors[] = 'El inicio no puede ser posterior al fin.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return [$numero, $empresa, $desc !== '' ? $desc : null, $inicio, (string) $fin];
    }

    /** Acepta aaaa-mm-dd (selector de fecha) o dd-mm-aaaa / dd/mm/aaaa. */
    private static function fecha(string $v): ?string
    {
        $v = trim($v);
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y'] as $f) {
            $d = \DateTimeImmutable::createFromFormat('!' . $f, $v);
            if ($d !== false && $d->format($f) === $v) {
                return $d->format('Y-m-d');
            }
        }
        return null;
    }
}
