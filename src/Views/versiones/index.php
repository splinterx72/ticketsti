<?php
/**
 * @var array{version: string, fecha: string} $actual
 * @var list<array{version: string, detectada_en: string}> $historial
 * @var array<string, array{fecha: string, cambios: list<string>, sql?: string}> $notas
 */
$vistas = array_column($historial, 'detectada_en', 'version');
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4 mb-0"><i class="bi bi-box-seam me-1"></i>Versiones</h1>
</div>
<div class="row g-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm mb-4 border-start border-success border-3">
            <div class="card-body">
                <div class="small text-body-secondary">Versión instalada</div>
                <div class="fs-3 fw-semibold font-monospace"><?= e($actual['version']) ?></div>
                <div class="small text-body-secondary">Paquete del <?= e(fecha_mx($actual['fecha'], false)) ?><?php if (isset($vistas[$actual['version']])): ?> · en el servidor desde el <?= e(fecha_mx($vistas[$actual['version']])) ?><?php endif; ?></div>
            </div>
        </div>
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Subidas a este servidor</div>
            <ul class="list-group list-group-flush small">
                <?php foreach ($historial as $h): ?>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span class="font-monospace"><?= e($h['version']) ?><?= $h['version'] === $actual['version'] ? ' <span class="badge text-bg-success">actual</span>' : '' ?></span>
                        <span class="text-body-secondary"><?= e(fecha_mx($h['detectada_en'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="card-body small text-body-secondary pt-2">Se registra la fecha en que el sistema vio cada versión por primera vez. Las subidas antes del 11-12-2026 no quedaron registradas.</div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Notas de las versiones</div>
            <ul class="list-group list-group-flush">
                <?php foreach ($notas as $ver => $n):
                    $estado = $ver === $actual['version'] ? ['Instalada', 'text-bg-success']
                        : (isset($vistas[$ver]) ? ['Subida antes', 'text-bg-secondary']
                        : (strnatcmp($ver, $actual['version']) < 0 ? ['Incluida', 'text-bg-light border'] : ['Pendiente de subir', 'text-bg-warning'])); ?>
                    <li class="list-group-item">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <span><span class="font-monospace fw-semibold"><?= e($ver) ?></span> <span class="small text-body-secondary">· <?= e(fecha_mx($n['fecha'], false)) ?></span></span>
                            <span class="badge <?= e($estado[1]) ?>"><?= e($estado[0]) ?></span>
                        </div>
                        <ul class="small mb-0 mt-1">
                            <?php foreach ($n['cambios'] as $c): ?><li><?= e($c) ?></li><?php endforeach; ?>
                        </ul>
                        <?php if (!empty($n['sql'])): ?>
                            <div class="small mt-1"><i class="bi bi-database me-1"></i>SQL: <code><?= e($n['sql']) ?></code></div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
</div>
