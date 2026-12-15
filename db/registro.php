<?php
/**
 * Sharclean RRHH – Autorregistro de empleados (helpers compartidos admin + portal)
 *
 * Liga general: {APP_URL}/portal/registro.php?k={registro_clave}
 *  · Solo funciona con registro_activo=1 y la clave vigente (RRHH puede generar
 *    una nueva para invalidar la anterior si se compartió de más).
 *  · Solo activa empleados YA dados de alta por RRHH, sin acceso al portal todavía.
 * Requiere db/config.php, db/app_config.php y db/security.php cargados.
 */

declare(strict_types=1);

function registroDisponible(mysqli $db): bool
{
    $res = $db->query("SHOW COLUMNS FROM empleados LIKE 'registro_estado'");
    return $res && $res->num_rows > 0;
}

function registroActivo(): bool
{
    return appConfig('registro_activo') === '1' && strlen(appConfig('registro_clave')) === 32;
}

function registroUrl(string $clave): string
{
    return appBaseUrl() . '/portal/registro.php?k=' . rawurlencode($clave);
}

function registroNuevaClave(): string
{
    $clave = bin2hex(random_bytes(16));
    setAppConfig('registro_clave', $clave);
    return $clave;
}

function registroPendientes(mysqli $db): int
{
    $res = $db->query("SELECT COUNT(*) FROM empleados WHERE registro_estado='pendiente'");
    return $res ? (int)$res->fetch_row()[0] : 0;
}

/** Últimos 10 dígitos (quita lada +52, espacios, guiones). '' si no hay 10 dígitos. */
function normalizarTelefono(string $tel): string
{
    $d = preg_replace('/\D+/', '', $tel);
    return strlen($d) >= 10 ? substr($d, -10) : '';
}

/** e****@gmail.com — para mostrar a dónde se envió el código sin revelar el correo completo. */
function enmascararCorreo(string $email): string
{
    [$u, $dom] = array_pad(explode('@', $email, 2), 2, '');
    return mb_substr($u, 0, 1) . str_repeat('•', max(3, min(8, mb_strlen($u) - 1))) . '@' . $dom;
}

/* ── Invitaciones individuales (correo / WhatsApp) ─────────── */

/**
 * Empleados que pueden activar su cuenta: no están de baja, no tienen contraseña ni PIN
 * y no tienen un registro en revisión. Mismo criterio que regElegible() en portal/registro.php.
 */
const REGISTRO_ELEGIBLE_SQL = "e.estatus <> 'baja_definitiva'
    AND e.portal_password_hash IS NULL AND e.portal_pin_hash IS NULL
    AND (e.registro_estado IS NULL OR e.registro_estado = 'rechazado')";

/** ¿Ya se ejecutó migrate_invitaciones_v1.sql? (sin ella se envía igual, solo no se registra cuándo) */
function invitacionDisponible(mysqli $db): bool
{
    $res = $db->query("SHOW COLUMNS FROM empleados LIKE 'invitacion_fecha'");
    return $res && $res->num_rows > 0;
}

/**
 * Código de invitación personal: "<clave de la liga>-<número de empleado>" (solo letras, números y guiones).
 * Va en UN solo parámetro (?i=) porque el botón de una plantilla de WhatsApp Business admite una
 * sola variable al final de la URL. Solo pre-escribe el número: la identificación por teléfono/correo sigue igual.
 */
function registroCodigoInvitacion(string $clave, string $numeroEmpleado): string
{
    return $clave . '-' . preg_replace('/[^A-Za-z0-9-]/', '', $numeroEmpleado);
}

/** Liga personal de invitación (correo, WhatsApp Web y WhatsApp API usan la misma). */
function registroUrlPersonal(string $clave, string $numeroEmpleado): string
{
    return appBaseUrl() . '/portal/registro.php?i=' . rawurlencode(registroCodigoInvitacion($clave, $numeroEmpleado));
}

/** Primer correo válido de la ficha (personal, luego corporativo). */
function empleadoCorreo(array $e): string
{
    return empleadoCorreos($e)[0] ?? '';
}

/** Destinos de correo para invitaciones: ambos | personal | empresarial. */
const INVITACION_DESTINOS = ['ambos' => 'Personal y empresarial', 'personal' => 'Solo personal', 'empresarial' => 'Solo empresarial'];

