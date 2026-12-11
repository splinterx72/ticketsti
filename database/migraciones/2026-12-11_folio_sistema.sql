-- =====================================================================
-- Migración: el folio externo del ticket ahora es de GLPI o de Zammad
-- (antes solo Remedy). Se guarda de qué sistema es (`tickets.folio_sistema`);
-- el folio sigue en `tickets.folio_remedy`. Los folios anteriores se conservan.
-- Aplicar UNA sola vez desde phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "Duplicate column name", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE tickets
    ADD COLUMN folio_sistema VARCHAR(10) NULL AFTER folio_remedy;
