<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
requirePermiso('usuarios');
require_once __DIR__ . '/../db/mailer.php';
$db = getAdminDB();

function fetchAll($result): array {
    $rows = [];
    if ($result) while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$me    = adminUser();
$csrf  = generateCsrfToken();
$saved = false;
$errors= [];
$tab   = in_array($_GET['tab'] ?? '', ['usuarios','perfiles']) ? $_GET['tab'] : 'usuarios';

/* ── POST: guardar usuario ─────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act      = $_POST['action']   ?? '';
    $uid      = (int)($_POST['uid'] ?? 0);

    // Solo un super_admin puede crear o modificar cuentas super_admin
    // (el formulario oculta la opción; aquí se hace cumplir del lado del servidor)
    $esSuper = $me['slug'] === 'super_admin';
    if (!$esSuper && $uid > 0) {
        $tgt = $db->query("SELECT p.slug FROM admin_usuarios u JOIN admin_perfiles p ON p.id=u.perfil_id WHERE u.id=$uid LIMIT 1");
        if ((($tgt ? $tgt->fetch_assoc() : null)['slug'] ?? '') === 'super_admin') {
            http_response_code(403);
            exit('No autorizado para modificar una cuenta de Super Administrador.');
        }
    }

    if ($act === 'save_user') {
        $nombre   = trim($_POST['nombre']    ?? '');
        $email    = trim($_POST['email']     ?? '') ?: null;
        $username = trim($_POST['username']  ?? '');
        $pass     = $_POST['pass']     ?? '';
        $perfil_id= (int)($_POST['perfil_id'] ?? 1);
        // Si se edita la propia cuenta, activo viene disabled y no se envía en POST
        // — preservar el valor actual en lugar de poner 0.
        if ($uid > 0 && $uid === $me['id']) {
            $cur = $db->query("SELECT activo FROM admin_usuarios WHERE id=$uid LIMIT 1")->fetch_assoc();
            $activo = (int)($cur['activo'] ?? 1);
        } else {
            $activo = isset($_POST['activo']) ? 1 : 0;
        }

        $pSlug = $db->query("SELECT slug FROM admin_perfiles WHERE id=$perfil_id LIMIT 1");
        $pSlug = $pSlug ? ($pSlug->fetch_assoc()['slug'] ?? null) : null;
        if ($pSlug === null) $errors[] = 'Perfil no válido.';
        elseif ($pSlug === 'super_admin' && !$esSuper) $errors[] = 'Solo un Super Administrador puede asignar ese perfil.';
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'El email no es válido.';
        if (!$nombre || !$username) $errors[] = 'Nombre y usuario son obligatorios.';
        if (strlen($username) < 3)  $errors[] = 'El usuario debe tener al menos 3 caracteres.';
        if (!$uid && strlen($pass) < 8) $errors[] = 'La contraseña debe tener al menos 8 caracteres.';
        if ($pass && strlen($pass) < 8) $errors[] = 'La nueva contraseña debe tener al menos 8 caracteres.';

        if (empty($errors)) {
            $n = $db->real_escape_string($nombre);
            $e = $email ? $db->real_escape_string($email) : null;
            $u = $db->real_escape_string($username);
            $e_val = $e ? "'$e'" : 'NULL';

            if ($uid > 0) {
                // Editar
                $hashSql = '';
                if ($pass) {
                    $h_val = $db->real_escape_string(password_hash($pass, PASSWORD_DEFAULT));
                    $hashSql = ", password_hash='$h_val'";
                }
                $ok = $db->query(
                    "UPDATE admin_usuarios SET nombre='$n', email=$e_val, username='$u',
                     perfil_id=$perfil_id, activo=$activo $hashSql WHERE id=$uid"
                );
            } else {
                // Nuevo
                $h_val = $db->real_escape_string(password_hash($pass, PASSWORD_DEFAULT));
                $ok = $db->query(
                    "INSERT INTO admin_usuarios (nombre, email, username, password_hash, perfil_id, activo)
                     VALUES ('$n', $e_val, '$u', '$h_val', $perfil_id, $activo)"
                );
            }
            if ($ok && !$db->error) {
                $saved = true;
                header('Location: usuarios.php?tab=usuarios&saved=1');
                exit;
            } else {
                $errors[] = str_contains($db->error ?? '', 'Duplicate') ? 'Ese nombre de usuario ya existe.' : ($db->error ?: 'Error al guardar.');
            }
        }
    }

    if ($act === 'toggle_activo' && $uid > 0 && $uid !== $me['id']) {
        $db->query("UPDATE admin_usuarios SET activo = NOT activo WHERE id=$uid");
        header('Location: usuarios.php?tab=usuarios'); exit;
    }

    if ($act === 'delete_user' && $uid > 0 && $uid !== $me['id']) {
        $fr = $db->query("SELECT foto FROM admin_usuarios WHERE id=$uid LIMIT 1");
        $f  = basename((string)(($fr ? $fr->fetch_assoc() : null)['foto'] ?? ''));
        if ($f !== '' && is_file(__DIR__ . '/../uploads/usuarios/' . $f)) unlink(__DIR__ . '/../uploads/usuarios/' . $f);
        $db->query("DELETE FROM admin_usuarios WHERE id=$uid");
        header('Location: usuarios.php?tab=usuarios'); exit;
    }

    if ($act === 'send_reset' && $uid > 0) {
        $row = $db->query("SELECT id, nombre, email FROM admin_usuarios WHERE id=$uid LIMIT 1")->fetch_assoc();
        if (!$row || !$row['email']) {
            header('Location: usuarios.php?tab=usuarios&reset_err=1'); exit;
        }
        // Invalidar tokens anteriores
        $db->query("UPDATE admin_reset_tokens SET used=1 WHERE user_id=$uid");
        $token   = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', time() + 3600);
        $t = $db->real_escape_string($token);
        $db->query("INSERT INTO admin_reset_tokens (user_id, token, expires_at) VALUES ($uid, '$t', '$expires')");

        // APP_URL (.env) en lugar del Host de la petición: evita enlaces de reseteo hacia dominios falsos
        $link = appBaseUrl() . '/admin/reset_password.php?token=' . urlencode($token);

        $nombre = h($row['nombre']);
        require_once __DIR__ . '/../db/color.php';
        $btnColor = marcaColores(appConfig('sistema_color', COLOR_MARCA_DEFAULT))['tinta'];
        $html   = emailLayout('Restablecer contraseña', <<<HTML
<h2 style="margin:0 0 16px;font-size:20px;">Restablecer contraseña</h2>
<p>Hola <strong>$nombre</strong>,</p>
<p>Recibiste este correo porque se solicitó restablecer la contraseña de tu cuenta en el sistema administrativo de Sharclean.</p>
<p style="margin:24px 0;">
  <a href="$link"
     style="display:inline-block;background:$btnColor;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;font-size:15px;">
    Restablecer contraseña
  </a>
</p>
<p style="font-size:13px;color:#64748b;">El enlace expira en <strong>1 hora</strong>. Si no solicitaste este cambio, ignora este mensaje.</p>
<p style="font-size:12px;color:#64748b;word-break:break-all;">Si el botón no funciona, copia este enlace en tu navegador:<br>$link</p>
HTML);
        $sent = sendMail($row['email'], 'Restablecer contraseña – Sharclean Admin', $html);
        header('Location: usuarios.php?tab=usuarios&reset_ok=' . ($sent ? '1' : '0')); exit;
    }
}

/* ── Datos ─────────────────────────────────────────────────── */
$savedMsg  = isset($_GET['saved']);
$editUid   = (int)($_GET['edit'] ?? 0);
$editRow   = null;
$showForm  = isset($_GET['new']) || $editUid > 0;

if ($editUid > 0) {
    $editRow = $db->query("SELECT * FROM admin_usuarios WHERE id=$editUid LIMIT 1")->fetch_assoc();
}

$sqlUsuarios = "SELECT u.id, u.nombre, u.username, u.email, u.activo, u.ultimo_login, %s p.nombre AS perfil, p.slug AS perfil_slug
     FROM admin_usuarios u
     JOIN admin_perfiles p ON p.id = u.perfil_id
     ORDER BY u.id";
$res = $db->query(sprintf($sqlUsuarios, 'u.foto,'));
if ($res === false) $res = $db->query(sprintf($sqlUsuarios, ''));   // migrate_admin_v2.sql aún no ejecutada
$usuarios = fetchAll($res);

$perfiles = fetchAll($db->query("SELECT * FROM admin_perfiles ORDER BY id"));

$PERMISOS_LABELS = [
    '*'             => '🌟 Todo',
    'panel'         => 'Panel',
    'empleados'     => '👥 Empleados',
    'asistencia'    => '📅 Asistencia',
    'nomina'        => '📋 Nómina',
    'vacaciones'    => '🏖 Vacaciones',
    'finiquitos'    => '💼 Finiquitos',
    'reportes'      => '📊 Reportes',
    'configuracion' => '⚙️ Config',
    'usuarios'      => '👤 Usuarios',
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Usuarios – Admin</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,sans-serif;background:var(--n-50);color:var(--n-800);font-size:14px}
a{color:inherit;text-decoration:none}
.body{padding:24px;max-width:1100px;margin:0 auto}
/* Tabs */
.tabs{display:flex;gap:2px;border-bottom:2px solid var(--n-200);margin-bottom:24px}
.tab-btn{padding:10px 20px;border:none;background:none;cursor:pointer;font-size:14px;color:var(--n-500);border-bottom:2px solid transparent;margin-bottom:-2px;font-family:inherit}
.tab-btn.active{color:var(--brand-ink);border-bottom-color:var(--brand);font-weight:600}
.tab-btn:hover:not(.active){color:var(--n-800);background:var(--n-100);border-radius:6px 6px 0 0}
/* Cards */
.card{background:var(--n-0);border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.06);overflow:hidden;margin-bottom:20px}
.card-head{display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid var(--n-100)}
.card-head h3{font-size:15px;font-weight:700}
/* Table */
table{width:100%;border-collapse:collapse}
th{padding:10px 14px;text-align:left;font-size:12px;font-weight:600;color:var(--n-500);background:var(--n-50);border-bottom:1px solid var(--n-200);white-space:nowrap}
td{padding:10px 14px;border-bottom:1px solid var(--n-100);vertical-align:middle}
tr:last-child td{border-bottom:none}
tr:hover td{background:var(--n-50)}
/* Form */
.form-wrap{padding:24px}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.field{margin-bottom:0}
.field label{display:block;font-size:12px;font-weight:600;color:var(--n-600);margin-bottom:6px;text-transform:uppercase;letter-spacing:.04em}
.field input,.field select{width:100%;padding:9px 12px;border:1px solid var(--n-300);border-radius:7px;font-size:14px;font-family:inherit;background:var(--n-0);transition:border-color .15s}
.field input:focus,.field select:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px var(--brand-soft)}
.field-hint{font-size:11px;color:var(--muted);margin-top:4px}
.check-row{display:flex;align-items:center;gap:8px;margin-top:8px}
.check-row input{width:auto}
/* Buttons */
.btn{display:inline-flex;align-items:center;gap:5px;padding:7px 14px;border-radius:7px;border:none;cursor:pointer;font-size:13px;font-family:inherit;font-weight:500;transition:background .15s}

