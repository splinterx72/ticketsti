<?php
/**
 * @var array<string, mixed> $tarea
 * @var list<array{id: int, nombre: string, prestado: bool}> $agentes  agentes de sus instalaciones que aún no están en la tarea
 * @var bool $conLista
 * @var list<array{id: int, nombre: string}> $categorias
 * @var array<string, string> $old
 */
$t = $tarea;
$v = static fn (string $k, string $def) => (string) ($old[$k] ?? $def);
$unidad = \App\Services\TareaService::unidad($t);
$tieneLista = $t['lista'] !== [];
$admiteLista = $conLista && ($tieneLista || $t['meta_unidad'] === null || $t['meta_unidad'] === 'equipos');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
    <div>
        <div class="small text-body-secondary font-monospace"><?= e($t['folio']) ?></div>
        <h1 class="h4 mb-0"><i class="bi bi-pencil me-1"></i>Modificar tarea</h1>
    </div>
    <a href="<?= e(url('/tareas/' . (int) $t['id'])) ?>" class="btn btn-link"><i class="bi bi-arrow-left me-1"></i>Volver a la tarea</a>
</div>
<p class="small text-body-secondary">Lo ya reportado, intervenido o aceptado no cambia. Si agregas carga, quien ya había hecho el cierre vuelve a "En proceso" y el aviso del 100 % se envía de nuevo cuando corresponda.</p>

