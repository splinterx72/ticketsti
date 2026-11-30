<?php

declare(strict_types=1);

use App\Core\ValidationException;
use App\Services\ContratoService;

function contrato_nuevo(array $extra = []): array
{
    $svc = new ContratoService(test_pdo());
    $ti = usuario('AG' . bin2hex(random_bytes(2)), 'agente_ti');
    $id = $svc->guardar(null, $extra + ['numero' => 'c-100', 'empresa' => 'Rentas del Golfo', 'inicio' => '', 'fin' => date('Y-m-d', strtotime('-10 days'))], $ti);
    return [$svc, $id, $ti];
}

function test_contrato_valida_y_calcula_estado(): void
{
    [$svc, $id, $ti] = contrato_nuevo();
    assert_eq($svc->contrato($id)['numero'], 'C-100', 'número en mayúsculas');
    assert_eq($svc->contrato($id)['estado'], 'vencido', 'fin pasado = vencido');
    assert_throws(ValidationException::class, fn () => $svc->guardar(null, ['numero' => 'C-100', 'empresa' => 'X', 'fin' => '2027-01-01'], $ti), 'número repetido');
    assert_throws(ValidationException::class, fn () => $svc->guardar(null, ['numero' => 'C-2', 'empresa' => 'Empresa', 'fin' => 'mañana'], $ti), 'fecha inválida');
    $v = $svc->guardar(null, ['numero' => 'C-2', 'empresa' => 'Empresa', 'fin' => date('d-m-Y', strtotime('+10 days'))], $ti);
    assert_eq($svc->contrato($v)['estado'], 'por_vencer', 'acepta dd-mm-aaaa y avisa "por vencer" a 30 días');
}

function test_equipos_por_lineas_completan_datos_del_inventario(): void
{
    [$svc, $id, $ti] = contrato_nuevo();
    $u = usuario('22222');
    equipo_geca($u, 'INV-1');
    $r = $svc->agregarEquipos($id, "inv-1\nTER-1\tCPU\tlaptop\tHP\tProBook\tNave 1\nTER-1\nTER-2\t22222", $ti);
    assert_eq($r, ['agregados' => 3, 'repetidos' => 0], 'sin repetir la misma serie');
    assert_eq($svc->agregarEquipos($id, 'TER-2', $ti), ['agregados' => 0, 'repetidos' => 1], 'ya estaba');
    $eqs = array_column($svc->equipos($id), null, 'serie');
    assert_eq([$eqs['INV-1']['ficha'], $eqs['INV-1']['marca']], ['22222', 'Dell'], 'del inventario toma usuario y marca');
    assert_eq([$eqs['TER-1']['tipo'], $eqs['TER-1']['ubicacion'], $eqs['TER-1']['usuario_id']], ['LAPTOP', 'Nave 1', null], 'de terceros con sus columnas');
    assert_eq($eqs['TER-1']['etapa_efectiva'], 'por_ubicar', 'contrato vencido: por ubicar');
}

function test_ubicar_carta_pase_y_retiro_en_orden(): void
{
    [$svc, $id, $ti] = contrato_nuevo();
    $inst = instalacion('Km 4.5');
    test_pdo()->prepare('UPDATE instalaciones SET ciudad = ? WHERE id = ?')->execute(['Villahermosa, Tabasco', $inst]);
    $svc->agregarEquipos($id, "A-1\nA-2", $ti);
    $ids = array_map(static fn (array $e): int => (int) $e['id'], $svc->equipos($id));

    assert_throws(ValidationException::class, fn () => $svc->accion($id, 'pase', $ids, [], $ti), 'pase antes de la carta no');
    assert_throws(ValidationException::class, fn () => $svc->accion($id, 'ubicar', $ids, [], $ti), 'ubicar pide dónde');
    $svc->accion($id, 'ubicar', $ids, ['instalacion_id' => (string) $inst, 'ubicacion' => 'Almacén'], $ti);
    assert_eq(array_column($svc->equipos($id), 'etapa'), ['ubicado', 'ubicado'], 'ubicados');

    $carta = $svc->accion($id, 'carta', $ids, [], $ti);
    $doc = $svc->documentoPorId((int) $carta);
    assert_true(preg_match('/^CB-\d{4}-\d{6}$/', (string) $doc['folio']) === 1, 'folio CB-AAAA-NNNNNN');
    assert_eq([count($doc['datos']['equipos']), $doc['datos']['lugar']], [2, 'Villahermosa, Tabasco'], 'datos congelados con lugar');
    assert_true(str_contains(ContratoService::rellenar((string) $doc['datos']['texto'], $doc['datos']), 'C-100'), 'texto con el contrato');
    assert_throws(ValidationException::class, fn () => $svc->accion($id, 'carta', $ids, [], $ti), 'sin carta repetida');
    assert_throws(ValidationException::class, fn () => $svc->accion($id, 'retirar', $ids, [], $ti), 'retirar requiere pase');

    $pase = $svc->accion($id, 'pase', [$ids[0]], [], $ti);
    assert_true(str_starts_with((string) $svc->documentoPorId((int) $pase)['folio'], 'PS-'), 'folio PS');
    $svc->accion($id, 'retirar', [$ids[0]], [], $ti);
    assert_eq(array_column($svc->equipos($id), 'etapa'), ['carta_baja', 'retirado'], 'uno retirado, otro con carta');
    assert_throws(ValidationException::class, fn () => $svc->accion($id, 'quitar', $ids, [], $ti), 'no se quitan con documentos');
    assert_eq(count($svc->documentosDe($id)), 2, 'documentos del contrato');
}

function test_renovar_pasa_los_equipos_no_retirados(): void
{
    [$svc, $id, $ti] = contrato_nuevo();
    $svc->agregarEquipos($id, "R-1\nR-2", $ti);
    $ids = array_map(static fn (array $e): int => (int) $e['id'], $svc->equipos($id));
    $svc->accion($id, 'ubicar', [$ids[0]], ['ubicacion' => 'Taller'], $ti);
    $svc->accion($id, 'carta', [$ids[0]], [], $ti);
    $svc->accion($id, 'pase', [$ids[0]], [], $ti);
    $svc->accion($id, 'retirar', [$ids[0]], [], $ti);

    $nuevo = $svc->renovar($id, ['numero' => 'C-100-R', 'inicio' => date('Y-m-d'), 'fin' => date('Y-m-d', strtotime('+1 year'))], $ti);
    assert_eq($svc->contrato($id)['estado'], 'renovado', 'el anterior queda renovado');
    assert_eq($svc->contrato($nuevo)['empresa'], 'Rentas del Golfo', 'hereda la empresa');
    assert_eq(array_column($svc->equipos($nuevo), 'serie'), ['R-2'], 'pasa el que no se retiró');
    assert_eq(array_column($svc->equipos($nuevo), 'etapa_efectiva'), ['en_uso'], 'y vuelve a estar en uso');
    assert_eq(array_column($svc->equipos($id), 'serie'), ['R-1'], 'el retirado se queda en el contrato anterior');
    assert_throws(ValidationException::class, fn () => $svc->renovar($id, ['numero' => 'X', 'fin' => '2030-01-01'], $ti), 'no se renueva dos veces');
    assert_throws(ValidationException::class, fn () => $svc->agregarEquipos($id, 'Z-1', $ti), 'equipos nuevos van al vigente');
}
