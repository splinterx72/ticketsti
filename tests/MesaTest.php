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

    assert_throws(ValidationException::class, fn () => $svc->create($ag, mesa_form($t, $inst, ['asignar' => (string) $ag2['id']])), 'no se asigna a quien no es de la instalación');
    asignar_agente($ag2['id'], $inst);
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

function test_mesa_companeros_ven_lo_que_levanta_uno_aunque_sea_en_otra_instalacion(): void
{
    $pdo = test_pdo();
    $km = instalacion('KM 45');
    $torre = instalacion('Torre');
    $otra = instalacion('Laguna');
    $a = usuario('AGA', 'agente_ti');
    $b = usuario('AGB', 'agente_ti');
    $sup = usuario('SUPK', 'supervisor');
    $c = usuario('AGC', 'agente_ti');
    asignar_agente($a['id'], $km);
    asignar_agente($b['id'], $km);
    asignar_supervisor($sup['id'], $km);
    asignar_agente($c['id'], $otra);
    $trab = usuario('70001');
    $svc = new TicketService($pdo);
    $r = $svc->create($a, mesa_form($trab, $torre));
    $t = $svc->find($r['id']);
    $alc = new \App\Services\Alcance($pdo);
    assert_true($alc->puedeVerTicket($b, $t), 'el compañero de KM45 ve lo que levantó A en Torre');
    assert_true($alc->puedeVerTicket($sup, $t), 'el supervisor de KM45 también');
    assert_true(!$alc->puedeVerTicket($c, $t), 'alguien de otra instalación no');
    [$w, $p] = $alc->filtroTicketsSql($b, 't');
    assert_eq((int) scalar("SELECT COUNT(*) FROM tickets t WHERE t.id = ? AND {$w}", array_merge([$r['id']], $p)), 1, 'y aparece en su bandeja');
    [$w, $p] = $alc->filtroTicketsSql($c, 't');
    assert_eq((int) scalar("SELECT COUNT(*) FROM tickets t WHERE t.id = ? AND {$w}", array_merge([$r['id']], $p)), 0, 'no en la de otra instalación');
    assert_eq(count((new MesaService($pdo))->levantadosPor($a['id'])), 1, 'A lo ve en "Levantados por mí"');
    // En la fila de KM45 no aparece: es de Torre.
    assert_eq((new MesaService($pdo))->siguiente($km), null, 'no entra a la fila de KM45');
    assert_eq((new MesaService($pdo))->siguiente($torre), $r['id'], 'sí a la de Torre');
}

function test_asignar_solo_a_personal_de_la_instalacion_o_a_uno_mismo(): void
{
    $pdo = test_pdo();
    $km = instalacion('KM 45');
    $otra = instalacion('Laguna');
    $a = usuario('AGA2', 'agente_ti');
    $b = usuario('AGB2', 'agente_ti');
    $c = usuario('AGC2', 'agente_ti');
    $admin = usuario('ADM2', 'admin_ti');
    asignar_agente($a['id'], $km);
    asignar_agente($b['id'], $km);
    asignar_agente($c['id'], $otra);
    $svc = new TicketService($pdo);
    $r = $svc->create($a, mesa_form(usuario('70002'), $km));
    $base = static function (array $t, int $ag): array {
        return ['estado_id' => (string) $t['estado_id'], 'prioridad' => $t['prioridad'], 'departamento_id' => (string) $t['departamento_id'],
                'agente_asignado_id' => (string) $ag];
    };
    $t = $svc->find($r['id']);
    assert_throws(ValidationException::class, fn () => $svc->manage($t, $a, $base($t, $c['id'])), 'a otro de otra instalación no');
    assert_eq($svc->manage($t, $a, $base($t, $b['id'])), 1, 'a un compañero sí');
    $t = $svc->find($r['id']);
    assert_eq($svc->manage($t, $c, $base($t, $c['id'])), 1, 'cualquiera se lo asigna a sí mismo');
    $t = $svc->find($r['id']);
    assert_eq($svc->manage($t, $a, $base($t, $c['id'])), 0, 'dejar al asignado actual no es error');
    assert_eq($svc->manage($t, $admin, $base($t, $b['id'])), 1, 'el Admin TI asigna a cualquiera');
    $nombres = array_column((new \App\Services\Alcance($pdo))->asignables($km, $a), 'id');
    sort($nombres);
    $esperado = [$a['id'], $b['id']];
    sort($esperado);
    assert_eq($nombres, $esperado, 'la lista de asignables de KM45');
}

