-- ============================================================
-- Sharclean RRHH – Zona horaria por empleado (v1)
-- Ejecutar UNA sola vez contra sharclea_dbapp. Requiere migrate_checkin_v1.sql
--
--   · empleados.zona_horaria: zona donde trabaja (la asigna RRHH en la ficha, pestaña Laboral).
--     NULL = zona del sistema (APP_TIMEZONE del .env o America/Mexico_City).
--   · asistencia.checkin_tz_dispositivo / checkout_tz_dispositivo: zona que reportó el celular
--     al checar. Si no coincide con la del empleado, el registro queda "⚠ revisar".
-- Las horas viejas NO se corrigen aquí: ver Configuración → Correo / Sistema (zona del servidor).
-- Compatible: MySQL 5.7+ / MariaDB 10.3+
-- ============================================================

USE `sharclea_dbapp`;

ALTER TABLE `empleados`
  ADD COLUMN IF NOT EXISTS `zona_horaria` VARCHAR(40) NULL
    COMMENT 'Zona IANA donde trabaja (ej. America/Cancun); NULL = la del sistema' AFTER `tolerancia_min`;

ALTER TABLE `asistencia`
  ADD COLUMN IF NOT EXISTS `checkin_tz_dispositivo`  VARCHAR(40) NULL
    COMMENT 'Zona horaria que reportó el celular en el check-in' AFTER `checkout_face_score`,
  ADD COLUMN IF NOT EXISTS `checkout_tz_dispositivo` VARCHAR(40) NULL
    COMMENT 'Zona horaria que reportó el celular en el check-out' AFTER `checkin_tz_dispositivo`;
