<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Services\VersionService;

/** Gestión › Versiones (solo Admin TI): versión instalada, historial y notas. */
final class VersionController extends Controller
{
    public function index(): void
    {
        $this->requireRole(['admin_ti']);
        $svc = new VersionService(Database::getInstance());
        $svc->registrarSiCambio();
        $this->view('versiones/index', [
            'title'     => 'Versiones',
            'actual'    => VersionService::actual(),
            'historial' => array_reverse($svc->historial()),
            'notas'     => VersionService::notas(),
        ]);
    }
}
