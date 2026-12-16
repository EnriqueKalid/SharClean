<?php
/**
 * Sharclean Admin – Catálogo de puestos y departamentos
 *  · Normaliza los puestos escritos a mano (texto libre) asignándolos al catálogo.
 *  · Alta, edición, fusión y baja de puestos; alta/edición de departamentos.
 * El nombre del puesto se copia a empleados.puesto_nombre en cada cambio (lo leen otros módulos).
 */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
requirePermiso('empleados');
require_once __DIR__ . '/../db/puestos.php';

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function jsTxt(string $s): string { return h(json_encode($s, JSON_HEX_QUOT | JSON_HEX_APOS | JSON_HEX_TAG | JSON_HEX_AMP)); }
function fetchAll($result): array { $rows = []; if ($result) while ($r = $result->fetch_assoc()) $rows[] = $r; return $rows; }

$db   = getAdminDB();
$csrf = generateCsrfToken();

/** Copia nombre y departamento del catálogo a los empleados de ese puesto. */
function sincronizarEmpleados(mysqli $db, int $puestoId): void
{
    $db->query("UPDATE empleados e JOIN puestos p ON p.id = e.puesto_id
                SET e.puesto_nombre = p.nombre, e.departamento_id = p.departamento_id
                WHERE e.puesto_id = $puestoId");
}

/** ¿Existe otro puesto con el mismo nombre (sin importar mayúsculas/acentos)? */
function puestoDuplicado(array $catalogo, string $nombre, int $exceptoId): ?array
{
    $k = puestoClave($nombre);
    foreach ($catalogo as $p) if ((int)$p['id'] !== $exceptoId && puestoClave($p['nombre']) === $k) return $p;
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act  = $_POST['action'] ?? '';
    $id   = (int)($_POST['id'] ?? 0);
    $cat  = puestosCatalogo($db);
    $deps = [];
    foreach (fetchAll($db->query('SELECT id, nombre FROM departamentos')) as $d) $deps[(int)$d['id']] = $d['nombre'];
    $msg  = '';

    if ($act === 'puesto_save') {
        $nombre = puestoLimpiarNombre($_POST['nombre'] ?? '');
        $dep    = (int)($_POST['departamento_id'] ?? 0);
        if ($nombre === '' || mb_strlen($nombre) > 150) {
            $msg = 'err:Escribe el nombre del puesto (máx. 150 caracteres).';
        } elseif (!isset($deps[$dep])) {
            $msg = 'err:Elige el departamento del puesto.';
        } elseif ($dup = puestoDuplicado($cat, $nombre, $id)) {
            $msg = 'err:Ya existe el puesto "' . $dup['nombre'] . '". Usa ese o fusiónalos.';
        } else {
            $n = $db->real_escape_string($nombre);
            if ($id > 0 && isset($cat[$id])) {
                $db->query("UPDATE puestos SET nombre='$n', departamento_id=$dep WHERE id=$id");
                sincronizarEmpleados($db, $id);
                $msg = 'ok:Puesto actualizado; los empleados con este puesto ya muestran el cambio.';
            } else {
                $db->query("INSERT INTO puestos (nombre, departamento_id) VALUES ('$n', $dep)");
                $msg = 'ok:Puesto "' . $nombre . '" agregado al catálogo.';
            }
        }
    } elseif ($act === 'puesto_toggle' && isset($cat[$id])) {
        $db->query("UPDATE puestos SET activo = NOT activo WHERE id=$id");
        $msg = 'ok:Estado actualizado.';
    } elseif ($act === 'puesto_delete' && isset($cat[$id])) {
        $n = (int)$db->query("SELECT COUNT(*) FROM empleados WHERE puesto_id=$id")->fetch_row()[0];
        if ($n > 0) {
            $msg = "err:No se puede eliminar: $n empleado(s) tienen este puesto. Fusiónalo con otro o desactívalo.";
        } else {
            $db->query("DELETE FROM puestos WHERE id=$id");
            $msg = 'ok:Puesto eliminado.';
        }
    } elseif ($act === 'puesto_merge' && isset($cat[$id])) {
        $dest = (int)($_POST['destino'] ?? 0);
        if ($dest === $id || !isset($cat[$dest])) {
            $msg = 'err:Elige el puesto con el que se fusionará.';
        } else {
            $db->query("UPDATE empleados SET puesto_id=$dest WHERE puesto_id=$id");
            $movidos = $db->affected_rows;
            sincronizarEmpleados($db, $dest);
            $db->query("DELETE FROM puestos WHERE id=$id");
            $msg = 'ok:"' . $cat[$id]['nombre'] . '" se fusionó con "' . $cat[$dest]['nombre'] . "\" ($movidos empleado(s) movidos).";
        }
    } elseif ($act === 'normalizar') {
        /* Cada fila: texto libre → puesto existente, puesto nuevo o pendiente */
        $textos  = (array)($_POST['texto'] ?? []);
        $destino = (array)($_POST['destino'] ?? []);
        $depNuevo = (array)($_POST['dep_nuevo'] ?? []);
        $hechos = 0; $empleados = 0; $errores = [];
        foreach ($textos as $i => $texto) {
            $texto = (string)$texto;
            $d     = (string)($destino[$i] ?? '');
            if ($d === '' || $texto === '') continue;
            if ($d === 'nuevo') {
                $nombre = puestoLimpiarNombre($texto);
                $dep    = (int)($depNuevo[$i] ?? 0);
                if (!isset($deps[$dep])) { $errores[] = "\"$texto\": falta el departamento"; continue; }
                if ($dup = puestoDuplicado($cat, $nombre, 0)) {
                    $pid = (int)$dup['id'];
                } else {
                    $n = $db->real_escape_string(mb_substr($nombre, 0, 150));
                    $db->query("INSERT INTO puestos (nombre, departamento_id) VALUES ('$n', $dep)");
                    $pid = (int)$db->insert_id;
                    $cat[$pid] = ['id' => $pid, 'nombre' => $nombre, 'departamento_id' => $dep, 'activo' => 1];
                }
            } else {
                $pid = (int)$d;
                if (!isset($cat[$pid])) continue;
            }
            $t = $db->real_escape_string($texto);
            /* Mismo texto (sin importar mayúsculas/acentos, por la intercalación) y aún sin normalizar */
            $where = "e.puesto_nombre = '$t' AND (e.puesto_id IS NULL OR p.id IS NULL OR e.puesto_nombre <> p.nombre)";
            $empleados += (int)$db->query("SELECT COUNT(*) FROM empleados e LEFT JOIN puestos p ON p.id = e.puesto_id WHERE $where")->fetch_row()[0];
            $db->query("UPDATE empleados e LEFT JOIN puestos p ON p.id = e.puesto_id SET e.puesto_id = $pid WHERE $where");
            sincronizarEmpleados($db, $pid);
            $hechos++;
        }
        $msg = $hechos
            ? "ok:$hechos puesto(s) normalizados, $empleados empleado(s) actualizados." . ($errores ? ' Pendientes: ' . implode('; ', $errores) . '.' : '')
            : 'err:' . ($errores ? implode('; ', $errores) : 'Elige a qué puesto corresponde al menos un texto.');
    } elseif ($act === 'dep_save') {
        $nombre = puestoLimpiarNombre($_POST['nombre'] ?? '');
        if ($nombre === '' || mb_strlen($nombre) > 100) {
            $msg = 'err:Escribe el nombre del departamento.';
        } else {
            $dup = null;
            foreach ($deps as $did => $dn) if ($did !== $id && puestoClave($dn) === puestoClave($nombre)) $dup = $dn;
            if ($dup) {
                $msg = "err:Ya existe el departamento \"$dup\".";
            } else {
                $n = $db->real_escape_string($nombre);
                $db->query($id > 0 && isset($deps[$id])
                    ? "UPDATE departamentos SET nombre='$n' WHERE id=$id"
                    : "INSERT INTO departamentos (nombre) VALUES ('$n')");
                $msg = 'ok:Departamento guardado.';
            }
        }
    } elseif ($act === 'dep_toggle' && $id > 0) {
        $db->query("UPDATE departamentos SET activo = NOT activo WHERE id=$id");
        $msg = 'ok:Estado del departamento actualizado.';
    }

    $_SESSION['puestos_flash'] = $msg;
    header('Location: puestos.php' . ($act === 'normalizar' ? '#pendientes' : ''));
    exit;
}

/* ── Datos ─────────────────────────────────────────────────── */
$catalogo = puestosCatalogo($db);
$deptos   = fetchAll($db->query('SELECT id, nombre, activo FROM departamentos ORDER BY nombre'));
$depNom   = array_column($deptos, 'nombre', 'id');

$usos = [];
foreach (fetchAll($db->query('SELECT puesto_id, COUNT(*) n FROM empleados WHERE puesto_id IS NOT NULL GROUP BY puesto_id')) as $r)
    $usos[(int)$r['puesto_id']] = (int)$r['n'];

/* Textos libres pendientes: sin puesto de catálogo, o con un texto distinto al del catálogo */
$pendientes = fetchAll($db->query(
    "SELECT e.puesto_nombre AS texto, COUNT(*) AS n,
            MAX(e.puesto_id) AS puesto_actual,
            SUBSTRING_INDEX(GROUP_CONCAT(e.departamento_id ORDER BY e.departamento_id IS NULL), ',', 1) AS dep
     FROM empleados e LEFT JOIN puestos p ON p.id = e.puesto_id
     WHERE e.puesto_nombre IS NOT NULL AND e.puesto_nombre <> ''
       AND (e.puesto_id IS NULL OR p.id IS NULL OR e.puesto_nombre <> p.nombre)
     GROUP BY e.puesto_nombre ORDER BY n DESC, e.puesto_nombre"));

$porDep = [];
foreach ($catalogo as $p) $porDep[(int)$p['departamento_id']][] = $p;

$flash = $_SESSION['puestos_flash'] ?? '';
unset($_SESSION['puestos_flash']);
[$flashTipo, $flashMsg] = $flash !== '' ? explode(':', $flash, 2) : ['', ''];

$depOptions = function (int $sel, bool $soloActivos = true) use ($deptos): string {
    $o = '<option value="">— Departamento —</option>';
    foreach ($deptos as $d) {
        if ($soloActivos && !$d['activo'] && (int)$d['id'] !== $sel) continue;
        $o .= '<option value="' . (int)$d['id'] . '"' . ((int)$d['id'] === $sel ? ' selected' : '') . '>' . h($d['nombre']) . '</option>';
    }
    return $o;
};
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Puestos — Admin</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-size:14px}
a{color:inherit;text-decoration:none}
.body{padding:28px;max-width:1000px;margin:0 auto}
.head-row{display:flex;align-items:center;gap:12px;margin-bottom:20px;flex-wrap:wrap}
.head-row p{color:var(--n-500);font-size:13px;flex:1;min-width:240px}
.card{margin-bottom:18px;overflow:hidden}
.card-head{padding:14px 18px;border-bottom:1px solid var(--n-100);display:flex;align-items:center;justify-content:space-between;gap:12px}
.card-head h2,.card-head h3{font-size:14px;font-weight:700}
.card-head span{font-size:12px;color:var(--muted)}
.card-note{padding:12px 18px;font-size:13px;color:var(--n-600);background:var(--n-50);border-bottom:1px solid var(--n-100)}
.row{display:flex;align-items:center;gap:12px;padding:12px 18px;border-bottom:1px solid var(--n-100)}
.row:last-child{border-bottom:none}
.row.off{opacity:.55}
.row-main{flex:1;min-width:0}
.row-main strong{font-weight:600}
.uses{font-size:12px;color:var(--n-500);white-space:nowrap}
details.edit summary{list-style:none;cursor:pointer}
details.edit summary::-webkit-details-marker{display:none}
.edit-form{display:grid;grid-template-columns:2fr 1.3fr auto;gap:10px;align-items:end;padding:14px 18px;background:var(--n-50);border-bottom:1px solid var(--n-100)}
.edit-form label,.mini-label{display:block;font-size:11px;font-weight:600;color:var(--n-500);margin-bottom:4px;text-transform:uppercase;letter-spacing:.04em}
.edit-form input,.edit-form select,.norm select{width:100%;padding:8px 10px;border:1px solid var(--n-300);border-radius:8px;font:inherit;font-size:13px;background:var(--n-0)}
.edit-form input:focus,.edit-form select:focus,.norm select:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 3px var(--brand-soft)}
.tools{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;padding:10px 18px 14px;background:var(--n-50);border-bottom:1px solid var(--n-100)}
.tools form{display:flex;gap:6px;align-items:center}
.tools select{padding:6px 8px;border:1px solid var(--n-300);border-radius:8px;font:inherit;font-size:13px;max-width:220px}
.norm{width:100%;border-collapse:collapse}
.norm th{font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:var(--n-500);text-align:left;padding:10px 18px;border-bottom:1px solid var(--n-100)}
.norm td{padding:10px 18px;border-bottom:1px solid var(--n-100);vertical-align:middle}
.norm td.n{text-align:right;font-variant-numeric:tabular-nums;color:var(--n-600);width:90px}
.norm .texto{font-weight:600}
.norm .sug{display:block;font-size:12px;color:var(--tone-success,var(--green-ink));margin-top:2px}
.norm .dep-nuevo{margin-top:6px}
.norm .dep-nuevo[hidden]{display:none}
.foot{display:flex;justify-content:flex-end;gap:8px;padding:14px 18px}
.dep-row form{display:flex;gap:8px;align-items:center;flex:1}
.dep-row input{flex:1;padding:7px 10px;border:1px solid var(--n-300);border-radius:8px;font:inherit;font-size:13px}
@media (max-width:640px){
  .body{padding:16px}
  .edit-form{grid-template-columns:1fr}
  .norm thead{display:none}
  .norm tr{display:block;padding:10px 0;border-bottom:1px solid var(--n-100)}
  .norm td{display:block;border:0;padding:4px 16px}
  .norm td.n{text-align:left;width:auto}
  .tools{justify-content:stretch}
}
</style>
<link rel="stylesheet" href="assets/admin.css?v=<?= @filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>
<?php $navTitle = 'Puestos'; $activeModule = 'empleados'; require __DIR__ . '/_nav.php'; ?>

<div class="body" role="main" id="contenido" tabindex="-1">
  <?php if ($flashMsg !== ''): ?>
    <div class="alert <?= $flashTipo === 'ok' ? 'alert-ok' : 'alert-err' ?>" role="status"><?= h($flashMsg) ?></div>
  <?php endif ?>

  <div class="head-row">
    <a href="empleados.php" class="btn btn-outline">← Empleados</a>
    <p>El puesto de cada empleado se elige de este catálogo. Al renombrar o fusionar un puesto,
       todos los empleados que lo tienen se actualizan.</p>
  </div>

  <?php if ($pendientes): ?>
  <!-- ═══ Por normalizar ═══ -->
  <form method="post" class="card" id="pendientes">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="normalizar">
    <div class="card-head">
      <h2>Puestos escritos a mano por normalizar</h2>
      <span><?= count($pendientes) ?> texto(s) · <?= array_sum(array_column($pendientes, 'n')) ?> empleado(s)</span>
    </div>
    <p class="card-note">Elige a qué puesto del catálogo corresponde cada texto, o créalo como puesto nuevo.
      Ya viene preseleccionada la sugerencia cuando el nombre se parece a uno existente; revísala antes de aplicar.</p>
    <table class="norm">
      <thead><tr><th>Texto en la ficha</th><th>Empleados</th><th>Asignar al puesto</th></tr></thead>
      <tbody>
      <?php foreach ($pendientes as $i => $pe):
        $actual = $pe['puesto_actual'] ? ($catalogo[(int)$pe['puesto_actual']] ?? null) : null;
        $sug    = $actual ?: puestoSugerencia($catalogo, $pe['texto']);
        $selId  = $sug ? (int)$sug['id'] : 0; ?>
        <tr>
          <td>
            <span class="texto"><?= h($pe['texto']) ?></span>
            <?php if ($actual): ?><span class="sug">Su puesto de catálogo es "<?= h($actual['nombre']) ?>"</span>
            <?php elseif ($sug): ?><span class="sug">Sugerencia: <?= h($sug['nombre']) ?></span><?php endif ?>
            <input type="hidden" name="texto[<?= $i ?>]" value="<?= h($pe['texto']) ?>">
          </td>
          <td class="n"><?= (int)$pe['n'] ?></td>
          <td>
            <label class="sr-only" for="dest-<?= $i ?>">Puesto para "<?= h($pe['texto']) ?>"</label>
            <select name="destino[<?= $i ?>]" id="dest-<?= $i ?>" class="js-destino" data-i="<?= $i ?>">
              <option value="">— Dejar pendiente —</option>
              <option value="nuevo">+ Crear "<?= h(puestoLimpiarNombre($pe['texto'])) ?>" como puesto nuevo</option>
              <?php foreach ($deptos as $d): if (empty($porDep[(int)$d['id']])) continue; ?>
                <optgroup label="<?= h($d['nombre']) ?>">
                  <?php foreach ($porDep[(int)$d['id']] as $p): if (!$p['activo'] && (int)$p['id'] !== $selId) continue; ?>
                    <option value="<?= (int)$p['id'] ?>"<?= (int)$p['id'] === $selId ? ' selected' : '' ?>><?= h($p['nombre']) ?></option>
                  <?php endforeach ?>
                </optgroup>
              <?php endforeach ?>
            </select>
            <div class="dep-nuevo" id="depn-<?= $i ?>" hidden>
              <label class="mini-label" for="depsel-<?= $i ?>">Departamento del puesto nuevo</label>
              <select name="dep_nuevo[<?= $i ?>]" id="depsel-<?= $i ?>"><?= $depOptions((int)$pe['dep']) ?></select>
            </div>
          </td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
    <div class="foot"><button type="submit" class="btn btn-primary">Aplicar</button></div>
  </form>
  <?php endif ?>

  <!-- ═══ Agregar puesto ═══ -->
  <div class="card">
    <div class="card-head"><h2>Agregar puesto</h2></div>
    <form method="post" class="edit-form">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="puesto_save">
      <div><label for="np-nombre">Nombre del puesto</label><input type="text" id="np-nombre" name="nombre" maxlength="150" required placeholder="Ej. Auxiliar de limpieza"></div>
      <div><label for="np-dep">Departamento</label><select id="np-dep" name="departamento_id" required><?= $depOptions(0) ?></select></div>
      <div><button type="submit" class="btn btn-primary">Agregar</button></div>
    </form>
  </div>

  <!-- ═══ Catálogo por departamento ═══ -->
  <?php foreach ($deptos as $d): $lista = $porDep[(int)$d['id']] ?? []; if (!$lista) continue; ?>
  <div class="card">
    <div class="card-head">
      <h3><?= h($d['nombre']) ?><?= $d['activo'] ? '' : ' (inactivo)' ?></h3>
      <span><?= count($lista) ?> puesto(s)</span>
    </div>
    <?php foreach ($lista as $p): $pid = (int)$p['id']; $n = $usos[$pid] ?? 0; ?>
    <details class="edit">
      <summary class="row<?= $p['activo'] ? '' : ' off' ?>">
        <div class="row-main"><strong><?= h($p['nombre']) ?></strong>
          <?php if (!$p['activo']): ?><span class="badge">Inactivo</span><?php endif ?></div>
        <span class="uses"><?= $n ?> empleado(s)</span>
        <span class="btn btn-outline btn-sm">Editar</span>
      </summary>
      <form method="post" class="edit-form">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="puesto_save">
        <input type="hidden" name="id" value="<?= $pid ?>">
        <div><label for="p<?= $pid ?>-n">Nombre</label><input type="text" id="p<?= $pid ?>-n" name="nombre" maxlength="150" required value="<?= h($p['nombre']) ?>"></div>
        <div><label for="p<?= $pid ?>-d">Departamento</label><select id="p<?= $pid ?>-d" name="departamento_id" required><?= $depOptions((int)$p['departamento_id'], false) ?></select></div>
        <div><button type="submit" class="btn btn-primary btn-sm">Guardar</button></div>
      </form>
      <div class="tools">
        <form method="post" onsubmit="return confirm(<?= jsTxt('¿Fusionar "' . $p['nombre'] . '" con el puesto elegido? Sus ' . $n . ' empleado(s) pasarán a ese puesto y este se eliminará.') ?>)">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="puesto_merge">
          <input type="hidden" name="id" value="<?= $pid ?>">
          <label class="sr-only" for="m<?= $pid ?>">Fusionar con</label>
          <select name="destino" id="m<?= $pid ?>" required>
            <option value="">Fusionar con…</option>
            <?php foreach ($catalogo as $o): if ((int)$o['id'] === $pid) continue; ?>
              <option value="<?= (int)$o['id'] ?>"><?= h($o['nombre']) ?></option>
            <?php endforeach ?>
          </select>
          <button type="submit" class="btn btn-outline btn-sm">Fusionar</button>
        </form>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="puesto_toggle">
          <input type="hidden" name="id" value="<?= $pid ?>">
          <button type="submit" class="btn btn-outline btn-sm"><?= $p['activo'] ? 'Desactivar' : 'Activar' ?></button>
        </form>
        <?php if ($n === 0): ?>
        <form method="post" onsubmit="return confirm(<?= jsTxt('¿Eliminar el puesto "' . $p['nombre'] . '"?') ?>)">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="puesto_delete">
          <input type="hidden" name="id" value="<?= $pid ?>">
          <button type="submit" class="btn btn-danger btn-sm">Eliminar</button>
        </form>
        <?php endif ?>
      </div>
    </details>
    <?php endforeach ?>
  </div>
  <?php endforeach ?>

  <!-- ═══ Departamentos ═══ -->
  <div class="card">
    <div class="card-head"><h2>Departamentos</h2><span><?= count($deptos) ?></span></div>
    <?php foreach ($deptos as $d): $did = (int)$d['id']; ?>
    <div class="row dep-row<?= $d['activo'] ? '' : ' off' ?>">
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="dep_save">
        <input type="hidden" name="id" value="<?= $did ?>">
        <label class="sr-only" for="d<?= $did ?>">Nombre del departamento</label>
        <input type="text" id="d<?= $did ?>" name="nombre" maxlength="100" required value="<?= h($d['nombre']) ?>">
        <button type="submit" class="btn btn-outline btn-sm">Renombrar</button>
      </form>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="dep_toggle">
        <input type="hidden" name="id" value="<?= $did ?>">
        <button type="submit" class="btn btn-outline btn-sm"><?= $d['activo'] ? 'Desactivar' : 'Activar' ?></button>
      </form>
    </div>
    <?php endforeach ?>
    <form method="post" class="edit-form" style="grid-template-columns:1fr auto">
      <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="dep_save">
      <div><label for="nd">Nuevo departamento</label><input type="text" id="nd" name="nombre" maxlength="100" required></div>
      <div><button type="submit" class="btn btn-primary btn-sm">Agregar</button></div>
    </form>
  </div>
</div>

<script>
/* "Crear como puesto nuevo" → pedir el departamento */
document.querySelectorAll('.js-destino').forEach(function (sel) {
  var box = document.getElementById('depn-' + sel.dataset.i);
  var sync = function () { box.hidden = sel.value !== 'nuevo'; box.querySelector('select').required = !box.hidden; };
  sel.addEventListener('change', sync); sync();
});
</script>
</body>
</html>
