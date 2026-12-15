-- ============================================================
-- Sharclean — WhatsApp del sitio + bot + webhook (v2)
-- Requiere migrate_whatsapp_v1.sql (claves wa_*: credenciales de la API y plantilla).
-- Se puede ejecutar más de una vez (phpMyAdmin → SQL).
--  · Números y mensajes de WhatsApp del sitio en Configuración → WhatsApp
--  · Horario de atención en Configuración → Empresa (lo usan el sitio y el bot)
--  · Datos del webhook y del bot
--  · whatsapp_mensajes: bitácora de mensajes enviados/recibidos por la API
--  · Unifica: las claves whatsapp_api_activo / whatsapp_api_phone_id (de una versión
--    previa de esta migración) duplicaban wa_activo / wa_phone_number_id. Se pasa su valor
--    a las wa_* (solo si estas están vacías) y se borran.
-- ============================================================
USE sharclea_dbapp;

INSERT IGNORE INTO `config` (`clave`, `valor`, `grupo`, `etiqueta`, `tipo`, `orden`) VALUES
('empresa_horario',            'Lunes – Viernes: 9:00 am – 6:00 pm', 'empresa',  'Horario de atención', 'text', 9),
('whatsapp_clientes',          '5529729014',                         'whatsapp', 'WhatsApp de atención a clientes (10 dígitos)', 'tel', 20),
('whatsapp_msg_clientes',      'Hola, me gustaría obtener más información sobre sus servicios.', 'whatsapp', 'Mensaje inicial de clientes', 'text', 21),
('whatsapp_reclutamiento',     '5534028946',                         'whatsapp', 'WhatsApp de reclutamiento (10 dígitos)', 'tel', 22),
('whatsapp_msg_reclutamiento', 'Hola, me interesa trabajar con ustedes. Mi nombre es ', 'whatsapp', 'Mensaje inicial de candidatos', 'text', 23),
('whatsapp_api_waba_id',       '',                                   'whatsapp', 'WhatsApp Business Account ID (Meta)', 'text', 7),
('whatsapp_api_verify_token',  '',                                   'whatsapp', 'Token de verificación del webhook', 'text', 8),
('whatsapp_bot_activo',        '1',                                  'whatsapp', 'Responder automáticamente con el bot', 'boolean', 9);

-- Orden en la pestaña: primero los números del sitio, luego la API
UPDATE `config` SET `orden` = 20 WHERE `clave` = 'whatsapp_clientes';
UPDATE `config` SET `orden` = 21 WHERE `clave` = 'whatsapp_msg_clientes';
UPDATE `config` SET `orden` = 22 WHERE `clave` = 'whatsapp_reclutamiento';
UPDATE `config` SET `orden` = 23 WHERE `clave` = 'whatsapp_msg_reclutamiento';
UPDATE `config` SET `orden` = 7  WHERE `clave` = 'whatsapp_api_waba_id';
UPDATE `config` SET `orden` = 8  WHERE `clave` = 'whatsapp_api_verify_token';
UPDATE `config` SET `orden` = 9  WHERE `clave` = 'whatsapp_bot_activo';
UPDATE `config` SET `etiqueta` = 'Activar WhatsApp Business API (invitaciones y bot)' WHERE `clave` = 'wa_activo';

-- Unificar claves duplicadas (conserva el valor capturado en cualquiera de las dos)
UPDATE `config` w JOIN `config` d ON d.`clave` = 'whatsapp_api_phone_id'
   SET w.`valor` = d.`valor`
 WHERE w.`clave` = 'wa_phone_number_id' AND w.`valor` = '' AND d.`valor` <> '';
UPDATE `config` w JOIN `config` d ON d.`clave` = 'whatsapp_api_activo'
   SET w.`valor` = '1'
 WHERE w.`clave` = 'wa_activo' AND d.`valor` = '1';
DELETE FROM `config` WHERE `clave` IN ('whatsapp_api_activo', 'whatsapp_api_phone_id');

CREATE TABLE IF NOT EXISTS `whatsapp_mensajes` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `direccion`     ENUM('entrante','saliente') NOT NULL,
  `telefono`      VARCHAR(20)     NOT NULL,
  `tipo`          VARCHAR(20)     NOT NULL DEFAULT 'texto',
  `contenido`     TEXT            NULL,
  `wa_message_id` VARCHAR(100)    NULL,
  `estado`        VARCHAR(20)     NULL,
  `error`         VARCHAR(255)    NULL,
  `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_tel` (`telefono`, `created_at`),
  UNIQUE INDEX `uq_wamid` (`wa_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
