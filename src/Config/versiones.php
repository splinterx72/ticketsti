<?php

declare(strict_types=1);

/*
 * Notas de cada versión publicada (la más reciente primero). Se muestra en
 * Gestión › Versiones (solo Admin TI). "sql" = migración que había que importar.
 *
 * @return array<string, array{fecha: string, cambios: list<string>, sql?: string}>
 */
return [
    '2026.12.11-15' => ['fecha' => '2026-12-11', 'cambios' => [
        'Ticket tipo "Reasignación de equipo" con etapas: el supervisor pide la autorización al jefe (correo con botones Autorizo / No autorizo), el agente envía el formulario (Forms), verifica con evidencia y captura en el GECA; se cierra solo cuando la carga del GECA trae el equipo aceptado.',
        'Plantillas de correo del proceso (editables, no se borran), enlace del Forms en Gestión › Correo y Remedy, recordatorios al jefe a los 2 y 4 días, historial de reasignaciones en la ficha del equipo.',
    ], 'sql' => '2026-12-11_reasignacion.sql'],
    '2026.12.11-14' => ['fecha' => '2026-12-11', 'cambios' => [
        'Nuevo ticket: una ficha que no existe primero se avisa (por si se escribió mal) con botón "Registrarlo" que lleva al alta de la Mesa.',
    ]],
    '2026.12.11-13' => ['fecha' => '2026-12-11', 'cambios' => [
        'Nuevo ticket: si la ficha no existe lleva a la Mesa con "Registrarlo" abierto; enlace "¿No está en el GECA? Registrarlo".',
    ]],
    '2026.12.11-12' => ['fecha' => '2026-12-11', 'cambios' => [
        'Mesa: alta rápida de trabajadores que no vienen en el GECA ("Registrarlo"); quedan "pendientes en GECA" hasta que la carga trae su ficha. Sin ficha, provisional EXT-NNNNNN.',
    ], 'sql' => '2026-12-11_alta_trabajador.sql'],
    '2026.12.11-11' => ['fecha' => '2026-12-11', 'cambios' => [
        'Logo en los correos: uno general y uno por instalación (Gestión › Correo y Remedy).',
        'Gestión › Versiones: versión instalada, historial y notas de cada versión.',
    ]],
    '2026.12.11-10' => ['fecha' => '2026-12-11', 'cambios' => [
        'Ticket levantado por TI: la ficha completa va a todos los agentes y supervisores de la instalación, incluido quien lo levantó.',
    ]],
    '2026.12.11-9' => ['fecha' => '2026-12-11', 'cambios' => [
        'Los monitores casados aparecen con su serie en el selector de equipo (Nuevo ticket, Mesa y Editar ticket).',
    ]],
    '2026.12.11-8' => ['fecha' => '2026-12-11', 'cambios' => [
        'Correo a quien levanta el ticket con la ubicación física y el contacto del trabajador.',
    ]],
    '2026.12.11-7' => ['fecha' => '2026-12-11', 'cambios' => [
        'El distintivo del rol en el encabezado siempre se ve (solo se recorta el nombre).',
    ]],
    '2026.12.11-6' => ['fecha' => '2026-12-11', 'sql' => '2026-12-11_folio_sistema.sql', 'cambios' => [
        'Folio del ticket GLPI / Zammad con selector de sistema (ya no Remedy).',
    ]],
    '2026.12.11-5' => ['fecha' => '2026-12-11', 'cambios' => [
        'Borrar tickets por rango de fechas o todos (solo Admin TI).',
    ]],
    '2026.12.11-4' => ['fecha' => '2026-12-11', 'cambios' => [
        'Gestión TI del ticket: selector de instalación para pasarlo a otra y asignar solo a agentes y supervisores (sin cuentas de prueba).',
    ]],
    '2026.12.11-3' => ['fecha' => '2026-12-11', 'sql' => '2026-12-10_recibe_correos.sql', 'cambios' => [
        'Los compañeros de instalación ven los tickets que levanta uno; vista "Levantados por mí".',
        'Asignar solo al personal de la instalación o a uno mismo.',
        'Correo, extensión y "¿Recibe correos?" del trabajador al levantar o editar.',
    ]],
    '2026.12.11-2' => ['fecha' => '2026-12-11', 'cambios' => [
        'Todo TI levanta tickets a nombre de cualquier trabajador; nombre editable en cuentas de administración y prueba; distintivo del rol en el encabezado.',
    ]],
    '2026.12.11-1' => ['fecha' => '2026-12-11', 'cambios' => [
        'Levantar tickets en cualquier instalación; la fila muestra solo las propias.',
    ]],
    '2026.12.10-1' => ['fecha' => '2026-12-10', 'sql' => '2026-12-09_mesa_tickets.sql', 'cambios' => [
        'Mesa de Tickets: turno diario por instalación, fila con críticos primero, "Tomar siguiente", resolver rápido y editar ticket.',
    ]],
];
