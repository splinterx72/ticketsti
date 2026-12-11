<?php
/**
 * @var array<string, mixed> $ticket
 * @var array{id: int, ficha: string, nombre: string} $trab   trabajador (el del ticket o el de la ficha escrita)
 * @var list<array<string, mixed>> $equipos   equipos de ese trabajador
 * @var list<array<string, mixed>> $catalogo
 * @var array{email: string, telefono_ext: string, registrado: bool, recibe: bool} $contacto
 * @var array<string, string> $old
 */
use App\Services\MesaService;

$t = $ticket;
$v = static fn (string $k, mixed $def): string => (string) ($old[$k] ?? $def);
$editableTipo = in_array($t['tipo_ticket'], ['incidencia', 'solicitud', 'garantia'], true);
$mismoTrab = (int) $trab['id'] === (int) $t['usuario_solicitante_id'];
$equipoSel = (int) $v('equipo_id', $mismoTrab ? (string) ($t['equipo_id'] ?? 0) : '0');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
    <div>
        <div class="small text-body-secondary font-monospace"><?= e($t['folio']) ?><?= !empty($t['turno']) ? ' · ' . e($t['turno']) : '' ?></div>
        <h1 class="h4 mb-0"><i class="bi bi-pencil-square me-1"></i>Editar ticket</h1>
    </div>
    <a href="<?= e(url('/tickets/' . (int) $t['id'])) ?>" class="btn btn-link"><i class="bi bi-arrow-left me-1"></i>Volver al ticket</a>
</div>
<p class="small text-body-secondary">Cada cambio queda en el seguimiento del ticket. Estado, prioridad, agente y categoría se cambian en el panel del ticket.</p>

<form method="get" action="<?= e(url('/tickets/' . (int) $t['id'] . '/editar')) ?>" class="card border-0 shadow-sm mb-3" style="max-width: 36rem;">
    <div class="card-body d-flex flex-wrap gap-2 align-items-end">
        <div class="flex-grow-1">
            <label class="form-label small fw-semibold mb-1" for="ficha_b">Trabajador (ficha)</label>
            <input class="form-control font-monospace" id="ficha_b" name="ficha" maxlength="20" value="<?= e($trab['ficha']) ?>">
        </div>
        <button class="btn btn-outline-primary" type="submit">Cambiar trabajador</button>
        <div class="w-100 small"><?= e($trab['nombre']) ?><?= $mismoTrab ? '' : ' <span class="badge text-bg-warning">nuevo</span>' ?></div>
    </div>
</form>

<form method="post" action="<?= e(url('/tickets/' . (int) $t['id'] . '/editar')) ?>" class="needs-loading" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="ficha" value="<?= e($trab['ficha']) ?>">
    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="tipo_ticket">Tipo</label>
                        <?php if ($editableTipo): ?>
                            <select class="form-select" id="tipo_ticket" name="tipo_ticket">
                                <?php foreach (['incidencia' => 'Incidencia', 'solicitud' => 'Orden de servicio / solicitud', 'garantia' => 'Garantía'] as $k => $label): ?>
                                    <option value="<?= e($k) ?>" <?= $v('tipo_ticket', (string) $t['tipo_ticket']) === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <div><?= e(tipo_label((string) $t['tipo_ticket'])) ?> <span class="small text-body-secondary">(este tipo no se cambia)</span></div>
                        <?php endif; ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="titulo">Título</label>
                        <input class="form-control" id="titulo" name="titulo" maxlength="180" value="<?= e($v('titulo', (string) $t['titulo'])) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="descripcion">Descripción</label>
                        <textarea class="form-control" id="descripcion" name="descripcion" rows="6" maxlength="5000"><?= e($v('descripcion', (string) $t['descripcion'])) ?></textarea>
                    </div>
                    <div class="row g-2">
                        <div class="col-sm-4">
                            <label class="form-label small fw-semibold mb-1" for="canal">Llegó por</label>
                            <select class="form-select form-select-sm" id="canal" name="canal">
                                <option value="">—</option>
                                <?php foreach (MesaService::CANALES as $k => $label): ?><option value="<?= e($k) ?>" <?= $v('canal', (string) ($t['canal'] ?? '')) === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-5">
                            <label class="form-label small fw-semibold mb-1" for="reporta_nombre">Quién reportó <span class="fw-normal text-body-secondary">(si no fue el trabajador)</span></label>
                            <input class="form-control form-control-sm" id="reporta_nombre" name="reporta_nombre" maxlength="150" value="<?= e($v('reporta_nombre', (string) ($t['reporta_nombre'] ?? ''))) ?>">
                        </div>
                        <div class="col-sm-3">
                            <label class="form-label small fw-semibold mb-1" for="reporta_ext">Su ext.</label>
                            <input class="form-control form-control-sm" id="reporta_ext" name="reporta_ext" maxlength="30" value="<?= e($v('reporta_ext', (string) ($t['reporta_ext'] ?? ''))) ?>">
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-semibold">Contacto de <?= e($trab['nombre']) ?></div>
                <div class="card-body pb-1">
                    <?= partial('contacto_trabajador', ['contacto' => $contacto, 'old' => $old, 'chico' => true]) ?>
                </div>
            </div>
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-semibold">Equipo de <?= e($trab['nombre']) ?></div>
                <div class="card-body">
                    <select class="form-select mb-2" name="equipo_id" aria-label="Equipo">
                        <option value="0">Sin equipo / incidencia general</option>
                        <?php foreach ($equipos as $eq): ?>
                            <option value="<?= e($eq['id']) ?>" <?= (int) $eq['id'] === $equipoSel ? 'selected' : '' ?>><?= e(trim((tipo_equipo((string) ($eq['tipo_componente'] ?? '')) ? tipo_equipo((string) $eq['tipo_componente']) . ' · ' : '') . $eq['serie'] . ' — ' . ($eq['marca'] ?? '') . ' ' . ($eq['modelo'] ?? ''))) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="d-flex flex-wrap gap-1" role="group" aria-label="Componente">
                        <?php foreach (['equipo' => 'Equipo', 'monitor_1' => 'Monitor 1', 'monitor_2' => 'Monitor 2', 'general' => 'General'] as $k => $label): ?>
                            <input type="radio" class="btn-check" name="componente_afectado" id="ce_<?= e($k) ?>" value="<?= e($k) ?>" <?= $v('componente_afectado', (string) $t['componente_afectado']) === $k ? 'checked' : '' ?>>
                            <label class="btn btn-sm btn-outline-primary" for="ce_<?= e($k) ?>"><?= e($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-semibold">Ubicación física</div>
                <div class="card-body">
                    <?= partial('ubicacion_picker', [
                        'catalogo' => $catalogo, 'prefijo' => 'reportada', 'requerido' => false, 'refPlaceholder' => 'Ej. junto a la sala de juntas',
                        'sel' => ['instalacion_id' => $t['instalacion_id'], 'ubicacion_fisica_id' => $t['reportada_ubicacion_fisica_id'],
                                  'nivel_id' => $t['reportada_nivel_id'], 'ala' => $t['reportada_ala'], 'referencia' => $t['referencia']],
                    ]) ?>
                </div>
            </div>
        </div>
    </div>
    <div class="d-flex justify-content-end gap-2 mt-4">
        <a class="btn btn-link" href="<?= e(url('/tickets/' . (int) $t['id'])) ?>">Cancelar</a>
        <button type="submit" class="btn btn-primary btn-lg"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span><i class="bi bi-check2 me-1"></i>Guardar cambios</button>
    </div>
</form>
