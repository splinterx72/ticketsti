<?php
/** @var array<string, mixed> $v valores actuales */
$val = static fn (string $k): string => (string) ($v[$k] ?? '');
?>
<div class="mb-2">
    <label class="form-label small fw-semibold mb-1">Número de contrato</label>
    <input class="form-control font-monospace" name="numero" maxlength="60" required value="<?= e($val('numero')) ?>">
</div>
<div class="mb-2">
    <label class="form-label small fw-semibold mb-1">Empresa</label>
    <input class="form-control" name="empresa" maxlength="150" required value="<?= e($val('empresa')) ?>">
</div>
<div class="row g-2 mb-2">
    <div class="col-6">
        <label class="form-label small fw-semibold mb-1">Inicio <span class="fw-normal text-body-secondary">(opcional)</span></label>
        <input type="date" class="form-control" name="inicio" value="<?= e($val('inicio')) ?>">
    </div>
    <div class="col-6">
        <label class="form-label small fw-semibold mb-1">Fin</label>
        <input type="date" class="form-control" name="fin" required value="<?= e($val('fin')) ?>">
    </div>
</div>
<div>
    <label class="form-label small fw-semibold mb-1">Descripción <span class="fw-normal text-body-secondary">(opcional)</span></label>
    <textarea class="form-control" name="descripcion" rows="2" maxlength="500"><?= e($val('descripcion')) ?></textarea>
</div>
