<?php
/**
 * WhatsApp — punto único para todo lo de WhatsApp del sistema.
 *  · waLink(): enlaces wa.me del sitio (números y mensajes desde Configuración → WhatsApp).
 *  · waEnviarTexto() / waEnviarPlantilla(): WhatsApp Business API (Cloud API de Meta), listas
 *    para usarse en cuanto se configure. Token y secreto en el .env:
 *        WHATSAPP_TOKEN=...        (token permanente de usuario del sistema)
 *        WHATSAPP_APP_SECRET=...   (secreto de la app, para validar el webhook)
 *  · El webhook (whatsapp/webhook.php) responde con el mismo bot del sitio (db/bot.php).
 * Requiere db/config.php y db/app_config.php cargados.
 */
declare(strict_types=1);

const WA_GRAPH_VERSION = 'v21.0';

/** Número para wa.me / API: 52 + 10 dígitos. Acepta con o sin lada, espacios o "+". */
function waNormalizar(string $tel): string
{
    $d = preg_replace('/\D+/', '', $tel);
    if (strlen($d) === 13 && str_starts_with($d, '521')) $d = '52' . substr($d, 3);   // formato anterior "521"
    if (strlen($d) === 10) $d = '52' . $d;
    return (strlen($d) >= 11 && strlen($d) <= 15) ? $d : '';
}

/** Número configurado del canal ('clientes' | 'reclutamiento'); si clientes está vacío usa reclutamiento. */
function waNumero(string $canal = 'clientes'): string
{
    $n = waNormalizar(appConfig('whatsapp_' . $canal, ''));
    if ($n === '' && $canal === 'clientes') $n = waNormalizar(appConfig('whatsapp_reclutamiento', ''));
    return $n;
}

/** Enlace wa.me del canal con el mensaje inicial configurado (o $texto). '' si no hay número. */
function waLink(string $canal = 'clientes', ?string $texto = null): string
{
    $num = waNumero($canal);
    if ($num === '') return '';
    $texto ??= appConfig('whatsapp_msg_' . $canal, '');
    return 'https://wa.me/' . $num . ($texto !== '' ? '?text=' . rawurlencode($texto) : '');
}

/* ── WhatsApp Business API ─────────────────────────────────────────────── */

function waApiConfigurada(): bool
{
    return appConfig('whatsapp_api_activo', '0') === '1'
        && appConfig('whatsapp_api_phone_id', '') !== ''
        && ($_ENV['WHATSAPP_TOKEN'] ?? '') !== '';
}

function waBitacora(string $dir, string $tel, string $tipo, ?string $contenido, ?string $wamid = null, ?string $estado = null, ?string $error = null): bool
{
    try {
        $db = getDB();
        $e  = fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string(mb_substr($v, 0, 4000)) . "'";
        return $db->query('INSERT IGNORE INTO whatsapp_mensajes (direccion, telefono, tipo, contenido, wa_message_id, estado, error) VALUES ('
            . $e($dir) . ',' . $e($tel) . ',' . $e($tipo) . ',' . $e($contenido) . ',' . $e($wamid) . ',' . $e($estado) . ',' . $e($error ? mb_substr($error, 0, 250) : null) . ')') && $db->affected_rows > 0;
    } catch (Throwable $t) { return true; /* la bitácora nunca debe romper el envío */ }
}

/** @return array{ok:bool, id?:string, error?:string} */
function waApiPost(array $payload): array
{
    if (!waApiConfigurada()) return ['ok' => false, 'error' => 'WhatsApp Business API no configurada'];
    if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'El servidor no tiene cURL'];
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . rawurlencode(appConfig('whatsapp_api_phone_id')) . '/messages';
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $_ENV['WHATSAPP_TOKEN'], 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    curl_close($ch);
    $j = is_string($res) ? json_decode($res, true) : null;
    if ($code >= 200 && $code < 300 && !empty($j['messages'][0]['id'])) return ['ok' => true, 'id' => $j['messages'][0]['id']];
    return ['ok' => false, 'error' => $j['error']['message'] ?? ($cerr ?: "HTTP $code")];
}

/** Texto libre: solo se entrega dentro de las 24 h posteriores al último mensaje del cliente (regla de Meta). */
function waEnviarTexto(string $telefono, string $texto): array
{
    $to = waNormalizar($telefono);
    if ($to === '') return ['ok' => false, 'error' => 'Teléfono no válido'];
    $r = waApiPost(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text',
                    'text' => ['preview_url' => true, 'body' => mb_substr($texto, 0, 4096)]]);
    waBitacora('saliente', $to, 'texto', $texto, $r['id'] ?? null, $r['ok'] ? 'enviado' : 'error', $r['error'] ?? null);
    return $r;
}

/** Plantilla aprobada en Meta (para escribir primero, p. ej. avisos a empleados o candidatos). */
function waEnviarPlantilla(string $telefono, string $plantilla, array $parametros = [], string $idioma = 'es_MX'): array
{
    $to = waNormalizar($telefono);
    if ($to === '') return ['ok' => false, 'error' => 'Teléfono no válido'];
    $tpl = ['name' => $plantilla, 'language' => ['code' => $idioma]];
    if ($parametros) {
        $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], array_values($parametros))]];
    }
    $r = waApiPost(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $tpl]);
    waBitacora('saliente', $to, 'plantilla', $plantilla . ($parametros ? ' ' . json_encode($parametros, JSON_UNESCAPED_UNICODE) : ''), $r['id'] ?? null, $r['ok'] ? 'enviado' : 'error', $r['error'] ?? null);
    return $r;
}
