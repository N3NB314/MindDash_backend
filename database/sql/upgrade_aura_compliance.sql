-- Script idempotente para actualizar u105882512_BASEAPP en Hostinger (Aura)
-- Conserva cursos, lecciones, preguntas, explicaciones IA y usuarios actuales.

ALTER TABLE `usuarios`
    ADD COLUMN IF NOT EXISTS `fecha_nacimiento` DATE NULL AFTER `grado`,
    ADD COLUMN IF NOT EXISTS `es_menor` TINYINT(1) NOT NULL DEFAULT 0 AFTER `fecha_nacimiento`,
    ADD COLUMN IF NOT EXISTS `consentimiento_parental` TINYINT(1) NOT NULL DEFAULT 0 AFTER `es_menor`,
    ADD COLUMN IF NOT EXISTS `acepto_terminos_en` DATETIME NULL AFTER `consentimiento_parental`,
    ADD COLUMN IF NOT EXISTS `acepto_privacidad_en` DATETIME NULL AFTER `acepto_terminos_en`,
    ADD COLUMN IF NOT EXISTS `version_politicas` VARCHAR(20) NULL AFTER `acepto_privacidad_en`,
    ADD COLUMN IF NOT EXISTS `estado_cuenta` ENUM('activo','suspendido','eliminado') NOT NULL DEFAULT 'activo' AFTER `version_politicas`,
    ADD COLUMN IF NOT EXISTS `motivo_suspension` VARCHAR(255) NULL AFTER `estado_cuenta`,
    ADD COLUMN IF NOT EXISTS `intentos_fallidos` INT(11) NOT NULL DEFAULT 0 AFTER `motivo_suspension`,
    ADD COLUMN IF NOT EXISTS `bloqueado_hasta` DATETIME NULL AFTER `intentos_fallidos`;

ALTER TABLE `tokens_api`
    ADD COLUMN IF NOT EXISTS `ultimo_uso_en` DATETIME NULL AFTER `expira_en`,
    ADD COLUMN IF NOT EXISTS `ip_origen` VARCHAR(45) NULL AFTER `dispositivo`;

ALTER TABLE `reportes_usuarios`
    ADD COLUMN IF NOT EXISTS `estado` ENUM('pendiente','en_revision','resuelto','descartado') NOT NULL DEFAULT 'pendiente' AFTER `detalle`,
    ADD COLUMN IF NOT EXISTS `revisado_en` DATETIME NULL AFTER `estado`;

-- Corrige collation y cascada de aura_fox_mascotas al eliminar cuenta (Apple/Google Play)
DELETE FROM `aura_fox_mascotas` WHERE `user_id` NOT IN (SELECT `id` FROM `usuarios`);
ALTER TABLE `aura_fox_mascotas`
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
ALTER TABLE `aura_fox_mascotas`
    ADD CONSTRAINT `fk_fox_usuario` FOREIGN KEY (`user_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE;

CREATE TABLE IF NOT EXISTS `password_reset_codes` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `usuario_id` INT(11) NOT NULL,
    `codigo_hash` CHAR(64) NOT NULL,
    `expira_en` DATETIME NOT NULL,
    `intentos` TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
    `usado_en` DATETIME NULL DEFAULT NULL,
    `creado_en` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_prc_usuario` (`usuario_id`),
    CONSTRAINT `fk_prc_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `compras_iap` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `usuario_id` INT(11) NOT NULL,
    `plataforma` ENUM('google_play','app_store') NOT NULL,
    `id_paquete` VARCHAR(50) NOT NULL,
    `producto_store_id` VARCHAR(100) NOT NULL,
    `transaction_id` VARCHAR(191) NOT NULL,
    `purchase_token_hash` CHAR(64) NOT NULL,
    `estado` ENUM('pendiente','verificada','reembolsada','rechazada') NOT NULL DEFAULT 'pendiente',
    `payload_resumen` JSON NULL,
    `verificada_en` DATETIME NULL,
    `creado_en` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_iap_tx` (`transaction_id`),
    KEY `idx_iap_usuario` (`usuario_id`),
    CONSTRAINT `fk_iap_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `auditoria_seguridad` (
    `id` BIGINT(20) NOT NULL AUTO_INCREMENT,
    `usuario_id` INT(11) NULL,
    `evento` VARCHAR(60) NOT NULL,
    `ip` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `detalle` JSON NULL,
    `creado_en` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_evento` (`evento`, `creado_en`),
    KEY `idx_audit_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
