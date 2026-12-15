-- ============================================================
-- Sharclean — Centros de trabajo y geocerca del check-in (v1)
-- Ejecutar una sola vez en el servidor (phpMyAdmin → SQL).
--  · centros_trabajo: lugar (oficina o cliente) con su ubicación y radio permitido
--  · empleados.centro_trabajo_id: centro asignado (NULL = sin restricción de ubicación)
--  · asistencia.checkin/checkout_distancia_m: distancia al centro al marcar (auditoría)
-- ============================================================
USE sharclea_dbapp;

CREATE TABLE IF NOT EXISTS `centros_trabajo` (
  `id`          INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `nombre`      VARCHAR(150)     NOT NULL,
  `direccion`   VARCHAR(255)     NULL,
  `lat`         DECIMAL(10,7)    NULL,
  `lng`         DECIMAL(10,7)    NULL,
  `radio_m`     SMALLINT UNSIGNED NOT NULL DEFAULT 150,
  `activo`      TINYINT(1)       NOT NULL DEFAULT 1,
  `created_at`  TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `empleados`
  ADD COLUMN IF NOT EXISTS `centro_trabajo_id` INT UNSIGNED NULL AFTER `puesto_nombre`,
  ADD INDEX IF NOT EXISTS `idx_centro` (`centro_trabajo_id`);

ALTER TABLE `asistencia`
  ADD COLUMN IF NOT EXISTS `checkin_distancia_m`  INT UNSIGNED NULL AFTER `checkin_lng`,
  ADD COLUMN IF NOT EXISTS `checkout_distancia_m` INT UNSIGNED NULL AFTER `checkout_lng`;
