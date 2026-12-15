<?php
/**
 * Sharclean – WhatsApp Business (Cloud API de Meta)
 *
 * Envía mensajes desde el servidor, sin abrir WhatsApp uno por uno.
 * Meta solo permite INICIAR conversaciones con plantillas aprobadas, así que la invitación
 * se manda con la plantilla configurada en Configuración → WhatsApp:
 *   · Cuerpo con 3 variables: {{1}} nombre, {{2}} empresa, {{3}} número de empleado.
 *   · Botón "Visitar sitio web" con URL dinámica: {APP_URL}/portal/registro.php?i={{1}}
 *     (la variable del botón es el código de invitación: clave de la liga + número de empleado).
 *
 * Configuración (tabla config, grupo 'whatsapp'; ver db/migrate_whatsapp_v1.sql):
 *   wa_activo, wa_phone_number_id, wa_token, wa_plantilla, wa_idioma, wa_api_version
 * Requiere db/app_config.php y db/registro.php cargados.
 */

declare(strict_types=1);

/** ¿Está activada y con credenciales? */
function waApiConfigurada(): bool
{
    return appConfig('wa_activo') === '1'
        && preg_match('/^\d{5,30}$/', appConfig('wa_phone_number_id'))
        && strlen(appConfig('wa_token')) > 20
        && preg_match('/^[a-z0-9_]{1,512}$/', appConfig('wa_plantilla'));
}

/**
 * Envía una plantilla. $numero en formato internacional sin "+" (ver whatsappNumero()).
 * Devuelve ['ok'=>true,'id'=>wamid] o ['ok'=>false,'error'=>texto legible].
 */
function waEnviarPlantilla(string $numero, string $plantilla, string $idioma, array $paramsCuerpo, ?string $paramBotonUrl = null): array
{
    if ($numero === '') return ['ok' => false, 'error' => 'Teléfono no válido'];
    $version = preg_match('/^v\d{1,3}\.\d$/', appConfig('wa_api_version')) ? appConfig('wa_api_version') : 'v23.0';
    $url     = "https://graph.facebook.com/$version/" . appConfig('wa_phone_number_id') . '/messages';

    $componentes = [];
    if ($paramsCuerpo) {
        $componentes[] = ['type' => 'body', 'parameters' => array_map(
            fn($t) => ['type' => 'text', 'text' => mb_substr(trim((string)$t) ?: '-', 0, 200)], array_values($paramsCuerpo))];
    }
    if ($paramBotonUrl !== null) {
        $componentes[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0',
                          'parameters' => [['type' => 'text', 'text' => $paramBotonUrl]]];
    }
    $payload = json_encode([
        'messaging_product' => 'whatsapp',
        'to'                => $numero,
        'type'              => 'template',
        'template'          => ['name' => $plantilla, 'language' => ['code' => $idioma ?: 'es_MX'], 'components' => $componentes],
    ], JSON_UNESCAPED_UNICODE);

    $headers = ['Authorization: Bearer ' . appConfig('wa_token'), 'Content-Type: application/json'];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $neterr = $resp === false ? curl_error($ch) : '';
        curl_close($ch);
    } else {
        $ctx  = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers),
                                                  'content' => $payload, 'timeout' => 20, 'ignore_errors' => true]]);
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
        131047       => 'Se necesita una plantilla aprobada para escribir a este número.',
        131056, 130429 => 'Demasiados mensajes seguidos. Espera unos minutos e intenta de nuevo.',
        100          => 'Datos de configuración incorrectos (revisa el ID del número de teléfono). Detalle: ' . $original,
        default      => $original,
    };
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
