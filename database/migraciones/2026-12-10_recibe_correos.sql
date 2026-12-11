-- =====================================================================
-- Migración: el trabajador puede no recibir correos (lo indica TI al
-- levantarle el ticket en la Mesa, en Nuevo ticket o al editarlo).
-- Aplicar DESPUÉS de 2026-12-09_mesa_tickets.sql, UNA sola vez,
-- desde phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "Duplicate column name", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE usuarios
    ADD COLUMN recibe_correos TINYINT(1) NOT NULL DEFAULT 1 AFTER celular;
