<?php
/**
 * Selector de registros desde Excel/CSV: listado → "Seleccionados" → destino.
 *
 * @var string $modo      clave (serie o ficha → textareas) | contrato (columnas → líneas con tabulador)
 * @var string $titulo
 * @var array<string, string> $destinos  contrato: ['lineas' => id textarea]
 * @var array<string, string> $sync      clave: ['serie' => nombre del campo, 'ficha' => nombre del campo] — lo seleccionado se
 *                                       guarda solo en esos campos ocultos (serie⇥datos del archivo), sin botón extra
 * @var array<string, string> $old
 */
$sync ??= [];
?>
<div class="importador border rounded-3 p-3 bg-body-tertiary" data-importador data-modo="<?= e($modo) ?>"
     data-url="<?= e(url('/importar/hoja')) ?>" data-csrf="<?= e(\App\Core\Csrf::token()) ?>"
     <?php foreach ($destinos as $k => $id): ?>data-destino-<?= e($k) ?>="<?= e($id) ?>" <?php endforeach; ?>>
    <div class="fw-semibold mb-2"><i class="bi bi-file-earmark-spreadsheet me-1"></i><?= e($titulo) ?></div>
    <?php foreach ($sync as $tipo => $campo): ?>
        <textarea class="d-none" name="<?= e($campo) ?>" data-imp-sync="<?= e($tipo) ?>" aria-hidden="true" tabindex="-1"><?= e($old[$campo] ?? '') ?></textarea>
    <?php endforeach; ?>
    <?php if ($sync !== []): ?><div class="small text-success mb-2 d-none" data-imp-previos></div><?php endif; ?>
    <div class="d-flex flex-wrap gap-2 align-items-end">
        <div class="flex-grow-1">
            <label class="form-label small mb-1">Archivo Excel (.xlsx) o CSV</label>
            <input type="file" class="form-control form-control-sm" accept=".xlsx,.csv" data-imp-archivo>
        </div>
        <select class="form-select form-select-sm w-auto d-none" aria-label="Hoja" data-imp-hoja></select>
        <button type="button" class="btn btn-sm btn-outline-primary" data-imp-leer><i class="bi bi-upload me-1"></i>Leer archivo</button>
    </div>
    <div class="small text-danger mt-1" data-imp-error></div>

    <div class="d-none mt-3" data-imp-panel>
        <div class="row g-2 mb-2" data-imp-config></div>
        <div class="mb-2">
            <span class="form-label small mb-1 d-block">Columnas que ves en la lista <span class="text-body-secondary">(marca las que te sirvan, p. ej. el nombre del usuario)</span></span>
            <div class="d-flex flex-wrap gap-1" data-imp-ver></div>
        </div>
        <div class="row g-2 mb-2">
            <div class="col-sm-4">
                <label class="form-label small mb-1">Filtrar por columna <span class="text-body-secondary">(p. ej. Servicio)</span></label>
                <select class="form-select form-select-sm" data-imp-filtro-col><option value="">Sin filtro</option></select>
            </div>
            <div class="col-sm-4">
                <label class="form-label small mb-1">Valor</label>
                <div class="d-flex gap-1">
                    <select class="form-select form-select-sm" data-imp-filtro-val disabled><option value="">Todos</option></select>
                    <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" data-imp-quitar-filtro title="Quitar filtro y búsqueda">Quitar</button>
                </div>
            </div>
            <div class="col-sm-4">
                <label class="form-label small mb-1">Buscar</label>
                <input type="search" class="form-control form-control-sm" data-imp-buscar placeholder="Texto en cualquier columna">
            </div>
        </div>
        <div class="row g-3">
            <div class="col-lg-7">
                <div class="d-flex justify-content-between align-items-center mb-1 small">
                    <label class="form-check-label"><input class="form-check-input me-1" type="checkbox" data-imp-todos>Marcar todos los visibles</label>
                    <span data-imp-conteo></span>
                </div>
                <div class="table-responsive bg-white border rounded" style="max-height: 20rem;">
                    <table class="table table-sm table-hover small mb-0"><thead class="table-light" style="position: sticky; top: 0;" data-imp-thead></thead><tbody data-imp-tbody></tbody></table>
                </div>
                <button type="button" class="btn btn-sm btn-primary mt-2" data-imp-agregar>Agregar marcados <i class="bi bi-arrow-right"></i></button>
            </div>
            <div class="col-lg-5">
                <div class="d-flex justify-content-between align-items-center mb-1 small">
                    <span class="fw-semibold">Seleccionados (<span data-imp-nsel>0</span>)</span>
                    <button type="button" class="btn btn-sm btn-link text-danger p-0" data-imp-vaciar>Vaciar</button>
                </div>
                <ul class="list-group small bg-white" style="max-height: 20rem; overflow-y: auto;" data-imp-sel></ul>
                <?php if ($sync === []): ?>
                    <button type="button" class="btn btn-sm btn-success mt-2" data-imp-usar><i class="bi bi-check2 me-1"></i>Usar seleccionados</button>
                <?php else: ?>
                    <div class="small text-body-secondary mt-2"><i class="bi bi-info-circle me-1"></i>Los seleccionados entran a la tarea al guardarla, con los datos del archivo que ves en la lista.</div>
                <?php endif; ?>
                <div class="small text-success mt-1" data-imp-ok></div>
            </div>
        </div>
    </div>
</div>
