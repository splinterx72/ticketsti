<?php
/**
 * @var list<array{id: int, nombre: string, clave: string, mia: bool}> $instalaciones
 * @var list<array{id: int, nombre: string, clave: string, mia: bool}> $destinos  todas las activas (para levantar)
 * @var int $sel
 * @var string $q
 * @var list<array<string, mixed>> $resultados
 * @var array<string, mixed>|null $trabajador
 * @var list<array<string, mixed>> $equipos
 * @var list<array<string, mixed>> $catalogo
 * @var list<array{id: int, nombre: string}> $categorias
 * @var list<array{id: int, nombre: string, insts: string}> $asignables  personal de TI con sus instalaciones ("*" = todas)
 * @var array{email: string, telefono_ext: string, registrado: bool, recibe: bool} $contacto
 * @var list<array<string, mixed>> $levantados  abiertos que levanté (cualquier instalación)
 * @var array{espera: list<array<string, mixed>>, atencion: list<array<string, mixed>>, cerrados: list<array<string, mixed>>} $fila
 * @var bool $exigeRemedy
 * @var array<string, mixed> $authUser
 * @var array<string, string> $old
 */
use App\Services\MesaService;

$v = static fn (string $k, string $def = ''): string => (string) ($old[$k] ?? $def);
$destino = (int) $v('mesa_instalacion_id', (string) ($sel ?: ($destinos[0]['id'] ?? 0)));
$instNombre = array_column($instalaciones, 'nombre', 'id')[$sel] ?? '';
$mios = array_values(array_filter($fila['atencion'], static fn (array $t): bool => (int) $t['agente_asignado_id'] === (int) $authUser['id']));
$otros = array_values(array_filter($fila['atencion'], static fn (array $t): bool => (int) $t['agente_asignado_id'] !== (int) $authUser['id']));
$canalIco = ['telefono' => 'bi-telephone', 'presencial' => 'bi-person', 'correo' => 'bi-envelope', 'teams' => 'bi-microsoft-teams', 'portal' => 'bi-globe'];
$turnoTxt = static fn (array $t): string => $t['turno'] ?: $t['folio'];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h4 mb-0"><i class="bi bi-telephone-inbound me-1"></i>Mesa de Tickets</h1>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <?php if (count($instalaciones) > 1): ?>
            <form method="get" action="<?= e(url('/mesa')) ?>" class="m-0">
                <select name="inst" class="form-select" aria-label="Instalación donde atiendo" data-autoenviar>
                    <?php foreach ($instalaciones as $i): ?><option value="<?= e($i['id']) ?>" <?= $i['id'] === $sel ? 'selected' : '' ?>><?= e($i['nombre']) ?></option><?php endforeach; ?>
                </select>
            </form>
        <?php elseif ($instNombre !== ''): ?>
            <span class="fw-semibold"><?= e($instNombre) ?></span>
        <?php endif; ?>
        <?php if ($sel > 0): ?>
            <form method="post" action="<?= e(url('/mesa/siguiente')) ?>" class="m-0">
                <?= csrf_field() ?>
                <input type="hidden" name="inst" value="<?= e($sel) ?>">
                <button class="btn btn-success btn-lg" type="submit" <?= $fila['espera'] === [] ? 'disabled' : '' ?>>
                    <i class="bi bi-skip-forward-fill me-1"></i>Tomar siguiente<?= $fila['espera'] !== [] ? ' (' . e($turnoTxt($fila['espera'][0])) . ')' : '' ?>
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($destinos === []): ?>
    <div class="alert alert-info">Aún no hay instalaciones dadas de alta. El Admin TI las crea en Supervisión › Ubicaciones.</div>
<?php else: ?>
<?php if ($instalaciones === []): ?>
    <div class="alert alert-info small">Puedes levantar tickets en cualquier instalación, pero aún no tienes instalación asignada para ver su fila. Tu supervisor te asigna en Supervisión › Agentes.</div>