function test_asignables_sin_pruebas_y_pasar_a_otra_instalacion(): void
{
    $pdo = test_pdo();
    $km = instalacion('KM 45');
    $torre = instalacion('Torre');
    $a = usuario('AGP1', 'agente_ti');
    $sup = usuario('SUP1', 'supervisor');
    $prueba = usuario('AGP2', 'agente_ti');
    $pdo->prepare("UPDATE usuarios SET tipo_cuenta = 'prueba' WHERE id = ?")->execute([$prueba['id']]);
    $coord = usuario('COO1', 'coordinador');
    $c = usuario('AGP3', 'agente_ti');
    asignar_agente($a['id'], $km);
    asignar_agente($prueba['id'], $km);
    asignar_agente($coord['id'], $km);
    asignar_supervisor($sup['id'], $km);
    asignar_agente($c['id'], $torre);
    $alcance = new \App\Services\Alcance($pdo);
    $ids = array_column($alcance->asignablesEn($km), 'id');
    sort($ids);
    $esperado = [$a['id'], $sup['id']];
    sort($esperado);
    assert_eq($ids, $esperado, 'solo agentes y supervisores, sin cuentas de prueba ni coordinadores');
    $ids = array_column($alcance->asignables($km, $prueba), 'id');
    assert_true(in_array($prueba['id'], $ids, true), 'la cuenta de prueba sí se asigna a sí misma');

    $svc = new TicketService($pdo);
    $r = $svc->create($a, mesa_form(usuario('90001'), $km));
    $t = $svc->find($r['id']);
    $base = ['estado_id' => (string) $t['estado_id'], 'prioridad' => $t['prioridad'], 'departamento_id' => (string) $t['departamento_id']];
    assert_throws(ValidationException::class, fn () => $svc->manage($t, $a, $base + ['agente_asignado_id' => (string) $prueba['id']]), 'a la de prueba no');
    assert_throws(ValidationException::class, fn () => $svc->manage($t, $a, $base + ['agente_asignado_id' => (string) $c['id']]), 'a otro de Torre sin pasarlo no');
    assert_throws(ValidationException::class, fn () => $svc->manage($t, $a, $base + ['instalacion_id' => '99999', 'agente_asignado_id' => '0']), 'instalación inexistente');
    $n = $svc->manage($t, $a, $base + ['instalacion_id' => (string) $torre, 'agente_asignado_id' => (string) $c['id']]);
    assert_eq($n, 2, 'instalación y asignado');
    assert_eq((int) scalar('SELECT instalacion_id FROM tickets WHERE id = ?', [$r['id']]), $torre, 'pasó a Torre');
    assert_eq((int) scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r['id']]), $c['id'], 'asignado a Carlos');
    assert_true(str_contains((string) scalar("SELECT mensaje FROM comentarios WHERE ticket_id = ? ORDER BY id DESC LIMIT 1", [$r['id']]), 'nstalación: KM 45 → Torre'), 'queda en la bitácora');
    // Pasarlo sin asignar: queda en la fila de la otra instalación.
    $t = $svc->find($r['id']);
    assert_eq($svc->manage($t, $c, $base + ['instalacion_id' => (string) $km, 'agente_asignado_id' => '0']), 2, 'regresa a KM sin agente');
    assert_eq(scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r['id']]), null, 'sin agente');
}

