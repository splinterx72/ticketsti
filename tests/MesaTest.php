<?php

declare(strict_types=1);

use App\Core\ValidationException;
use App\Services\MesaService;
use App\Services\TicketService;

function mesa_form(array $trab, int $inst, array $extra = []): array
{
    return $extra + ticket_form([
        'mesa' => '1', 'para_usuario_id' => (string) $trab['id'], 'mesa_instalacion_id' => (string) $inst,
        'canal' => 'telefono', 'asignar' => 'fila',
    ]);
}

function test_mesa_clave_de_la_instalacion(): void
{
    assert_eq(MesaService::claveDe('Zona Industrial KM 4.5', null), 'KM45', 'siglas + números');
    assert_eq(MesaService::claveDe('Torre Ejecutiva', null), 'TORR', 'sin siglas: 4 letras');
    assert_eq(MesaService::claveDe('Lo que sea', 'cpa-1'), 'CPA1', 'la capturada manda');
}

function test_mesa_turno_diario_y_fila_con_criticos_primero(): void
{
    $pdo = test_pdo();
    $inst = instalacion('Zona Industrial KM 4.5');
    $ag = usuario('AG1', 'agente_ti');
    asignar_agente($ag['id'], $inst);
    $trab = usuario('33333');
    $svc = new TicketService($pdo);
    $r1 = $svc->create($ag, mesa_form($trab, $inst));
    $r2 = $svc->create($ag, mesa_form($trab, $inst, ['prioridad' => 'alta']));
    $r3 = $svc->create($ag, mesa_form($trab, $inst, ['prioridad' => 'critica']));
    $meses = MesaService::MESES[(int) date('n') - 1];
    assert_eq(scalar('SELECT turno FROM tickets WHERE id = ?', [$r1['id']]), "KM45-{$meses}-" . date('d') . '-001', 'formato KM45-MES-DÍA-001');
    assert_eq(scalar('SELECT turno FROM tickets WHERE id = ?', [$r3['id']]), "KM45-{$meses}-" . date('d') . '-003', 'consecutivo');
    assert_eq(scalar('SELECT canal FROM tickets WHERE id = ?', [$r1['id']]), 'telefono', 'canal');
    assert_eq((int) scalar('SELECT instalacion_id FROM tickets WHERE id = ?', [$r1['id']]), $inst, 'queda en la instalación de la mesa');
    assert_eq(scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r1['id']]), null, 'en la fila, sin agente');

    $mesa = new MesaService($pdo);
    $ids = array_map(static fn (array $t): int => (int) $t['id'], $mesa->fila($inst)['espera']);
    assert_eq($ids, [$r3['id'], $r1['id'], $r2['id']], 'crítico primero y luego por turno');

    // Turno de ayer va antes que los de hoy.
    $pdo->prepare('UPDATE tickets SET turno_fecha = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id = ?')->execute([$r2['id']]);
    $ids = array_map(static fn (array $t): int => (int) $t['id'], $mesa->fila($inst)['espera']);
    assert_eq($ids, [$r3['id'], $r2['id'], $r1['id']], 'los de días anteriores antes que los de hoy');
}

function test_mesa_tomar_fuera_de_turno_queda_registrado(): void
{
    $pdo = test_pdo();
    $inst = instalacion('Planta Norte');
    $ag = usuario('AG2', 'agente_ti');
    asignar_agente($ag['id'], $inst);
    $trab = usuario('44444');
    $svc = new TicketService($pdo);
    $r1 = $svc->create($ag, mesa_form($trab, $inst));
    $r2 = $svc->create($ag, mesa_form($trab, $inst));
    $mesa = new MesaService($pdo);

    $res = $mesa->tomar($r2['id'], $ag);
    assert_true($res['fuera_de_turno'], 'tomar el segundo = fuera de turno');
    assert_eq((int) scalar('SELECT fuera_de_turno FROM tickets WHERE id = ?', [$r2['id']]), 1, 'marcado en el ticket');
    assert_eq((int) scalar("SELECT COUNT(*) FROM comentarios WHERE ticket_id = ? AND mensaje LIKE '%fuera de turno%'", [$r2['id']]), 1, 'en la bitácora');
    assert_throws(ValidationException::class, fn () => $mesa->tomar($r2['id'], $ag), 'no se toma dos veces');

    assert_eq($mesa->siguiente($inst), $r1['id'], 'el siguiente es el primero');
    $res = $mesa->tomar($r1['id'], $ag);
    assert_true(!$res['fuera_de_turno'], 'en orden no se marca');
    assert_eq($mesa->siguiente($inst), null, 'fila vacía');
}

