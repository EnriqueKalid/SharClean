<?php
/**
 * bot.php — Respuestas del chat de la portada (motor y contenido en db/bot.php,
 * el mismo que contesta por WhatsApp). POST msg → JSON {texto, sugerencias, enlaces, accion}.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require_once __DIR__ . '/db/config.php';
require_once __DIR__ . '/db/app_config.php';
require_once __DIR__ . '/db/security.php';
require_once __DIR__ . '/db/whatsapp.php';
require_once __DIR__ . '/db/bot.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido']);
    exit;
}

/* Límite suave por sesión: 40 mensajes por minuto */
if (session_status() === PHP_SESSION_NONE) session_start();
$ahora = time();
$_SESSION['bot_t'] = array_values(array_filter($_SESSION['bot_t'] ?? [], fn($t) => $t > $ahora - 60));
if (count($_SESSION['bot_t']) >= 40) {
    http_response_code(429);
    echo json_encode(['texto' => 'Estás enviando mensajes muy rápido. Espera un momento e intenta de nuevo.', 'sugerencias' => [], 'enlaces' => []]);
    exit;
}
$_SESSION['bot_t'][] = $ahora;
session_write_close();

$msg = trim((string)($_POST['msg'] ?? ''));
if ($msg === '') {
    echo json_encode(['texto' => '¿En qué te puedo ayudar?', 'sugerencias' => [], 'enlaces' => []]);
    exit;
}

echo json_encode(botResponder($msg, 'web'), JSON_UNESCAPED_UNICODE);
