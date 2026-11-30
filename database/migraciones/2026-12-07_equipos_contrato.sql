-- =====================================================================
-- Migración: módulo Equipos x Contrato (contratos, sus equipos, cartas de
-- baja y pases de salida).
-- Aplicar DESPUÉS de 2026-12-06_tarea_equipos.sql, UNA sola vez, desde
-- phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "already exists", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

-- Equipos x Contrato: equipos rentados o vendidos por contrato (pueden no
-- estar en el GECA). Al vencer sin renovar: ubicar → carta de baja → pase de
-- salida → retirado. Si la empresa vuelve a rentar, se renueva el contrato.
CREATE TABLE contratos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    numero VARCHAR(60) NOT NULL UNIQUE,
    empresa VARCHAR(150) NOT NULL,
    descripcion VARCHAR(500) NULL,
    inicio DATE NULL,
    fin DATE NOT NULL,
    renovado_por_id INT UNSIGNED NULL,
    creado_por INT UNSIGNED NULL,
    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_contrato_renovado FOREIGN KEY (renovado_por_id) REFERENCES contratos(id) ON DELETE SET NULL,
    CONSTRAINT fk_contrato_creo FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cartas de baja y pases de salida (folio CB-/PS-AAAA-NNNNNN) con los datos
-- congelados de los equipos que ampara cada documento.
CREATE TABLE contrato_documentos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    folio VARCHAR(25) NOT NULL UNIQUE,
    contrato_id INT UNSIGNED NOT NULL,
    tipo ENUM('carta_baja', 'pase_salida') NOT NULL,
    datos MEDIUMTEXT NOT NULL,
    creado_por INT UNSIGNED NULL,
    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cdoc_contrato FOREIGN KEY (contrato_id) REFERENCES contratos(id) ON DELETE CASCADE,
    CONSTRAINT fk_cdoc_creo FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contrato_equipos (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contrato_id INT UNSIGNED NOT NULL,
    serie VARCHAR(60) NOT NULL,
    equipo_id INT UNSIGNED NULL,
    tipo VARCHAR(30) NULL,
    marca VARCHAR(60) NULL,
    modelo VARCHAR(80) NULL,
    ficha VARCHAR(20) NULL,
    usuario_id INT UNSIGNED NULL,
    instalacion_id INT UNSIGNED NULL,
    ubicacion VARCHAR(255) NULL,
    etapa ENUM('en_uso', 'ubicado', 'carta_baja', 'pase_salida', 'retirado') NOT NULL DEFAULT 'en_uso',
    observaciones VARCHAR(500) NULL,
    carta_id INT UNSIGNED NULL,
    pase_id INT UNSIGNED NULL,
    retirado_en DATETIME NULL,
    actualizado_por INT UNSIGNED NULL,
    actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_contrato_serie (contrato_id, serie),
    INDEX idx_cequ_etapa (etapa),
    INDEX idx_cequ_serie (serie),
    CONSTRAINT fk_cequ_contrato FOREIGN KEY (contrato_id) REFERENCES contratos(id) ON DELETE CASCADE,
    CONSTRAINT fk_cequ_equipo FOREIGN KEY (equipo_id) REFERENCES equipos(id) ON DELETE SET NULL,
    CONSTRAINT fk_cequ_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_cequ_instalacion FOREIGN KEY (instalacion_id) REFERENCES instalaciones(id) ON DELETE SET NULL,
    CONSTRAINT fk_cequ_carta FOREIGN KEY (carta_id) REFERENCES contrato_documentos(id) ON DELETE SET NULL,
    CONSTRAINT fk_cequ_pase FOREIGN KEY (pase_id) REFERENCES contrato_documentos(id) ON DELETE SET NULL,
    CONSTRAINT fk_cequ_actualizo FOREIGN KEY (actualizado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO modulos (clave, nombre, descripcion, roles) VALUES
('contratos', 'Equipos x Contrato', 'Equipos por contrato: vigencia, renovación y, al vencer, ubicación, carta de baja, pase de salida y retiro.', 'agente_ti,supervisor,coordinador');
