<?php
declare(strict_types=1);

require_once __DIR__ . '/../db/security.php';
require_once __DIR__ . '/../db/csrf.php';
startSecureSession();
sendSecurityHeaders();

if (!empty($_SESSION['admin_logged_in'])) {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/../db/config.php';

$error = '';
if (isset($_GET['expired']))  $error = 'Tu sesión expiró por inactividad. Inicia sesión de nuevo.';
if (isset($_GET['disabled'])) $error = 'Tu cuenta fue desactivada. Contacta al administrador.';

/* ── Detectar si hay usuarios en BD o usar fallback .env ── */
function dbUsersExist(mysqli $db): bool
{
    try {
        $r = $db->query('SELECT COUNT(*) FROM admin_usuarios WHERE activo=1');
        return $r && (int)$r->fetch_row()[0] > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/* ── Anti fuerza bruta: máx. 5 fallos por IP+usuario y 20 por IP en 15 min ── */
function loginBloqueado(mysqli $db, string $ip, string $user): bool
{
    $i = $db->real_escape_string($ip);
    $u = $db->real_escape_string($user);
    $r = $db->query("SELECT COUNT(*) AS por_ip, COALESCE(SUM(username='$u'),0) AS por_user
                     FROM admin_login_intentos
                     WHERE ip='$i' AND created_at > NOW() - INTERVAL 15 MINUTE");
    if (!$r) return false;   // migrate_admin_v2.sql aún no ejecutada
    $row = $r->fetch_assoc();
    return (int)$row['por_ip'] >= 20 || (int)$row['por_user'] >= 5;
}

function registrarFallo(mysqli $db, string $ip, string $user): void
{
    $i = $db->real_escape_string($ip);
    $u = $db->real_escape_string(substr($user, 0, 60));
    $db->query("INSERT INTO admin_login_intentos (ip, username) VALUES ('$i', '$u')");
    if (random_int(1, 50) === 1) $db->query('DELETE FROM admin_login_intentos WHERE created_at < NOW() - INTERVAL 1 DAY');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Token de seguridad inválido o vencido. Recargue la página e intente de nuevo.');
    }
    $user = trim($_POST['user'] ?? '');
    $pass = $_POST['pass'] ?? '';
    $ip   = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $db   = getDB();

    if (loginBloqueado($db, $ip, $user)) {
        $error = 'Demasiados intentos fallidos. Espera 15 minutos e intenta de nuevo.';
    } elseif (dbUsersExist($db)) {
        /* ── Autenticación por BD ── */
        $u = $db->real_escape_string($user);
        $row = $db->query(
            "SELECT u.*, p.permisos, p.nombre AS perfil_nombre, p.slug AS perfil_slug
             FROM admin_usuarios u
             JOIN admin_perfiles p ON p.id = u.perfil_id
             WHERE u.username = '$u' AND u.activo = 1
             LIMIT 1"
        )->fetch_assoc();

        if ($row && password_verify($pass, $row['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_logged_in']    = true;
            $_SESSION['admin_user_id']      = (int)$row['id'];
            $_SESSION['admin_user_name']    = $row['nombre'];
            $_SESSION['admin_perfil']       = $row['perfil_nombre'];
            $_SESSION['admin_perfil_slug']  = $row['perfil_slug'];
            $_SESSION['admin_permisos']     = json_decode($row['permisos'], true) ?? [];
            $_SESSION['admin_last_activity'] = time();

            $id = (int)$row['id'];
            $db->query("UPDATE admin_usuarios SET ultimo_login=NOW() WHERE id=$id");
            $db->close();
            header('Location: dashboard.php');
            exit;
        }
        $error = 'Usuario o contraseña incorrectos.';
        registrarFallo($db, $ip, $user);
    } else {
        /* ── Fallback .env (sin usuarios en BD) ── */
        $adminUser = $_ENV['ADMIN_USER'] ?? 'admin';
        $adminPass = $_ENV['ADMIN_PASS'] ?? '';
        if ($adminPass !== '' && hash_equals($adminUser, $user) && hash_equals($adminPass, $pass)) {
            session_regenerate_id(true);
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_last_activity'] = time();
            $db->close();
            header('Location: dashboard.php');
            exit;
        }
        $error = 'Usuario o contraseña incorrectos.';
        registrarFallo($db, $ip, $user);
    }
    if (isset($db)) $db->close();
}

require_once __DIR__ . '/../db/color.php';
$brand    = colorTinta(COLOR_MARCA_DEFAULT);
$logoPath = 'images/logo.png';
try {
    require_once __DIR__ . '/../db/app_config.php';
    $logoPath = appConfig('sistema_logo', 'images/logo.png');
    $brand    = marcaColores(appConfig('sistema_color', COLOR_MARCA_DEFAULT))['tinta'];
    $empresa  = appConfig('empresa_nombre', 'Admin');
} catch (Throwable $e) {
    $empresa = 'Admin';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Iniciar sesión – <?= htmlspecialchars($empresa, ENT_QUOTES, 'UTF-8') ?></title>
<style>
:root{--brand:<?= $brand ?>;--brand-hover:color-mix(in srgb,var(--brand) 82%,#000)}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:system-ui,-apple-system,sans-serif;background:#f1f5f9;display:flex;align-items:center;justify-content:center;min-height:100vh;}
.card{background:#fff;border-radius:14px;padding:40px;box-shadow:0 4px 24px rgba(0,0,0,.10);width:100%;max-width:380px;}
.logo{text-align:center;margin-bottom:32px}
.logo img{height:48px;margin-bottom:10px}
.logo h1{color:var(--brand);font-size:22px;font-weight:800}
.logo p{color:#64748b;font-size:13px;margin-top:4px}
label{display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;text-transform:uppercase;letter-spacing:.04em}
input{width:100%;padding:11px 14px;border:1.5px solid #e2e8f0;border-radius:7px;font-size:16px;font-family:inherit;outline:none;transition:border-color .15s}
input:focus{border-color:var(--brand);box-shadow:0 0 0 3px color-mix(in srgb,var(--brand) 12%,transparent)}
.fg{margin-bottom:18px}
.btn{width:100%;padding:11px;background:var(--brand);color:#fff;border:none;border-radius:7px;font-size:15px;font-weight:600;cursor:pointer;transition:background .15s;font-family:inherit}
.btn:hover{background:var(--brand-hover)}
.err{background:#fee2e2;color:#991b1b;padding:10px 14px;border-radius:7px;font-size:13px;margin-bottom:16px;border:1px solid #fecaca}
</style>
</head>
<body>
<main class="card">
  <div class="logo">
    <img src="../<?= htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8') ?>" alt="" onerror="this.style.display='none'">
    <h1><?= htmlspecialchars($empresa, ENT_QUOTES, 'UTF-8') ?></h1>
    <p>Panel de administración</p>
  </div>

  <?php if ($error): ?>
    <div class="err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif ?>

  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
    <div class="fg">
      <label for="user">Usuario</label>
      <input type="text" id="user" name="user" required autofocus autocomplete="username">
    </div>
    <div class="fg">
      <label for="pass">Contraseña</label>
      <input type="password" id="pass" name="pass" required autocomplete="current-password">
    </div>
    <button type="submit" class="btn">Iniciar sesión</button>
  </form>
</main>
</body>
</html>
