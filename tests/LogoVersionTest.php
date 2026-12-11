<?php

declare(strict_types=1);

use App\Core\ValidationException;
use App\Services\Mail\LogoCorreo;
use App\Services\Mail\Notifier;
use App\Services\VersionService;

function imagen_prueba(string $ruta): void
{
    $im = imagecreatetruecolor(400, 400);
    imagefill($im, 0, 0, (int) imagecolorallocate($im, 255, 255, 255));
    imagefilledrectangle($im, 150, 100, 250, 300, (int) imagecolorallocate($im, 11, 93, 115));
    imagejpeg($im, $ruta);
    imagedestroy($im);
}

function test_logo_por_instalacion_con_respaldo_general_y_en_el_correo(): void
{
    $dir = sys_get_temp_dir() . '/logos' . bin2hex(random_bytes(3));
    $img = $dir . '-in.jpg';
    imagen_prueba($img);
    $logos = new LogoCorreo($dir);
    assert_eq($logos->para(5), null, 'sin logos');
    $logos->guardar(['tmp_name' => $img, 'error' => UPLOAD_ERR_OK], null, false);
    assert_eq($logos->para(5), $dir . '/logo-general.png', 'sin el de la instalación usa el general');
    $logos->guardar(['tmp_name' => $img, 'error' => UPLOAD_ERR_OK], 5, false);
    assert_eq($logos->para(5), $dir . '/logo-inst-5.png', 'el de la instalación manda');
    [$w, $h] = getimagesize($dir . '/logo-inst-5.png');
    assert_true($w < 200 && $h < 300, "recorta el margen blanco ({$w}x{$h})");
    file_put_contents($dir . '-txt.jpg', '<?php echo 1;');
    assert_throws(ValidationException::class, fn () => $logos->guardar(['tmp_name' => $dir . '-txt.jpg', 'error' => UPLOAD_ERR_OK], 5, false), 'no es imagen', 'imagen');
    $logos->borrar(5);
    assert_eq($logos->para(5), $dir . '/logo-general.png', 'al quitarlo vuelve al general');
    @unlink($img);
    @unlink($dir . '-txt.jpg');
    @unlink($dir . '/logo-general.png');
    @rmdir($dir);
}

function test_el_correo_del_ticket_lleva_el_logo_de_su_instalacion(): void
{
    $GLOBALS['__app_config']['mail']['driver'] = 'smtp';
    Notifier::reiniciarCola();
    $img = sys_get_temp_dir() . '/logo-in-' . bin2hex(random_bytes(3)) . '.jpg';
    imagen_prueba($img);
    $inst = instalacion('KM 45');
    $logos = new LogoCorreo();
    try {
        $logos->guardar(['tmp_name' => $img, 'error' => UPLOAD_ERR_OK], $inst, false);
        $trab = usuario('77001', 'usuario', 'trab@pemex.com');
        $t = ticket_de($trab, $inst);
        Notifier::ticketCreado($t['id']);
        $m = array_values(array_filter(Notifier::cola(), static fn (array $x): bool => $x['to'] === 'trab@pemex.com'))[0];
        assert_eq($m['inline'][0]['path'] ?? null, $logos->ruta($inst), 'lleva el logo de su instalación');
        assert_true(str_contains($m['html'], 'cid:' . LogoCorreo::CID), 'el HTML lo muestra incrustado');
        Notifier::reiniciarCola();
        Notifier::libre('x@pemex.com', 'Hola', 'Prueba');
        assert_eq(Notifier::cola()[0]['inline'], [], 'sin ticket ni logo general: sin logo');
    } finally {
        $logos->borrar($inst);
        @unlink($img);
        Notifier::reiniciarCola();
        $GLOBALS['__app_config']['mail']['driver'] = 'off';
    }
}

function test_mailer_arma_multipart_related_con_la_imagen(): void
{
    $img = sys_get_temp_dir() . '/logo-m-' . bin2hex(random_bytes(3)) . '.png';
    $im = imagecreatetruecolor(4, 4);
    imagepng($im, $img);
    // Servidor SMTP falso: guarda lo que recibe.
    $srv = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
    $pid = pcntl_fork();
    if ($pid === 0) {
        $c = stream_socket_accept($srv, 5);
        fwrite($c, "220 ok\r\n");
        $data = '';
        $enData = false;
        while (($l = fgets($c)) !== false) {
            if ($enData) {
                if (rtrim($l) === '.') { $enData = false; fwrite($c, "250 ok\r\n"); continue; }
                $data .= $l;
                continue;
            }
            $cmd = strtoupper(substr($l, 0, 4));
            if ($cmd === 'DATA') { $enData = true; fwrite($c, "354 go\r\n"); continue; }
            if ($cmd === 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
            fwrite($c, "250 ok\r\n");
        }
        file_put_contents($img . '.eml', $data);
        exit(0);
    }
    $mailer = new \App\Services\Mail\Mailer(['driver' => 'smtp', 'from_email' => 'mesa@pemex.com', 'from_name' => 'Mesa',
        'smtp' => ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => '', 'timeout' => 5]]);
    $mailer->send('a@pemex.com', 'Prueba', 'texto', '<img src="cid:logo-mesa">', [['cid' => 'logo-mesa', 'path' => $img, 'mime' => 'image/png']]);
    pcntl_waitpid($pid, $st);
    $eml = (string) @file_get_contents($img . '.eml');
    assert_true(str_contains($eml, 'multipart/related'), 'multipart/related');
    assert_true(str_contains($eml, 'Content-ID: <logo-mesa>'), 'la imagen va con su Content-ID');
    assert_true(str_contains($eml, 'multipart/alternative'), 'texto y HTML siguen como alternativa');
    @unlink($img);
    @unlink($img . '.eml');
}

function test_versiones_registra_cada_version_una_vez(): void
{
    $marca = sys_get_temp_dir() . '/ver-' . bin2hex(random_bytes(3)) . '.txt';
    $svc = new VersionService(test_pdo(), $marca);
    $svc->registrarSiCambio('2026.12.11-10');
    $svc->registrarSiCambio('2026.12.11-10');
    $svc->registrarSiCambio('2026.12.11-11');
    assert_eq(array_column($svc->historial(), 'version'), ['2026.12.11-10', '2026.12.11-11'], 'historial sin repetir');
    assert_eq(trim((string) file_get_contents($marca)), '2026.12.11-11', 'marca con la última');
    $actual = VersionService::actual()['version'];
    assert_true(isset(VersionService::notas()[$actual]), "la versión instalada ({$actual}) tiene sus notas");
    @unlink($marca);
}
