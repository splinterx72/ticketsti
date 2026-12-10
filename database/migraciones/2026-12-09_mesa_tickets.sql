-- =====================================================================
-- Migración: Mesa de Tickets. Clave corta por instalación, turno del día
-- (KM45-DIC-10-007), canal por el que llegó, quién reporta y si se tomó
-- fuera de turno.
-- Aplicar DESPUÉS de 2026-12-08_tarea_equipos_archivo.sql, UNA sola vez,
-- desde phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "Duplicate column name", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE instalaciones
    ADD COLUMN clave VARCHAR(10) NULL AFTER ciudad;

ALTER TABLE tickets
    ADD COLUMN turno VARCHAR(30) NULL AFTER categoria_id,
    ADD COLUMN turno_fecha DATE NULL AFTER turno,
    ADD COLUMN turno_num SMALLINT UNSIGNED NULL AFTER turno_fecha,
    ADD COLUMN canal ENUM('portal', 'telefono', 'presencial', 'correo', 'teams') NULL AFTER turno_num,
    ADD COLUMN reporta_nombre VARCHAR(150) NULL AFTER canal,
    ADD COLUMN reporta_ext VARCHAR(30) NULL AFTER reporta_nombre,
    ADD COLUMN fuera_de_turno TINYINT(1) NOT NULL DEFAULT 0 AFTER reporta_ext,
    ADD INDEX idx_tickets_turno (instalacion_id, turno_fecha, turno_num);

-- Mesa de Tickets: consecutivo del día por instalación (turno KM45-DIC-10-007).
CREATE TABLE mesa_turnos (
    instalacion_id INT UNSIGNED NOT NULL,
    fecha DATE NOT NULL,
    ultimo SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (instalacion_id, fecha),
    CONSTRAINT fk_mturno_instalacion FOREIGN KEY (instalacion_id) REFERENCES instalaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
