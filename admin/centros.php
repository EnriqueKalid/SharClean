<?php
/**
 * Sharclean Admin – Centros de trabajo (geocerca del check-in)
 * Cada centro tiene ubicación y radio permitido. El empleado con centro asignado solo puede
 * marcar entrada/salida dentro de ese radio (ver db/centros.php y portal/checkin_submit.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
requirePermiso('empleados');
require_once __DIR__ . '/../db/centros.php';
// Esta página sí usa el GPS del navegador ("Usar mi ubicación actual")
header('Permissions-Policy: camera=(self), microphone=(), geolocation=(self), payment=()');

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function jsTxt(string $s): string { return h(json_encode($s, JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP)); }
function fetchAll($result): array { $rows = []; if ($result) while ($r = $result->fetch_assoc()) $rows[] = $r; return $rows; }

$db   = getAdminDB();
$csrf = generateCsrfToken();
$sinMigrar = !centrosDisponible($db);

if (!$sinMigrar && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    $id  = (int)($_POST['id'] ?? 0);
    $msg = '';

    if ($act === 'save') {
        $nombre = trim(preg_replace('/\s+/u', ' ', $_POST['nombre'] ?? ''));
        $dir    = trim($_POST['direccion'] ?? '');
        $ubic   = trim($_POST['ubicacion'] ?? '');
        $coords = parsearCoordenadas($ubic);
        $radio  = (int)($_POST['radio_m'] ?? 150);
        if ($nombre === '' || mb_strlen($nombre) > 150 || mb_strlen($dir) > 255) {
            $msg = 'err:Escribe el nombre del centro (máx. 150 caracteres).';
        } elseif ($ubic !== '' && !$coords) {
            $msg = 'err:No se reconoció la ubicación. Pega las coordenadas (ej. 19.4326, -99.1332) o el enlace de Google Maps.';
        } elseif ($radio < 30 || $radio > 5000) {
            $msg = 'err:El radio debe estar entre 30 y 5000 metros.';
        } else {
            $n = $db->real_escape_string($nombre);
            $d = $dir !== '' ? "'" . $db->real_escape_string($dir) . "'" : 'NULL';
            [$la, $lo] = $coords ? [sprintf('%.7F', $coords[0]), sprintf('%.7F', $coords[1])] : ['NULL', 'NULL'];
            $db->query($id > 0
                ? "UPDATE centros_trabajo SET nombre='$n', direccion=$d, lat=$la, lng=$lo, radio_m=$radio WHERE id=$id"
                : "INSERT INTO centros_trabajo (nombre, direccion, lat, lng, radio_m) VALUES ('$n', $d, $la, $lo, $radio)");
            $msg = 'ok:Centro guardado.' . ($coords ? '' : ' Sin ubicación no se restringe el check-in de sus empleados.');
        }
    } elseif ($act === 'toggle' && $id > 0) {
        $db->query("UPDATE centros_trabajo SET activo = NOT activo WHERE id=$id");
        $msg = 'ok:Estado actualizado. Un centro inactivo no restringe el check-in.';
    } elseif ($act === 'delete' && $id > 0) {
        $n = (int)$db->query("SELECT COUNT(*) FROM empleados WHERE centro_trabajo_id=$id")->fetch_row()[0];
        if ($n > 0) {
            $msg = "err:No se puede eliminar: $n empleado(s) están asignados a este centro.";
        } else {
            $db->query("DELETE FROM centros_trabajo WHERE id=$id");
            $msg = 'ok:Centro eliminado.';
        }
    } elseif ($act === 'asignar' && $id > 0) {
        /* Empleados marcados = asignados a este centro; desmarcados que estaban aquí = sin centro */
        $ids = array_values(array_filter(array_map('intval', (array)($_POST['emp'] ?? []))));
        $db->query("UPDATE empleados SET centro_trabajo_id=NULL WHERE centro_trabajo_id=$id"
            . ($ids ? ' AND id NOT IN (' . implode(',', $ids) . ')' : ''));
        if ($ids) $db->query("UPDATE empleados SET centro_trabajo_id=$id WHERE id IN (" . implode(',', $ids) . ')');
        $msg = 'ok:' . count($ids) . ' empleado(s) asignados al centro.';
    }

    $_SESSION['centros_flash'] = $msg;
    header('Location: centros.php');
    exit;
}

