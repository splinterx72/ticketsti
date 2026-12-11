<?php

declare(strict_types=1);

use App\Core\ValidationException;
use App\Services\AltaTrabajadorService;

function test_alta_trabajador_con_ficha_y_provisional(): void
{
    $ag = usuario('AG10', 'agente_ti', 'ag10@pemex.com');
    $svc = new AltaTrabajadorService(test_pdo());
    $r = $svc->registrar(['ficha' => ' 778899 ', 'nombre' => 'Laura  Gómez Ruiz', 'telefono_ext' => '58911', 'email' => 'Laura@Pemex.com'], $ag);
    assert_eq('778899', $r['ficha'], 'ficha limpia');
    $u = test_pdo()->query('SELECT * FROM usuarios WHERE id = ' . $r['id'])->fetch();
    assert_eq('Laura Gómez Ruiz', $u['nombre'], 'nombre');
    assert_eq('laura@pemex.com', $u['email'], 'correo');
    assert_eq(0, (int) $u['registrado'], 'sin activar');
    assert_eq('geca', $u['tipo_cuenta'], 'tipo geca');
    assert_eq((int) $ag['id'], (int) $u['alta_ti_por'], 'quién lo registró');
    assert_eq('Pendiente en GECA', AltaTrabajadorService::distintivo($u), 'distintivo');

    $p = $svc->registrar(['ficha' => '', 'nombre' => 'Contratista Sin Ficha'], $ag);
    assert_true(preg_match('/^EXT-\d{6}$/', $p['ficha']) === 1, 'ficha provisional');
    $u2 = test_pdo()->query('SELECT * FROM usuarios WHERE id = ' . $p['id'])->fetch();
    assert_eq('Ficha provisional', AltaTrabajadorService::distintivo($u2), 'distintivo provisional');
    assert_eq(0, (int) $u2['recibe_correos'], 'sin correo no recibe');

    assert_throws(ValidationException::class, fn () => $svc->registrar(['ficha' => '778899', 'nombre' => 'Otra Persona'], $ag), 'ficha repetida', 'ya existe');
    assert_throws(ValidationException::class, fn () => $svc->registrar(['ficha' => '', 'nombre' => 'Otra Persona', 'email' => 'laura@pemex.com'], $ag), 'correo repetido', '778899');
    assert_throws(ValidationException::class, fn () => $svc->registrar(['ficha' => 'EXT-1', 'nombre' => 'Otra Persona'], $ag), 'no inventar provisional', 'provisionales');
    assert_throws(ValidationException::class, fn () => $svc->registrar(['nombre' => 'Ana'], $ag), 'nombre corto', 'nombre completo');
    $trab = usuario('U10', 'usuario', 'u10@pemex.com');
    assert_throws(ValidationException::class, fn () => $svc->registrar(['nombre' => 'Alguien Más'], $trab), 'solo TI', 'TI');
}
