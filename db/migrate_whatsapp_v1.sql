-- ============================================================
-- Sharclean — WhatsApp centralizado + base para WhatsApp Business API (v1)
-- Ejecutar una sola vez en el servidor (phpMyAdmin → SQL).
--  · Números y mensajes de WhatsApp del sitio en Configuración → WhatsApp
--  · Horario de atención en Configuración → Empresa (lo usan el sitio y el bot)
--  · Datos de la API de Meta (el token y el secreto van en el .env, NO aquí)
--  · whatsapp_mensajes: bitácora de mensajes enviados/recibidos por la API
-- ============================================================
USE sharclea_dbapp;

INSERT IGNORE INTO `config` (`clave`, `valor`, `grupo`, `etiqueta`, `tipo`, `orden`) VALUES
('empresa_horario',            'Lunes – Viernes: 9:00 am – 6:00 pm', 'empresa',  'Horario de atención', 'text', 9),
('whatsapp_clientes',          '5529729014',                                 'whatsapp', 'WhatsApp de atención a clientes (10 dígitos)', 'tel', 1),
('whatsapp_msg_clientes',      'Hola, me gustaría obtener más información sobre sus servicios.', 'whatsapp', 'Mensaje inicial de clientes', 'text', 2),
('whatsapp_reclutamiento',     '5534028946',                         'whatsapp', 'WhatsApp de reclutamiento (10 dígitos)', 'tel', 3),
('whatsapp_msg_reclutamiento', 'Hola, me interesa trabajar con ustedes. Mi nombre es ', 'whatsapp', 'Mensaje inicial de candidatos', 'text', 4),
('whatsapp_api_activo',        '0',                                  'whatsapp', 'Usar WhatsApp Business API (Meta)', 'boolean', 10),
('whatsapp_api_phone_id',      '',                                   'whatsapp', 'Phone number ID (Meta)', 'text', 11),
('whatsapp_api_waba_id',       '',                                   'whatsapp', 'WhatsApp Business Account ID (Meta)', 'text', 12),
('whatsapp_api_verify_token',  '',                                   'whatsapp', 'Token de verificación del webhook', 'text', 13),
('whatsapp_bot_activo',        '1',                                  'whatsapp', 'Responder automáticamente con el bot', 'boolean', 14);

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