$centros = $empleados = [];
$usos = [];
if (!$sinMigrar) {
    $centros = fetchAll($db->query('SELECT * FROM centros_trabajo ORDER BY activo DESC, nombre'));
    foreach (fetchAll($db->query('SELECT centro_trabajo_id c, COUNT(*) n FROM empleados WHERE centro_trabajo_id IS NOT NULL GROUP BY centro_trabajo_id')) as $r)
        $usos[(int)$r['c']] = (int)$r['n'];
    $empleados = fetchAll($db->query(
        "SELECT id, numero_empleado, CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) AS nom,
                puesto_nombre, centro_trabajo_id
         FROM empleados WHERE estatus <> 'baja_definitiva' ORDER BY nombre, apellido_paterno"));
}
$nomCentro = array_column($centros, 'nombre', 'id');

$flash = $_SESSION['centros_flash'] ?? '';
unset($_SESSION['centros_flash']);
[$flashTipo, $flashMsg] = $flash !== '' ? explode(':', $flash, 2) : ['', ''];

$form = function (array $c) use ($csrf): void {
    $cid  = (int)($c['id'] ?? 0);
    $pfx  = $cid ? "c$cid" : 'cn';
    $ubic = ($c['lat'] ?? null) !== null ? rtrim(rtrim((string)$c['lat'], '0'), '.') . ', ' . rtrim(rtrim((string)$c['lng'], '0'), '.') : ''; ?>
    <form method="post" class="edit-form">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= $cid ?>">
      <div><label for="<?= $pfx ?>-n">Nombre</label>
        <input type="text" id="<?= $pfx ?>-n" name="nombre" maxlength="150" required value="<?= h($c['nombre'] ?? '') ?>" placeholder="Ej. Oficina central / Plaza Norte"></div>
      <div><label for="<?= $pfx ?>-r">Radio permitido (m)</label>
        <input type="number" id="<?= $pfx ?>-r" name="radio_m" min="30" max="5000" step="10" required value="<?= (int)($c['radio_m'] ?? 150) ?>"></div>
      <div class="full"><label for="<?= $pfx ?>-d">Dirección <span>(referencia)</span></label>
        <input type="text" id="<?= $pfx ?>-d" name="direccion" maxlength="255" value="<?= h($c['direccion'] ?? '') ?>"></div>
      <div class="full"><label for="<?= $pfx ?>-u">Ubicación <span>(coordenadas o enlace de Google Maps)</span></label>
        <div class="ubic-row">
          <input type="text" id="<?= $pfx ?>-u" name="ubicacion" class="js-ubic" value="<?= h($ubic) ?>" placeholder="19.4326, -99.1332" autocomplete="off">
          <button type="button" class="btn btn-outline btn-sm js-aqui">Usar mi ubicación actual</button>
          <a class="btn btn-outline btn-sm js-mapa" target="_blank" rel="noopener" href="#"<?= $ubic === '' ? ' hidden' : '' ?>>Ver en mapa</a>
        </div>
        <small class="hint js-hint">En Google Maps: clic derecho sobre el lugar → copia las coordenadas que aparecen arriba y pégalas aquí.</small>
      </div>
      <div class="foot"><button type="submit" class="btn btn-primary btn-sm"><?= $cid ? 'Guardar' : 'Agregar centro' ?></button></div>
    </form>
<?php };
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Centros de trabajo — Admin</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-size:14px}
a{color:inherit;text-decoration:none}
.body{padding:28px;max-width:1000px;margin:0 auto}
.head-row{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap}
.head-row p{color:var(--n-500);font-size:13px;flex:1;min-width:240px}
.card{margin-bottom:18px;overflow:hidden}
.card-head{padding:14px 18px;border-bottom:1px solid var(--n-100);display:flex;align-items:center;justify-content:space-between;gap:12px}
.card-head h2{font-size:14px;font-weight:700}
.card-head span{font-size:12px;color:var(--muted)}
.row{display:flex;align-items:center;gap:12px;padding:12px 18px;border-bottom:1px solid var(--n-100)}
.row.off{opacity:.55}
.row-main{flex:1;min-width:0}
.row-main strong{font-weight:600}
.row-main small{display:block;color:var(--muted);font-size:12px;margin-top:2px}
.uses{font-size:12px;color:var(--n-500);white-space:nowrap}
details.edit summary{list-style:none;cursor:pointer}
details.edit summary::-webkit-details-marker{display:none}
.edit-form{display:grid;grid-template-columns:2fr 1fr;gap:12px;padding:14px 18px;background:var(--n-50);border-bottom:1px solid var(--n-100)}
.edit-form .full,.edit-form .foot{grid-column:1/-1}
.edit-form .foot{display:flex;justify-content:flex-end}
.edit-form label{display:block;font-size:11px;font-weight:600;color:var(--n-500);margin-bottom:4px;text-transform:uppercase;letter-spacing:.04em}
.edit-form label span{text-transform:none;letter-spacing:0;font-weight:400}
.edit-form input{width:100%;padding:8px 10px;border:1px solid var(--n-300);border-radius:8px;font:inherit;font-size:13px;background:var(--n-0)}
.edit-form input:focus,.asig-search:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px var(--brand-soft)}
.ubic-row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.ubic-row input{flex:1;min-width:200px}
.hint{display:block;font-size:12px;color:var(--muted);margin-top:5px}
.hint.err{color:var(--tone-danger)}
.tools{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;padding:10px 18px 14px;background:var(--n-50);border-bottom:1px solid var(--n-100)}
.b-warn{background:var(--tone-warning-bg);color:var(--tone-warning)}
.asig{padding:14px 18px;background:var(--n-0);border-bottom:1px solid var(--n-100)}
.asig-search{width:100%;padding:8px 10px;border:1px solid var(--n-300);border-radius:8px;font:inherit;font-size:13px;margin-bottom:10px}
.asig-list{max-height:320px;overflow:auto;border:1px solid var(--n-100);border-radius:8px}
.asig-list label{display:flex;gap:10px;align-items:center;padding:8px 10px;border-bottom:1px solid var(--n-50);font-size:13px;cursor:pointer}
.asig-list label:hover{background:var(--n-50)}
.asig-list label[hidden]{display:none}
.asig-list small{color:var(--muted);margin-left:auto;text-align:right}
.asig-foot{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:10px;font-size:12px;color:var(--muted)}
@media (max-width:640px){.body{padding:16px}.edit-form{grid-template-columns:1fr}.row{flex-wrap:wrap}}
</style>
<link rel="stylesheet" href="assets/admin.css?v=<?= @filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>
<?php $navTitle = 'Centros de trabajo'; $activeModule = 'empleados'; require __DIR__ . '/_nav.php'; ?>