<form method="post" action="<?= e(url('/tareas/' . (int) $t['id'] . '/editar')) ?>" class="needs-loading" novalidate>
    <?= csrf_field() ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-semibold">Datos</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="titulo" class="form-label fw-semibold">Título</label>
                        <input type="text" class="form-control" id="titulo" name="titulo" maxlength="180" required value="<?= e($v('titulo', (string) $t['titulo'])) ?>">
                    </div>
                    <div class="mb-3">
                        <label for="instrucciones" class="form-label fw-semibold">Instrucciones</label>
                        <textarea class="form-control" id="instrucciones" name="instrucciones" rows="5" maxlength="5000" required><?= e($v('instrucciones', (string) $t['instrucciones'])) ?></textarea>
                    </div>
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label for="entrega_en" class="form-label fw-semibold">Fecha y hora de entrega</label>
                            <input type="datetime-local" class="form-control" id="entrega_en" name="entrega_en" required value="<?= e($v('entrega_en', date('Y-m-d\TH:i', (int) strtotime((string) $t['entrega_en'])))) ?>">
                        </div>
                        <div class="col-sm-6">
                            <label for="prioridad" class="form-label fw-semibold">Prioridad</label>
                            <select class="form-select" id="prioridad" name="prioridad">
                                <?php foreach (\App\Services\Catalog::PRIORIDADES as $k => $label): ?>
                                    <option value="<?= e($k) ?>" <?= $v('prioridad', (string) $t['prioridad']) === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-semibold">Agentes</div>
                <div class="card-body">
                    <div class="small mb-2"><span class="text-body-secondary">Ya asignados:</span>
                        <?= e(implode(', ', array_map(static fn (array $a): string => $a['agente_nombre'], $t['asignaciones']))) ?></div>
                    <?php if ($agentes === []): ?>
                        <div class="small text-body-secondary">No hay más agentes en tus instalaciones para agregar.</div>
                    <?php else: ?>
                        <span class="form-label small fw-semibold d-block mb-1">Agregar</span>
                        <?php foreach ($agentes as $a): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="agentes[]" value="<?= e($a['id']) ?>" id="ag<?= e($a['id']) ?>">
                                <label class="form-check-label" for="ag<?= e($a['id']) ?>"><?= e($a['nombre']) ?><?php if ($a['prestado']): ?> <span class="badge text-bg-info">Prestado</span><?php endif; ?></label>
                            </div>
                        <?php endforeach; ?>
                        <div class="form-text">Les llega un correo con la tarea.</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-square me-1"></i>Más carga de trabajo</div>
                <div class="card-body">
                    <?php if ($tieneLista || $admiteLista): ?>
                        <p class="small mb-2"><?= $tieneLista ? 'La lista tiene <strong>' . e(count($t['lista'])) . '</strong> equipos. Agrega más (los que ya están se omiten):' : 'Agrega equipos para que la tarea tenga lista (la meta pasa a ser el número de equipos):' ?></p>
                        <label class="form-label small fw-semibold mb-1" for="equipos_series">Series</label>
                        <textarea class="form-control font-monospace mb-2" id="equipos_series" name="equipos_series" rows="3" spellcheck="false" placeholder="5CG1234XYZ"><?= e($old['equipos_series'] ?? '') ?></textarea>
                        <label class="form-label small fw-semibold mb-1" for="equipos_fichas">Fichas <span class="fw-normal text-body-secondary">(todos sus equipos vigentes)</span></label>
                        <textarea class="form-control font-monospace" id="equipos_fichas" name="equipos_fichas" rows="2" spellcheck="false"><?= e($old['equipos_fichas'] ?? '') ?></textarea>
                        <div class="border rounded-3 p-2 mt-2 bg-body-tertiary">
                            <span class="form-label small fw-semibold d-block mb-1">¿Generar una orden de servicio por cada equipo nuevo?</span>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="generar_tickets" value="si" id="ge_si" <?= ($old['generar_tickets'] ?? '') === 'si' ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="ge_si">Sí, una por equipo nuevo, repartidas entre los agentes</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="generar_tickets" value="no" id="ge_no" <?= ($old['generar_tickets'] ?? '') === 'no' ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="ge_no">No</label>
                            </div>
                            <?php if ($categorias !== []): ?>
                                <label class="form-label small mb-1 mt-1" for="cat_ed">Categoría de las órdenes</label>
                                <select class="form-select form-select-sm" id="cat_ed" name="categoria_id">
                                    <?php foreach ($categorias as $c): ?><option value="<?= e($c['id']) ?>" <?= (int) ($old['categoria_id'] ?? 0) === $c['id'] ? 'selected' : '' ?>><?= e($c['nombre']) ?></option><?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!$tieneLista && $t['meta_unidad'] !== null): ?>
                        <div class="<?= $admiteLista ? 'mt-3 pt-3 border-top' : '' ?>">
                            <label class="form-label small fw-semibold" for="meta_cantidad"><?= $admiteLista ? 'O solo sube la meta por agente' : 'Meta por agente' ?> (<?= e($unidad) ?>)</label>
                            <input type="number" class="form-control" id="meta_cantidad" name="meta_cantidad" min="1" max="100000" value="<?= e($v('meta_cantidad', (string) ($t['meta_cantidad'] ?? ''))) ?>">
                            <div class="form-text">Súbela para dar más carga a cada agente.</div>
                        </div>
                    <?php endif; ?>
                    <?php if (!$admiteLista && $t['meta_unidad'] === null): ?>
                        <div class="small text-body-secondary">Esta tarea no tiene meta.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php if ($admiteLista): ?>
        <div class="mt-4">
            <?= partial('importador', [
                'modo' => 'clave', 'titulo' => 'Agregar equipos desde un Excel (por serie o por ficha)',
                'destinos' => [], 'sync' => ['serie' => 'equipos_archivo', 'ficha' => 'fichas_archivo'], 'old' => $old,
            ]) ?>
        </div>
    <?php endif; ?>
    <div class="d-flex justify-content-end gap-2 mt-4">
        <a class="btn btn-link" href="<?= e(url('/tareas/' . (int) $t['id'])) ?>">Cancelar</a>
        <button type="submit" class="btn btn-primary btn-lg"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span><i class="bi bi-check2 me-1"></i>Guardar cambios</button>
    </div>
</form>
