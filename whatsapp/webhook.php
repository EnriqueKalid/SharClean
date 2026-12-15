<?php
/**
 * Webhook de WhatsApp Business API (Cloud API de Meta).
 * URL para registrar en Meta: https://sharclean.com.mx/whatsapp/webhook.php
 *  · GET  → verificación (hub.verify_token = Configuración → WhatsApp → "Token de verificación").
 *  · POST → mensajes entrantes. Se valida la firma X-Hub-Signature-256 con WHATSAPP_APP_SECRET (.env),
 *           se guardan en whatsapp_mensajes y, si el bot está activo, se responde con db/bot.php.
 * Mientras la API no esté activada en Configuración, no hace nada (responde 404).
 */
declare(strict_types=1);

require_once __DIR__ . '/../db/config.php';
require_once __DIR__ . '/../db/app_config.php';
require_once __DIR__ . '/../db/security.php';
require_once __DIR__ . '/../db/whatsapp.php';
require_once __DIR__ . '/../db/bot.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (appConfig('whatsapp_api_activo', '0') !== '1') { http_response_code(404); exit; }

/* ── Verificación del webhook ── */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = appConfig('whatsapp_api_verify_token', '');
    if ($token !== '' && ($_GET['hub_mode'] ?? '') === 'subscribe'
        && hash_equals($token, (string)($_GET['hub_verify_token'] ?? ''))) {
        echo preg_replace('/\D/', '', (string)($_GET['hub_challenge'] ?? ''));
        exit;
    }
    http_response_code(403);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

/* ── Firma de Meta ── */
$raw    = (string)file_get_contents('php://input', false, null, 0, 1024 * 1024);
$secret = $_ENV['WHATSAPP_APP_SECRET'] ?? '';
$firma  = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $firma)) {
    http_response_code(401);
    exit;
}

/* Responder 200 de inmediato (Meta reintenta si tarda) y procesar después */
http_response_code(200);
echo 'OK';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

$data = json_decode($raw, true);
foreach ($data['entry'] ?? [] as $entry) {
    foreach ($entry['changes'] ?? [] as $change) {
        $v = $change['value'] ?? [];

        /* Estados de mensajes enviados (entregado, leído, fallido) */
        foreach ($v['statuses'] ?? [] as $st) {
            try {
                $db = getDB();
                $id = $db->real_escape_string((string)($st['id'] ?? ''));
                $es = $db->real_escape_string(substr((string)($st['status'] ?? ''), 0, 20));
                if ($id !== '') $db->query("UPDATE whatsapp_mensajes SET estado='$es' WHERE wa_message_id='$id'");
            } catch (Throwable $t) {}
        }

        /* Mensajes entrantes */
        foreach ($v['messages'] ?? [] as $m) {
            $de    = waNormalizar((string)($m['from'] ?? ''));
            $tipo  = (string)($m['type'] ?? '');
            $texto = match ($tipo) {
                'text'        => (string)($m['text']['body'] ?? ''),
                'button'      => (string)($m['button']['text'] ?? ''),
                'interactive' => (string)($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? ''),
                default       => '',
            };
            if ($de === '') continue;
            // Meta reintenta envíos: si el id ya estaba registrado, no se vuelve a contestar
            if (!waBitacora('entrante', $de, $tipo ?: 'otro', $texto !== '' ? $texto : "[$tipo]", (string)($m['id'] ?? '') ?: null, 'recibido')) continue;

            if (appConfig('whatsapp_bot_activo', '1') !== '1') continue;
            if ($texto === '') {
                waEnviarTexto($de, 'Por ahora solo puedo leer mensajes de texto. Escriba su pregunta y con gusto le ayudo.');
                continue;
            }
            waEnviarTexto($de, botResponder($texto, 'whatsapp')['texto']);
        }
    }
}
