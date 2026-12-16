<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
requirePermiso('configuracion');
require_once __DIR__ . '/../db/csrf.php';
require_once __DIR__ . '/../db/cp_import.php';
require_once __DIR__ . '/../db/foto_upload.php';
require_once __DIR__ . '/../db/color.php';
require_once __DIR__ . '/../db/registro.php';
require_once __DIR__ . '/../db/whatsapp.php';
require_once __DIR__ . '/../db/mailer.php';
$db = getAdminDB();

function fetchAll($result): array {
    $rows = [];
    if ($result) while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}

// ── Guardar sección ───────────────────────────────────────────────────────
$saved  = false;
$errors = [];
$csrf   = generateCsrfToken();

// Mensaje de prueba de WhatsApp Business API (con la plantilla de invitación y datos ficticios)
$waPrueba = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'wa_prueba') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Token inválido.'); }
    $num = whatsappNumero((string)($_POST['wa_numero'] ?? ''));
    if (!waApiConfigurada()) {
        $waPrueba = ['ok' => false, 'error' => 'Primero activa la API y guarda el ID del número, el token y el nombre de la plantilla.'];
    } elseif ($num === '') {
        $waPrueba = ['ok' => false, 'error' => 'Escribe un celular de 10 dígitos (o con lada internacional).'];
    } else {
        $waPrueba = waEnviarPlantilla($num, appConfig('wa_plantilla'), appConfig('wa_idioma', 'es_MX'),
            ['Prueba', appConfig('empresa_nombre', 'Sharclean'), 'EMP-0000'],
            registroCodigoInvitacion(str_repeat('0', 32), 'EMP-0000'));
    }
}

// Correo de prueba: muestra si el servidor aceptó el envío (lo que pase después se ve en cPanel → Rastrear entrega)
$correoPrueba = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'correo_prueba') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Token inválido.'); }
    $to = trim((string)($_POST['correo_destino'] ?? ''));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $correoPrueba = ['ok' => false, 'msg' => 'Escribe un correo válido.'];
    } else {
        $html = emailLayout('Correo de prueba', '<p>Este es un correo de prueba del sistema, enviado el '
              . htmlspecialchars(date('d/m/Y H:i'), ENT_QUOTES, 'UTF-8') . '.</p><p>Si lo recibiste, el envío funciona. '
              . 'En Gmail abre ⋮ → <strong>Mostrar original</strong> y revisa que SPF, DKIM y DMARC digan PASS.</p>');
        $ok   = sendMail($to, 'Prueba de correo – ' . appConfig('empresa_nombre', 'Sharclean'), $html);
        $correoPrueba = ['ok' => $ok, 'msg' => $ok
            ? "El servidor aceptó el correo para $to. Si no llega en 5 minutos (revisa también Spam), entra a cPanel → Correo → Rastrear entrega, busca $to y copia el mensaje que aparece."
            : 'El servidor NO aceptó el correo (la función mail() falló). Revisa el error_log de la carpeta admin/ o pregunta al hosting si el envío desde PHP está habilitado.'];
    }
}

