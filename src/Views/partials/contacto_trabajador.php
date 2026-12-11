<?php
/**
 * Contacto del trabajador que captura TI: correo, extensión y si recibe correos.
 *
 * @var array{email: string, telefono_ext: string, registrado: bool, recibe: bool} $contacto
 * @var array<string, string> $old   valores devueltos tras un error
 * @var bool $chico                  controles pequeños (Mesa)
 */
$old = $old ?? [];
$sm = !empty($chico) ? ' form-control-sm' : '';
$smSel = !empty($chico) ? ' form-select-sm' : '';
$fijo = $contacto['registrado'] && $contacto['email'] !== '';
$correo = (string) ($old['correo_trabajador'] ?? $contacto['email']);
$recibe = (string) ($old['recibe_correos'] ?? ($contacto['recibe'] ? '1' : '0'));
?>
<div class="row g-2 mb-2 contacto-trabajador">
    <div class="col-sm-6">
        <label class="form-label small fw-semibold mb-1" for="correo_trabajador">Correo del trabajador</label>
        <input type="email" class="form-control<?= $sm ?>" id="correo_trabajador" name="correo_trabajador" maxlength="150"
               value="<?= e($correo) ?>" placeholder="nombre@empresa.com" <?= $fijo ? 'readonly' : '' ?>>
        <?php if ($fijo): ?><div class="form-text">Cuenta activada: el correo lo cambia el trabajador en Mi cuenta.</div><?php endif; ?>
    </div>
    <div class="col-6 col-sm-3">
        <label class="form-label small fw-semibold mb-1" for="ext_trabajador">Extensión</label>
        <input class="form-control<?= $sm ?>" id="ext_trabajador" name="ext_trabajador" maxlength="30" value="<?= e((string) ($old['ext_trabajador'] ?? $contacto['telefono_ext'])) ?>">
    </div>
    <div class="col-6 col-sm-3">
        <label class="form-label small fw-semibold mb-1" for="recibe_correos">¿Recibe correos?</label>
        <select class="form-select<?= $smSel ?>" id="recibe_correos" name="recibe_correos">
            <option value="1" <?= $recibe === '1' ? 'selected' : '' ?>>Sí, avisarle</option>
            <option value="0" <?= $recibe === '0' ? 'selected' : '' ?>>No enviarle</option>
        </select>
    </div>
</div>
