<?php
/**
 * @var string $remedy
 * @var list<string> $copias
 * @var string $driver
 * @var list<array<string, mixed>> $instalaciones
 */
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0"><i class="bi bi-envelope-at me-1"></i>Correo y Remedy</h1>
</div>
<?php if ($driver === 'off'): ?>
    <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>El envío de correos está apagado (<code>mail.driver = off</code> en <code>config/config.php</code>). Lo que configures aquí aplicará cuando se encienda.</div>
<?php endif; ?>
<div class="row g-4">
    <div class="col-lg-6">
        <form method="post" action="<?= e(url('/ti/correo')) ?>" class="card border-0 shadow-sm">
            <?= csrf_field() ?>
            <div class="card-header bg-white fw-semibold">Destinos de cada ticket nuevo</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="remedy">Correo de la mesa institucional (Remedy)</label>
                    <input type="email" class="form-control" id="remedy" name="remedy" maxlength="150" value="<?= e($remedy) ?>" placeholder="mesadeayuda@pemex.com">
                    <div class="form-text">Recibe la ficha completa de cada ticket nuevo de las instalaciones que lo tengan encendido. Vacío = no se envía a Remedy.</div>
                </div>
                <div>
                    <label class="form-label fw-semibold" for="copias">Copias fijas <span class="fw-normal text-body-secondary">(opcional)</span></label>
                    <textarea class="form-control" id="copias" name="copias" rows="3" placeholder="Un correo por línea o separados por coma"><?= e(implode("\n", $copias)) ?></textarea>
                    <div class="form-text">Reciben todos los tickets nuevos, sin importar la instalación.</div>
                </div>
            </div>
            <div class="card-footer bg-white text-end"><button class="btn btn-primary" type="submit">Guardar</button></div>
        </form>
    </div>
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">¿Qué instalaciones envían a Remedy?</div>
            <div class="card-body small text-body-secondary pb-0">Lo deciden el supervisor o el coordinador de cada instalación en <em>Supervisión › Agentes</em>. Aquí también puedes cambiarlo.</div>
            <ul class="list-group list-group-flush">
                <?php foreach ($instalaciones as $i): $on = (int) $i['remedy_activo'] === 1; ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <span><?= e($i['nombre']) ?><?php if ($i['zona']): ?> <span class="small text-body-secondary">· <?= e($i['zona']) ?></span><?php endif; ?></span>
                        <form method="post" action="<?= e(url('/supervisor/instalaciones/' . (int) $i['id'] . '/remedy')) ?>" class="m-0 d-flex align-items-center gap-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="volver" value="correo">
                            <input type="hidden" name="remedy_activo" value="<?= $on ? '0' : '1' ?>">
                            <span class="small <?= $on ? 'text-success' : 'text-body-secondary' ?>"><i class="bi <?= $on ? 'bi-check-circle-fill' : 'bi-slash-circle' ?>"></i> <?= $on ? 'Envía' : 'No envía' ?></span>
                            <button class="btn btn-sm btn-outline-secondary" type="submit"><?= $on ? 'Apagar' : 'Encender' ?></button>
                        </form>
                    </li>
                <?php endforeach; ?>
                <?php if ($instalaciones === []): ?><li class="list-group-item small text-body-secondary">Aún no hay instalaciones.</li><?php endif; ?>
            </ul>
        </div>
    </div>
</div>

<?php if (($formsReasignacion ?? null) !== null): ?>
<form method="post" action="<?= e(url('/ti/correo/reasignacion')) ?>" class="card border-0 shadow-sm mt-4" id="forms">
    <?= csrf_field() ?>
    <div class="card-header bg-white fw-semibold"><i class="bi bi-ui-checks me-1"></i>Formulario de reasignación de equipo (Microsoft Forms)</div>
    <div class="card-body">
        <label class="form-label small" for="forms_url">Enlace que recibe el usuario en el correo «Reasignación de equipo: formulario del usuario»</label>
        <input class="form-control font-monospace small" id="forms_url" name="forms_url" maxlength="1000" value="<?= e($formsReasignacion) ?>">
        <div class="form-text">Para el enlace <strong>prellenado</strong> de Forms, cambia los valores de ejemplo por <code>{ficha}</code>, <code>{nombre}</code>, <code>{serie}</code> o <code>{folio}</code> y la app pone los datos reales. Vacío = <?= e(\App\Services\ReasignacionService::FORMS_POR_OMISION) ?>.</div>
        <button class="btn btn-primary btn-sm mt-2" type="submit">Guardar enlace</button>
    </div>
</form>
<?php endif; ?>

<div class="card border-0 shadow-sm mt-4" id="logos">
    <div class="card-header bg-white fw-semibold"><i class="bi bi-image me-1"></i>Logo de los correos</div>
    <div class="card-body small text-body-secondary pb-2">
        Va arriba de cada correo, incrustado (Outlook lo muestra sin descargar imágenes). Los correos de un ticket usan el logo de su instalación; si no tiene, el general.
        Sube PNG o JPG (máx. 5 MB): se recorta el margen blanco y se reduce solo.
    </div>
    <ul class="list-group list-group-flush">
        <?php foreach (array_merge([['id' => null, 'nombre' => 'General (todas las instalaciones y avisos sin ticket)', 'zona' => null]], $instalaciones) as $i):
            $iid = $i['id'] !== null ? (int) $i['id'] : null;
            $tiene = $logos->tiene($iid);
            $qs = $iid !== null ? '?inst=' . $iid : ''; ?>
            <li class="list-group-item">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="border rounded d-flex align-items-center justify-content-center bg-white" style="width:84px;height:84px">
                        <?php if ($tiene): ?>
                            <img src="<?= e(url('/ti/correo/logo') . $qs . '&v=' . (int) @filemtime((string) $logos->ruta($iid))) ?>" alt="Logo" style="max-width:78px;max-height:78px">
                        <?php else: ?>
                            <span class="small text-body-secondary text-center"><?= $iid !== null && $logos->tiene(null) ? 'Usa el general' : 'Sin logo' ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="flex-grow-1">
                        <div class="fw-semibold"><?= e($i['nombre']) ?></div>
                        <form method="post" action="<?= e(url('/ti/correo/logo')) ?>" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 mt-1">
                            <?= csrf_field() ?>
                            <?php if ($iid !== null): ?><input type="hidden" name="inst" value="<?= $iid ?>"><?php endif; ?>
                            <input type="file" class="form-control form-control-sm w-auto" name="logo" accept="image/png,image/jpeg,image/gif,image/webp" required aria-label="Logo">
                            <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-upload me-1"></i><?= $tiene ? 'Cambiar' : 'Subir' ?></button>
                        </form>
                    </div>
                    <?php if ($tiene): ?>
                        <form method="post" action="<?= e(url('/ti/correo/logo/borrar')) ?>" class="m-0" data-confirm="¿Quitar este logo?">
                            <?= csrf_field() ?>
                            <?php if ($iid !== null): ?><input type="hidden" name="inst" value="<?= $iid ?>"><?php endif; ?>
                            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash3 me-1"></i>Quitar</button>
                        </form>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
