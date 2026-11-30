-- =====================================================================
-- Migración: la lista de equipos de una tarea acepta series que no están
-- en el inventario y guarda los datos del Excel de cada una.
-- Aplicar DESPUÉS de 2026-12-07_equipos_contrato.sql, UNA sola vez, desde
-- phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "Duplicate column name", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE tarea_equipos
    ADD COLUMN serie VARCHAR(60) NULL AFTER equipo_id,
    ADD COLUMN datos VARCHAR(1000) NULL AFTER serie,
    MODIFY COLUMN equipo_id INT UNSIGNED NULL,
    ADD INDEX idx_teq_equipo (equipo_id);

UPDATE tarea_equipos te JOIN equipos e ON e.id = te.equipo_id SET te.serie = e.serie WHERE te.serie IS NULL;

ALTER TABLE tarea_equipos
    ADD UNIQUE KEY uk_tarea_serie (tarea_id, serie),
    DROP INDEX uk_tarea_equipo;
