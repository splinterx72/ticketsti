<?php
/**
 * @var array{modo: string, desde: string, hasta: string, solo_cerrados: string} $f
 * @var int|null $conteo
 * @var string $texto
 * @var int $total
 */
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0"><i class="bi bi-trash3 me-1"></i>Borrar tickets</h1>
    <a href="<?= e(url('/ti/tickets')) ?>" class="btn btn-link"><i class="bi bi-arrow-left me-1"></i>Bandeja de TI</a>
</div>

<div class="msg msg-error mb-4"><span class="msg-ico"><i class="bi bi-exclamation-octagon"></i></span><div class="msg-cuerpo">
    <div class="msg-titulo">No se puede deshacer</div>
    <div class="msg-texto">Se borran los tickets con su seguimiento, notas internas, adjuntos y equipos ligados. Los formatos, tareas y correos enviados se conservan, pero quedan sin ticket. Hay <?= e($total) ?> ticket(s) en total.</div>
</div></div>

<div class="row g-4">
    <div class="col-lg-5">
        <form method="get" action="<?= e(url('/ti/tickets/borrar')) ?>" class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">1. ¿Qué tickets?</div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="modo" id="modo_rango" value="rango" <?= $f['modo'] !== 'todos' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="modo_rango">Por rango de fechas de creación</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="modo" id="modo_todos" value="todos" <?= $f['modo'] === 'todos' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="modo_todos">Todos los creados</label>
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold" for="desde">Desde</label>
                        <input type="date" class="form-control form-control-sm" id="desde" name="desde" value="<?= e($f['desde']) ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold" for="hasta">Hasta (incluido)</label>
                        <input type="date" class="form-control form-control-sm" id="hasta" name="hasta" value="<?= e($f['hasta']) ?>">
                    </div>
                    <div class="col-12 form-text mt-0">Las fechas solo cuentan con "Por rango de fechas".</div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="solo_cerrados" id="solo_cerrados" value="1" <?= $f['solo_cerrados'] === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="solo_cerrados">Solo los cerrados (resueltos o cancelados)</label>
                </div>
                <button class="btn btn-outline-primary w-100" type="submit" name="contar" value="1"><i class="bi bi-calculator me-1"></i>Contar tickets</button>
            </div>
        </form>
    </div>

    <?php if ($conteo !== null): ?>
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm border-start border-danger border-3">
                <div class="card-header bg-white fw-semibold">2. Confirmar</div>
                <div class="card-body">
                    <?php if ($conteo === 0): ?>
                        <p class="mb-0 text-body-secondary">No hay tickets con ese filtro (<?= e($texto) ?>).</p>
                    <?php else: ?>
                        <p>Se borrarán <strong class="text-danger fs-5"><?= e($conteo) ?></strong> ticket(s): <?= e($texto) ?>.</p>
                        <form method="post" action="<?= e(url('/ti/tickets/borrar')) ?>" data-confirm="¿Borrar <?= e($conteo) ?> ticket(s)? No se puede deshacer.">
                            <?= csrf_field() ?>
                            <?php foreach (['modo', 'desde', 'hasta', 'solo_cerrados'] as $k): ?>
                                <input type="hidden" name="<?= e($k) ?>" value="<?= e($f[$k]) ?>">
                            <?php endforeach; ?>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold" for="confirmacion">Escribe <strong>BORRAR</strong> para confirmar</label>
                                <input type="text" class="form-control" id="confirmacion" name="confirmacion" autocomplete="off" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold" for="password">Tu contraseña</label>
                                <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" required>
                            </div>
                            <button class="btn btn-danger w-100" type="submit"><i class="bi bi-trash3 me-1"></i>Borrar <?= e($conteo) ?> ticket(s)</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
