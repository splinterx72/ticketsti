<?php

declare(strict_types=1);

use App\Core\ValidationException;
use App\Services\TicketBorradoService;

function test_borrar_tickets_por_rango_y_todos(): void
{
    $pdo = test_pdo();
    $dir = sys_get_temp_dir() . '/borrado' . bin2hex(random_bytes(3));
    mkdir($dir);
    $hash = password_hash('Secreto12345!', PASSWORD_DEFAULT);
    $admin = usuario('ADMB', 'admin_ti');
    $pdo->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([$hash, $admin['id']]);
    $agente = usuario('AGB', 'agente_ti');
    $pdo->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([$hash, $agente['id']]);
    $trab = usuario('55001');
    $inst = instalacion('KM 45');

    $viejo = ticket_de($trab, $inst);
    $pdo->prepare("UPDATE tickets SET creado_en = '2026-11-05 10:00:00', turno_fecha = '2026-11-05', turno_num = 1 WHERE id = ?")->execute([$viejo['id']]);
    $nov = ticket_de($trab, $inst);
    $pdo->prepare("UPDATE tickets SET creado_en = '2026-11-30 23:59:00' WHERE id = ?")->execute([$nov['id']]);
    $dic = ticket_de($trab, $inst);
    $pdo->prepare("UPDATE tickets SET creado_en = '2026-12-01 00:00:01' WHERE id = ?")->execute([$dic['id']]);
    insert('mesa_turnos', ['instalacion_id' => $inst, 'fecha' => '2026-11-05', 'ultimo' => 1]);
    insert('comentarios', ['ticket_id' => $viejo['id'], 'usuario_id' => $agente['id'], 'mensaje' => 'Seguimiento', 'es_nota_interna' => 0]);
    file_put_contents($dir . '/adjunto.png', 'x');
    insert('ticket_archivos', ['ticket_id' => $viejo['id'], 'ruta' => 'adjunto.png', 'nombre_original' => 'a.png', 'mime' => 'image/png', 'tamano' => 1]);

    $svc = new TicketBorradoService($pdo, $dir);
    $rango = ['modo' => 'rango', 'desde' => '2026-11-01', 'hasta' => '2026-11-30'];
    assert_eq($svc->contar($rango), 2, 'noviembre: 2 (el del 30 a las 23:59 cuenta)');
    assert_throws(ValidationException::class, fn () => $svc->contar(['modo' => 'rango', 'desde' => '2026-12-01', 'hasta' => '2026-11-01']), 'desde > hasta');
    assert_throws(ValidationException::class, fn () => $svc->contar(['modo' => 'rango', 'desde' => '', 'hasta' => '']), 'sin fechas');
    assert_eq($svc->contar($rango + ['solo_cerrados' => '1']), 0, 'solo cerrados: ninguno');

    assert_throws(ValidationException::class, fn () => $svc->borrar($rango + ['password' => 'Secreto12345!', 'confirmacion' => 'BORRAR'], $agente), 'un agente no', 'Admin TI');
    assert_throws(ValidationException::class, fn () => $svc->borrar($rango + ['password' => 'otra', 'confirmacion' => 'BORRAR'], $admin), 'contraseña mala', 'contraseña');
    assert_throws(ValidationException::class, fn () => $svc->borrar($rango + ['password' => 'Secreto12345!', 'confirmacion' => 'si'], $admin), 'sin escribir BORRAR', 'BORRAR');
    assert_eq((int) scalar('SELECT COUNT(*) FROM tickets'), 3, 'nada borrado aún');

    assert_eq($svc->borrar($rango + ['password' => 'Secreto12345!', 'confirmacion' => 'borrar'], $admin), 2, 'borra noviembre');
    assert_eq((int) scalar('SELECT COUNT(*) FROM tickets'), 1, 'queda diciembre');
    assert_eq((int) scalar('SELECT COUNT(*) FROM comentarios WHERE ticket_id = ?', [$viejo['id']]), 0, 'sin seguimiento');
    assert_eq((int) scalar('SELECT COUNT(*) FROM ticket_archivos'), 0, 'sin adjuntos en la base');
    assert_true(!is_file($dir . '/adjunto.png'), 'el archivo se borró del disco');
    assert_eq((int) scalar('SELECT COUNT(*) FROM mesa_turnos'), 0, 'el turno del día sin tickets se reinicia');

    assert_eq($svc->borrar(['modo' => 'todos', 'password' => 'Secreto12345!', 'confirmacion' => 'BORRAR'], $admin), 1, 'todos');
    assert_eq((int) scalar('SELECT COUNT(*) FROM tickets'), 0, 'sin tickets');
    assert_eq((int) scalar('SELECT COUNT(*) FROM usuarios WHERE id = ?', [$trab['id']]), 1, 'los usuarios no se tocan');
    @rmdir($dir);
}