<?php endif; ?>
<div class="row g-3 mb-4">
    <?php foreach ([[count($fila['espera']), 'En espera', 'bi-hourglass-split', 'warning'], [count($fila['atencion']), 'En atención', 'bi-tools', 'primary'],
                    [count($mios), 'Míos en atención', 'bi-person-check', 'info'], [count($fila['cerrados']), 'Resueltos hoy', 'bi-check-circle', 'success']] as [$n, $etq, $ico, $color]): ?>
        <div class="col-6 col-lg-3">
            <div class="card h-100 border-0 shadow-sm stat-card"><div class="card-body">
                <i class="bi <?= e($ico) ?> text-<?= e($color) ?> fs-4"></i>
                <div class="fs-3 fw-semibold mt-1"><?= e($n) ?></div>
                <div class="small text-body-secondary"><?= e($etq) ?></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <div class="col-xl-5">
        <div class="card border-0 shadow-sm" id="captura">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-plus-circle me-1"></i>Levantar ticket</div>
            <div class="card-body">
                <form method="get" action="<?= e(url('/mesa')) ?>" class="d-flex gap-2 mb-3">
                    <input type="hidden" name="inst" value="<?= e($sel) ?>">
                    <input class="form-control" name="q" value="<?= e($q !== '' ? $q : ($trabajador['ficha'] ?? '')) ?>" placeholder="Ficha, nombre o extensión del trabajador" aria-label="Buscar trabajador" autofocus>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i><span class="visually-hidden">Buscar</span></button>
                </form>

                <?php if ($trabajador === null): ?>
                    <?php if ($q !== '' && $resultados === []): ?>
                        <div class="small text-body-secondary">Sin coincidencias. Revisa la ficha o busca por nombre.</div>
                    <?php endif; ?>
                    <div class="list-group">
                        <?php foreach ($resultados as $r): ?>
                            <a class="list-group-item list-group-item-action" href="<?= e(url('/mesa?inst=' . $sel . '&u=' . (int) $r['id'] . '#captura')) ?>">
                                <span class="font-monospace fw-semibold"><?= e($r['ficha']) ?></span> · <?= e($r['nombre']) ?>
                                <span class="d-block small text-body-secondary"><?= e((int) $r['equipos']) ?> equipos<?= $r['telefono_ext'] ? ' · ext. ' . e($r['telefono_ext']) : '' ?><?= (int) $r['registrado'] === 1 ? '' : ' · sin cuenta activada' ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!empty($altaDisponible)):
                        $abrir = isset($_GET['alta']) || ($q !== '' && $resultados === []);
                        $fichaQ = preg_match('/^[\p{L}\p{N}._-]{2,20}$/u', $q) === 1 && preg_match('/\d/', $q) === 1 ? $q : '';
                        $nombreQ = $fichaQ === '' ? $q : ''; ?>
                        <details class="mt-3 border rounded-3 p-2"<?= $abrir ? ' open' : '' ?>>
                            <summary class="small fw-semibold">¿No aparece en el GECA? Registrarlo</summary>
                            <form method="post" action="<?= e(url('/mesa/trabajador')) ?>" class="mt-2 needs-loading">
                                <?= csrf_field() ?>
                                <input type="hidden" name="inst" value="<?= e($sel) ?>">
                                <div class="row g-2">
                                    <div class="col-5"><label class="form-label small mb-0" for="alta_ficha">Ficha</label>
                                        <input class="form-control form-control-sm" id="alta_ficha" name="alta_ficha" maxlength="20" value="<?= e($v('alta_ficha', $fichaQ)) ?>" placeholder="Vacía = provisional"></div>
                                    <div class="col-7"><label class="form-label small mb-0" for="alta_nombre">Nombre completo</label>
                                        <input class="form-control form-control-sm" id="alta_nombre" name="alta_nombre" maxlength="150" required value="<?= e($v('alta_nombre', $nombreQ)) ?>"></div>
                                    <div class="col-7"><label class="form-label small mb-0" for="alta_jefe">Jefe (opcional)</label>
                                        <input class="form-control form-control-sm" id="alta_jefe" name="alta_jefe" maxlength="150" value="<?= e($v('alta_jefe')) ?>"></div>
                                    <div class="col-5"><label class="form-label small mb-0" for="alta_ext">Extensión</label>
                                        <input class="form-control form-control-sm" id="alta_ext" name="alta_ext" maxlength="30" value="<?= e($v('alta_ext')) ?>"></div>
                                    <div class="col-12"><label class="form-label small mb-0" for="alta_email">Correo (opcional)</label>
                                        <input class="form-control form-control-sm" id="alta_email" name="alta_email" type="email" maxlength="150" value="<?= e($v('alta_email')) ?>"></div>
                                    <div class="col-12 form-check ms-1">
                                        <input class="form-check-input" type="checkbox" id="alta_recibe" name="alta_recibe" value="1"<?= ($old['alta_recibe'] ?? '1') !== '' ? ' checked' : '' ?>>
                                        <label class="form-check-label small" for="alta_recibe">Recibe correos de sus tickets</label>
                                    </div>
                                </div>
                                <div class="form-text">Queda como <strong>pendiente en GECA</strong>; cuando la carga semanal traiga su ficha se actualiza sola. Sin ficha se le asigna una provisional (EXT-…).</div>
                                <button class="btn btn-sm btn-primary mt-2" type="submit"><i class="bi bi-person-plus me-1"></i>Registrar y continuar</button>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="border rounded-3 p-2 mb-3 bg-body-tertiary small">
                        <div class="d-flex justify-content-between">
                            <span><span class="font-monospace fw-semibold"><?= e($trabajador['ficha']) ?></span> · <strong><?= e($trabajador['nombre']) ?></strong></span>
                            <a href="<?= e(url('/mesa?inst=' . $sel)) ?>">Cambiar</a>
                        </div>
                        <?php if ($trabajador['jefe_nombre']): ?><div class="text-body-secondary">Jefe: <?= e($trabajador['jefe_nombre']) ?></div><?php endif; ?>
                        <?php if ($dist = \App\Services\AltaTrabajadorService::distintivo($trabajador)): ?><span class="badge text-bg-warning mt-1"><i class="bi bi-exclamation-triangle me-1"></i><?= e($dist) ?></span><?php endif; ?>
                    </div>
                    <form method="post" action="<?= e(url('/mesa')) ?>" class="needs-loading" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="para_usuario_id" value="<?= e($trabajador['id']) ?>">
                        <label class="form-label small fw-semibold mb-1" for="mesa_instalacion_id">Instalación del ticket</label>
                        <select class="form-select form-select-sm mb-2" id="mesa_instalacion_id" name="mesa_instalacion_id" data-sync-instalacion="reportada_instalacion_id">
                            <?php foreach ([1 => 'Mis instalaciones', 0 => 'Otras instalaciones'] as $mia => $grupo):
                                $del = array_filter($destinos, static fn (array $i): bool => $i['mia'] === (bool) $mia);
                                if ($del === []) { continue; } ?>
                                <optgroup label="<?= e($grupo) ?>">
                                    <?php foreach ($del as $i): ?><option value="<?= e($i['id']) ?>" <?= $i['id'] === $destino ? 'selected' : '' ?>><?= e($i['nombre']) ?></option><?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>

                        <span class="form-label small fw-semibold d-block mb-1">Llegó por</span>
                        <div class="d-flex flex-wrap gap-1 mb-2">
                            <?php foreach (array_diff_key(MesaService::CANALES, ['portal' => true]) as $k => $label): ?>
                                <input type="radio" class="btn-check" name="canal" id="cn_<?= e($k) ?>" value="<?= e($k) ?>" <?= $v('canal', 'telefono') === $k ? 'checked' : '' ?>>
                                <label class="btn btn-sm btn-outline-primary" for="cn_<?= e($k) ?>"><i class="bi <?= e($canalIco[$k]) ?> me-1"></i><?= e($label) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-7"><input class="form-control form-control-sm" name="reporta_nombre" maxlength="150" value="<?= e($v('reporta_nombre')) ?>" placeholder="Quién llama (si no es el trabajador)" aria-label="Quién reporta"></div>
                            <div class="col-5"><input class="form-control form-control-sm" name="reporta_ext" maxlength="30" value="<?= e($v('reporta_ext')) ?>" placeholder="Su extensión" aria-label="Extensión de quien reporta"></div>
                        </div>
                        <?= partial('contacto_trabajador', ['contacto' => $contacto, 'old' => $old, 'chico' => true]) ?>

                        <div class="row g-2 mb-2">
                            <div class="col-sm-6">
                                <label class="form-label small fw-semibold mb-1" for="tipo_ticket">Tipo</label>
                                <select class="form-select form-select-sm" id="tipo_ticket" name="tipo_ticket">
                                    <?php foreach (['incidencia' => 'Incidencia', 'solicitud' => 'Orden de servicio / solicitud', 'garantia' => 'Garantía']
                                        + (\App\Services\ReasignacionService::disponible(\App\Config\Database::getInstance()) ? ['reasignacion' => 'Reasignación de equipo'] : []) as $k => $label): ?>
                                        <option value="<?= e($k) ?>" <?= $v('tipo_ticket', 'incidencia') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label small fw-semibold mb-1" for="prioridad">Prioridad</label>
                                <select class="form-select form-select-sm" id="prioridad" name="prioridad">
                                    <?php foreach (\App\Services\Catalog::PRIORIDADES as $k => $label): ?>
                                        <option value="<?= e($k) ?>" <?= $v('prioridad', 'media') === $k ? 'selected' : '' ?>><?= e($label) ?><?= $k === 'critica' ? ' (salta la fila)' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <?php if ($categorias !== []): ?>
                            <label class="form-label small fw-semibold mb-1" for="categoria_id">Categoría</label>
                            <select class="form-select form-select-sm mb-2" id="categoria_id" name="categoria_id" data-categoria>
                                <option value="">Elige…</option>
                                <?php foreach ($categorias as $c): ?><option value="<?= e($c['id']) ?>" data-descripcion="<?= e($c['descripcion'] ?? '') ?>" <?= (int) $v('categoria_id', '0') === $c['id'] ? 'selected' : '' ?>><?= e($c['nombre']) ?></option><?php endforeach; ?>
                            </select>
                            <div class="form-text mt-0 mb-2" data-categoria-descripcion></div>
                        <?php endif; ?>
                        <label class="form-label small fw-semibold mb-1" for="titulo">Título</label>
                        <input class="form-control form-control-sm mb-2" id="titulo" name="titulo" maxlength="180" value="<?= e($v('titulo')) ?>" placeholder="Ej. No enciende el monitor">
                        <label class="form-label small fw-semibold mb-1" for="descripcion">Qué reporta</label>
                        <textarea class="form-control form-control-sm mb-2" id="descripcion" name="descripcion" rows="3" maxlength="5000"><?= e($v('descripcion')) ?></textarea>

                        <label class="form-label small fw-semibold mb-1" for="equipo_id">Equipo</label>
                        <select class="form-select form-select-sm mb-1" id="equipo_id" name="equipo_id" data-sync-componente>
                            <?= partial('equipo_opciones', ['equipos' => $equipos, 'sel' => (int) $v('equipo_id', (string) ($equipos[0]['id'] ?? 0)), 'comp' => $v('componente_afectado', 'equipo'), 'marcas' => true]) ?>
                            <option value="0" <?= $equipos === [] || $v('equipo_id') === '0' ? 'selected' : '' ?>>Sin equipo / incidencia general</option>
                        </select>
                        <div class="d-flex flex-wrap gap-1 mb-2" role="group" aria-label="Componente">
                            <?php foreach (['equipo' => 'Equipo', 'monitor_1' => 'Monitor 1', 'monitor_2' => 'Monitor 2', 'general' => 'General'] as $k => $label): ?>
                                <input type="radio" class="btn-check" name="componente_afectado" id="cm_<?= e($k) ?>" value="<?= e($k) ?>" <?= $v('componente_afectado', $equipos !== [] ? 'equipo' : 'general') === $k ? 'checked' : '' ?>>
                                <label class="btn btn-sm btn-outline-primary" for="cm_<?= e($k) ?>"><?= e($label) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <details class="mb-2" <?= $v('reportada_ubicacion_fisica_id') !== '' ? 'open' : '' ?>>
                            <summary class="small fw-semibold">Ubicación física (opcional)</summary>
                            <div class="mt-2">
                                <?= partial('ubicacion_picker', [
                                    'catalogo' => $catalogo, 'prefijo' => 'reportada', 'requerido' => false, 'refPlaceholder' => 'Ej. cubículo 14',
                                    'sel' => ['instalacion_id' => $destino, 'ubicacion_fisica_id' => $v('reportada_ubicacion_fisica_id'), 'nivel_id' => $v('reportada_nivel_id'),
                                              'ala' => $v('reportada_ala'), 'referencia' => $v('reportada_referencia')],
                                ]) ?>
                            </div>
                        </details>
                        <label class="form-label small fw-semibold mb-1" for="asignar">Al guardar</label>
                        <select class="form-select form-select-sm mb-1" id="asignar" name="asignar" data-filtra-inst="mesa_instalacion_id">
                            <option value="fila" <?= $v('asignar', 'fila') === 'fila' ? 'selected' : '' ?>>Dejarlo en la fila (por turno)</option>
                            <option value="yo" <?= $v('asignar') === 'yo' ? 'selected' : '' ?>>Lo atiendo yo ahora</option>
                            <?php foreach ($asignables as $a): if ($a['id'] === (int) $authUser['id']) { continue; } ?>
                                <option value="<?= e($a['id']) ?>" data-inst="<?= e($a['insts']) ?>" <?= $v('asignar') === (string) $a['id'] ? 'selected' : '' ?>>Asignar a <?= e($a['nombre']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text mt-0 mb-3">Solo aparece el personal de TI de la instalación del ticket.</div>
                        <div class="d-grid"><button class="btn btn-primary" type="submit"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span><i class="bi bi-send me-1"></i>Levantar ticket</button></div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-xl-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><i class="bi bi-hourglass-split me-1"></i>Fila — en espera</span>
                <span class="small text-body-secondary">Críticos primero, luego los de días anteriores y por turno</span>
            </div>
            <?php if ($fila['espera'] === []): ?>
                <div class="card-body small text-body-secondary">No hay tickets en espera.</div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($fila['espera'] as $n => $t): $ayer = $t['turno_fecha'] !== null && $t['turno_fecha'] < date('Y-m-d'); ?>
                        <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2 <?= $n === 0 ? 'bg-success-subtle' : '' ?>">
                            <div class="me-auto">
                                <div><span class="turno"><?= e($turnoTxt($t)) ?></span>
                                    <?= $t['prioridad'] === 'critica' ? '<span class="badge text-bg-danger ms-1">Crítica</span>' : '' ?>
                                    <?= $ayer ? '<span class="badge text-bg-warning ms-1">De días anteriores</span>' : '' ?>
                                    <?= $n === 0 ? '<span class="badge text-bg-success ms-1">Siguiente</span>' : '' ?>
                                    <span class="small text-body-secondary ms-1"><i class="bi <?= e($canalIco[$t['canal'] ?? 'portal'] ?? 'bi-globe') ?>"></i> <?= e(hace($t['creado_en'])) ?></span>
                                </div>
                                <div class="small"><a href="<?= e(url('/tickets/' . (int) $t['id'])) ?>"><?= e($t['titulo']) ?></a></div>
                                <div class="small text-body-secondary"><?= e($t['ficha'] . ' · ' . $t['solicitante']) ?><?= $t['telefono_ext'] ? ' · ext. ' . e($t['telefono_ext']) : '' ?></div>
                            </div>
                            <form method="post" action="<?= e(url('/mesa/' . (int) $t['id'] . '/tomar')) ?>" class="m-0"
                                <?= $n > 0 ? 'data-confirm="Vas a tomar un ticket fuera de turno (el siguiente es ' . e($turnoTxt($fila['espera'][0])) . '). Quedará registrado. ¿Continuar?"' : '' ?>>
                                <?= csrf_field() ?>
                                <button class="btn btn-sm <?= $n === 0 ? 'btn-success' : 'btn-outline-secondary' ?>" type="submit">Tomar</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card border-0 shadow-sm mb-4" id="mios">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-person-check me-1"></i>Míos en atención</div>
            <?php if ($mios === []): ?>
                <div class="card-body small text-body-secondary">No tienes tickets en atención en esta instalación.</div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($mios as $t): ?>
                        <div class="list-group-item">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <div>
                                    <span class="turno"><?= e($turnoTxt($t)) ?></span> <a class="small" href="<?= e(url('/tickets/' . (int) $t['id'])) ?>"><?= e($t['titulo']) ?></a>
                                    <div class="small text-body-secondary"><?= e($t['ficha'] . ' · ' . $t['solicitante']) ?><?= $t['telefono_ext'] ? ' · ext. ' . e($t['telefono_ext']) : '' ?> · <?= e($t['estado']) ?></div>
                                </div>
                            </div>
                            <form method="post" action="<?= e(url('/mesa/' . (int) $t['id'] . '/cerrar')) ?>" class="d-flex gap-2 mt-2">
                                <?= csrf_field() ?>
                                <input class="form-control form-control-sm" name="solucion" maxlength="3000" required placeholder="Solución (la ve el trabajador)" aria-label="Solución">
                                <?php if ($exigeRemedy && (string) ($t['folio_remedy'] ?? '') === ''): ?>
                                    <select class="form-select form-select-sm w-auto" name="folio_sistema" required aria-label="Sistema del folio">
                                        <option value="">Sistema</option>
                                        <?php foreach (\App\Services\TicketService::SISTEMAS_FOLIO as $k => $n): ?><option value="<?= e($k) ?>"><?= e($n) ?></option><?php endforeach; ?>
                                    </select>
                                    <input class="form-control form-control-sm w-auto" name="folio_remedy" maxlength="40" required placeholder="Folio" aria-label="Folio GLPI o Zammad">
                                <?php endif; ?>
                                <button class="btn btn-sm btn-outline-success text-nowrap" type="submit"><i class="bi bi-check2 me-1"></i>Resolver</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-tools me-1"></i>En atención por otros</div>
            <?php if ($otros === []): ?>
                <div class="card-body small text-body-secondary">Nadie más tiene tickets en atención.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($otros as $t): ?>
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span><span class="turno"><?= e($turnoTxt($t)) ?></span> <a href="<?= e(url('/tickets/' . (int) $t['id'])) ?>"><?= e($t['titulo']) ?></a>
                                <?= (int) $t['fuera_de_turno'] === 1 ? '<span class="badge text-bg-warning">fuera de turno</span>' : '' ?></span>
                            <span class="text-body-secondary text-nowrap"><?= e($t['agente']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <div class="card border-0 shadow-sm mb-4" id="levantados">
            <div class="card-header bg-white fw-semibold"><i class="bi bi-pencil-square me-1"></i>Levantados por mí (abiertos, cualquier instalación)</div>
            <?php if ($levantados === []): ?>
                <div class="card-body small text-body-secondary">No tienes tickets abiertos levantados por ti.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($levantados as $t): ?>
                        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                            <span><span class="turno"><?= e($turnoTxt($t)) ?></span> <a href="<?= e(url('/tickets/' . (int) $t['id'])) ?>"><?= e($t['titulo']) ?></a>
                                <span class="text-body-secondary">· <?= e($t['solicitante']) ?></span></span>
                            <span class="text-body-secondary text-nowrap"><?= e($t['instalacion'] ?? 'Sin instalación') ?> · <?= e($t['agente'] ?? 'en espera') ?> · <?= e($t['estado']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <details class="card border-0 shadow-sm">
            <summary class="card-header bg-white fw-semibold"><i class="bi bi-check-circle me-1"></i>Resueltos hoy (<?= e(count($fila['cerrados'])) ?>)</summary>
            <ul class="list-group list-group-flush small">
                <?php foreach ($fila['cerrados'] as $t): ?>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span><span class="turno"><?= e($turnoTxt($t)) ?></span> <a href="<?= e(url('/tickets/' . (int) $t['id'])) ?>"><?= e($t['titulo']) ?></a></span>
                        <span class="text-body-secondary text-nowrap"><?= e($t['agente'] ?? '') ?> · <?= e(date('H:i', (int) strtotime((string) $t['cerrado_en']))) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    </div>
</div>
<?php endif; ?>