.btn-grp{display:flex;gap:6px;flex-wrap:wrap}
/* Badges */
.badge{display:inline-block;padding:2px 8px;border-radius:99px;font-size:11px;font-weight:600}
.badge-green{background:var(--green-bg);color:var(--green-ink)}
.badge-gray{background:var(--n-100);color:var(--n-600)}
.badge-blue{background:var(--blue-bg);color:var(--blue-ink)}
/* Permisos tags */
.perm-tag{display:inline-block;background:var(--blue-bg);color:var(--blue-ink);border:1px solid var(--blue-line);padding:2px 7px;border-radius:5px;font-size:11px;margin:2px}
/* Alerts */
.alert{padding:12px 16px;border-radius:8px;margin-bottom:20px;font-size:13px}

.no-data{padding:48px;text-align:center;color:var(--muted);font-size:13px}
.me-badge{font-size:10px;background:var(--amber-bg);color:var(--amber-ink);padding:1px 5px;border-radius:4px;margin-left:4px}
.u-name{display:inline-flex;align-items:center;gap:10px}
.u-av{width:30px;height:30px;border-radius:50%;object-fit:cover;flex:0 0 30px;display:inline-grid;place-items:center;background:var(--blue-bg);color:var(--blue-ink);font-weight:700;font-size:12px;text-transform:uppercase}
</style>
<link rel="stylesheet" href="assets/admin.css?v=<?= @filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>
<?php
$navTitle    = '👤 Usuarios';
$activeModule = 'usuarios';
require __DIR__ . '/_nav.php';
?>
<div class="body" role="main" id="contenido" tabindex="-1">

  <?php if ($savedMsg): ?>
    <div class="alert alert-success">✓ Usuario guardado correctamente.</div>
  <?php endif ?>
  <?php if (isset($_GET['reset_ok'])): ?>
    <?php if ($_GET['reset_ok'] === '1'): ?>
      <div class="alert alert-success">✓ Correo de reseteo enviado correctamente.</div>
    <?php else: ?>
      <div class="alert alert-error">✗ No se pudo enviar el correo. Verifica la configuración SMTP.</div>
    <?php endif ?>
  <?php endif ?>
  <?php if (isset($_GET['reset_err'])): ?>
    <div class="alert alert-error">✗ Este usuario no tiene email registrado. Agrégalo primero.</div>
  <?php endif ?>
  <?php foreach ($errors as $err): ?>
    <div class="alert alert-error">✗ <?= h($err) ?></div>
  <?php endforeach ?>

  <?php if ($tab === 'usuarios' && !$showForm): ?>
  <div class="page-head">
    <div class="page-actions"><a href="?tab=usuarios&new=1" class="btn btn-primary">+ Nuevo usuario</a></div>
  </div>
  <?php endif ?>

  <div class="tabs">
    <button class="tab-btn <?= $tab==='usuarios'?'active':'' ?>" onclick="location.href='?tab=usuarios'">Usuarios</button>
    <button class="tab-btn <?= $tab==='perfiles'?'active':'' ?>" onclick="location.href='?tab=perfiles'">Perfiles</button>
  </div>

  <?php if ($tab === 'usuarios'): ?>

  <!-- ═══ LISTA + FORMULARIO ════════════════════════════════════ -->
  <?php if ($showForm): ?>
  <div class="card" style="margin-bottom:20px">
    <div class="card-head">
      <h3><?= $editUid ? 'Editar usuario' : 'Nuevo usuario' ?></h3>
      <a href="?tab=usuarios" class="btn btn-outline btn-sm">✕ Cancelar</a>
    </div>
    <form method="post" class="form-wrap">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="save_user">
      <input type="hidden" name="uid" value="<?= $editUid ?>">
      <div class="form-grid" style="margin-bottom:16px">
        <div class="field">
          <label>Nombre completo</label>
          <input type="text" name="nombre" required value="<?= h($editRow['nombre'] ?? $_POST['nombre'] ?? '') ?>">
        </div>
        <div class="field">
          <label>Email</label>
          <input type="email" name="email" value="<?= h($editRow['email'] ?? $_POST['email'] ?? '') ?>">
        </div>
        <div class="field">
          <label>Nombre de usuario</label>
          <input type="text" name="username" required autocomplete="off"
                 value="<?= h($editRow['username'] ?? $_POST['username'] ?? '') ?>"
                 <?= ($editUid && $editUid === $me['id']) ? 'readonly' : '' ?>>
        </div>
        <div class="field">
          <label>Perfil</label>
          <select name="perfil_id">
            <?php foreach ($perfiles as $p):
              $sel = ((int)($editRow['perfil_id'] ?? $_POST['perfil_id'] ?? 1)) === (int)$p['id'] ? 'selected' : '';
              // Evitar que alguien se asigne super_admin si no es super_admin
              if ($p['slug'] === 'super_admin' && $me['slug'] !== 'super_admin') continue;
            ?>
            <option value="<?= $p['id'] ?>" <?= $sel ?>><?= h($p['nombre']) ?></option>
            <?php endforeach ?>
          </select>
        </div>
        <div class="field">
          <label><?= $editUid ? 'Nueva contraseña' : 'Contraseña' ?></label>
          <input type="password" name="pass" autocomplete="new-password"
                 <?= $editUid ? '' : 'required' ?> placeholder="<?= $editUid ? 'Dejar en blanco para no cambiar' : 'Mínimo 8 caracteres' ?>">
          <?php if ($editUid): ?><span class="field-hint">Dejar en blanco para mantener la actual.</span><?php endif ?>
        </div>
        <div class="field" style="display:flex;align-items:flex-end">
          <div class="check-row">
            <input type="checkbox" name="activo" id="activo" value="1"
                   <?= ($editRow ? (int)$editRow['activo'] : 1) ? 'checked' : '' ?>
                   <?= ($editUid && $editUid === $me['id']) ? 'disabled' : '' ?>>
            <label for="activo" style="text-transform:none;letter-spacing:0;font-size:14px">Usuario activo</label>
          </div>
        </div>
      </div>
      <button type="submit" class="btn btn-primary">Guardar usuario</button>
    </form>
  </div>
  <?php endif ?>

  <div class="card">
    <div class="card-head">
      <h3>Usuarios del sistema</h3>
    </div>
    <?php if (empty($usuarios)): ?>
      <div class="no-data">No hay usuarios registrados.</div>
    <?php else: ?>
    <table>
      <thead><tr>
        <th>#</th><th>Nombre</th><th>Usuario</th><th>Email</th>
        <th>Perfil</th><th>Último acceso</th><th>Estado</th><th>Acciones</th>
      </tr></thead>
      <tbody>
      <?php foreach ($usuarios as $u): $isMe = (int)$u['id'] === $me['id']; ?>
        <tr>
          <td><?= $u['id'] ?></td>
          <td>
            <span class="u-name">
              <?php if (!empty($u['foto'])): ?>
                <img class="u-av" src="usuario_foto.php?id=<?= (int)$u['id'] ?>&amp;v=<?= substr(md5($u['foto']), 0, 8) ?>" alt="">
              <?php else: ?>
                <span class="u-av"><?= h(function_exists('mb_substr') ? mb_substr($u['nombre'], 0, 1) : substr($u['nombre'], 0, 1)) ?></span>
              <?php endif ?>
              <?= h($u['nombre']) ?>
              <?php if ($isMe): ?><span class="me-badge">Tú</span><?php endif ?>
            </span>
          </td>
          <td style="font-family:monospace;font-size:13px"><?= h($u['username']) ?></td>
          <td><?= $u['email'] ? h($u['email']) : '<span style="color:var(--muted)">—</span>' ?></td>
          <td>
            <span class="badge <?= $u['perfil_slug']==='super_admin'?'badge-blue':'badge-gray' ?>">
              <?= h($u['perfil']) ?>
            </span>
          </td>
          <td style="font-size:12px;color:var(--n-500)">
            <?= $u['ultimo_login'] ? date('d/m/Y H:i', strtotime($u['ultimo_login'])) : '—' ?>
          </td>
          <td>
            <span class="badge <?= $u['activo']?'badge-green':'badge-gray' ?>">
              <?= $u['activo'] ? 'Activo' : 'Inactivo' ?>
            </span>
          </td>
          <td>
            <div class="btn-grp">
              <a href="?tab=usuarios&edit=<?= $u['id'] ?>" class="btn btn-outline btn-sm">Editar</a>
              <?php if ($u['email']): ?>
              <form method="post" style="display:inline" onsubmit="return confirm(<?= h(json_encode('¿Enviar correo de reseteo de contraseña a ' . $u['email'] . '?', JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP)) ?>)">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="send_reset">
                <input type="hidden" name="uid" value="<?= $u['id'] ?>">
                <button type="submit" class="btn btn-outline btn-sm" title="Enviar enlace de reseteo por correo">🔑 Resetear</button>
              </form>
              <?php endif ?>
              <?php if (!$isMe): ?>
              <form method="post" style="display:inline" onsubmit="return confirm('<?= $u['activo'] ? '¿Desactivar este usuario?' : '¿Activar este usuario?' ?>')">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="toggle_activo">
                <input type="hidden" name="uid" value="<?= $u['id'] ?>">
                <button type="submit" class="btn btn-outline btn-sm">
                  <?= $u['activo'] ? 'Desactivar' : 'Activar' ?>
                </button>
              </form>
              <form method="post" style="display:inline" onsubmit="return confirm('¿Eliminar definitivamente este usuario?')">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="uid" value="<?= $u['id'] ?>">
                <button type="submit" class="btn btn-danger btn-sm">Eliminar</button>
              </form>
              <?php endif ?>
            </div>
          </td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
    <?php endif ?>
  </div>

  <?php elseif ($tab === 'perfiles'): ?>

  <!-- ═══ PERFILES ══════════════════════════════════════════════ -->
  <div class="card">
    <div class="card-head">
      <h3>Perfiles del sistema</h3>
      <span style="font-size:12px;color:var(--muted)">Los perfiles predeterminados no se pueden editar</span>
    </div>
    <table>
      <thead><tr>
        <th>Perfil</th><th>Descripción</th><th>Módulos permitidos</th><th>Usuarios</th>
      </tr></thead>
      <tbody>
      <?php foreach ($perfiles as $p):
        $perms = json_decode($p['permisos'], true) ?? [];
        $cnt   = (int)$db->query("SELECT COUNT(*) FROM admin_usuarios WHERE perfil_id={$p['id']}")->fetch_row()[0];
      ?>
        <tr>
          <td>
            <strong><?= h($p['nombre']) ?></strong><br>
            <span style="font-size:11px;color:var(--muted);font-family:monospace"><?= h($p['slug']) ?></span>
          </td>
          <td style="font-size:13px;color:var(--n-500)"><?= h($p['descripcion'] ?? '') ?></td>
          <td>
            <?php foreach ($perms as $perm): ?>
            <span class="perm-tag"><?= h($PERMISOS_LABELS[$perm] ?? $perm) ?></span>
            <?php endforeach ?>
          </td>
          <td style="font-weight:700"><?= $cnt ?></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  </div>

  <?php endif ?>
</div>
</body>
</html>
