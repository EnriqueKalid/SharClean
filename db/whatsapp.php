<?php
/**
 * Sharclean – WhatsApp: punto único para todo lo de WhatsApp del sistema.
 *
 *  · waLink(): enlaces wa.me del sitio (números y mensajes en Configuración → WhatsApp:
 *    whatsapp_clientes, whatsapp_reclutamiento, whatsapp_msg_*).
 *  · WhatsApp Business (Cloud API de Meta), configurada en Configuración → WhatsApp
 *    (ver db/migrate_whatsapp_v1.sql y v2):
 *        wa_activo, wa_phone_number_id, wa_token, wa_api_version, wa_plantilla, wa_idioma,
 *        whatsapp_api_waba_id, whatsapp_api_verify_token, whatsapp_bot_activo
 *    El token también puede ir en el .env (WHATSAPP_TOKEN) si no se captura en Configuración.
 *    El secreto de la app (para validar el webhook) va en el .env: WHATSAPP_APP_SECRET.
 *  · Meta solo permite INICIAR conversaciones con plantillas aprobadas. La invitación al portal
 *    usa la plantilla configurada:
 *      · Cuerpo con 3 variables: {{1}} nombre, {{2}} empresa, {{3}} número de empleado.
 *      · Botón "Visitar sitio web" con URL dinámica: {APP_URL}/portal/registro.php?i={{1}}
 *        (la variable del botón es el código de invitación: clave de la liga + número de empleado).
 *  · Texto libre (waEnviarTexto) solo dentro de las 24 h posteriores al último mensaje del
 *    cliente; lo usa el webhook (whatsapp/webhook.php) para responder con el bot (db/bot.php).
 *
 * Requiere db/config.php y db/app_config.php cargados (y db/registro.php para invitaciones).
 */

declare(strict_types=1);

/* ── Enlaces wa.me del sitio ───────────────────────────────────────────── */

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

/** Token: el de Configuración → WhatsApp; si está vacío, WHATSAPP_TOKEN del .env. */
function waToken(): string
{
    $t = appConfig('wa_token', '');
    return $t !== '' ? $t : (string)($_ENV['WHATSAPP_TOKEN'] ?? getenv('WHATSAPP_TOKEN') ?: '');
}

/** ¿Está activada y con credenciales? (La plantilla se valida al enviar invitaciones.) */
function waApiConfigurada(): bool
{
    return appConfig('wa_activo', '0') === '1'
        && preg_match('/^\d{5,30}$/', appConfig('wa_phone_number_id', ''))
        && strlen(waToken()) > 20;
}

/** Guarda el mensaje en la bitácora. true si se insertó (false = repetido). Nunca rompe el envío. */
function waBitacora(string $dir, string $tel, string $tipo, ?string $contenido, ?string $wamid = null, ?string $estado = null, ?string $error = null): bool
{
    try {
        $db = getDB();
        $e  = fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string(mb_substr($v, 0, 4000)) . "'";
        return $db->query('INSERT IGNORE INTO whatsapp_mensajes (direccion, telefono, tipo, contenido, wa_message_id, estado, error) VALUES ('
            . $e($dir) . ',' . $e($tel) . ',' . $e($tipo) . ',' . $e($contenido) . ',' . $e($wamid) . ',' . $e($estado) . ',' . $e($error ? mb_substr($error, 0, 250) : null) . ')') && $db->affected_rows > 0;
    } catch (Throwable $t) { return true; /* sin tabla (migración v2 pendiente) o error: no bloquear */ }
}

/**
 * POST a /{phone_number_id}/messages.
 * @return array{ok:bool, id?:string, error?:string}
 */
