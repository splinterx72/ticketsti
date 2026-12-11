<?php /** @var bool $autoriza */ ?>
<div class="card border-0 shadow-sm">
    <div class="card-body p-4 text-center">
        <i class="bi <?= $autoriza ? 'bi-check-circle text-success' : 'bi-x-circle text-danger' ?> display-5"></i>
        <h2 class="h5 mt-2"><?= $autoriza ? 'Autorización registrada' : 'Respuesta registrada' ?></h2>
        <p class="mb-0 text-body-secondary"><?= $autoriza
            ? 'Gracias. Soporte TI continuará con la asignación del equipo y le enviará el formulario al usuario.'
            : 'Gracias. Avisamos al supervisor de TI que no autorizó la asignación.' ?></p>
    </div>
</div>