function test_mesa_valida_instalacion_asigna_y_guarda_contacto(): void
{
    $pdo = test_pdo();
    $inst = instalacion('Planta Sur');
    $otra = instalacion('Otra');
    $ag = usuario('AG3', 'agente_ti');
    $ag2 = usuario('AG4', 'agente_ti');
    asignar_agente($ag['id'], $inst);
    $trab = insert('usuarios', ['ficha' => '55555', 'nombre' => 'Sin Cuenta', 'rol' => 'usuario', 'registrado' => 0, 'activo' => 1]);
    $t = ['id' => $trab];
    $svc = new TicketService($pdo);

    assert_throws(ValidationException::class, fn () => $svc->create($ag, mesa_form($t, 999999)), 'instalación inexistente no');
    $ajeno = $svc->create($ag, mesa_form($t, $otra));
    assert_eq((int) scalar('SELECT instalacion_id FROM tickets WHERE id = ?', [$ajeno['id']]), $otra, 'cualquier agente levanta en cualquier instalación');
    $tk = $svc->find($ajeno['id']);
    assert_true((new \App\Services\Alcance($pdo))->puedeVerTicket($ag, $tk), 'y ve el ticket que levantó');
    assert_true(in_array($otra, array_column((new MesaService($pdo))->instalacionesMesa($ag), 'id'), true), 'la Mesa ofrece todas las instalaciones');
    assert_eq((new MesaService($pdo))->instalacionesMesa($ag)[0]['id'], $inst, 'las suyas primero');
    assert_eq(array_column((new MesaService($pdo))->instalacionesFila($ag), 'id'), [$inst], 'la fila solo muestra las suyas');
    assert_eq((new MesaService($pdo))->siguiente($inst), null, 'el de la otra instalación no entra a su fila');
    assert_throws(ValidationException::class, fn () => $svc->create(usuario('66666'), mesa_form($t, $inst)), 'un trabajador no usa la mesa');

    $r = $svc->create($ag, mesa_form($t, $inst, ['asignar' => 'yo', 'correo_trabajador' => 'nuevo@empresa.com', 'ext_trabajador' => '12345',
        'reporta_nombre' => 'Secretaria', 'reporta_ext' => '999']));
    assert_eq((int) scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r['id']]), $ag['id'], 'lo atiende quien captura');
    assert_true(scalar('SELECT atendido_en FROM tickets WHERE id = ?', [$r['id']]) !== null, 'cuenta como atendido');
    assert_eq(scalar('SELECT email FROM usuarios WHERE id = ?', [$trab]), 'nuevo@empresa.com', 'guarda el correo del trabajador');
    assert_eq(scalar('SELECT telefono_ext FROM usuarios WHERE id = ?', [$trab]), '12345', 'y su extensión');
    assert_eq(scalar('SELECT reporta_nombre FROM tickets WHERE id = ?', [$r['id']]), 'Secretaria', 'quién reportó');

    $r2 = $svc->create($ag, mesa_form($t, $inst, ['asignar' => (string) $ag2['id']]));
    assert_eq((int) scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r2['id']]), $ag2['id'], 'asignado a otro agente');
}

function test_ti_edita_los_datos_del_ticket(): void
{
    $pdo = test_pdo();
    $inst = instalacion('Planta Este');
    $ag = usuario('AG5', 'agente_ti');
    asignar_agente($ag['id'], $inst);
    $a = usuario('77777');
    $b = usuario('88888');
    $eqB = equipo_geca($b, 'SER-B1');
    $svc = new TicketService($pdo);
    $r = $svc->create($ag, mesa_form($a, $inst));
    $t = $svc->find($r['id']);

    assert_eq($svc->editarDatos($t, $ag, ['titulo' => $t['titulo'], 'descripcion' => $t['descripcion'], 'canal' => 'telefono']), 0, 'sin cambios');
    assert_throws(ValidationException::class, fn () => $svc->editarDatos($t, $ag, [
        'titulo' => $t['titulo'], 'descripcion' => $t['descripcion'], 'equipo_id' => (string) $eqB,
    ]), 'equipo de otro trabajador no');

    $n = $svc->editarDatos($t, $ag, [
        'titulo' => 'Cambia el monitor', 'descripcion' => $t['descripcion'], 'tipo_ticket' => 'solicitud', 'ficha' => '88888',
        'equipo_id' => (string) $eqB, 'componente_afectado' => 'monitor_1', 'canal' => 'presencial',
    ]);
    assert_true($n >= 4, 'varios cambios');
    $t2 = $svc->find($r['id']);
    assert_eq((int) $t2['usuario_solicitante_id'], $b['id'], 'nuevo trabajador');
    assert_eq((int) $t2['equipo_id'], $eqB, 'su equipo');
    assert_eq($t2['tipo_ticket'], 'solicitud', 'nuevo tipo');
    assert_eq($t2['canal'], 'presencial', 'nuevo canal');
    assert_eq((int) scalar("SELECT COUNT(*) FROM comentarios WHERE ticket_id = ? AND mensaje LIKE '[Sistema] Datos corregidos%'", [$r['id']]), 1, 'queda en la bitácora');
}
