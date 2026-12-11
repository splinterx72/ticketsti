-- =====================================================================
-- Migración: ticket tipo "Reasignación de equipo" con sus etapas
-- (autorización del jefe por enlace, formulario al usuario, captura y
-- aceptación en el GECA) y las dos plantillas de correo del proceso.
-- Aplicar DESPUÉS de 2026-12-11_alta_trabajador.sql, UNA sola vez,
-- desde phpMyAdmin › tu base › Importar. No borra datos.
-- Si se detiene con "Duplicate column name", ya estaba aplicada.
-- =====================================================================
SET NAMES utf8mb4;

ALTER TABLE tickets
    MODIFY tipo_ticket ENUM('incidencia', 'solicitud', 'actualizacion_ubicacion', 'garantia', 'formateo', 'tarea', 'actualizaciones', 'levantamiento', 'instruccion', 'formateos', 'bajas', 'altas', 'reasignacion') NOT NULL DEFAULT 'incidencia';

ALTER TABLE plantillas_correo
    ADD COLUMN clave VARCHAR(40) NULL UNIQUE AFTER id;

CREATE TABLE reasignaciones (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    etapa ENUM('solicitado', 'esperando_jefe', 'autorizado', 'rechazado', 'formulario_enviado', 'verificado', 'capturado_geca', 'aceptado_geca') NOT NULL DEFAULT 'solicitado',
    equipo_id INT UNSIGNED NULL,
    serie VARCHAR(60) NULL,
    usuario_anterior_id INT UNSIGNED NULL,
    nuevo_usuario_id INT UNSIGNED NOT NULL,
    jefe_id INT UNSIGNED NULL,
    jefe_ficha VARCHAR(20) NULL,
    jefe_nombre VARCHAR(150) NULL,
    jefe_email VARCHAR(150) NULL,
    motivo TEXT NULL,
    token_hash CHAR(64) NULL,
    token_expira DATETIME NULL,
    solicitado_jefe_en DATETIME NULL,
    solicitado_por INT UNSIGNED NULL,
    recordatorios TINYINT UNSIGNED NOT NULL DEFAULT 0,
    respuesta ENUM('autorizado', 'rechazado') NULL,
    respuesta_motivo VARCHAR(500) NULL,
    respondido_en DATETIME NULL,
    respondido_ip VARCHAR(45) NULL,
    formulario_enviado_en DATETIME NULL,
    formulario_por INT UNSIGNED NULL,
    verificado_en DATETIME NULL,
    verificado_por INT UNSIGNED NULL,
    folio_geca VARCHAR(40) NULL,
    capturado_en DATETIME NULL,
    capturado_por INT UNSIGNED NULL,
    aceptado_en DATETIME NULL,
    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    actualizado_en TIMESTAMP NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_reasig_ticket (ticket_id),
    UNIQUE KEY uk_reasig_token (token_hash),
    INDEX idx_reasig_etapa (etapa),
    INDEX idx_reasig_equipo (equipo_id),
    CONSTRAINT fk_reasig_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_reasig_equipo FOREIGN KEY (equipo_id) REFERENCES equipos(id) ON DELETE SET NULL,
    CONSTRAINT fk_reasig_anterior FOREIGN KEY (usuario_anterior_id) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_reasig_nuevo FOREIGN KEY (nuevo_usuario_id) REFERENCES usuarios(id),
    CONSTRAINT fk_reasig_jefe FOREIGN KEY (jefe_id) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_reasig_solicito FOREIGN KEY (solicitado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_reasig_formulario FOREIGN KEY (formulario_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_reasig_verifico FOREIGN KEY (verificado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    CONSTRAINT fk_reasig_capturo FOREIGN KEY (capturado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO plantillas_correo (clave, nombre, asunto, cuerpo) VALUES
('reasignacion_jefe', 'Reasignación de equipo: autorización del jefe', '[{folio}] Autorización para asignar equipo a {usuario}', 'Buen día {jefe}:\n\nRecibimos la solicitud {folio} para asignar un equipo de cómputo a {usuario} (ficha {ficha_usuario}).\n\nMotivo: {motivo}\n\nPor favor indíquenos si autoriza la asignación con los botones de este correo. El agente {agente} dará seguimiento.\n\nAtentamente,\n{supervisor}\nSoporte TI'),
('reasignacion_usuario', 'Reasignación de equipo: formulario del usuario', '[{folio}] Datos para el resguardo de tu equipo', 'Buen día {usuario}:\n\nSoy {agente} de TI.\n\nPara completar el resguardo del equipo que se le asignará, le pido amablemente llenar el formulario con sus datos (ficha, nombre, extensión, ubicación, departamento y piso) y los de su jefe inmediato (ficha, nombre, extensión y ubicación/piso):\n\n{formulario}\n\nDespués recibirá en el GECA la propuesta de resguardo para aceptarla.\n\nGracias.\n¡Saludos cordiales!');
