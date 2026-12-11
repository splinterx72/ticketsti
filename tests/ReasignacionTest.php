<?php

declare(strict_types=1);

use App\Core\ValidationException;
use App\Services\Mail\Notifier;
use App\Services\ReasignacionService;
use App\Services\TicketService;

/** Trabajador que pide equipo, su jefe, el supervisor y el agente de KM. @return array<string, mixed> */
function reasig_escenario(): array
{
    $pdo = test_pdo();
    $u = ejemplos_usuario();
    $sup = usuario('SUPR', 'supervisor', 'supr@pemex.com');
    $ag = usuario('AGR', 'agente_ti', 'agr@pemex.com');
    asignar_supervisor($sup['id'], $u['km']);
    asignar_agente($ag['id'], $u['km']);
    $jefe = usuario('JEF1', 'usuario', 'jefe@pemex.com');
    $nuevo = usuario('NUE1', 'usuario', 'nuevo@pemex.com');
    $pdo->prepare("UPDATE usuarios SET jefe_ficha = 'JEF1', jefe_nombre = 'Jefe Uno' WHERE id = ?")->execute([$nuevo['id']]);
    $anterior = usuario('ANT1', 'usuario', 'ant@pemex.com');
    $eq = insert('equipos', ['serie' => 'SERREA1', 'usuario_id' => $anterior['id'], 'vigente_en_geca' => 1, 'tipo_componente' => 'LAPTOP', 'marca' => 'HP']);
    $t = (new TicketService($pdo))->create($nuevo, ticket_form([
        'tipo_ticket' => 'reasignacion', 'titulo' => 'Necesito un equipo', 'descripcion' => 'Ingresé al área y no tengo equipo asignado.',
        'reportada_instalacion_id' => (string) $u['km'], 'reportada_ubicacion_fisica_id' => (string) $u['holkanaab'],
        'reportada_nivel_id' => (string) nivel_id('1'), 'reportada_ala' => 'sur',
    ]));
    return ['u' => $u, 'sup' => $sup, 'ag' => $ag, 'jefe' => $jefe, 'nuevo' => $nuevo, 'anterior' => $anterior, 'eq' => $eq, 't' => $t['id']];
}

function reasig_archivo(): array
{
    $img = imagecreatetruecolor(20, 20);
    $tmp = tempnam(sys_get_temp_dir(), 'img');
    imagepng($img, $tmp);
    return (new App\Services\ArchivoService(sys_get_temp_dir() . '/mesa_reasig_' . getmypid(), false))
        ->guardar(['name' => 'respuesta.png', 'tmp_name' => $tmp, 'size' => (int) filesize($tmp), 'error' => UPLOAD_ERR_OK], 'adjuntos');
}

function reasig_token(string $para): string
{
    foreach (Notifier::cola() as $m) {
        if ($m['to'] === $para && preg_match('#/reasignacion/([a-f0-9]{64})\?r=si#', $m['text'], $x) === 1) {
            return $x[1];
        }
    }
    return '';
}

