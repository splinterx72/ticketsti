<?php
/**
 * @var array<string, mixed> $c
 * @var array{etapa: string, instalacion: int, q: string} $filtros
 * @var list<array<string, mixed>> $equipos
 * @var array<string, int> $conteo
 * @var int $total
 * @var list<array<string, mixed>> $documentos
 * @var list<array{id: int, nombre: string}> $instalaciones
 * @var bool $puedeTextos
 */
use App\Services\ContratoService;

[$estEtq, $estColor] = ContratoService::ESTADOS_CONTRATO[$c['estado']];
$vencido = $c['estado'] === 'vencido';
$renovado = $c['estado'] === 'renovado';
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
    <div>
        <div class="small text-body-secondary">Equipos x Contrato</div>
        <h1 class="h4 mb-1"><span class="font-monospace"><?= e($c['numero']) ?></span> · <?= e($c['empresa']) ?></h1>
        <div class="d-flex flex-wrap gap-2 align-items-center small">
            <span class="badge text-bg-<?= e($estColor) ?>"><?= e($estEtq) ?></span>
            <span><?= $c['inicio'] ? e(fecha_mx($c['inicio'], false)) . ' al ' : 'Hasta el ' ?><?= e(fecha_mx($c['fin'], false)) ?></span>
            <?php if ($renovado): ?><span>· Renovado con <a href="<?= e(url('/contratos/' . (int) $c['renovado_por_id'])) ?>" class="font-monospace"><?= e($c['renovado_por_numero']) ?></a></span><?php endif; ?>
            <?php foreach ($c['anteriores'] as $a): ?><span>· Renueva a <a href="<?= e(url('/contratos/' . (int) $a['id'])) ?>" class="font-monospace"><?= e($a['numero']) ?></a></span><?php endforeach; ?>
        </div>
        <?php if ($c['descripcion']): ?><div class="small text-body-secondary mt-1"><?= e($c['descripcion']) ?></div><?php endif; ?>
    </div>
    <a href="<?= e(url('/contratos')) ?>" class="btn btn-link"><i class="bi bi-arrow-left me-1"></i>Contratos</a>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
    <a class="badge rounded-pill text-decoration-none <?= $filtros['etapa'] === '' ? 'text-bg-dark' : 'text-bg-light border' ?>" href="<?= e(url('/contratos/' . (int) $c['id'] . '#equipos')) ?>">Todos <?= e($total) ?></a>
    <?php foreach (ContratoService::ETAPAS as $k => [$etq, $color, $ico]): if (empty($conteo[$k])) { continue; } ?>
        <a class="badge rounded-pill text-decoration-none <?= $filtros['etapa'] === $k ? 'text-bg-' . e($color) : 'text-bg-light border' ?>" href="<?= e(url('/contratos/' . (int) $c['id'] . '?etapa=' . $k . '#equipos')) ?>"><i class="bi <?= e($ico) ?> me-1"></i><?= e($etq) ?> <?= e($conteo[$k]) ?></a>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-xl-8" id="equipos">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white">
                <form method="get" action="<?= e(url('/contratos/' . (int) $c['id'])) ?>" class="d-flex flex-wrap gap-2 m-0">
                    <input type="hidden" name="etapa" value="<?= e($filtros['etapa']) ?>">
                    <select class="form-select form-select-sm w-auto" name="inst" aria-label="Instalación">
                        <option value="0">Todas las instalaciones</option>
                        <?php foreach ($instalaciones as $i): ?><option value="<?= e($i['id']) ?>" <?= $filtros['instalacion'] === (int) $i['id'] ? 'selected' : '' ?>><?= e($i['nombre']) ?></option><?php endforeach; ?>
                    </select>
                    <input class="form-control form-control-sm" style="max-width: 16rem;" name="q" value="<?= e($filtros['q']) ?>" placeholder="Serie, ficha, nombre o ubicación">
                    <button class="btn btn-sm btn-outline-primary" type="submit">Filtrar</button>
                </form>
            </div>
            <?php if ($equipos === []): ?>
                <div class="card-body small text-body-secondary">No hay equipos<?= $total > 0 ? ' con esos filtros' : '; agrégalos abajo o desde un Excel' ?>.</div>
            <?php else: ?>
                <div class="table-responsive" style="max-height: 30rem;">
                    <table class="table table-sm table-hover align-middle small mb-0">
                        <thead class="table-light" style="position: sticky; top: 0;">
                            <tr><th><input class="form-check-input" type="checkbox" aria-label="Marcar todos" data-marcar-todos="cequ"></th><th>Serie</th><th>Etapa</th><th>Equipo</th><th>Usuario</th><th>Ubicación</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($equipos as $q): [$etq, $color, $ico] = ContratoService::ETAPAS[$q['etapa_efectiva']]; ?>
                                <tr>
                                    <td><input class="form-check-input" type="checkbox" value="<?= e($q['id']) ?>" data-id-check="cequ" aria-label="Marcar <?= e($q['serie']) ?>"></td>
                                    <td class="font-monospace fw-semibold"><?php if ($q['equipo_id']): ?><a href="<?= e(url('/ti/equipos/' . (int) $q['equipo_id'])) ?>"><?= e($q['serie']) ?></a><?php else: ?><?= e($q['serie']) ?><?php endif; ?></td>
                                    <td>
                                        <span class="badge text-bg-<?= e($color) ?>"><i class="bi <?= e($ico) ?> me-1"></i><?= e($etq) ?></span>
                                        <?php if ($q['carta_folio']): ?><a class="d-block font-monospace" href="<?= e(url('/contratos/documento/' . (int) $q['carta_id'])) ?>"><?= e($q['carta_folio']) ?></a><?php endif; ?>
                                        <?php if ($q['pase_folio']): ?><a class="d-block font-monospace" href="<?= e(url('/contratos/documento/' . (int) $q['pase_id'])) ?>"><?= e($q['pase_folio']) ?></a><?php endif; ?>
                                    </td>
                                    <td><?= e(trim(($q['tipo'] ? tipo_equipo((string) $q['tipo']) . ' · ' : '') . ($q['marca'] ?? '') . ' ' . ($q['modelo'] ?? ''))) ?></td>
                                    <td><?= $q['ficha'] ? e($q['ficha'] . ($q['usuario_nombre'] ? ' · ' . $q['usuario_nombre'] : '')) : '<span class="text-body-secondary">—</span>' ?></td>
                                    <td><?= e(trim(($q['instalacion'] ?? '') . ($q['instalacion'] && $q['ubicacion'] ? ' · ' : '') . ($q['ubicacion'] ?? ''))) ?: '<span class="text-body-secondary">—</span>' ?></td>

                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <form method="post" action="<?= e(url('/contratos/' . (int) $c['id'] . '/accion')) ?>" class="card-footer bg-white" data-junta-ids="cequ">
                    <?= csrf_field() ?>
                    <input type="hidden" name="ids" value="">
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-4">
                            <label class="form-label small mb-1" for="accion">Con los marcados</label>
                            <select class="form-select form-select-sm" id="accion" name="accion" required data-accion-contrato>
                                <option value="">Elige…</option>
                                <option value="ubicar">Registrar ubicación</option>
                                <?php if ($vencido): ?>
                                    <option value="carta">Generar carta de baja</option>
                                    <option value="pase">Generar pase de salida</option>
                                    <option value="retirar">Marcar como retirados</option>
                                <?php endif; ?>
                                <option value="quitar">Quitar del contrato</option>
                            </select>
                        </div>
                        <div class="col-sm-3 d-none" data-solo-ubicar>
                            <label class="form-label small mb-1" for="instalacion_id">Instalación</label>
                            <select class="form-select form-select-sm" id="instalacion_id" name="instalacion_id">
                                <option value="0">—</option>
                                <?php foreach ($instalaciones as $i): ?><option value="<?= e($i['id']) ?>"><?= e($i['nombre']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-3 d-none" data-solo-ubicar>
                            <label class="form-label small mb-1" for="ubicacion">Dónde está</label>
                            <input class="form-control form-control-sm" id="ubicacion" name="ubicacion" maxlength="255" placeholder="Edificio, piso, área…">
                        </div>
                        <div class="col-sm-2 d-grid"><button class="btn btn-sm btn-primary" type="submit">Aplicar</button></div>
                    </div>
                    <div class="form-text"><?= $vencido ? 'El orden es: ubicar → carta de baja → pase de salida → retirado. Cada carta o pase ampara a todos los equipos marcados.' : 'Mientras el contrato esté vigente los equipos están en uso; al vencer sin renovarse aparecen las acciones de baja.' ?></div>
                </form>
            <?php endif; ?>
        </div>

        <?php if (!$renovado): ?>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-lg me-1"></i>Agregar equipos</div>
                <div class="card-body">
                    <form method="post" action="<?= e(url('/contratos/' . (int) $c['id'] . '/equipos')) ?>" class="mb-3">
                        <?= csrf_field() ?>
                        <label class="form-label small fw-semibold" for="lineas">Series <span class="fw-normal text-body-secondary">(una por línea; si existen en el inventario se completan tipo, modelo y usuario)</span></label>
                        <textarea class="form-control font-monospace" id="lineas" name="lineas" rows="4" spellcheck="false" placeholder="5CG1234XYZ&#10;5CG5678ABC"></textarea>
                        <div class="text-end mt-2"><button class="btn btn-primary btn-sm" type="submit">Agregar al contrato</button></div>
                    </form>
                    <?= partial('importador', [
                        'modo' => 'contrato', 'titulo' => 'O tráelos de un Excel (serie, ficha, tipo, marca, modelo, ubicación)',
                        'destinos' => ['lineas' => 'lineas'],
                    ]) ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="col-xl-4">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-file-earmark-text me-1"></i>Documentos</div>
            <?php if ($documentos === []): ?>
                <div class="card-body small text-body-secondary">Aún no hay cartas de baja ni pases de salida.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($documentos as $d): ?>
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span><a class="font-monospace" href="<?= e(url('/contratos/documento/' . (int) $d['id'])) ?>"><?= e($d['folio']) ?></a>
                                <span class="d-block text-body-secondary"><?= e($d['tipo'] === 'carta_baja' ? 'Carta de baja' : 'Pase de salida') ?> · <?= e((int) $d['equipos']) ?> equipos · <?= e(fecha_mx($d['creado_en'])) ?></span></span>
                            <a class="btn btn-sm btn-outline-secondary align-self-start" href="<?= e(url('/contratos/documento/' . (int) $d['id'])) ?>"><i class="bi bi-printer"></i><span class="visually-hidden">Imprimir</span></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <?php if (!$renovado): ?>
            <details class="card border-0 shadow-sm mb-4" id="renovar" <?= $c['estado'] === 'por_vencer' || $vencido ? 'open' : '' ?>>
                <summary class="card-header bg-white fw-semibold"><i class="bi bi-arrow-repeat me-1"></i>Renovar contrato</summary>
                <form method="post" action="<?= e(url('/contratos/' . (int) $c['id'] . '/renovar')) ?>" class="card-body" data-confirm="¿Renovar el contrato? Los equipos que no se han retirado pasarán al nuevo contrato.">
                    <?= csrf_field() ?>
                    <p class="small text-body-secondary">Si la empresa vuelve a rentar: registra el nuevo contrato y los equipos que no se han retirado pasan a él (en uso).</p>
                    <?= partial('contrato_campos', ['v' => ['empresa' => $c['empresa'], 'descripcion' => $c['descripcion']]]) ?>
                    <div class="text-end mt-2"><button class="btn btn-sm btn-primary" type="submit">Renovar</button></div>
                </form>
            </details>
        <?php endif; ?>

        <details class="card border-0 shadow-sm mb-4">
            <summary class="card-header bg-white fw-semibold"><i class="bi bi-pencil me-1"></i>Datos del contrato</summary>
            <form method="post" action="<?= e(url('/contratos/' . (int) $c['id'])) ?>" class="card-body">
                <?= csrf_field() ?>
                <?= partial('contrato_campos', ['v' => $c]) ?>
                <div class="text-end mt-2"><button class="btn btn-sm btn-primary" type="submit">Guardar</button></div>
            </form>
        </details>

        <?php if ($puedeTextos): $svc = new ContratoService(\App\Config\Database::getInstance()); ?>
            <details class="card border-0 shadow-sm" id="textos">
                <summary class="card-header bg-white fw-semibold"><i class="bi bi-card-text me-1"></i>Texto de la carta y del pase</summary>
                <form method="post" action="<?= e(url('/contratos/textos')) ?>" class="card-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="contrato" value="<?= e($c['id']) ?>">
                    <label class="form-label small fw-semibold" for="t_carta">Carta de baja</label>
                    <textarea class="form-control form-control-sm mb-2" id="t_carta" name="carta_baja" rows="5" maxlength="4000"><?= e($svc->texto('carta_baja')) ?></textarea>
                    <label class="form-label small fw-semibold" for="t_pase">Pase de salida</label>
                    <textarea class="form-control form-control-sm mb-2" id="t_pase" name="pase_salida" rows="4" maxlength="4000"><?= e($svc->texto('pase_salida')) ?></textarea>
                    <div class="form-text mb-2">Variables: {contrato} {empresa} {fin} {fecha} {lugar} {cantidad}. Vacío = texto de omisión. Aplica a documentos nuevos.</div>
                    <div class="text-end"><button class="btn btn-sm btn-primary" type="submit">Guardar textos</button></div>
                </form>
            </details>
        <?php endif; ?>
    </div>
</div>
