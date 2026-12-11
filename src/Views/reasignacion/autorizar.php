<?php
/**
 * Página pública del jefe (enlace único del correo).
 *
 * @var array<string, mixed>|null $r
 * @var string $token
 * @var string $elegido si|no
 */
?>
<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <?php if ($r === null): ?>
            <h2 class="h5"><i class="bi bi-link-45deg me-1"></i>Enlace no disponible</h2>
            <p class="mb-0 text-body-secondary">Este enlace ya se usó, venció o fue reemplazado por uno más reciente (revisa el último correo). Si necesitas ayuda, comunícate con Soporte TI.</p>
        <?php else: ?>
            <h2 class="h5 mb-1">Autorización de asignación de equipo</h2>
            <div class="small text-body-secondary mb-3"><?= e($r['folio']) ?> · Para <?= e($r['jefe_nombre'] ?: $r['jefe_ficha']) ?></div>
            <dl class="row small mb-3">
                <dt class="col-5">Usuario que recibe</dt><dd class="col-7"><?= e($r['nuevo_nombre']) ?> (<?= e($r['nuevo_ficha']) ?>)</dd>
                <dt class="col-5">Equipo</dt><dd class="col-7"><span class="font-monospace"><?= e($r['serie']) ?></span> <?= e(trim($r['equipo_tipo'] . ' ' . $r['equipo_marca'] . ' ' . $r['equipo_modelo'])) ?></dd>
                <dt class="col-5">Lo tiene hoy</dt><dd class="col-7"><?= $r['anterior_nombre'] ? e($r['anterior_nombre'] . ' (' . $r['anterior_ficha'] . ')') : 'Sin resguardante' ?></dd>
                <dt class="col-5">Motivo</dt><dd class="col-7"><?= texto_multilinea((string) $r['motivo']) ?></dd>
                <?php if ($r['solicito_nombre']): ?><dt class="col-5">Solicita</dt><dd class="col-7"><?= e($r['solicito_nombre']) ?> (Supervisor TI)</dd><?php endif; ?>
            </dl>
            <form method="post" action="<?= e(url('/reasignacion/' . $token)) ?>" class="needs-loading">
                <?= csrf_field() ?>
                <div class="d-flex gap-2 mb-3" role="group" aria-label="Respuesta">
                    <input type="radio" class="btn-check" name="respuesta" id="resp_si" value="si" <?= $elegido === 'si' ? 'checked' : '' ?>>
                    <label class="btn btn-outline-success flex-fill" for="resp_si"><i class="bi bi-check-circle me-1"></i>Autorizo</label>
                    <input type="radio" class="btn-check" name="respuesta" id="resp_no" value="no" <?= $elegido === 'no' ? 'checked' : '' ?>>
                    <label class="btn btn-outline-danger flex-fill" for="resp_no"><i class="bi bi-x-circle me-1"></i>No autorizo</label>
                </div>
                <label class="form-label small fw-semibold" for="motivo">Comentario <span class="fw-normal text-body-secondary">(obligatorio si no autoriza)</span></label>
                <textarea class="form-control mb-3" id="motivo" name="motivo" rows="3" maxlength="500"></textarea>
                <button class="btn btn-primary w-100" type="submit">Enviar respuesta</button>
                <p class="small text-body-secondary mt-2 mb-0">Su respuesta queda registrada con la fecha y hora en el ticket <?= e($r['folio']) ?>.</p>
            </form>
        <?php endif; ?>
    </div>
</div>
