<?php
/**
 * @var string $q
 * @var bool $renovados
 * @var list<array<string, mixed>> $contratos
 * @var array<string, string> $old
 */
use App\Services\ContratoService;

$tot = ['equipos' => 0, 'por_ubicar' => 0, 'ubicado' => 0, 'carta_baja' => 0, 'pase_salida' => 0, 'retirado' => 0];
foreach ($contratos as $c) {
    $tot['equipos'] += (int) $c['equipos'];
    $tot['por_ubicar'] += $c['estado'] === 'vencido' ? (int) $c['en_uso'] : 0;
    foreach (['ubicado', 'carta_baja', 'pase_salida', 'retirado'] as $k) {
        $tot[$k] += (int) $c[$k];
    }
}
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0"><i class="bi bi-file-earmark-ruled me-1"></i>Equipos x Contrato</h1>
</div>
<p class="small text-body-secondary">Equipos rentados o vendidos por contrato (aunque no estén en el GECA). Al vencer un contrato sin renovarse, sus equipos siguen: por ubicar → ubicado → carta de baja → pase de salida → retirado. Si la empresa vuelve a rentar, se renueva y los equipos pasan al nuevo contrato.</p>

<div class="row g-3 mb-4">
    <?php foreach ([['equipos', 'Equipos', 'bi-pc-display'], ['por_ubicar', 'Por ubicar', 'bi-search'], ['ubicado', 'Ubicados', 'bi-geo-alt'],
                    ['carta_baja', 'Con carta de baja', 'bi-file-earmark-text'], ['pase_salida', 'Con pase de salida', 'bi-box-arrow-right'], ['retirado', 'Retirados', 'bi-check-circle']] as [$k, $etq, $ico]): ?>
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card h-100 border-0 shadow-sm stat-card"><div class="card-body">
                <i class="bi <?= e($ico) ?> text-primary fs-4"></i>
                <div class="fs-3 fw-semibold mt-1"><?= e(number_format($tot[$k])) ?></div>
                <div class="small text-body-secondary"><?= e($etq) ?></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <form method="get" action="<?= e(url('/contratos')) ?>" class="d-flex flex-wrap gap-2 mb-2">
            <input class="form-control form-control-sm" style="max-width: 20rem;" name="q" value="<?= e($q) ?>" placeholder="Contrato, empresa, serie o ficha">
            <label class="form-check-label small d-flex align-items-center gap-1"><input class="form-check-input" type="checkbox" name="renovados" value="1" <?= $renovados ? 'checked' : '' ?>> Incluir renovados</label>
            <button class="btn btn-sm btn-primary" type="submit">Buscar</button>
        </form>
        <?php if ($contratos === []): ?>
            <div class="card border-0 shadow-sm"><div class="card-body small text-body-secondary">No hay contratos registrados.</div></div>
        <?php else: ?>
            <div class="list-group shadow-sm">
                <?php foreach ($contratos as $c): [$estEtq, $estColor] = ContratoService::ESTADOS_CONTRATO[$c['estado']];
                    $total = max(1, (int) $c['equipos']); $ret = (int) $c['retirado']; ?>
                    <a class="list-group-item list-group-item-action py-3" href="<?= e(url('/contratos/' . (int) $c['id'])) ?>">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <div>
                                <div class="fw-semibold"><span class="font-monospace"><?= e($c['numero']) ?></span> · <?= e($c['empresa']) ?></div>
                                <div class="small text-body-secondary"><?= $c['inicio'] ? e(fecha_mx($c['inicio'], false)) . ' al ' : 'Hasta el ' ?><?= e(fecha_mx($c['fin'], false)) ?> · <?= e(number_format((int) $c['equipos'])) ?> equipos</div>
                            </div>
                            <div class="text-end" style="min-width: 12rem;">
                                <span class="badge text-bg-<?= e($estColor) ?>"><?= e($estEtq) ?></span>
                                <?php if ($c['estado'] === 'vencido' && (int) $c['equipos'] > 0): ?>
                                    <div class="small mt-1"><?= e($ret) ?> de <?= e($c['equipos']) ?> retirados</div>
                                    <div class="progress" style="height: 6px;" role="progressbar" aria-label="Retirados" aria-valuenow="<?= e($ret) ?>" aria-valuemax="<?= e($total) ?>"><div class="progress-bar bg-success" style="width: <?= e(round($ret * 100 / $total)) ?>%"></div></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-4">
        <form method="post" action="<?= e(url('/contratos')) ?>" class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-lg me-1"></i>Nuevo contrato</div>
            <div class="card-body">
                <?= csrf_field() ?>
                <?= partial('contrato_campos', ['v' => $old]) ?>
            </div>
            <div class="card-footer bg-white text-end"><button class="btn btn-primary" type="submit">Registrar</button></div>
        </form>
    </div>
</div>