function test_contacto_del_trabajador_correo_y_recibe_correos(): void
{
    $pdo = test_pdo();
    $km = instalacion('KM 45');
    $a = usuario('AGA3', 'agente_ti');
    asignar_agente($a['id'], $km);
    $sinCuenta = ['id' => insert('usuarios', ['ficha' => '80001', 'nombre' => 'Sin Cuenta', 'rol' => 'usuario', 'registrado' => 0, 'activo' => 1])];
    $activado = usuario('80002', 'usuario', 'activado@pemex.com');
    usuario('80003', 'usuario', 'ocupado@pemex.com');
    $svc = new TicketService($pdo);

    assert_throws(ValidationException::class, fn () => $svc->create($a, mesa_form($sinCuenta, $km, ['correo_trabajador' => 'no-es-correo'])), 'correo inválido', 'no es válido');
    assert_throws(ValidationException::class, fn () => $svc->create($a, mesa_form($sinCuenta, $km, ['correo_trabajador' => 'ocupado@pemex.com'])), 'correo de otra ficha', '80003');

    $r = $svc->create($a, mesa_form($sinCuenta, $km, ['correo_trabajador' => 'Nuevo@Pemex.com', 'recibe_correos' => '0']));
    assert_eq(scalar('SELECT email FROM usuarios WHERE id = ?', [$sinCuenta['id']]), 'nuevo@pemex.com', 'guarda el correo');
    assert_eq((int) scalar('SELECT recibe_correos FROM usuarios WHERE id = ?', [$sinCuenta['id']]), 0, 'no recibe correos');
    assert_eq((int) $svc->find($r['id'])['solicitante_recibe'], 0, 'el ticket lo sabe');

    $svc->create($a, mesa_form($activado, $km, ['correo_trabajador' => 'otro@pemex.com']));
    assert_eq(scalar('SELECT email FROM usuarios WHERE id = ?', [$activado['id']]), 'activado@pemex.com', 'a una cuenta activada no se le cambia el correo');

    // Desde Nuevo ticket (no Mesa) también.
    $r2 = $svc->create($a, ticket_form(['para_usuario_id' => (string) $sinCuenta['id'], 'recibe_correos' => '1']));
    assert_eq((int) scalar('SELECT recibe_correos FROM usuarios WHERE id = ?', [$sinCuenta['id']]), 1, 'Nuevo ticket también lo cambia');
    assert_eq((int) scalar('SELECT creado_por_id FROM tickets WHERE id = ?', [$r2['id']]), $a['id'], 'queda quién lo levantó');

    // Editar: contacto.
    $t = $svc->find($r['id']);
    $n = $svc->editarDatos($t, $a, ['titulo' => $t['titulo'], 'descripcion' => $t['descripcion'], 'canal' => 'telefono', 'recibe_correos' => '0', 'ext_trabajador' => '5555']);
    assert_eq($n, 1, 'un cambio: contacto');
    assert_eq((int) scalar('SELECT recibe_correos FROM usuarios WHERE id = ?', [$sinCuenta['id']]), 0, 'editado');
    assert_eq(scalar('SELECT telefono_ext FROM usuarios WHERE id = ?', [$sinCuenta['id']]), '5555', 'extensión editada');
}

function test_fila_robusta(): void
{
    $pdo = test_pdo();
    $km = instalacion('KM 45');
    $a = usuario('AGA4', 'agente_ti');
    $b = usuario('AGB4', 'agente_ti');
    asignar_agente($a['id'], $km);
    asignar_agente($b['id'], $km);
    $trab = usuario('90001');
    $svc = new TicketService($pdo);
    $mesa = new MesaService($pdo);
    $r1 = $svc->create($a, mesa_form($trab, $km));
    $r2 = $svc->create($a, mesa_form($trab, $km, ['asignar' => 'yo']));
    $r3 = $svc->create($b, mesa_form($trab, $km, ['asignar' => (string) $a['id']]));
    $f = $mesa->fila($km);
    assert_eq(array_map('intval', array_column($f['espera'], 'id')), [$r1['id']], 'en espera solo el que quedó en la fila');
    assert_eq(count($f['atencion']), 2, 'los asignados están en atención');
    assert_eq((int) scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r3['id']]), $a['id'], 'B se lo asignó a A');

    // Dos toman el mismo: el segundo recibe aviso, no se duplica.
    $mesa->tomar($r1['id'], $a);
    assert_throws(ValidationException::class, fn () => $mesa->tomar($r1['id'], $b), 'ya lo tomó otro');
    assert_eq((int) scalar('SELECT agente_asignado_id FROM tickets WHERE id = ?', [$r1['id']]), $a['id'], 'sigue con quien lo tomó primero');

    // Cerrado no se toma.
    $pdo->prepare('UPDATE tickets SET agente_asignado_id = NULL, estado_id = ? WHERE id = ?')->execute([\App\Services\Catalog::estadoIdPorNombre('Resuelto'), $r1['id']]);
    assert_throws(ValidationException::class, fn () => $mesa->tomar($r1['id'], $b), 'cerrado no');

    // Los turnos siguen la secuencia aunque se asignen al crear.
    $turnos = array_map(static fn (int $id): string => (string) scalar('SELECT turno_num FROM tickets WHERE id = ?', [$id]), [$r1['id'], $r2['id'], $r3['id']]);
    assert_eq($turnos, ['1', '2', '3'], 'consecutivo 1, 2, 3');
}

