-- =====================================================================
-- Migración: alta rápida de trabajadores que no vienen en el GECA
-- (Mesa de Tickets › "Registrarlo"). Quedan "pendientes en GECA" hasta
-- que la carga semanal trae su ficha.
-- Aplicar DESPUÉS de 2026-12-10_recibe_correos.sql, UNA sola vez,
-- desde phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "Duplicate column name", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE usuarios
    ADD COLUMN alta_ti_por INT UNSIGNED NULL AFTER recibe_correos,
    ADD COLUMN alta_ti_en DATETIME NULL AFTER alta_ti_por;
