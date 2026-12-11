<?php
/**
 * Panel del ticket "Reasignación de equipo": barra de etapas, datos y la
 * acción que toca según la etapa y quién la ve.
 *
 * @var array<string, mixed> $r  ReasignacionService::deTicket + es_supervisor, puede_atender, agentes, jefe_sugerido, forms
 * @var int $ticketId
 * @var bool $esTi
 * @var bool $cerrado
 * @var array<string, string> $old
 */
use App\Services\ReasignacionService;

$etapa = (string) $r['etapa'];
$pasos = ReasignacionService::PASOS;
$actual = array_search($etapa === 'rechazado' ? 'autorizado' : $etapa, $pasos, true);
$v = static fn (string $k, string $def = ''): string => (string) ($old[$k] ?? $def);
$f = static fn (?string $d): string => $d ? fecha_mx($d) : '';
$base = '/tickets/' . $ticketId . '/reasignacion/';
?>
<div class="card border-0 shadow-sm mb-4" id="reasignacion">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-arrow-left-right me-1"></i>Reasignación de equipo</span>
        <span class="badge <?= $etapa === 'rechazado' ? 'text-bg-danger' : ($etapa === 'aceptado_geca' ? 'text-bg-success' : 'text-bg-primary') ?>"><?= e(ReasignacionService::ETAPAS[$etapa] ?? $etapa) ?></span>
    </div>
    <div class="card-body">
        <ol class="reasig-pasos list-unstyled d-flex flex-wrap gap-1 small mb-3" aria-label="Etapas">
            <?php foreach ($pasos as $i => $p):
                $esRechazo = $p === 'autorizado' && $etapa === 'rechazado';
                $clase = $esRechazo ? 'text-bg-danger' : ($i < $actual || $etapa === 'aceptado_geca' ? 'text-bg-success' : ($i === $actual ? 'text-bg-primary' : 'bg-body-tertiary text-body-secondary'));
                $texto = $esRechazo ? ReasignacionService::ETAPAS['rechazado'] : ReasignacionService::ETAPAS[$p]; ?>
                <li class="badge rounded-pill <?= $clase ?>" <?= $i === $actual ? 'aria-current="step"' : '' ?>>
                    <?php if ($i < $actual || $etapa === 'aceptado_geca'): ?><i class="bi bi-check-lg"></i><?php elseif ($esRechazo): ?><i class="bi bi-x-lg"></i><?php endif; ?>
                    <?= $i + 1 ?>. <?= e($texto) ?>
                </li>
            <?php endforeach; ?>
        </ol>

        <dl class="row small mb-0">
            <dt class="col-sm-4">Usuario que recibe</dt><dd class="col-sm-8"><?= e($r['nuevo_nombre']) ?> (<?= e($r['nuevo_ficha']) ?>)<?= $r['nuevo_email'] ? ' · ' . e($r['nuevo_email']) : ' · <span class="text-danger">sin correo</span>' ?></dd>
            <?php if ($r['serie']): ?>
                <dt class="col-sm-4">Equipo</dt><dd class="col-sm-8"><a class="font-monospace" href="<?= e(url('/ti/equipos/' . (int) $r['equipo_id'])) ?>"><?= e($r['serie']) ?></a> <?= e(trim($r['equipo_tipo'] . ' ' . $r['equipo_marca'] . ' ' . $r['equipo_modelo'])) ?></dd>
                <dt class="col-sm-4">Lo tiene hoy</dt><dd class="col-sm-8"><?= $r['anterior_nombre'] ? e($r['anterior_nombre'] . ' (' . $r['anterior_ficha'] . ')') : 'Sin resguardante' ?></dd>
            <?php endif; ?>
            <?php if ($r['jefe_email']): ?>
                <dt class="col-sm-4">Jefe que autoriza</dt><dd class="col-sm-8"><?= e($r['jefe_nombre'] ?: $r['jefe_ficha']) ?> · <?= e($r['jefe_email']) ?>
                    <?php if ($etapa === 'esperando_jefe'): ?><span class="text-body-secondary">— enviado <?= e($f($r['solicitado_jefe_en'])) ?><?= (int) $r['recordatorios'] > 0 ? ' · ' . (int) $r['recordatorios'] . ' recordatorio(s)' : '' ?></span><?php endif; ?></dd>
            <?php endif; ?>
            <?php if ($r['respondido_en']): ?>
                <dt class="col-sm-4">Respuesta del jefe</dt><dd class="col-sm-8"><strong class="<?= $r['respuesta'] === 'autorizado' ? 'text-success' : 'text-danger' ?>"><?= $r['respuesta'] === 'autorizado' ? 'Autorizó' : 'No autorizó' ?></strong> el <?= e($f($r['respondido_en'])) ?><?= $r['respuesta_motivo'] ? ' — ' . e($r['respuesta_motivo']) : '' ?></dd>
            <?php endif; ?>
            <?php if ($r['formulario_enviado_en']): ?><dt class="col-sm-4">Formulario</dt><dd class="col-sm-8">Enviado por <?= e($r['formulario_nombre']) ?> el <?= e($f($r['formulario_enviado_en'])) ?></dd><?php endif; ?>
            <?php if ($r['verificado_en']): ?><dt class="col-sm-4">Verificado</dt><dd class="col-sm-8">Por <?= e($r['verifico_nombre']) ?> el <?= e($f($r['verificado_en'])) ?> (evidencia en el seguimiento, nota interna)</dd><?php endif; ?>
            <?php if ($r['folio_geca']): ?><dt class="col-sm-4">GECA</dt><dd class="col-sm-8">Folio <span class="font-monospace"><?= e($r['folio_geca']) ?></span>, capturó <?= e($r['capturo_nombre']) ?> el <?= e($f($r['capturado_en'])) ?></dd><?php endif; ?>
            <?php if ($r['aceptado_en']): ?><dt class="col-sm-4">Aceptado en GECA</dt><dd class="col-sm-8"><?= e(fecha_mx((string) $r['aceptado_en'], false)) ?></dd><?php endif; ?>
        </dl>

        <?php if ($esTi && !$cerrado): ?>
            <hr>
            <?php if (in_array($etapa, ['solicitado', 'esperando_jefe', 'rechazado'], true)): ?>
                <?php if ($r['es_supervisor']): ?>
                    <form method="post" action="<?= e(url($base . 'jefe')) ?>" class="needs-loading">
                        <?= csrf_field() ?>
                        <div class="fw-semibold small mb-2"><?= $etapa === 'solicitado' ? 'Pedir autorización al jefe' : 'Reenviar la solicitud de autorización' ?></div>
                        <div class="row g-2">
                            <div class="col-sm-6"><label class="form-label small mb-0" for="rs_serie">Serie del equipo a asignar</label>
                                <input class="form-control form-control-sm font-monospace" id="rs_serie" name="serie" maxlength="60" required value="<?= e($v('serie', (string) $r['serie'])) ?>"></div>
                            <div class="col-sm-6"><label class="form-label small mb-0" for="rs_agente">Agente que lo atenderá</label>
                                <select class="form-select form-select-sm" id="rs_agente" name="agente_id" required>
                                    <option value="">Elige…</option>
                                    <?php foreach ($r['agentes'] as $a): $selA = $v('agente_id', (string) ($r['agente_asignado_id'] ?? '')); ?>
                                        <option value="<?= (int) $a['id'] ?>" <?= $selA === (string) $a['id'] ? 'selected' : '' ?>><?= e($a['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </select></div>
                            <div class="col-sm-4"><label class="form-label small mb-0" for="rs_jefe">Ficha del jefe</label>
                                <input class="form-control form-control-sm font-monospace" id="rs_jefe" name="jefe_ficha" maxlength="20" required value="<?= e($v('jefe_ficha', $r['jefe_sugerido']['ficha'])) ?>"></div>
                            <div class="col-sm-8"><label class="form-label small mb-0" for="rs_jefe_email">Correo del jefe</label>
                                <input class="form-control form-control-sm" id="rs_jefe_email" name="jefe_email" type="email" maxlength="150" value="<?= e($v('jefe_email', $r['jefe_sugerido']['email'])) ?>" placeholder="nombre@pemex.com"></div>
                            <div class="col-12"><label class="form-label small mb-0" for="rs_motivo">Motivo</label>
                                <textarea class="form-control form-control-sm" id="rs_motivo" name="motivo" rows="2" maxlength="5000" required><?= e((string) $r['motivo']) ?></textarea></div>
                        </div>
                        <div class="form-text">Se envía la plantilla «Reasignación de equipo: autorización del jefe» con los botones <strong>Autorizo</strong> / <strong>No autorizo</strong>. Si no responde, se le recuerda a los 2 y 4 días.</div>
                        <button class="btn btn-sm btn-primary mt-2" type="submit"><i class="bi bi-send me-1"></i><?= $etapa === 'solicitado' ? 'Enviar al jefe' : 'Reenviar al jefe' ?></button>
                    </form>
                <?php else: ?>
                    <p class="small text-body-secondary mb-0"><i class="bi bi-hourglass-split me-1"></i><?= $etapa === 'esperando_jefe' ? 'Esperando la respuesta del jefe.' : 'El supervisor de la instalación pide la autorización al jefe y asigna al agente.' ?></p>
                <?php endif; ?>
            <?php elseif (in_array($etapa, ['autorizado', 'formulario_enviado'], true) && $r['puede_atender']): ?>
                <form method="post" action="<?= e(url($base . 'formulario')) ?>" class="needs-loading mb-3"<?= $etapa === 'formulario_enviado' ? ' data-confirm="¿Enviar otra vez el formulario al usuario?"' : '' ?>>
                    <?= csrf_field() ?>
                    <button class="btn btn-sm <?= $etapa === 'autorizado' ? 'btn-primary' : 'btn-outline-secondary' ?>" type="submit"><i class="bi bi-envelope-paper me-1"></i><?= $etapa === 'autorizado' ? 'Enviar formulario al usuario' : 'Reenviar formulario' ?></button>
                    <span class="form-text ms-1">Plantilla «Reasignación de equipo: formulario del usuario» con el <a href="<?= e($r['forms']) ?>" target="_blank" rel="noopener">formulario</a>.</span>
                </form>
                <?php if ($etapa === 'formulario_enviado'): ?>
                    <form method="post" action="<?= e(url($base . 'verificar')) ?>" enctype="multipart/form-data" class="needs-loading">
                        <?= csrf_field() ?>
                        <div class="fw-semibold small mb-1">Verificar respuesta y firma</div>
                        <input class="form-control form-control-sm mb-2" type="file" name="evidencia[]" multiple required aria-label="Evidencia">
                        <input class="form-control form-control-sm mb-2" name="nota" maxlength="1000" placeholder="Nota (opcional): qué se revisó">
                        <div class="form-text mb-2">Evidencia <strong>obligatoria</strong>: respuesta del formulario (PDF o captura), firma, etc. Queda como nota interna.</div>
                        <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-patch-check me-1"></i>Marcar verificado</button>
                    </form>
                <?php endif; ?>
            <?php elseif ($etapa === 'verificado' && $r['puede_atender']): ?>
                <form method="post" action="<?= e(url($base . 'geca')) ?>" class="needs-loading d-flex flex-wrap gap-2 align-items-end">
                    <?= csrf_field() ?>
                    <div><label class="form-label small mb-0" for="rs_folio">Folio del resguardo en el GECA</label>
                        <input class="form-control form-control-sm font-monospace" id="rs_folio" name="folio_geca" maxlength="40" required></div>
                    <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-database-check me-1"></i>Capturado en GECA</button>
                </form>
            <?php elseif ($etapa === 'capturado_geca'): ?>
                <p class="small text-body-secondary mb-0"><i class="bi bi-hourglass-split me-1"></i>Falta que el usuario acepte la propuesta en el GECA (CSD o a mano). El ticket se cierra solo cuando la carga del GECA trae el equipo a su nombre con fecha de aceptación.</p>
            <?php elseif (!$r['puede_atender']): ?>
                <p class="small text-body-secondary mb-0">Lo atiende <?= e($r['agente_nombre'] ?? 'el agente asignado') ?>.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
