<?php
/**
 * Opciones del selector de equipo: cada equipo y, debajo, sus monitores
 * casados (en el GECA viven dentro de la computadora como monitor 1/2) con
 * su serie. Cada opción lleva data-comp (equipo | monitor_1 | monitor_2) para
 * marcar el componente con falla (assets/js/app.js, select[data-sync-componente]).
 *
 * @var list<array<string, mixed>> $equipos
 * @var int $sel equipo elegido
 * @var string $comp componente elegido
 * @var (callable(array<string, mixed>): string)|null $attrs atributos extra por equipo (ya escapados)
 * @var bool $marcas ★ Principal / (no vigente)
 */
$attrs ??= null;
$marcas ??= false;
foreach ($equipos as $eq):
    $extra = $attrs !== null ? ' ' . $attrs($eq) : '';
    $esEste = (int) $eq['id'] === (int) $sel;
    $tipoEq = !empty($eq['tipo_componente']) ? tipo_equipo((string) $eq['tipo_componente']) : 'Equipo'; ?>
    <option value="<?= e($eq['id']) ?>" data-comp="equipo"<?= $extra ?> <?= $esEste && !in_array($comp, ['monitor_1', 'monitor_2'], true) ? 'selected' : '' ?>><?= e($tipoEq . ' · ' . $eq['serie'] . ' — ' . trim(($eq['marca'] ?? '') . ' ' . ($eq['modelo'] ?? ''))) ?><?= $marcas && (int) ($eq['es_principal'] ?? 0) === 1 ? ' ★ Principal' : '' ?><?= $marcas && (int) ($eq['vigente_en_geca'] ?? 1) === 0 ? ' (no vigente)' : '' ?></option>
    <?php foreach ([1, 2] as $n): if (empty($eq['serie_monitor' . $n])) { continue; } ?>
        <option value="<?= e($eq['id']) ?>" data-comp="monitor_<?= $n ?>"<?= $extra ?> <?= $esEste && $comp === 'monitor_' . $n ? 'selected' : '' ?>>&nbsp;&nbsp;↳ Monitor <?= $n ?> · <?= e($eq['serie_monitor' . $n] . ' — ' . trim(($eq['marca_monitor' . $n] ?? '') . ' ' . ($eq['modelo_monitor' . $n] ?? ''))) ?> (de <?= e($tipoEq . ' ' . $eq['serie']) ?>)</option>
    <?php endforeach; ?>
<?php endforeach;