/** Correos válidos y distintos de la ficha según el destino elegido. */
function empleadoCorreos(array $e, string $destino = 'ambos'): array
{
    $lista = match ($destino) {
        'personal'    => [$e['email'] ?? ''],
        'empresarial' => [$e['email_corporativo'] ?? ''],
        default       => [$e['email'] ?? '', $e['email_corporativo'] ?? ''],
    };
    $ok = [];
    foreach ($lista as $m) {
        $m = trim((string)$m);
        if ($m !== '' && filter_var($m, FILTER_VALIDATE_EMAIL) && !in_array(mb_strtolower($m), array_map('mb_strtolower', $ok), true)) $ok[] = $m;
    }
    return $ok;
}

/** Número de WhatsApp internacional sin "+" (México: 52 + 10 dígitos). '' si no es válido. */
function whatsappNumero(string $telefono): string
{
    $d = preg_replace('/\D+/', '', $telefono);
    if (strlen($d) === 10)                                   return '52' . $d;
    if (strlen($d) === 13 && str_starts_with($d, '521'))     return '52' . substr($d, 3);   // formato viejo de celular
    return strlen($d) >= 11 && strlen($d) <= 15 ? $d : '';
}

/** wa.me con el número en formato internacional (México por defecto: 52 + 10 dígitos). '' si no hay teléfono válido. */
function whatsappUrl(string $telefono, string $texto): string
{
    $d = whatsappNumero($telefono);
    return $d === '' ? '' : 'https://wa.me/' . $d . '?text=' . rawurlencode($texto);
}

function invitacionTextoWhatsapp(array $e, string $url, string $empresa): string
{
    return "Hola {$e['nombre']}, te escribimos de Recursos Humanos de $empresa.\n\n"
         . "Activa tu cuenta del portal de empleados para checar tu asistencia desde tu celular. "
         . "Solo necesitas tomarte una selfie y crear tu contraseña o un PIN de números.\n\n"
         . "Tu número de empleado: *{$e['numero_empleado']}*\n"
         . "Te pediremos también el teléfono o correo que diste al contratarte.\n\n"
         . "Entra aquí: $url\n\n"
         . "¿Ya activaste tu cuenta? Para checar entra a: " . portalLoginUrl() . "\n"
         . "Guárdalo en tu pantalla de inicio para tenerlo a la mano.";
}

/** Entrada al Check-in (para quien ya se registró y perdió la app o la liga). */
function portalLoginUrl(): string
{
    return appBaseUrl() . '/portal/login.php';
}

function invitacionCorreoHtml(array $e, string $url, string $empresa): string
{
    $hx     = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $color  = function_exists('appConfig') ? appConfig('sistema_color', '#0284C7') : '#0284C7';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#0284C7';
    $nombre = $hx($e['nombre']);
    $numero = $hx($e['numero_empleado']);
    $link   = $hx($url);
    $emp    = $hx($empresa);
    $login  = $hx(portalLoginUrl());
    return emailLayout('Activa tu cuenta', <<<HTML
<p>Hola <strong>$nombre</strong>,</p>
<p>Recursos Humanos de $emp te invita a activar tu cuenta del <strong>portal de empleados</strong>,
desde donde podrás checar tu entrada y salida con tu celular.</p>
<p>Es rápido, solo necesitas:</p>
<ul style="padding-left:20px;margin:8px 0 16px;">
  <li>Tu número de empleado: <strong style="font-size:16px;">$numero</strong></li>
  <li>El teléfono o correo que diste al contratarte</li>
  <li>Tomarte una selfie (con ella se verifica tu identidad al checar)</li>
  <li>Crear tu contraseña y/o un PIN de 4 a 6 números</li>
</ul>
<p style="text-align:center;margin:28px 0;">
  <a href="$link" style="background:$color;color:#fff;text-decoration:none;font-weight:700;padding:14px 28px;border-radius:10px;display:inline-block;">Activar mi cuenta</a>
</p>
<p style="font-size:12px;color:#64748b;">Si el botón no funciona, copia esta dirección en tu navegador:<br>
<span style="word-break:break-all;">$link</span></p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0 8px;">
<tr><td style="background:#f1f5f9;border-radius:10px;padding:16px 18px;">
  <p style="margin:0 0 6px;font-weight:700;color:#0f172a;">¿Ya activaste tu cuenta?</p>
  <p style="margin:0 0 12px;font-size:13px;color:#475569;">Entra aquí para checar tu entrada y salida. Guarda este correo o instala el Check-in en tu celular (en esa página te dice cómo).</p>
  <a href="$login" style="color:$color;font-weight:700;text-decoration:none;">Ir al Check-in →</a>
  <p style="margin:8px 0 0;font-size:12px;color:#64748b;word-break:break-all;">$login</p>
</td></tr>
</table>
<p style="font-size:12px;color:#64748b;">Nadie de la empresa te pedirá tu contraseña o PIN. Si no trabajas en $emp, ignora este correo.</p>
HTML);
}