function test_reasignacion_flujo_completo_hasta_el_geca(): void
{
    $GLOBALS['__app_config']['mail']['driver'] = 'smtp';
    Notifier::reiniciarCola();
    try {
        $pdo = test_pdo();
        $e = reasig_escenario();
        $svc = new ReasignacionService($pdo);
        $r = $svc->deTicket($e['t']);
        assert_eq('solicitado', $r['etapa'], 'nace solicitada');
        assert_eq('Control de Resguardos GECA', scalar('SELECT d.nombre FROM tickets t JOIN departamentos d ON d.id = t.departamento_id WHERE t.id = ?', [$e['t']]), 'a Resguardos');

        // Solo el supervisor pide la autorización.
        $pedir = ['serie' => 'serrea1', 'jefe_ficha' => 'JEF1', 'agente_id' => $e['ag']['id'], 'motivo' => 'Nuevo ingreso al área'];
        assert_throws(ValidationException::class, fn () => $svc->solicitarJefe($e['t'], $e['ag'], $pedir), 'agente no pide', 'supervisor');
        $svc->solicitarJefe($e['t'], $e['sup'], $pedir);
        $r = $svc->deTicket($e['t']);
        assert_eq('esperando_jefe', $r['etapa'], 'esperando jefe');
        assert_eq('jefe@pemex.com', $r['jefe_email'], 'correo del jefe por su ficha');
        assert_eq((int) $e['anterior']['id'], (int) $r['usuario_anterior_id'], 'quién lo tiene hoy');
        assert_eq((int) $e['ag']['id'], (int) $r['agente_asignado_id'], 'agente asignado');
        $token = reasig_token('jefe@pemex.com');
        assert_true($token !== '', 'correo al jefe con botones');
        $jefeMail = array_values(array_filter(Notifier::cola(), static fn (array $m): bool => $m['to'] === 'jefe@pemex.com'))[0];
        assert_true(str_contains($jefeMail['html'], 'No autorizo') && str_contains($jefeMail['subject'], 'Autorización'), 'plantilla del jefe con dos botones');

        // El agente no puede mandar el formulario antes de la autorización.
        assert_throws(ValidationException::class, fn () => $svc->enviarFormulario($e['t'], $e['ag']), 'antes de autorizar', 'autorizó');

        // El jefe autoriza por el enlace; el enlace ya no sirve después.
        Notifier::reiniciarCola();
        $svc->responder($token, true, '', '10.0.0.1');
        assert_eq('autorizado', $svc->deTicket($e['t'])['etapa'], 'autorizado');
        $avisados = array_column(Notifier::cola(), 'to');
        assert_true(in_array('supr@pemex.com', $avisados, true) && in_array('agr@pemex.com', $avisados, true), 'aviso al supervisor y al agente');
        assert_throws(ValidationException::class, fn () => $svc->responder($token, true, '', ''), 'enlace de un uso', 'ya se usó');

        // Formulario al usuario con el enlace del Forms.
        Notifier::reiniciarCola();
        $svc->enviarFormulario($e['t'], $e['ag']);
        $m = Notifier::cola()[0];
        assert_eq('nuevo@pemex.com', $m['to'], 'correo al nuevo usuario');
        assert_true(str_contains($m['text'], ReasignacionService::FORMS_POR_OMISION), 'lleva el formulario');

        // Verificar exige evidencia.
        assert_throws(ValidationException::class, fn () => $svc->verificar($e['t'], $e['ag'], 'ok', []), 'sin evidencia', 'obligatoria');
        $svc->verificar($e['t'], $e['ag'], 'Firma correcta', [reasig_archivo()]);
        assert_eq(1, (int) scalar('SELECT COUNT(*) FROM ticket_archivos WHERE ticket_id = ? AND interno = 1', [$e['t']]), 'evidencia interna');

        $svc->capturarGeca($e['t'], $e['ag'], 'GECA-778');
        assert_eq('capturado_geca', $svc->deTicket($e['t'])['etapa'], 'capturado');

        // Carga del GECA: aún sin aceptar no cierra; con aceptación, cierra.
        $pdo->prepare('UPDATE equipos SET usuario_id = ? WHERE id = ?')->execute([$e['nuevo']['id'], $e['eq']]);
        assert_eq(0, $svc->confirmarConGeca(), 'sin fecha de aceptación no cierra');
        $pdo->prepare('UPDATE equipos SET usuario_fecha_aceptacion = NOW() WHERE id = ?')->execute([$e['eq']]);
        assert_eq(1, $svc->confirmarConGeca(), 'cierra con la aceptación');
        assert_eq('aceptado_geca', $svc->deTicket($e['t'])['etapa'], 'aceptado');
        assert_eq('Cerrado', scalar('SELECT s.nombre FROM tickets t JOIN estados s ON s.id = t.estado_id WHERE t.id = ?', [$e['t']]), 'ticket cerrado');
        assert_eq(1, count($svc->historialEquipo($e['eq'])), 'historial del equipo');
    } finally {
        Notifier::reiniciarCola();
        $GLOBALS['__app_config']['mail']['driver'] = 'off';
    }
}

function test_reasignacion_rechazo_reenvio_y_recordatorios(): void
{
    $GLOBALS['__app_config']['mail']['driver'] = 'smtp';
    Notifier::reiniciarCola();
    try {
        $pdo = test_pdo();
        $e = reasig_escenario();
        $svc = new ReasignacionService($pdo);
        $pedir = ['serie' => 'SERREA1', 'jefe_ficha' => 'JEF1', 'agente_id' => $e['ag']['id'], 'motivo' => 'Nuevo ingreso al área'];
        $svc->solicitarJefe($e['t'], $e['sup'], $pedir);
        $token = reasig_token('jefe@pemex.com');
        assert_throws(ValidationException::class, fn () => $svc->responder($token, false, '', ''), 'rechazo sin motivo', 'motivo');
        $svc->responder($token, false, 'No hay presupuesto', '');
        assert_eq('rechazado', $svc->deTicket($e['t'])['etapa'], 'rechazado');

        // El supervisor reenvía a otro jefe (correo capturado a mano).
        $svc->solicitarJefe($e['t'], $e['sup'], ['jefe_ficha' => 'OTRO9', 'jefe_email' => 'otro@pemex.com'] + $pedir);
        $r = $svc->deTicket($e['t']);
        assert_eq('esperando_jefe', $r['etapa'], 'reenviada');
        assert_eq(null, $r['respuesta'], 'se limpia la respuesta anterior');

        // Recordatorios: a los 2 días y a los 4 (con aviso al supervisor); el enlace viejo deja de servir.
        $viejo = reasig_token('otro@pemex.com');
        Notifier::reiniciarCola();
        $pdo->prepare('UPDATE reasignaciones SET solicitado_jefe_en = DATE_SUB(NOW(), INTERVAL 5 DAY) WHERE ticket_id = ?')->execute([$e['t']]);
        assert_eq(1, $svc->recordatorios(), 'primer recordatorio');
        assert_eq(null, $svc->porToken($viejo), 'enlace anterior reemplazado');
        assert_true(reasig_token('otro@pemex.com') !== '', 'nuevo enlace');
        assert_eq(1, $svc->recordatorios(), 'segundo recordatorio');
        assert_true(in_array('supr@pemex.com', array_column(Notifier::cola(), 'to'), true), 'aviso al supervisor');
        assert_eq(0, $svc->recordatorios(), 'no más de dos');
    } finally {
        Notifier::reiniciarCola();
        $GLOBALS['__app_config']['mail']['driver'] = 'off';
    }
}