// Importar catálogo de códigos postales (SEPOMEX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'importar_cp') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Token inválido.'); }
    $f = $_FILES['cp_file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        $errors[] = ($f && in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE]))
            ? 'El archivo excede el tamaño máximo de subida del servidor. Sube el .zip en lugar del .txt.'
            : 'Selecciona el archivo descargado de SEPOMEX.';
    } else {
        $r = importarCatalogoCP($db, $f['tmp_name']);
        if ($r['ok']) {
            setAppConfig('cp_catalogo_importado', date('Y-m-d H:i'));
            header('Location: configuracion.php?tab=cp&cp_ok=' . $r['filas']);
            exit;
        }
        $errors[] = $r['error'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['grupo'] ?? '') === 'whatsapp') {
    require_once __DIR__ . '/../db/whatsapp.php';
    foreach (['whatsapp_clientes' => 'clientes', 'whatsapp_reclutamiento' => 'reclutamiento'] as $k => $lbl) {
        $n = trim($_POST[$k] ?? '');
        if ($n !== '' && waNormalizar($n) === '') $errors[] = "El WhatsApp de $lbl debe tener 10 dígitos (ej. 55 1234 5678).";
        elseif ($n !== '') $_POST[$k] = substr(waNormalizar($n), -10);   // se guarda en 10 dígitos
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($errors) && !isset($_POST['accion'])) {
    $grupo = $db->real_escape_string($_POST['grupo'] ?? '');

    // Subida de logo: es público (se ve en el login), por eso va en images/brand/ y no en uploads/
    $logoGuardado = '';
    if (!empty($_FILES['logo_file']['name'])) {
        $r = procesarLogo($_FILES['logo_file'], __DIR__ . '/../images/brand');
        if ($r['ok']) {
            $logoGuardado = 'images/brand/' . $r['filename'];
            $anterior = appConfig('sistema_logo');
            $anteriorPath = __DIR__ . '/../images/brand/' . basename($anterior);
            if (str_starts_with($anterior, 'images/brand/') && is_file($anteriorPath)) unlink($anteriorPath);
        } else {
            $errors[] = $r['error'];
        }
    }

    if (empty($errors)) {
        // Cargar todos los campos del grupo
        $campos = fetchAll($db->query("SELECT clave, tipo FROM config WHERE grupo='$grupo'"));
        foreach ($campos as $c) {
            $clave = $c['clave'];
            if ($clave === 'sistema_logo' && $logoGuardado !== '') {
                $val = $logoGuardado;
            } elseif ($c['tipo'] === 'password' && trim($_POST[$clave] ?? '') === '') {
                continue;   // en blanco = conservar la contraseña actual
            } elseif ($clave === 'wa_activo' && !in_array($_POST[$clave] ?? '', ['0', '1'], true)) {
                continue;
            } elseif ($clave === 'sistema_color' && !preg_match('/^#[0-9a-fA-F]{6}$/', trim($_POST[$clave] ?? ''))) {
                continue;   // solo colores hex válidos (se imprimen dentro de <style>)
            } elseif (isset($_POST[$clave])) {
                $val = trim($_POST[$clave]);
            } else {
                continue;
            }
            $k = $db->real_escape_string($clave);
            $v = $db->real_escape_string($val);
            $db->query("UPDATE config SET valor='$v' WHERE clave='$k'");
        }
        // Invalidar cache
        $saved = true;
        header('Location: configuracion.php?tab='.$grupo.'&saved=1');
        exit;
    }
}

// ── Cargar config ─────────────────────────────────────────────────────────
$tab = in_array($_GET['tab'] ?? '', ['empresa','correo','whatsapp','sistema','cp']) ? $_GET['tab'] : 'empresa';
if (($_POST['grupo'] ?? '') === 'whatsapp') $tab = 'whatsapp';
if (isset($_POST['accion']) && $_POST['accion'] === 'importar_cp') $tab = 'cp';
if (isset($_POST['accion']) && $_POST['accion'] === 'wa_prueba')   $tab = 'whatsapp';
if (isset($_POST['accion']) && $_POST['accion'] === 'correo_prueba') $tab = 'correo';
/* Zona horaria: la del sistema, la que traía el servidor y la de MySQL (para corregir registros viejos) */
$tzInfo = ['sistema' => zonaDefault(), 'servidor_php' => SERVER_TZ_ORIGINAL, 'mysql' => ''];
if ($r = $db->query('SELECT @@global.time_zone AS g, @@system_time_zone AS s')) {
    $t = $r->fetch_assoc();
    $tzInfo['mysql'] = ($t['g'] === 'SYSTEM' ? 'SYSTEM (' . $t['s'] . ')' : $t['g']);
}
$savedMsg = isset($_GET['saved']);

if ($tab === 'cp') {
    $res = $db->query('SELECT COUNT(*) AS n, COUNT(DISTINCT cp) AS cps FROM codigos_postales');
    $cpStats = $res ? $res->fetch_assoc() : null;   // null = tabla aún no migrada
}

$rows_empresa = fetchAll($db->query("SELECT * FROM config WHERE grupo='empresa' ORDER BY orden"));
$rows_correo  = fetchAll($db->query("SELECT * FROM config WHERE grupo='correo'  ORDER BY orden"));
$rows_sistema = fetchAll($db->query("SELECT * FROM config WHERE grupo='sistema' ORDER BY orden"));
$rows_whatsapp = fetchAll($db->query("SELECT * FROM config WHERE grupo='whatsapp' ORDER BY orden"));
$waMensajes    = [];
if ($tab === 'whatsapp' && $rows_whatsapp) {
    try {   // la tabla la crea migrate_whatsapp_v2.sql
        $rm = $db->query('SELECT direccion, telefono, contenido, estado, error, created_at FROM whatsapp_mensajes ORDER BY id DESC LIMIT 15');
        $waMensajes = $rm ? fetchAll($rm) : [];
    } catch (Throwable $t) { $waMensajes = []; }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Configuración — Admin</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,sans-serif;background:var(--n-50);color:var(--n-800);font-size:14px}
a{color:inherit;text-decoration:none}
.body{padding:24px;max-width:860px;margin:0 auto}
/* Tabs */
.tabs{display:flex;gap:2px;border-bottom:2px solid var(--n-200);margin-bottom:28px}
.tab-btn{padding:10px 20px;border:none;background:none;cursor:pointer;font-size:14px;color:var(--n-500);border-bottom:2px solid transparent;margin-bottom:-2px;font-family:inherit}
.tab-btn.active{color:var(--brand-ink);border-bottom-color:var(--brand);font-weight:600}
.tab-btn:hover:not(.active){color:var(--n-800);background:var(--n-100);border-radius:6px 6px 0 0}
/* Formulario */
.card{background:var(--n-0);border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.07);padding:28px 32px;margin-bottom:20px}
.card-title{font-size:16px;font-weight:700;margin-bottom:20px;color:var(--n-800);padding-bottom:12px;border-bottom:1px solid var(--n-100)}
.field{margin-bottom:18px}
.field label{display:block;font-size:12px;font-weight:600;color:var(--n-600);margin-bottom:6px;text-transform:uppercase;letter-spacing:.04em}
.field input,.field textarea,.field select{width:100%;padding:9px 12px;border:1px solid var(--n-300);border-radius:8px;font-size:14px;font-family:inherit;background:var(--n-0);transition:border-color .15s}
.field input:focus,.field textarea:focus,.field select:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px var(--brand-soft)}
.field textarea{resize:vertical;min-height:80px}
.field input[type=color]{height:42px;padding:4px 8px;cursor:pointer}
.field-hint{display:block;font-size:11px;color:var(--n-500);margin-top:4px}
.color-hint{display:flex;align-items:center;gap:6px;font-size:12px;line-height:1.4}
.color-hint .swatch{flex:none;width:14px;height:14px;border-radius:4px;border:1px solid rgba(0,0,0,.15)}
.field-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}

