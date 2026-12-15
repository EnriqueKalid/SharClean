-- ============================================================
-- Sharclean – WhatsApp Business (Cloud API de Meta) (v1)
-- Ejecutar UNA sola vez contra sharclea_dbapp. Requiere migrate_config_v1.sql
--
-- Agrega la pestaña Configuración → WhatsApp (credenciales y plantilla).
-- Mientras wa_activo = 0 el sistema sigue usando solo WhatsApp Web (wa.me).
-- Compatible: MySQL 5.7+ / MariaDB 10.3+
-- ============================================================

USE `sharclea_dbapp`;

INSERT IGNORE INTO `config` (`clave`, `valor`, `grupo`, `etiqueta`, `tipo`, `orden`) VALUES
('wa_activo',          '0',                 'whatsapp', 'Enviar invitaciones por WhatsApp Business API (1 = sí, 0 = no)', 'text',     1),
('wa_phone_number_id', '',                  'whatsapp', 'ID del número de teléfono (Phone number ID)',                    'text',     2),
('wa_token',           '',                  'whatsapp', 'Token de acceso permanente (usuario del sistema)',                'password', 3),
('wa_plantilla',       'invitacion_portal', 'whatsapp', 'Nombre de la plantilla de invitación',                            'text',     4),
('wa_idioma',          'es_MX',             'whatsapp', 'Idioma de la plantilla (código de Meta)',                         'text',     5),
('wa_api_version',     'v23.0',             'whatsapp', 'Versión de la API de Graph',                                      'text',     6);