function test_ticket_de_ti_va_a_todos_los_agentes_y_supervisores_de_la_instalacion(): void
{
    $GLOBALS['__app_config']['mail']['driver'] = 'smtp';
    \App\Services\Mail\Notifier::reiniciarCola();
    try {
        $pdo = test_pdo();
        $u = ejemplos_usuario();
        $ag = usuario('AGM1', 'agente_ti', 'agm1@pemex.com');
        $ag2 = usuario('AGM2', 'agente_ti', 'agm2@pemex.com');
        $sup = usuario('SUPM', 'supervisor', 'supm@pemex.com');
        $prueba = usuario('AGMP', 'agente_ti', 'prueba@pemex.com');
        $pdo->prepare("UPDATE usuarios SET tipo_cuenta = 'prueba' WHERE id = ?")->execute([$prueba['id']]);
        $otra = usuario('AGL1', 'agente_ti', 'laguna@pemex.com');
        foreach ([$ag, $ag2, $prueba] as $x) {
            asignar_agente($x['id'], $u['km']);
        }
        asignar_supervisor($sup['id'], $u['km']);
        asignar_agente($otra['id'], $u['laguna']);
        $trab = usuario('66001', 'usuario', 'edgar@pemex.com');
        $pdo->prepare("UPDATE usuarios SET telefono_ext = '73558', celular = '9381234567' WHERE id = ?")->execute([$trab['id']]);
        $r = (new TicketService($pdo))->create($ag, mesa_form($trab, $u['km'], [
            'reportada_instalacion_id' => (string) $u['km'], 'reportada_ubicacion_fisica_id' => (string) $u['holkanaab'],
            'reportada_nivel_id' => (string) nivel_id('1'), 'reportada_ala' => 'sur', 'reportada_referencia' => 'Junto a la impresora',
        ]));
        \App\Services\Mail\Notifier::ticketCreado($r['id']);
        $cola = \App\Services\Mail\Notifier::cola();
        $porDestino = [];
        foreach ($cola as $m) {
            $porDestino[$m['to']][] = $m['text'];
        }
        foreach (['agm1@pemex.com', 'agm2@pemex.com', 'supm@pemex.com'] as $d) {
            assert_eq(count($porDestino[$d] ?? []), 1, "un solo correo a {$d}");
        }
        assert_true(!isset($porDestino['prueba@pemex.com']), 'la cuenta de prueba no');
        assert_true(!isset($porDestino['laguna@pemex.com']), 'otra instalación no');
        assert_true(isset($porDestino['edgar@pemex.com']), 'el trabajador recibe su confirmación');
        $txt = $porDestino['agm1@pemex.com'][0];
        foreach (['Edificio Holkanaab', 'Nivel 1', 'Ala Sur', '73558', '9381234567', 'Junto a la impresora', '66001', 'Turno'] as $esperado) {
            assert_true(str_contains($txt, $esperado), "quien lo levantó recibe la ficha completa con: {$esperado}");
        }
    } finally {
        \App\Services\Mail\Notifier::reiniciarCola();
        $GLOBALS['__app_config']['mail']['driver'] = 'off';
    }
}

function test_alta_trabajador_y_ticket_desde_la_mesa(): void
{
    $inst = instalacion('KM 4.5');
    $ag = usuario('AG11', 'agente_ti', 'ag11@pemex.com');
    asignar_agente($ag['id'], $inst);
    $r = (new App\Services\AltaTrabajadorService(test_pdo()))->registrar(['ficha' => '445566', 'nombre' => 'Pedro Nuevo Ingreso', 'telefono_ext' => '1234'], $ag);
    $trab = test_pdo()->query('SELECT * FROM usuarios WHERE id = ' . $r['id'])->fetch();
    $t = (new App\Services\TicketService(test_pdo()))->create($ag, mesa_form($trab, $inst));
    assert_eq($r['id'], (int) scalar('SELECT usuario_solicitante_id FROM tickets WHERE id = ?', [$t['id']]), 'ticket a su nombre');
}