/* Logo preview */
.logo-preview{display:flex;align-items:center;gap:16px;margin-bottom:16px}
.logo-preview img{max-height:56px;max-width:200px;border:1px solid var(--n-200);border-radius:8px;padding:6px;background:var(--n-50)}
.logo-preview span{font-size:12px;color:var(--n-500)}
/* Alert */
.alert{padding:12px 16px;border-radius:8px;margin-bottom:20px;font-size:13px}

/* Password toggle */
.pass-wrap{position:relative}
.pass-wrap input{padding-right:44px}
.wa-steps{padding-left:20px;line-height:1.75;color:var(--n-700);font-size:13px}
.wa-steps li{margin-bottom:6px}
.wa-tpl{background:var(--n-50);border:1px solid var(--n-200);border-radius:8px;padding:12px 14px;font-size:13px;line-height:1.6;white-space:pre-wrap;font-family:ui-monospace,Consolas,monospace;margin:6px 0 12px}
.wa-row{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap}
.wa-row .field{flex:1;min-width:200px;margin-bottom:0}
.pass-toggle{position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--muted);font-size:18px;line-height:1}
</style>
<link rel="stylesheet" href="assets/admin.css?v=<?= @filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>

<?php $navTitle = '⚙️ Configuración'; $activeModule = 'configuracion'; require __DIR__ . '/_nav.php'; ?>