/** Registra que se invitó (sin migración no hace nada). $canal: correo | whatsapp */
function invitacionMarcar(mysqli $db, int $id, string $canal): void
{
    if (!in_array($canal, ['correo', 'whatsapp'], true)) return;
    $db->query("UPDATE empleados SET invitacion_fecha = NOW(),
                  invitacion_canal = CASE
                    WHEN invitacion_canal IS NULL OR invitacion_canal = '$canal' THEN '$canal'
                    ELSE 'correo+whatsapp' END
                WHERE id = $id");
}

/* ── Recordatorio de acceso (empleados que YA se registraron) ─────────────── */

/** Empleados con cuenta del portal (contraseña o PIN), incluidos los que esperan aprobación. */
const REGISTRO_CON_ACCESO_SQL = "e.estatus <> 'baja_definitiva'
    AND (e.portal_password_hash IS NOT NULL OR e.portal_pin_hash IS NOT NULL)";

/** Cómo entra: usuario y/o PIN (nunca se envía la contraseña ni el PIN, solo cómo usarlos). */
function accesoComoEntrar(array $e): array
{
    $formas = [];
    if (!empty($e['portal_username']) && !empty($e['tiene_password'])) $formas[] = ['usuario', (string)$e['portal_username']];
    if (!empty($e['tiene_pin']))                                        $formas[] = ['pin', (string)$e['numero_empleado']];
    return $formas;
}

function accesoTextoWhatsapp(array $e, string $empresa): string
{
    $t = "Hola {$e['nombre']}, te escribimos de Recursos Humanos de $empresa.\n\n"
       . "Este es tu acceso al Check-in para registrar tu entrada y salida:\n" . portalLoginUrl() . "\n\n";
    foreach (accesoComoEntrar($e) as [$tipo, $valor]) {
        $t .= $tipo === 'usuario' ? "• Entra con tu usuario *$valor* y tu contraseña.\n"
                                  : "• O con tu número de empleado *$valor* y tu PIN.\n";
    }
    if (($e['registro_estado'] ?? null) === 'pendiente') {
        $t .= "\nTu registro todavía está en revisión; podrás entrar en cuanto lo aprobemos.\n";
    }
    return $t . "\nAl abrir la liga verás cómo instalarlo en tu celular para tenerlo siempre a la mano. "
              . "Si olvidaste tu contraseña o PIN, avísanos y lo restablecemos.";
}

function accesoCorreoHtml(array $e, string $empresa): string
{
    $hx    = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $color = function_exists('appConfig') ? appConfig('sistema_color', '#0284C7') : '#0284C7';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#0284C7';
    $login = $hx(portalLoginUrl());
    $emp   = $hx($empresa);
    $lis   = '';
    foreach (accesoComoEntrar($e) as [$tipo, $valor]) {
        $lis .= $tipo === 'usuario'
            ? '<li>Con tu usuario <strong>' . $hx($valor) . '</strong> y tu contraseña.</li>'
            : '<li>O con tu número de empleado <strong>' . $hx($valor) . '</strong> y tu PIN.</li>';
    }
    $pend = ($e['registro_estado'] ?? null) === 'pendiente'
        ? '<p style="background:#fffbeb;border-radius:8px;padding:10px 14px;color:#92400e;font-size:13px;">Tu registro todavía está en revisión: podrás entrar en cuanto Recursos Humanos lo apruebe.</p>'
        : '';
    $nombre = $hx($e['nombre']);
    return emailLayout('Tu acceso al Check-in', <<<HTML
<p>Hola <strong>$nombre</strong>,</p>
<p>Este es tu acceso al <strong>Check-in</strong> de $emp para registrar tu entrada y salida desde tu celular:</p>
<ul style="padding-left:20px;margin:8px 0 16px;">$lis</ul>
$pend
<p style="text-align:center;margin:28px 0;">
  <a href="$login" style="background:$color;color:#fff;text-decoration:none;font-weight:700;padding:14px 28px;border-radius:10px;display:inline-block;">Ir al Check-in</a>
</p>
<p style="font-size:13px;color:#475569;"><strong>Tip:</strong> al abrir la liga verás cómo instalar el Check-in en tu celular (Android o iPhone) para tenerlo siempre a la mano.</p>
<p style="font-size:12px;color:#64748b;">Si el botón no funciona, copia esta dirección en tu navegador:<br><span style="word-break:break-all;">$login</span></p>
<p style="font-size:12px;color:#64748b;">¿Olvidaste tu contraseña o PIN? Pide a Recursos Humanos que lo restablezca. Nadie de la empresa te lo pedirá por teléfono.</p>
HTML);
}