<div class="body" role="main" id="contenido" tabindex="-1">
  <?php if ($sinMigrar): ?>
    <div class="alert alert-err">Ejecuta primero <code>db/migrate_centros_trabajo_v1.sql</code> para habilitar los centros de trabajo.</div>
  <?php else: ?>

  <?php if ($flashMsg !== ''): ?>
    <div class="alert <?= $flashTipo === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="status"><?= h($flashMsg) ?></div>
  <?php endif ?>

  <div class="head-row">
    <a href="empleados.php" class="btn btn-outline">← Empleados</a>
    <p>Un empleado con centro asignado solo puede marcar entrada y salida dentro del radio del centro
       (se tolera la imprecisión del GPS hasta <?= GEOCERCA_MARGEN_MAX ?> m). Sin centro, o con un centro sin ubicación, no hay restricción.</p>
  </div>

  <div class="card">
    <details class="edit"<?= $centros ? '' : ' open' ?>>
      <summary class="card-head"><h2>+ Agregar centro de trabajo</h2><span>clic para abrir</span></summary>
      <?php $form([]); ?>
    </details>
  </div>

  <?php if ($centros): ?>
  <div class="card">
    <div class="card-head"><h2>Centros</h2><span><?= count($centros) ?></span></div>
    <?php foreach ($centros as $c): $cid = (int)$c['id']; $n = $usos[$cid] ?? 0; ?>
    <details class="edit">
      <summary class="row<?= $c['activo'] ? '' : ' off' ?>">
        <div class="row-main">
          <strong><?= h($c['nombre']) ?></strong>
          <?php if (!$c['activo']): ?><span class="badge">Inactivo</span>
          <?php elseif ($c['lat'] === null): ?><span class="badge b-warn">Sin ubicación</span><?php endif ?>
          <small><?= h($c['direccion'] ?: 'Sin dirección') ?> · radio <?= (int)$c['radio_m'] ?> m</small>
        </div>
        <span class="uses"><?= $n ?> empleado(s)</span>
        <span class="btn btn-outline btn-sm">Editar</span>
      </summary>
      <?php $form($c); ?>

      <form method="post" class="asig">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="asignar">
        <input type="hidden" name="id" value="<?= $cid ?>">
        <label class="sr-only" for="bus-<?= $cid ?>">Buscar empleado</label>
        <input type="search" id="bus-<?= $cid ?>" class="asig-search js-buscar" placeholder="Buscar empleado para asignar a <?= h($c['nombre']) ?>…">
        <div class="asig-list">
          <?php foreach ($empleados as $e): $otro = $e['centro_trabajo_id'] && (int)$e['centro_trabajo_id'] !== $cid; ?>
          <label data-q="<?= h(mb_strtolower($e['nom'] . ' ' . $e['numero_empleado'] . ' ' . $e['puesto_nombre'])) ?>">
            <input type="checkbox" name="emp[]" value="<?= (int)$e['id'] ?>"<?= (int)$e['centro_trabajo_id'] === $cid ? ' checked' : '' ?>>
            <span><?= h($e['nom']) ?> <span style="color:var(--muted)">· <?= h($e['numero_empleado']) ?></span></span>
            <small><?= h($e['puesto_nombre'] ?: '') ?><?= $otro ? '<br>hoy en ' . h($nomCentro[$e['centro_trabajo_id']] ?? '—') : '' ?></small>
          </label>
          <?php endforeach ?>
        </div>
        <div class="asig-foot">
          <span>Marcar un empleado que está en otro centro lo cambia a este.</span>
          <button type="submit" class="btn btn-primary btn-sm">Guardar asignación</button>
        </div>
      </form>

      <div class="tools">
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="toggle">
          <input type="hidden" name="id" value="<?= $cid ?>">
          <button type="submit" class="btn btn-outline btn-sm"><?= $c['activo'] ? 'Desactivar' : 'Activar' ?></button>
        </form>
        <?php if ($n === 0): ?>
        <form method="post" onsubmit="return confirm(<?= jsTxt('¿Eliminar el centro "' . $c['nombre'] . '"?') ?>)">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= $cid ?>">
          <button type="submit" class="btn btn-danger btn-sm">Eliminar</button>
        </form>
        <?php endif ?>
      </div>
    </details>
    <?php endforeach ?>
  </div>
  <?php endif ?>
  <?php endif ?>