<div class="body" role="main" id="contenido" tabindex="-1">

  <?php if ($savedMsg): ?>
    <div class="alert alert-success">✓ Configuración guardada correctamente.</div>
  <?php endif ?>
  <?php foreach ($errors as $e): ?>
    <div class="alert alert-error">✗ <?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endforeach ?>

  <div class="tabs">
    <button class="tab-btn <?= $tab==='empresa'?'active':'' ?>" onclick="location.href='?tab=empresa'">Empresa</button>
    <button class="tab-btn <?= $tab==='correo'?'active':'' ?>"  onclick="location.href='?tab=correo'">Correo</button>
    <button class="tab-btn <?= $tab==='whatsapp'?'active':'' ?>" onclick="location.href='?tab=whatsapp'">WhatsApp</button>
    <button class="tab-btn <?= $tab==='sistema'?'active':'' ?>" onclick="location.href='?tab=sistema'">Sistema</button>
    <button class="tab-btn <?= $tab==='cp'?'active':'' ?>"      onclick="location.href='?tab=cp'">Códigos postales</button>
  </div>

  <?php
  function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

  function renderField(array $row): void {
    $clave = $row['clave'];
    $val   = (string)($row['valor'] ?? '');
    $lbl   = $row['etiqueta'];
    $tipo  = $row['tipo'];

    echo '<div class="field">';
    echo '<label for="'.h($clave).'">'.h($lbl).'</label>';

    if ($tipo === 'password') {
      echo '<div class="pass-wrap">';
      // Nunca se imprime la contraseña guardada en el HTML; en blanco = conservarla
      echo '<input type="password" id="'.h($clave).'" name="'.h($clave).'" value="" placeholder="'.($val !== '' ? '•••••••• (guardada)' : '').'" autocomplete="new-password">';
      echo '<button type="button" class="pass-toggle" onclick="togglePass(\''.h($clave).'\')">👁</button>';
      echo '</div>';
      echo '<span class="field-hint">Déjalo en blanco para no modificar la contraseña.</span>';
    } elseif ($tipo === 'boolean') {
      echo '<select id="'.h($clave).'" name="'.h($clave).'"><option value="1"'.($val === '1' ? ' selected' : '').'>Sí</option><option value="0"'.($val !== '1' ? ' selected' : '').'>No</option></select>';
    } elseif ($tipo === 'textarea') {
      echo '<textarea id="'.h($clave).'" name="'.h($clave).'" rows="3">'.h($val).'</textarea>';
    } elseif ($tipo === 'color') {
      echo '<input type="color" id="'.h($clave).'" name="'.h($clave).'" value="'.h($val).'" aria-describedby="'.h($clave).'-hint">';
      // Botones, encabezados y títulos usan la versión accesible del color (db/color.php)
      $_mc = marcaColores($val);
      echo '<span class="field-hint color-hint" id="'.h($clave).'-hint">';
      if ($_mc['tinta'] === $_mc['base']) {
        echo 'Este color se lee bien con texto blanco y se usa tal cual.';
      } else {
        echo '<span class="swatch" style="background:'.h($_mc['tinta']).'"></span>'
           . 'Para que el texto se lea bien, botones y títulos usan una versión más oscura: <strong>'.h($_mc['tinta']).'</strong>.';
      }
      echo '</span>';
    } else {
      echo '<input type="'.h($tipo).'" id="'.h($clave).'" name="'.h($clave).'" value="'.h($val).'">';
    }
    echo '</div>';
  }
  ?>

  <!-- ═══ EMPRESA ══════════════════════════════════════════════════════════ -->
  <?php if ($tab === 'empresa'): ?>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="grupo" value="empresa">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card">
      <div class="card-title">Identidad de la empresa</div>
      <div class="field-grid">
        <?php foreach ($rows_empresa as $r): if ($r['clave'] === 'empresa_direccion') continue; ?>
          <?php renderField($r) ?>
        <?php endforeach ?>
      </div>
      <?php foreach ($rows_empresa as $r): if ($r['clave'] !== 'empresa_direccion') continue; ?>
        <?php renderField($r) ?>
      <?php endforeach ?>
    </div>
    <div style="display:flex;justify-content:flex-end">
      <button type="submit" class="btn btn-primary">Guardar empresa</button>
    </div>
  </form>

  <!-- ═══ CORREO ═══════════════════════════════════════════════════════════ -->
  <?php elseif ($tab === 'correo'): ?>
  <form method="post">
    <input type="hidden" name="grupo" value="correo">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card">
      <div class="card-title">Correo electrónico</div>
      <p style="font-size:13px;color:var(--n-500);margin-bottom:20px;line-height:1.6">
        Estos valores controlan el remitente (<strong>From</strong>) de todos los correos automáticos
        que envía el sistema (notificaciones de contacto, cotizaciones, solicitudes de empleo).
      </p>
      <?php foreach ($rows_correo as $r): renderField($r); endforeach ?>
      <span class="field-hint">La dirección del remitente debe ser de tu dominio (@<?= h(parse_url(appBaseUrl(), PHP_URL_HOST) ?: 'tu-dominio') ?>). Con una de Gmail u otro dominio, Gmail rechaza los correos.</span>
    </div>
    <div style="display:flex;justify-content:flex-end;margin-bottom:20px">
      <button type="submit" class="btn btn-primary">Guardar correo</button>
    </div>
  </form>

  <form method="post" class="card">
    <input type="hidden" name="accion" value="correo_prueba">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card-title">Correo de prueba</div>
    <?php if ($correoPrueba): ?>
      <div class="alert <?= $correoPrueba['ok'] ? 'alert-success' : 'alert-error' ?>"><?= $correoPrueba['ok'] ? '✓ ' : '✗ ' ?><?= h($correoPrueba['msg']) ?></div>
    <?php endif ?>
    <div class="wa-row">
      <div class="field">
        <label for="correo_destino">Enviar un correo de prueba a</label>
        <input type="email" id="correo_destino" name="correo_destino" placeholder="tucorreo@gmail.com" value="<?= h($_POST['correo_destino'] ?? '') ?>">
      </div>
      <button type="submit" class="btn btn-primary">Enviar prueba</button>
    </div>
  </form>

  <!-- ═══ WHATSAPP ═════════════════════════════════════════════════════════ -->
  <?php elseif ($tab === 'whatsapp'): ?>
  <?php $waUrlBoton = appBaseUrl() . '/portal/registro.php?i={{1}}'; ?>
  <?php if (!$rows_whatsapp): ?>
    <div class="alert alert-error">Para habilitar esta sección ejecuta <code>db/migrate_whatsapp_v1.sql</code> y <code>db/migrate_whatsapp_v2.sql</code>.</div>
  <?php else:
    // Números del sitio (wa.me) vs. credenciales de la API / webhook / bot
    $waClavesSitio = ['whatsapp_clientes', 'whatsapp_msg_clientes', 'whatsapp_reclutamiento', 'whatsapp_msg_reclutamiento'];
    $waSitio = array_filter($rows_whatsapp, fn($r) => in_array($r['clave'], $waClavesSitio, true));
    $waApi   = array_filter($rows_whatsapp, fn($r) => !in_array($r['clave'], $waClavesSitio, true));
    $waCfg   = array_column($rows_whatsapp, 'valor', 'clave');
    $waChk = [
      'API activada'                                         => ($waCfg['wa_activo'] ?? '') === '1',
      'ID del número de teléfono (Phone number ID) capturado' => ($waCfg['wa_phone_number_id'] ?? '') !== '',
      'Token de acceso guardado'                             => strlen(waToken()) > 20,
      'Token de verificación del webhook capturado'          => ($waCfg['whatsapp_api_verify_token'] ?? '') !== '',
      'WHATSAPP_APP_SECRET en el .env (para el webhook / bot)' => (string)($_ENV['WHATSAPP_APP_SECRET'] ?? '') !== '',
      'cURL disponible en el servidor'                       => function_exists('curl_init'),
    ];
  ?>
  <?php if (!isset($waCfg['whatsapp_clientes'])): ?>
    <div class="alert alert-error">Falta ejecutar <code>db/migrate_whatsapp_v2.sql</code> (números del sitio, bot y webhook).</div>
  <?php endif ?>
  <?php if ($waPrueba): ?>
    <div class="alert <?= $waPrueba['ok'] ? 'alert-success' : 'alert-error' ?>">
      <?= $waPrueba['ok'] ? '✓ Mensaje de prueba enviado. Revisa WhatsApp en ese celular.' : '✗ ' . h($waPrueba['error']) ?>
    </div>
  <?php endif ?>

  <?php if ($waSitio): ?>
  <form method="post">
    <input type="hidden" name="grupo" value="whatsapp">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card">
      <div class="card-title">WhatsApp del sitio web</div>
      <p style="font-size:13px;color:var(--n-500);margin-bottom:18px;line-height:1.6">
        Todos los botones y enlaces de WhatsApp del sitio salen de aquí. Si el de clientes queda vacío, se usa el de reclutamiento.
        <?php foreach (['clientes', 'reclutamiento'] as $c): $l = waLink($c); if ($l): ?>
          <br><a href="<?= h($l) ?>" target="_blank" rel="noopener" style="color:var(--brand-ink);text-decoration:underline">Probar enlace de <?= $c ?></a>
        <?php endif; endforeach ?>
      </p>
      <div class="field-grid"><?php foreach ($waSitio as $r) renderField($r); ?></div>
      <div style="display:flex;justify-content:flex-end;margin-top:12px">
        <button type="submit" class="btn btn-primary">Guardar números</button>
      </div>
    </div>
  </form>
  <?php endif ?>

  <div class="card">
    <div class="card-title">WhatsApp Business API (Meta)</div>
    <p style="font-size:13px;color:var(--n-500);margin-bottom:14px;line-height:1.6">
      Con la API, las invitaciones a los empleados se envían desde el servidor a todos los seleccionados con un clic,
      y el mismo bot del chat del sitio contesta los mensajes que lleguen por WhatsApp.
      Mientras esté desactivada, en Empleados → Invitar solo se puede usar WhatsApp Web (uno por uno) y el sitio usa enlaces normales.
      Meta cobra cada mensaje de tipo <strong>Utilidad</strong> (centavos de dólar).
    </p>
    <ol class="wa-steps">
      <li>En <strong>developers.facebook.com</strong> crea una app tipo <strong>Empresa</strong> y agrégale el producto <strong>WhatsApp</strong>. Registra y verifica el número que enviará los mensajes (no puede estar usándose en la app normal de WhatsApp).</li>
      <li>En <strong>WhatsApp → Configuración de la API</strong> copia el <strong>Identificador del número de teléfono</strong> (Phone number ID).</li>
      <li>En <strong>business.facebook.com → Configuración → Usuarios del sistema</strong> crea un usuario, asígnale la app y la cuenta de WhatsApp, y genera un <strong>token permanente</strong> con el permiso <code>whatsapp_business_messaging</code>.</li>
      <li>En <strong>Administrador de WhatsApp → Plantillas</strong> crea la plantilla de abajo y espera a que Meta la apruebe (de minutos a horas).</li>
      <li>Llena los datos de esta página, pon <strong>Activar = Sí</strong>, guarda y envía un mensaje de prueba.</li>
      <li>Para que el bot conteste: en la app de Meta → <strong>WhatsApp → Configuración</strong> registra el webhook
        <code><?= h(appBaseUrl() . '/whatsapp/webhook.php') ?></code> con el mismo <strong>token de verificación</strong> de abajo,
        suscríbete al campo <code>messages</code> y pon el <strong>secreto de la app</strong> en el <code>.env</code> del servidor como <code>WHATSAPP_APP_SECRET</code>.</li>
    </ol>
    <ul style="list-style:none;font-size:13px;margin-top:12px;display:grid;gap:6px">
      <?php foreach ($waChk as $txt => $ok): ?>
        <li><span class="badge" style="background:<?= $ok ? 'var(--tone-success-bg)' : 'var(--tone-warning-bg)' ?>;color:<?= $ok ? 'var(--tone-success)' : 'var(--tone-warning)' ?>"><?= $ok ? 'Listo' : 'Falta' ?></span> <?= h($txt) ?></li>
      <?php endforeach ?>
    </ul>
  </div>

  <div class="card">
    <div class="card-title">Plantilla de invitación (créala igual en Meta)</div>
    <div style="font-size:13px;color:var(--n-700);line-height:1.7">
      <strong>Categoría:</strong> Utilidad · <strong>Nombre:</strong> <code><?= h(appConfig('wa_plantilla', 'invitacion_portal')) ?></code> · <strong>Idioma:</strong> Español (MEX)
    </div>
    <div style="font-size:12px;font-weight:600;color:var(--n-600);margin-top:12px">CUERPO</div>
    <div class="wa-tpl">Hola {{1}}, Recursos Humanos de {{2}} te invita a activar tu cuenta del portal de empleados para registrar tu asistencia desde tu celular.

