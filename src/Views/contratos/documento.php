<?php
/**
 * Carta de baja o pase de salida (hoja carta, sin el layout del sistema).
 *
 * @var array<string, mixed> $d documento con 'datos'
 */
use App\Services\ContratoService;

$x = $d['datos'];
$esCarta = $d['tipo'] === 'carta_baja';
$titulo = $esCarta ? 'CARTA DE BAJA DE EQUIPO' : 'PASE DE SALIDA DE EQUIPO';
?>
<!doctype html>
<html lang="es-MX">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($d['folio'] . ' · ' . ($esCarta ? 'Carta de baja' : 'Pase de salida')) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= e(asset('css/formato.css')) ?>">
</head>
<body class="imprimir-cuerpo">
<div class="imprimir-barra">
    <a class="btn btn-sm btn-light" href="<?= e(url('/contratos/' . (int) $d['contrato_id'])) ?>">&larr; Volver</a>
    <span class="small text-body-secondary">Para PDF elige «Guardar como PDF», tamaño Carta y márgenes «Ninguno».</span>
    <button type="button" class="btn btn-sm btn-primary" data-imprimir>Imprimir / Guardar PDF</button>
</div>
<div class="hoja-scroll">
    <div class="hoja-carta">
        <div class="d-flex justify-content-between align-items-start">
            <div class="hoja-seccion">Contrato <?= e($x['contrato']) ?> · <?= e($x['empresa']) ?></div>
            <div class="text-end small">Folio <strong><?= e($d['folio']) ?></strong></div>
        </div>
        <hr class="hoja-linea">
        <h1 class="hoja-titulo"><?= e($titulo) ?></h1>
        <p class="hoja-lugar"><?= e(($x['lugar'] !== '' ? $x['lugar'] . ', a ' : '') . fecha_larga((string) $x['fecha'])) ?></p>
        <div class="hoja-politicas mb-3"><?= texto_multilinea(ContratoService::rellenar((string) $x['texto'], $x)) ?></div>
        <table class="hoja-tabla hoja-equipo mb-3">
            <thead><tr><th>#</th><th>Serie</th><th>Tipo</th><th>Marca / modelo</th><th>Usuario</th><th>Ubicación</th></tr></thead>
            <tbody>
                <?php foreach ($x['equipos'] as $i => $q): ?>
                    <tr>
                        <td><?= e($i + 1) ?></td>
                        <td><?= e($q['serie']) ?></td>
                        <td><?= e(tipo_equipo($q['tipo'])) ?></td>
                        <td><?= e(trim($q['marca'] . ' ' . $q['modelo'])) ?></td>
                        <td><?= e(trim($q['ficha'] . ' ' . $q['usuario'])) ?></td>
                        <td><?= e($q['ubicacion']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="small">Total de equipos: <strong><?= e(count($x['equipos'])) ?></strong></p>
        <table class="hoja-tabla mt-5" style="border: 0;">
            <tr>
                <?php foreach ($esCarta ? ['Elaboró (TI)', 'Vo. Bo.', 'Recibe (' . $x['empresa'] . ')'] : ['Autoriza', 'Entrega (TI)', 'Recibe (' . $x['empresa'] . ')'] as $firma): ?>
                    <td style="border: 0; width: 33%; text-align: center; padding-top: 14mm;"><div style="border-top: 1px solid #000; margin: 0 4mm;"></div><?= e($firma) ?><?= $firma === 'Elaboró (TI)' || $firma === 'Entrega (TI)' ? '<br>' . e($x['elaboro']) : '' ?></td>
                <?php endforeach; ?>
            </tr>
        </table>
    </div>
</div>
<script src="<?= e(asset('js/firma.js')) ?>"></script>
</body>
</html>