</div>

<script>
(function () {
  /* Misma lectura que parsearCoordenadas() en PHP */
  function coords(s) {
    var m = /@(-?\d+\.\d+),(-?\d+\.\d+)/.exec(s) || /!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)/.exec(s)
         || /(-?\d{1,2}\.\d{3,})\s*,\s*(-?\d{1,3}\.\d{3,})/.exec(s);
    return m ? [parseFloat(m[1]), parseFloat(m[2])] : null;
  }
  document.querySelectorAll('.edit-form').forEach(function (f) {
    var inp = f.querySelector('.js-ubic'), mapa = f.querySelector('.js-mapa'),
        aqui = f.querySelector('.js-aqui'), hint = f.querySelector('.js-hint');
    if (!inp) return;
    var hintTxt = hint.textContent;
    function sync() {
      var c = coords(inp.value);
      mapa.hidden = !c;
      if (c) mapa.href = 'https://www.google.com/maps?q=' + c[0] + ',' + c[1];
      var mal = inp.value.trim() !== '' && !c;
      hint.textContent = mal ? 'No se reconoce: pega "latitud, longitud" o el enlace de Google Maps.' : hintTxt;
      hint.classList.toggle('err', mal);
    }
    inp.addEventListener('input', sync); sync();
    aqui.addEventListener('click', function () {
      if (!navigator.geolocation) { hint.textContent = 'Este navegador no permite obtener la ubicación.'; return; }
      aqui.disabled = true; hint.textContent = 'Obteniendo ubicación…';
      navigator.geolocation.getCurrentPosition(function (p) {
        inp.value = p.coords.latitude.toFixed(6) + ', ' + p.coords.longitude.toFixed(6);
        sync(); aqui.disabled = false;
        hint.textContent = 'Ubicación tomada (precisión ±' + Math.round(p.coords.accuracy) + ' m). Úsala solo si estás en el centro.';
      }, function () {
        aqui.disabled = false; hint.textContent = 'No se pudo obtener la ubicación. Revisa el permiso del navegador (requiere HTTPS).';
      }, { enableHighAccuracy: true, timeout: 12000 });
    });
  });
  document.querySelectorAll('.js-buscar').forEach(function (s) {
    var items = s.closest('form').querySelectorAll('.asig-list label');
    s.addEventListener('input', function () {
      var q = s.value.trim().toLowerCase();
      items.forEach(function (l) { l.hidden = q !== '' && l.dataset.q.indexOf(q) === -1; });
    });
  });
})();
</script>
</body>
</html>