Tu número de empleado es {{3}}. Toca el botón para comenzar; te pediremos el teléfono o correo que diste al contratarte, una selfie y tu contraseña o PIN.</div>
    <div style="font-size:12px;color:var(--n-500)">Ejemplos para Meta: {{1}} = Juan, {{2}} = <?= h(appConfig('empresa_nombre', 'Sharclean')) ?>, {{3}} = EMP-0012</div>
    <div style="font-size:12px;font-weight:600;color:var(--n-600);margin-top:12px">BOTÓN · Visitar sitio web · URL dinámica</div>
    <div class="wa-tpl">Texto: Activar mi cuenta
URL:   <?= h($waUrlBoton) ?></div>
    <div style="font-size:12px;color:var(--n-500)">Ejemplo de la variable del botón: <code>0123456789abcdef0123456789abcdef-EMP-0012</code></div>
    <div style="font-size:12px;font-weight:600;color:var(--n-600);margin-top:12px">SEGUNDO BOTÓN · Visitar sitio web · URL estática</div>
    <div class="wa-tpl">Texto: Ya tengo cuenta: checar
URL:   <?= h(portalLoginUrl()) ?></div>
    <div style="font-size:12px;color:var(--n-500)">Este botón va <strong>después</strong> del de "Activar mi cuenta" (el orden importa). Si tu plantilla ya está aprobada sin él, puedes agregarlo editándola en Meta; mientras tanto sigue funcionando igual.</div>
  </div>

  <form method="post">
    <input type="hidden" name="grupo" value="whatsapp">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card">
      <div class="card-title">Credenciales</div>
      <?php foreach ($waApi as $r): ?>
        <?php if ($r['clave'] === 'wa_activo'): ?>
          <div class="field">
            <label for="wa_activo">Activar envío por WhatsApp Business API</label>
            <select id="wa_activo" name="wa_activo">
              <option value="0" <?= $r['valor'] !== '1' ? 'selected' : '' ?>>No (solo WhatsApp Web)</option>
              <option value="1" <?= $r['valor'] === '1' ? 'selected' : '' ?>>Sí</option>
            </select>
          </div>
        <?php else: renderField($r); endif ?>
      <?php endforeach ?>
    </div>
    <div style="display:flex;justify-content:flex-end;margin-bottom:20px">
      <button type="submit" class="btn btn-primary">Guardar WhatsApp</button>
    </div>
  </form>

  <form method="post" class="card">
    <input type="hidden" name="accion" value="wa_prueba">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card-title">Mensaje de prueba</div>
    <div class="wa-row">
      <div class="field">
        <label for="wa_numero">Celular que recibirá la prueba</label>
        <input type="tel" id="wa_numero" name="wa_numero" placeholder="55 1234 5678" value="<?= h($_POST['wa_numero'] ?? '') ?>">
      </div>
      <button type="submit" class="btn btn-primary">Enviar prueba</button>
    </div>
    <span class="field-hint">Usa la plantilla con datos ficticios (EMP-0000). El enlace del botón no activa ninguna cuenta.</span>
  </form>

  <?php if ($waMensajes): ?>
  <div class="card">
    <div class="card-title">Últimos mensajes por la API</div>
    <table style="width:100%;font-size:12.5px;border-collapse:collapse">
      <?php foreach ($waMensajes as $m): ?>
      <tr style="border-top:1px solid var(--n-100)">
        <td style="padding:6px 4px;white-space:nowrap;color:var(--n-500)"><?= h(substr($m['created_at'], 0, 16)) ?></td>
        <td style="padding:6px 4px"><?= $m['direccion'] === 'entrante' ? '⬅' : '➡' ?> <?= h($m['telefono']) ?></td>
        <td style="padding:6px 4px"><?= h(mb_strimwidth((string)$m['contenido'], 0, 90, '…')) ?></td>
        <td style="padding:6px 4px;color:var(--n-500)"><?= h($m['estado'] ?? '') ?><?= $m['error'] ? ' · ' . h($m['error']) : '' ?></td>
      </tr>
      <?php endforeach ?>
    </table>
  </div>
  <?php endif ?>
  <?php endif ?>

  <!-- ═══ SISTEMA ══════════════════════════════════════════════════════════ -->
  <?php elseif ($tab === 'sistema'): ?>
  <form method="post" enctype="multipart/form-data">
    <input type="hidden" name="grupo" value="sistema">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <div class="card">
      <div class="card-title">Apariencia y nombre del sistema</div>

      <?php
      $logoActual = appConfig('sistema_logo', 'images/logo.png');
      ?>
      <div class="field">
        <label>Logo actual</label>
        <div class="logo-preview">
          <img src="../<?= h($logoActual) ?>?t=<?= time() ?>" alt="Logo actual" id="logo-preview-img">
          <span><?= h($logoActual) ?></span>
        </div>
      </div>
      <div class="field">
        <label for="logo_file">Subir nuevo logo</label>
        <input type="file" id="logo_file" name="logo_file" accept=".png,.jpg,.jpeg,.webp"
               onchange="previewLogo(this)">
        <span class="field-hint">PNG, JPG o WEBP · Máx. 2 MB · Recomendado: fondo transparente</span>
      </div>

      <?php foreach ($rows_sistema as $r): if ($r['clave'] === 'sistema_logo') continue; renderField($r); endforeach ?>
    </div>
    <div style="display:flex;justify-content:flex-end">
      <button type="submit" class="btn btn-primary">Guardar sistema</button>
    </div>
  </form>

  <!-- ═══ CÓDIGOS POSTALES ═════════════════════════════════════════════════ -->
  <div class="card">
    <div class="card-title">Zona horaria</div>
    <p style="font-size:13px;color:var(--n-600);line-height:1.7">
      <strong>Zona del sistema:</strong> <?= h($tzInfo['sistema']) ?> — <?= h(date('d/m/Y H:i')) ?><br>
      <strong>Zona que traía el servidor (PHP):</strong> <?= h($tzInfo['servidor_php']) ?><br>
      <strong>Zona de MySQL:</strong> <?= h($tzInfo['mysql']) ?>
    </p>
    <p class="field-hint" style="margin-top:8px">La zona del sistema se cambia con <code>APP_TIMEZONE</code> en el <code>.env</code>.
      Cada empleado puede tener su propia zona en su ficha (pestaña Laboral).</p>
  </div>

  <?php elseif ($tab === 'cp'): ?>
  <?php if (isset($_GET['cp_ok'])): ?>
    <div class="alert alert-success">✓ Catálogo importado: <?= number_format((int)$_GET['cp_ok']) ?> registros.</div>
  <?php endif ?>
  <div class="card">
    <div class="card-title">Catálogo Nacional de Códigos Postales</div>
    <?php if ($cpStats === null): ?>
      <div class="alert alert-error">La tabla <code>codigos_postales</code> no existe. Ejecuta primero <code>db/migrate_codigos_postales_v1.sql</code>.</div>
    <?php else: ?>
      <p style="margin-bottom:6px">
        <strong><?= number_format((int)$cpStats['n']) ?></strong> asentamientos en
        <strong><?= number_format((int)$cpStats['cps']) ?></strong> códigos postales.
      </p>
      <p class="field-hint" style="margin-bottom:20px">
        Última importación: <?= appConfig('cp_catalogo_importado') !== '' ? h(appConfig('cp_catalogo_importado')) : 'nunca' ?>.
        Se usa para autollenar Colonia, Ciudad y Estado al capturar el C.P. de un empleado.
      </p>
    <?php endif ?>

    <form method="post" enctype="multipart/form-data"
          onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Importando… (puede tardar un minuto)'">
      <input type="hidden" name="accion" value="importar_cp">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <div class="field">
        <label for="cp_file">Archivo de SEPOMEX</label>
        <input type="file" id="cp_file" name="cp_file" accept=".zip,.txt" required>
        <span class="field-hint">
          Descárgalo en <a href="https://www.correosdemexico.gob.mx/SSLServicios/ConsultaCP/CodigoPostal_Exportar.aspx"
          target="_blank" rel="noopener" style="color:var(--brand-ink);text-decoration:underline">Correos de México</a>
          eligiendo <em>Todos</em> los estados y formato <em>TXT</em>. Sube el .zip tal cual o el CPdescarga.txt.
          La importación reemplaza el catálogo completo.
        </span>
      </div>
      <div style="display:flex;justify-content:flex-end">
        <button type="submit" class="btn btn-primary" <?= $cpStats === null ? 'disabled' : '' ?>>Importar catálogo</button>
      </div>
    </form>
  </div>
  <?php endif ?>

</div>

<script>
function togglePass(id) {
  const el = document.getElementById(id);
  el.type = el.type === 'password' ? 'text' : 'password';
}
function previewLogo(input) {
  if (input.files && input.files[0]) {
    const reader = new FileReader();
    reader.onload = e => document.getElementById('logo-preview-img').src = e.target.result;
    reader.readAsDataURL(input.files[0]);
  }
}
</script>
</body>
</html>