function waApiPost(array $payload): array
{
    if (!waApiConfigurada()) return ['ok' => false, 'error' => 'WhatsApp Business API no está activada o le faltan datos (Configuración → WhatsApp).'];
    $version = preg_match('/^v\d{1,3}\.\d$/', appConfig('wa_api_version', '')) ? appConfig('wa_api_version') : 'v23.0';
    $url     = "https://graph.facebook.com/$version/" . rawurlencode(appConfig('wa_phone_number_id')) . '/messages';
    $body    = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $headers = ['Authorization: Bearer ' . waToken(), 'Content-Type: application/json'];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $resp   = curl_exec($ch);
        $code   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $neterr = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
    } else {
        $ctx  = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers),
                                                  'content' => $body, 'timeout' => 20, 'ignore_errors' => true]]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int)$m[1] : 0;
        $neterr = $resp === false ? 'sin conexión con Meta' : '';
    }

    if ($neterr !== '') {
        error_log('[Sharclean WhatsApp] ' . $neterr);
        return ['ok' => false, 'error' => 'No hubo conexión con WhatsApp: ' . $neterr];
    }
    $data = json_decode((string)$resp, true) ?: [];
    if ($code >= 200 && $code < 300 && !empty($data['messages'][0]['id'])) {
        return ['ok' => true, 'id' => (string)$data['messages'][0]['id']];
    }
    $err = $data['error']['error_user_msg'] ?? $data['error']['message'] ?? ('respuesta HTTP ' . $code);
    error_log('[Sharclean WhatsApp] HTTP ' . $code . ': ' . substr((string)$resp, 0, 500));
    return ['ok' => false, 'error' => waTraducirError((int)($data['error']['code'] ?? 0), (string)$err)];
}

/** Mensajes de Meta más comunes, en palabras simples. */
function waTraducirError(int $code, string $original): string
{
    return match ($code) {
        190          => 'El token de acceso venció o no es válido. Genera uno nuevo en Meta y guárdalo en Configuración → WhatsApp.',
        132000, 132001 => 'La plantilla no existe o no está aprobada con ese nombre e idioma. Revísala en el administrador de WhatsApp de Meta.',
        132012       => 'La plantilla no coincide con los datos enviados (variables o botón). Debe tener 3 variables en el cuerpo y un botón de URL dinámica.',
        131026       => 'Ese número no tiene WhatsApp o no puede recibir mensajes.',
        131047       => 'Se necesita una plantilla aprobada para escribir a este número (pasaron más de 24 h desde su último mensaje).',
        131056, 130429 => 'Demasiados mensajes seguidos. Espera unos minutos e intenta de nuevo.',
        100          => 'Datos de configuración incorrectos (revisa el ID del número de teléfono). Detalle: ' . $original,
        default      => $original,
    };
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

/**
 * Envía una plantilla aprobada. $numero en formato internacional sin "+" (ver whatsappNumero()/waNormalizar()).
 * Devuelve ['ok'=>true,'id'=>wamid] o ['ok'=>false,'error'=>texto legible].
 */
function waEnviarPlantilla(string $numero, string $plantilla, string $idioma, array $paramsCuerpo, ?string $paramBotonUrl = null): array
{
    $to = waNormalizar($numero);
    if ($to === '') return ['ok' => false, 'error' => 'Teléfono no válido'];
    if (!preg_match('/^[a-z0-9_]{1,512}$/', $plantilla)) {
        return ['ok' => false, 'error' => 'Falta el nombre de la plantilla (Configuración → WhatsApp).'];
    }

    $componentes = [];
    if ($paramsCuerpo) {
        $componentes[] = ['type' => 'body', 'parameters' => array_map(
            fn($t) => ['type' => 'text', 'text' => mb_substr(trim((string)$t) ?: '-', 0, 200)], array_values($paramsCuerpo))];
    }
    if ($paramBotonUrl !== null) {
        $componentes[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0',
                          'parameters' => [['type' => 'text', 'text' => $paramBotonUrl]]];
    }
    $r = waApiPost([
        'messaging_product' => 'whatsapp',
        'to'                => $to,
        'type'              => 'template',
        'template'          => ['name' => $plantilla, 'language' => ['code' => $idioma ?: 'es_MX'], 'components' => $componentes],
    ]);
    waBitacora('saliente', $to, 'plantilla', $plantilla . ($paramsCuerpo ? ' ' . json_encode(array_values($paramsCuerpo), JSON_UNESCAPED_UNICODE) : ''),
               $r['id'] ?? null, $r['ok'] ? 'enviado' : 'error', $r['error'] ?? null);
    return $r;
}

/** Invitación de autorregistro por WhatsApp API. $e: fila de empleados (nombre, numero_empleado, telefono). */
function waEnviarInvitacion(array $e, string $clave, string $empresa): array
{
    return waEnviarPlantilla(
        whatsappNumero((string)($e['telefono'] ?? '')),
        appConfig('wa_plantilla', 'invitacion_portal'),
        appConfig('wa_idioma', 'es_MX'),
        [(string)$e['nombre'], $empresa, (string)$e['numero_empleado']],
        registroCodigoInvitacion($clave, (string)$e['numero_empleado'])
    );
}
