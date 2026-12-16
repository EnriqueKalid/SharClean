<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
requirePermiso('asistencia');
require_once __DIR__ . '/../db/csrf.php';
require_once __DIR__ . '/../db/asistencia_calc.php';
require_once __DIR__ . '/../db/centros.php';

/* ── Helpers ──────────────────────────────────────────────── */
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function fd(string $d): string { return $d ? date('d/m/Y', strtotime($d)) : '—'; }

function tbadge(string $tipo): string {
    $m = [
        'normal'              => ['var(--green-bg)','var(--green-ink)', 'Normal'],
        'falta_justificada'   => ['var(--orange-bg)','var(--orange-ink)', 'Falta Just.'],
        'falta_injustificada' => ['var(--red-bg)','var(--red-ink)', 'Falta Injust.'],
        'vacaciones'          => ['var(--blue-bg)','var(--blue-ink)', 'Vacaciones'],
        'incapacidad'         => ['var(--purple-bg)','var(--purple-ink)', 'Incapacidad'],
        'permiso_goce'        => ['var(--teal-bg)','var(--teal-ink)', 'Permiso c/Goce'],
        'permiso_sin_goce'    => ['var(--amber-bg)','var(--amber-ink)', 'Permiso s/Goce'],
        'descanso'            => ['var(--n-100)','var(--n-500)', 'Descanso'],
        'festivo'             => ['var(--n-100)','var(--n-400)', 'Festivo'],
    ];
    [$bg, $color, $label] = $m[$tipo] ?? ['var(--n-100)','var(--n-500)', $tipo];
    return "<span style='display:inline-block;padding:2px 7px;border-radius:4px;font-size:11px;font-weight:700;background:$bg;color:$color;'>$label</span>";
}
function ibadge(string $estado): string {
    $m = ['pendiente'=>['var(--amber-bg)','var(--amber-ink)','Pendiente'],'aprobada'=>['var(--green-bg)','var(--green-ink)','Aprobada'],'rechazada'=>['var(--red-bg)','var(--red-ink)','Rechazada']];
    [$bg,$c,$l] = $m[$estado] ?? ['var(--n-100)','var(--n-500)',$estado];
    return "<span style='display:inline-block;padding:2px 7px;border-radius:4px;font-size:11px;font-weight:700;background:$bg;color:$c;'>$l</span>";
}
function fetchAll($result): array {
    $rows = [];
    if ($result) while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}

$TIPOS_ASIST = ['normal'=>'Normal','falta_justificada'=>'Falta justificada','falta_injustificada'=>'Falta injustificada',
                'vacaciones'=>'Vacaciones','incapacidad'=>'Incapacidad','permiso_goce'=>'Permiso c/goce',
                'permiso_sin_goce'=>'Permiso s/goce','descanso'=>'Descanso','festivo'=>'Festivo'];
$TIPOS_INCID = ['falta_justificada'=>'Falta justificada','incapacidad_imss'=>'Incapacidad IMSS',
                'incapacidad_empresa'=>'Incapacidad empresa','vacaciones'=>'Vacaciones',
                'permiso_goce'=>'Permiso c/goce','permiso_sin_goce'=>'Permiso s/goce','suspension'=>'Suspensión','otro'=>'Otro'];

/* ── POST handler ─────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) { http_response_code(403); exit('Token inválido.'); }
    $db  = getAdminDB();
    $act = $_POST['action'] ?? '';

    if ($act === 'save_asistencia') {
        $empleado_id = (int)($_POST['empleado_id'] ?? 0);
        $fecha       = trim($_POST['fecha']         ?? date('Y-m-d'));
        $tipo        = $_POST['tipo'] ?? 'normal';
        $global_tipos= ['normal','falta_justificada','falta_injustificada','vacaciones','incapacidad','permiso_goce','permiso_sin_goce','descanso','festivo'];
        if (!in_array($tipo, $global_tipos)) $tipo = 'normal';
        $hora_entrada  = trim($_POST['hora_entrada'] ?? '') ?: null;
        $hora_salida   = trim($_POST['hora_salida']  ?? '') ?: null;
        $observaciones = trim($_POST['observaciones']?? '') ?: null;

        if ($empleado_id > 0) {
            $emp = $db->query("SELECT jornada_horas, hora_entrada_esperada, tolerancia_min FROM empleados WHERE id=$empleado_id LIMIT 1")->fetch_assoc();
            $jornada = (int)($emp['jornada_horas'] ?? 8);
            $horas_trabajadas = null;
            $horas_extra      = 0.0;
            $retardo          = false;
            $minutos_retardo  = 0;

            if (in_array($tipo, ['normal','permiso_goce'])) {
                $horas_trabajadas = calcHorasTrabajadas($hora_entrada, $hora_salida);
                $horas_extra      = calcHorasExtra($horas_trabajadas, $jornada);
                [$retardo, $minutos_retardo] = calcRetardo($hora_entrada, $emp['hora_entrada_esperada'] ?? '08:00:00', (int)($emp['tolerancia_min'] ?? 10));
            }

            $ret_i = $retardo ? 1 : 0;
            $s = $db->prepare(
                'INSERT INTO asistencia
                   (empleado_id,fecha,tipo,hora_entrada,hora_salida,horas_trabajadas,horas_extra,retardo,minutos_retardo,observaciones)
                 VALUES (?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                   tipo=VALUES(tipo),hora_entrada=VALUES(hora_entrada),hora_salida=VALUES(hora_salida),
                   horas_trabajadas=VALUES(horas_trabajadas),horas_extra=VALUES(horas_extra),
                   retardo=VALUES(retardo),minutos_retardo=VALUES(minutos_retardo),observaciones=VALUES(observaciones)'
            );
            $s->bind_param('issssddiis', $empleado_id,$fecha,$tipo,$hora_entrada,$hora_salida,$horas_trabajadas,$horas_extra,$ret_i,$minutos_retardo,$observaciones);
            $s->execute();
        }
    } elseif ($act === 'bulk_present') {
        $fecha = trim($_POST['fecha'] ?? date('Y-m-d'));
        $emps  = fetchAll($db->query(
            "SELECT e.id, e.hora_entrada_esperada FROM empleados e
             LEFT JOIN asistencia a ON a.empleado_id = e.id AND a.fecha = '$fecha'
             WHERE e.estatus = 'activo' AND a.id IS NULL"
        ));
        $s = $db->prepare("INSERT IGNORE INTO asistencia (empleado_id,fecha,tipo,hora_entrada,capturado_por) VALUES (?,'$fecha','normal',?,'Bulk-Admin')");
        foreach ($emps as $emp) {
            $hora = $emp['hora_entrada_esperada'] ?? '08:00:00';
            $s->bind_param('is', $emp['id'], $hora);
            $s->execute();
        }
    } elseif ($act === 'del_asistencia') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) { $s = $db->prepare('DELETE FROM asistencia WHERE id=?'); $s->bind_param('i',$id); $s->execute(); }
    } elseif ($act === 'save_incidencia') {
        $emp_id  = (int)($_POST['inc_empleado_id'] ?? 0);
        $tipo_i  = $_POST['inc_tipo'] ?? '';
        $fi      = trim($_POST['inc_fecha_inicio'] ?? '');
        $ff      = trim($_POST['inc_fecha_fin']    ?? '');
        $desc    = trim($_POST['inc_descripcion']  ?? '') ?: null;
        $tipos_v = ['falta_justificada','incapacidad_imss','incapacidad_empresa','vacaciones','permiso_goce','permiso_sin_goce','suspension','otro'];
        if ($emp_id > 0 && in_array($tipo_i, $tipos_v) && $fi && $ff) {
            $dias = (int)((strtotime($ff) - strtotime($fi)) / 86400) + 1;
            $s = $db->prepare('INSERT INTO incidencias (empleado_id,tipo,fecha_inicio,fecha_fin,dias,descripcion) VALUES (?,?,?,?,?,?)');
            $s->bind_param('isssss', $emp_id,$tipo_i,$fi,$ff,$dias,$desc);
            $s->execute();
        }
    } elseif ($act === 'upd_incidencia') {
        $id     = (int)($_POST['id']     ?? 0);
        $estado = $_POST['estado'] ?? '';
        if ($id > 0 && in_array($estado, ['aprobada','rechazada'])) {
            $s = $db->prepare("UPDATE incidencias SET estado=?,aprobado_por='Admin' WHERE id=?");
            $s->bind_param('si', $estado, $id);
            $s->execute();
        }
    } elseif ($act === 'del_incidencia') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) { $s = $db->prepare('DELETE FROM incidencias WHERE id=?'); $s->bind_param('i',$id); $s->execute(); }
    }

    $db->close();
    $back_fecha  = $_POST['fecha'] ?? date('Y-m-d');
    $back_view   = $_POST['back_view'] ?? 'dia';
    header("Location: asistencia.php?view=$back_view&fecha=$back_fecha"); exit;
}

/* ── Fetch data ───────────────────────────────────────────── */
$db   = getAdminDB();
$csrf = generateCsrfToken();

$view   = in_array($_GET['view'] ?? '', ['dia','resumen','incidencias']) ? $_GET['view'] : 'dia';
$fecha  = $_GET['fecha'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) $fecha = date('Y-m-d');
$mes    = substr($fecha, 0, 7);  // YYYY-MM
if (isset($_GET['mes']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mes'])) $mes = $_GET['mes'];
$f_dept = (int)($_GET['f_dept'] ?? 0);

/* Stats del día */
$today         = date('Y-m-d');
$cPresentes    = (int)$db->query("SELECT COUNT(*) FROM asistencia WHERE fecha='$today' AND tipo='normal'")->fetch_row()[0];
$cFaltas       = (int)$db->query("SELECT COUNT(*) FROM asistencia WHERE fecha='$today' AND tipo LIKE 'falta%'")->fetch_row()[0];
$cRetardos     = (int)$db->query("SELECT COUNT(*) FROM asistencia WHERE fecha='$today' AND retardo=1")->fetch_row()[0];
$cActivos      = (int)$db->query("SELECT COUNT(*) FROM empleados WHERE estatus='activo'")->fetch_row()[0];
$mes_ini       = $mes . '-01';
$mes_fin       = date('Y-m-t', strtotime($mes_ini));
$horasExtraMes = (float)($db->query("SELECT COALESCE(SUM(horas_extra),0) FROM asistencia WHERE fecha BETWEEN '$mes_ini' AND '$mes_fin'")->fetch_row()[0] ?? 0);

/* Catálogos */
$departamentos = fetchAll($db->query('SELECT id,nombre FROM departamentos WHERE activo=1 ORDER BY nombre'));
$empleadosAll  = fetchAll($db->query("SELECT id, CONCAT(nombre,' ',apellido_paterno) AS nombre FROM empleados WHERE estatus='activo' ORDER BY apellido_paterno,nombre"));

/* ── Vista: Día ── */
$roster = [];
if ($view === 'dia') {
    $deptWhere = $f_dept ? "AND e.departamento_id=$f_dept" : '';
    $geoCols   = centrosDisponible($db) ? ', a.checkin_distancia_m, a.checkout_distancia_m' : '';
    $tzCols    = zonaHorariaDisponible($db) ? ', e.zona_horaria, a.checkin_tz_dispositivo, a.checkout_tz_dispositivo' : '';
    $roster = fetchAll($db->query(
        "SELECT e.id, e.numero_empleado,
                CONCAT(e.nombre,' ',e.apellido_paterno) AS nombre_completo,
                e.jornada_horas, e.hora_entrada_esperada, e.tolerancia_min,
                d.nombre AS dept_nombre,
                a.id AS asist_id, a.tipo, a.hora_entrada, a.hora_salida,
                a.horas_trabajadas, a.horas_extra, a.retardo, a.minutos_retardo, a.observaciones,
                a.capturado_por, a.checkin_lat, a.checkin_lng, a.checkout_lat, a.checkout_lng,
                a.checkin_foto, a.checkout_foto, a.checkin_face_score, a.checkout_face_score,
                a.revision_manual $geoCols $tzCols
         FROM empleados e
         LEFT JOIN departamentos d ON d.id = e.departamento_id
         LEFT JOIN asistencia a ON a.empleado_id = e.id AND a.fecha = '$fecha'
         WHERE e.estatus = 'activo' $deptWhere
         ORDER BY d.nombre, e.apellido_paterno, e.nombre"
    ));
}

/* ── Vista: Resumen mensual ── */
$resumenEmps = [];
$pivotData   = [];
$diasEnMes   = 0;
if ($view === 'resumen') {
    $deptWhere = $f_dept ? "AND e.departamento_id=$f_dept" : '';
    $resumenEmps = fetchAll($db->query(
        "SELECT e.id, e.numero_empleado,
                CONCAT(e.nombre,' ',e.apellido_paterno) AS nombre_completo,
                d.nombre AS dept_nombre
         FROM empleados e
         LEFT JOIN departamentos d ON d.id = e.departamento_id
         WHERE e.estatus='activo' $deptWhere
         ORDER BY d.nombre, e.apellido_paterno"
    ));

    $asistMes = fetchAll($db->query(
        "SELECT empleado_id, fecha, tipo, horas_trabajadas, horas_extra, retardo, minutos_retardo
         FROM asistencia
         WHERE fecha BETWEEN '$mes_ini' AND '$mes_fin'"
    ));

    $diasEnMes = (int)date('t', strtotime($mes_ini));
    foreach ($resumenEmps as $e) $pivotData[$e['id']] = array_fill(1, $diasEnMes, null);
    foreach ($asistMes as $row) {
        $day = (int)date('j', strtotime($row['fecha']));
        $pivotData[$row['empleado_id']][$day] = $row;
    }
}

/* ── Vista: Incidencias ── */
$incidencias = [];
if ($view === 'incidencias') {
    $incidencias = fetchAll($db->query(
        "SELECT i.*, CONCAT(e.nombre,' ',e.apellido_paterno) AS emp_nombre, e.numero_empleado
         FROM incidencias i
         JOIN empleados e ON e.id = i.empleado_id
         ORDER BY i.estado ASC, i.fecha_inicio DESC
         LIMIT 200"
    ));
}

$db->close();

/* Helpers de vista */
$fechaLabel = fechaEs('l d \d\e F \d\e Y', strtotime($fecha));
$mesLabel   = fechaEs('F Y', strtotime($mes_ini));
$prevFecha  = date('Y-m-d', strtotime($fecha . ' -1 day'));
$nextFecha  = date('Y-m-d', strtotime($fecha . ' +1 day'));
$prevMes    = date('Y-m', strtotime($mes_ini . ' -1 month'));
$nextMes    = date('Y-m', strtotime($mes_ini . ' +1 month'));
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Asistencia – Sharclean Admin</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:var(--n-100);color:var(--n-800);font-size:14px;}
a{color:inherit;text-decoration:none;}
.body{max-width:1500px;margin:0 auto;padding:20px 16px;}
/* Stats */
.stats{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:20px;}
.stat{padding:16px 20px}
.stat-val{font-size:28px;font-weight:800;color:var(--brand-ink);}
.stat-lbl{font-size:12px;color:var(--n-500);margin-top:3px;}
/* Tabs */
.tabs{display:flex;gap:6px;margin-bottom:16px;}
.tab-link{padding:8px 18px;border-radius:8px;color:var(--n-500);background:var(--n-0);border:1px solid var(--n-200);font-weight:500;font-size:13px;}
.tab-link:hover{border-color:var(--brand);color:var(--brand-ink);}
.tab-link.active{background:var(--brand);color:#fff;border-color:var(--brand);}
/* Cards */
.card{background:var(--n-0);border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.07);overflow:hidden;margin-bottom:16px;}
.card-header{display:flex;align-items:center;justify-content:space-between;padding:12px 18px;border-bottom:1px solid var(--n-100);flex-wrap:wrap;gap:8px;}
.card-header h2{font-size:14px;font-weight:700;}
/* Nav fecha */
.date-nav{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.date-nav a:not(.btn),.date-nav input{height:var(--ctl-h-sm);padding:0 10px;border-radius:8px;border:1px solid var(--line-strong);font-size:13px;background:var(--n-0);cursor:pointer;}
.date-nav a:not(.btn){color:var(--n-600);}
.date-nav a:not(.btn):hover{border-color:var(--brand);color:var(--brand-ink);}
/* Filtros */
.filter-bar{display:flex;gap:8px;align-items:center;padding:10px 18px;background:var(--n-50);border-bottom:1px solid var(--n-200);flex-wrap:wrap;}
.filter-bar select{padding:5px 8px;border-radius:5px;border:1.5px solid var(--n-200);font-size:12px;background:var(--n-0);}
/* Table */
.tbl-wrap{overflow-x:auto;}
table{width:100%;border-collapse:collapse;}
th{background:var(--n-50);padding:9px 12px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--n-500);border-bottom:1px solid var(--n-200);white-space:nowrap;}
td{padding:8px 12px;border-bottom:1px solid var(--n-100);vertical-align:middle;}
tr:last-child td{border-bottom:none;}
tr:hover td{background:var(--n-50);}
/* Form elements */
.inp-sm{padding:5px 7px;border:1.5px solid var(--n-200);border-radius:5px;font-size:12px;font-family:inherit;outline:none;background:var(--n-0);}
.inp-sm:focus{border-color:var(--brand);}
select.inp-sm{min-width:130px;}
input[type=time].inp-sm{width:100px;}
input[type=text].inp-sm{width:180px;}
/* Buttons */
.btn{padding:5px 11px;border-radius:5px;font-size:12px;font-weight:600;cursor:pointer;border:none;white-space:nowrap;}

.btn-warning{background:var(--amber-bg);color:var(--amber-ink);}
/* Roster */
.emp-name{font-weight:600;font-size:13px;}
.emp-sub{font-size:11px;color:var(--muted);margin-top:1px;}
.num-emp{font-size:11px;font-weight:700;color:var(--purple);background:var(--purple-bg);padding:1px 6px;border-radius:3px;}
.retardo-badge{display:inline-block;padding:1px 6px;border-radius:4px;font-size:10px;font-weight:700;background:var(--amber-bg);color:var(--amber-ink);}
.chk-audit{display:flex;flex-wrap:wrap;gap:4px 8px;align-items:center;font-size:11px;color:var(--blue-ink);background:var(--blue-bg);padding:4px 8px;border-radius:5px;border:1px solid var(--blue-line);max-width:220px;}
.num-cell{font-size:13px;color:var(--n-600);white-space:nowrap;}
.chk-audit a{color:var(--brand-ink);text-decoration:underline;}
/* Resumen grid */
.res-cell{display:block;text-align:center;font-size:10px;font-weight:700;padding:3px 2px;border-radius:3px;min-width:22px;}
.claves{display:flex;flex-wrap:wrap;gap:6px 16px;margin:0;padding:10px 16px;list-style:none;border-bottom:1px solid var(--border);font-size:12px;color:var(--n-600)}
.claves li{display:inline-flex;align-items:center;gap:6px}
.claves .res-cell{display:inline-block;min-width:24px}
.res-empty{background:var(--n-50);color:var(--n-300);}
/* Incidencias form */
.inc-form{padding:16px 18px;background:var(--n-50);border-bottom:1px solid var(--n-200);}
.inc-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;align-items:end;}
.inc-field label{display:block;font-size:11px;font-weight:600;color:var(--n-600);margin-bottom:4px;}
.vf-inp{width:100%;padding:6px 8px;border:1.5px solid var(--n-200);border-radius:5px;font-size:13px;font-family:inherit;outline:none;background:var(--n-0);}
.vf-inp:focus{border-color:var(--brand);}
.empty{padding:48px;text-align:center;color:var(--muted);font-size:14px;}
@media(max-width:900px){.stats{grid-template-columns:repeat(3,1fr);}.inc-grid{grid-template-columns:repeat(2,1fr);}}
@media(max-width:580px){.stats{grid-template-columns:repeat(2,1fr);}}
</style>
<link rel="stylesheet" href="assets/admin.css?v=<?= @filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>

<?php $navTitle = '📅 Asistencia'; $activeModule = 'asistencia'; require __DIR__ . '/_nav.php'; ?>

<div class="body" role="main" id="contenido" tabindex="-1">

  <!-- Stats -->
  <div class="stats">
    <div class="stat">
      <div class="stat-val"><?= $cPresentes ?></div>
      <div class="stat-lbl">Presentes hoy</div>
    </div>
    <div class="stat">
      <div class="stat-val" style="color:var(--red);"><?= $cFaltas ?></div>
      <div class="stat-lbl">Faltas hoy</div>
    </div>
    <div class="stat">
      <div class="stat-val" style="color:var(--amber);"><?= $cRetardos ?></div>
      <div class="stat-lbl">Retardos hoy</div>
    </div>
    <div class="stat">
      <div class="stat-val" style="color:var(--purple-ink);"><?= number_format($horasExtraMes, 1) ?></div>
      <div class="stat-lbl">Hrs extra <?= fechaEs('M', strtotime($mes_ini)) ?></div>
    </div>
    <div class="stat">
      <div class="stat-val" style="color:var(--teal-ink);"><?= $cActivos ?></div>
      <div class="stat-lbl">Empleados activos</div>
    </div>
  </div>

  <!-- Tabs de vista -->
  <div class="tabs">
    <a href="?view=dia&fecha=<?= $fecha ?>"          class="tab-link <?= $view==='dia'         ? 'active' : '' ?>">Vista diaria</a>
    <a href="?view=resumen&mes=<?= $mes ?>"           class="tab-link <?= $view==='resumen'      ? 'active' : '' ?>">Resumen mensual</a>
    <a href="?view=incidencias&fecha=<?= $fecha ?>"  class="tab-link <?= $view==='incidencias'  ? 'active' : '' ?>">Incidencias</a>
  </div>

  <?php /* ══════════════ VISTA DÍA ══════════════ */ if ($view === 'dia'): ?>

  <div class="card">
    <div class="card-header">
      <h2>Asistencia — <?= h(ucfirst($fechaLabel)) ?></h2>
      <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <!-- Navegar fecha -->
        <div class="date-nav">
          <a href="?view=dia&fecha=<?= $prevFecha ?>&f_dept=<?= $f_dept ?>" class="btn btn-outline btn-sm">‹ Anterior</a>
          <form method="get" style="display:contents;">
            <input type="hidden" name="view"   value="dia">
            <input type="hidden" name="f_dept" value="<?= $f_dept ?>">
            <input type="date" name="fecha" class="inp-sm" aria-label="Fecha a consultar" value="<?= h($fecha) ?>" onchange="this.form.submit()">
          </form>
          <a href="?view=dia&fecha=<?= $nextFecha ?>&f_dept=<?= $f_dept ?>" class="btn btn-outline btn-sm">Siguiente ›</a>
          <a href="?view=dia&fecha=<?= date('Y-m-d') ?>" class="btn btn-outline btn-sm">Hoy</a>
        </div>
        <!-- Bulk present -->
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action"     value="bulk_present">
          <input type="hidden" name="fecha"      value="<?= h($fecha) ?>">
          <input type="hidden" name="back_view"  value="dia">
          <button type="submit" class="btn btn-success btn-sm"
                  onclick="return confirm('¿Marcar como presentes a todos los empleados sin registro en esta fecha?')">
            Marcar todos presentes
          </button>
        </form>
      </div>
    </div>

    <!-- Filtro departamento -->
    <div class="filter-bar">
      <form method="get" style="display:contents;">
        <input type="hidden" name="view"  value="dia">
        <input type="hidden" name="fecha" value="<?= h($fecha) ?>">
        <label style="font-size:12px;font-weight:600;color:var(--n-500);">Departamento:</label>
        <select name="f_dept" onchange="this.form.submit()">
          <option value="">Todos</option>
          <?php foreach ($departamentos as $d): ?>
            <option value="<?= $d['id'] ?>" <?= $f_dept===(int)$d['id'] ? 'selected' : '' ?>><?= h($d['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
      <span style="margin-left:auto;font-size:12px;color:var(--muted);"><?= count($roster) ?> empleado(s)</span>
    </div>

    <?php if (empty($roster)): ?>
      <div class="empty">No hay empleados activos.</div>
    <?php else: ?>
    <div class="tbl-wrap">
      <table>
        <thead><tr>
          <th>Empleado</th><th>Departamento</th>
          <th>Tipo</th><th>Entrada</th><th>Salida</th>
          <th>Hrs trabajadas</th><th>Hrs extra</th><th>Retardo</th>
          <th>Check-in</th><th>Observaciones</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($roster as $r):
          $ya_tiene = (bool)$r['asist_id'];
          $fid      = 'fa-' . (int)$r['id'];        // formulario de guardar de este renglón
          $did      = 'fd-' . (int)$r['id'];        // formulario de eliminar (separado: no se pueden anidar)
        ?>
          <tr style="<?= !$ya_tiene ? 'background:var(--amber-bg);' : '' ?>">
            <td>
              <div class="emp-name"><?= h($r['nombre_completo']) ?></div>
              <span class="num-emp"><?= h($r['numero_empleado']) ?></span>
              <form method="post" id="<?= $fid ?>">
                <input type="hidden" name="csrf_token"   value="<?= h($csrf) ?>">
                <input type="hidden" name="action"       value="save_asistencia">
                <input type="hidden" name="empleado_id"  value="<?= (int)$r['id'] ?>">
                <input type="hidden" name="fecha"        value="<?= h($fecha) ?>">
                <input type="hidden" name="back_view"    value="dia">
              </form>
              <?php if ($ya_tiene): ?>
              <form method="post" id="<?= $did ?>" onsubmit="return confirm('¿Eliminar este registro de asistencia?')">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action"     value="del_asistencia">
                <input type="hidden" name="id"         value="<?= (int)$r['asist_id'] ?>">
                <input type="hidden" name="fecha"      value="<?= h($fecha) ?>">
                <input type="hidden" name="back_view"  value="dia">
              </form>
              <?php endif; ?>
            </td>
            <td><span style="font-size:12px;color:var(--n-500);"><?= h($r['dept_nombre'] ?? '—') ?></span></td>
            <td>
              <select name="tipo" form="<?= $fid ?>" class="inp-sm tipo-sel" aria-label="Tipo de día de <?= h($r['nombre_completo']) ?>">
                <?php foreach ($TIPOS_ASIST as $tv => $tl): ?>
                  <option value="<?= $tv ?>" <?= ($r['tipo'] ?? 'normal') === $tv ? 'selected' : '' ?>><?= $tl ?></option>
                <?php endforeach; ?>
              </select>
            </td>
            <td><input type="time" name="hora_entrada" form="<?= $fid ?>" class="inp-sm hora-field" aria-label="Hora de entrada de <?= h($r['nombre_completo']) ?>"
                       value="<?= h(substr($r['hora_entrada'] ?? $r['hora_entrada_esperada'] ?? '08:00:00', 0, 5)) ?>"></td>
            <td><input type="time" name="hora_salida" form="<?= $fid ?>" class="inp-sm hora-field" aria-label="Hora de salida de <?= h($r['nombre_completo']) ?>"
                       value="<?= h(substr($r['hora_salida'] ?? '', 0, 5)) ?>"></td>
            <td class="num-cell"><?= $ya_tiene && $r['horas_trabajadas'] !== null ? number_format((float)$r['horas_trabajadas'], 1) . 'h' : '—' ?></td>
            <td class="num-cell">
              <?php if ((float)($r['horas_extra'] ?? 0) > 0): ?>
                <span style="color:var(--purple);font-weight:700;">+<?= number_format((float)$r['horas_extra'], 1) ?>h</span>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td>
              <?php if ($ya_tiene && $r['retardo']): ?>
                <span class="retardo-badge">⏰ <?= (int)$r['minutos_retardo'] ?> min</span>
              <?php else: ?><span style="color:var(--n-300);">—</span><?php endif; ?>
            </td>
            <td>
              <?php if (($r['capturado_por'] ?? '') === 'Empleado'): ?>
                <div class="chk-audit" title="Marcado por el propio empleado desde el portal de check-in">
                  <span>📱 Autoservicio</span>
                  <?php if ($r['checkin_foto']): ?>
                    <a href="asistencia_foto.php?a=<?= (int)$r['asist_id'] ?>&tipo=checkin" target="_blank" rel="noopener">📷 entrada</a>
                  <?php endif; ?>
                  <?php if ($r['checkout_foto']): ?>
                    <a href="asistencia_foto.php?a=<?= (int)$r['asist_id'] ?>&tipo=checkout" target="_blank" rel="noopener">📷 salida</a>
                  <?php endif; ?>
                  <?php if ($r['checkin_lat'] !== null && $r['checkin_lng'] !== null): ?>
                    <a href="https://www.google.com/maps?q=<?= h((string)$r['checkin_lat']) ?>,<?= h((string)$r['checkin_lng']) ?>" target="_blank" rel="noopener">📍 mapa</a>
                  <?php endif; ?>
                  <?php if (isset($r['checkin_distancia_m'])): ?>
                    <span title="Distancia al centro de trabajo al marcar">a <?= (int)$r['checkin_distancia_m'] ?> m<?= isset($r['checkout_distancia_m']) ? ' / ' . (int)$r['checkout_distancia_m'] . ' m' : '' ?> del centro</span>
                  <?php endif; ?>
                  <?php if ($r['checkin_face_score'] !== null): ?>
                    <span>rostro <?= number_format((float)$r['checkin_face_score'], 0) ?>%</span>
                  <?php endif; ?>
                  <?php if ($r['revision_manual']): ?>
                    <span class="retardo-badge" style="background:var(--red-bg);color:var(--red-ink);">⚠ revisar</span>
                  <?php endif; ?>
                  <?php
                    /* Celular en otra zona horaria que la asignada al empleado (posible manipulación o viaje) */
                    $zEmp = zonaEmpleado($r);
                    foreach (['checkin_tz_dispositivo' => 'entrada', 'checkout_tz_dispositivo' => 'salida'] as $tzc => $tzl):
                      $tzd = (string)($r[$tzc] ?? '');
                      if ($tzd !== '' && difMinutosZonas($tzd, $zEmp) !== 0): ?>
                    <span title="El celular reportó <?= h($tzd) ?>; el empleado tiene asignada <?= h($zEmp) ?>">🕒 <?= $tzl ?>: celular en otra zona</span>
                  <?php endif; endforeach; ?>
                </div>
              <?php else: ?><span style="color:var(--n-300);">—</span><?php endif; ?>
            </td>
            <td>
              <input type="text" name="observaciones" form="<?= $fid ?>" class="inp-sm" aria-label="Observaciones de <?= h($r['nombre_completo']) ?>"
                     value="<?= h($r['observaciones'] ?? '') ?>" placeholder="Observaciones…">
            </td>
            <td style="white-space:nowrap;">
              <button type="submit" form="<?= $fid ?>" class="btn btn-primary" title="Guardar">💾</button>
              <?php if ($ya_tiene): ?>
                <button type="submit" form="<?= $did ?>" class="btn btn-danger" title="Eliminar registro">🗑</button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>

  <?php /* ══════════════ VISTA RESUMEN ══════════════ */ elseif ($view === 'resumen'): ?>

  <div class="card">
    <div class="card-header">
      <h2>Resumen mensual — <?= h(ucfirst($mesLabel)) ?></h2>
      <div class="date-nav">
        <a href="?view=resumen&mes=<?= $prevMes ?>&f_dept=<?= $f_dept ?>" class="btn btn-outline btn-sm">‹ Mes anterior</a>
        <form method="get" style="display:contents;">
          <input type="hidden" name="view"   value="resumen">
          <input type="hidden" name="f_dept" value="<?= $f_dept ?>">
          <input type="month" name="mes" class="inp-sm" value="<?= h($mes) ?>" onchange="this.form.submit()">
        </form>
        <a href="?view=resumen&mes=<?= $nextMes ?>&f_dept=<?= $f_dept ?>" class="btn btn-outline btn-sm">Mes siguiente ›</a>
      </div>
    </div>

    <!-- Filtro departamento -->
    <div class="filter-bar">
      <form method="get" style="display:contents;">
        <input type="hidden" name="view" value="resumen">
        <input type="hidden" name="mes"  value="<?= h($mes) ?>">
        <label style="font-size:12px;font-weight:600;color:var(--n-500);">Departamento:</label>
        <select name="f_dept" onchange="this.form.submit()">
          <option value="">Todos</option>
          <?php foreach ($departamentos as $d): ?>
            <option value="<?= $d['id'] ?>" <?= $f_dept===(int)$d['id'] ? 'selected' : '' ?>><?= h($d['nombre']) ?></option>
          <?php endforeach; ?>
        </select>
      </form>
    </div>
    <?php
    /* Claves de la cuadrícula: [fondo, texto, clave, significado]. Única lista para celdas y explicación. */
    $colorMap = [
      'normal'              => ['var(--green-bg)','var(--green-ink)','N', 'Asistió'],
      'falta_justificada'   => ['var(--orange-bg)','var(--orange-ink)','FJ','Falta justificada'],
      'falta_injustificada' => ['var(--red-bg)','var(--red-ink)','FI','Falta injustificada'],
      'vacaciones'          => ['var(--blue-bg)','var(--blue-ink)','V', 'Vacaciones'],
      'incapacidad'         => ['var(--purple-bg)','var(--purple-ink)','I', 'Incapacidad'],
      'permiso_goce'        => ['var(--teal-bg)','var(--teal-ink)','PG','Permiso con goce'],
      'permiso_sin_goce'    => ['var(--amber-bg)','var(--amber-ink)','PS','Permiso sin goce'],
      'descanso'            => ['var(--n-100)','var(--n-500)','D', 'Descanso'],
      'festivo'             => ['var(--n-100)','var(--n-500)','Fe','Festivo'],
    ];
    ?>
    <ul class="claves" aria-label="Qué significa cada clave">
      <?php foreach ($colorMap as [$bg,$c,$lbl,$txt]): ?>
        <li><span class="res-cell" style="background:<?= $bg ?>;color:<?= $c ?>"><?= $lbl ?></span><?= $txt ?></li>
      <?php endforeach; ?>
      <li><span class="res-cell" style="background:var(--green-bg);color:var(--green-ink);text-decoration:underline dotted">N</span>Subrayada: llegó tarde</li>
    </ul>

    <?php if (empty($resumenEmps)): ?>
      <div class="empty">No hay empleados activos.</div>
    <?php else: ?>
    <div class="tbl-wrap">
      <table>
        <thead>
          <tr>
            <th style="position:sticky;left:0;z-index:2;background:var(--n-50);">Empleado</th>
            <th>Dept</th>
            <?php for ($d = 1; $d <= $diasEnMes; $d++): ?>
              <?php $dow = (int)date('N', strtotime("$mes-" . str_pad((string)$d,2,'0',STR_PAD_LEFT))); ?>
              <th style="<?= in_array($dow,[6,7]) ? 'color:var(--muted);' : '' ?>;min-width:28px;"><?= $d ?></th>
            <?php endfor; ?>
            <th>Días</th><th>Faltas</th><th>H.Extra</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($resumenEmps as $emp):
          $total_dias  = 0; $total_faltas = 0; $total_extra = 0.0;
        ?>
          <tr>
            <td style="position:sticky;left:0;z-index:1;background:var(--n-0);">
              <div style="font-size:12px;font-weight:600;"><?= h($emp['nombre_completo']) ?></div>
              <span class="num-emp"><?= h($emp['numero_empleado']) ?></span>
            </td>
            <td style="font-size:11px;color:var(--muted);white-space:nowrap;"><?= h($emp['dept_nombre'] ?? '—') ?></td>
            <?php for ($d = 1; $d <= $diasEnMes; $d++):
              $celda = $pivotData[$emp['id']][$d] ?? null;
              $dow   = (int)date('N', strtotime("$mes-" . str_pad((string)$d,2,'0',STR_PAD_LEFT)));
              $isWeekend = in_array($dow, [6,7]);
              if ($celda) {
                [$bg,$clr,$lbl,$txt] = $colorMap[$celda['tipo']] ?? ['var(--n-100)','var(--n-500)','?','Sin clasificar'];
                $tit = $d . ': ' . $txt . ($celda['retardo'] ? ' · llegó tarde' : '');
                if ($celda['tipo'] === 'normal') $total_dias++;
                elseif (str_contains($celda['tipo'],'falta')) $total_faltas++;
                $total_extra += (float)($celda['horas_extra'] ?? 0);
                echo "<td><span class='res-cell' title='" . h($tit) . "' style='background:$bg;color:$clr;" . ($celda['retardo'] ? 'text-decoration:underline dotted;' : '') . "'>$lbl</span></td>";
              } else {
                echo "<td><span class='res-cell res-empty'>" . ($isWeekend ? '—' : '') . "</span></td>";
              }
            endfor; ?>
            <td style="text-align:center;font-weight:700;font-size:13px;"><?= $total_dias ?></td>
            <td style="text-align:center;color:var(--red);font-weight:700;"><?= $total_faltas ?: '—' ?></td>
            <td style="text-align:center;color:var(--purple);font-weight:700;"><?= $total_extra > 0 ? number_format($total_extra,1) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>

  <?php /* ══════════════ VISTA INCIDENCIAS ══════════════ */ elseif ($view === 'incidencias'): ?>

  <!-- Formulario nueva incidencia -->
  <div class="card">
    <div class="card-header"><h2>➕ Registrar incidencia</h2></div>
    <div class="inc-form">
      <form method="post">
        <input type="hidden" name="csrf_token"  value="<?= h($csrf) ?>">
        <input type="hidden" name="action"      value="save_incidencia">
        <input type="hidden" name="back_view"   value="incidencias">
        <div class="inc-grid">
          <div class="inc-field">
            <label>Empleado *</label>
            <select name="inc_empleado_id" class="vf-inp" required>
              <option value="">— Seleccionar —</option>
              <?php foreach ($empleadosAll as $e): ?>
                <option value="<?= $e['id'] ?>"><?= h($e['nombre']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="inc-field">
            <label>Tipo *</label>
            <select name="inc_tipo" class="vf-inp" required>
              <option value="">— Seleccionar —</option>
              <?php foreach ($TIPOS_INCID as $tv => $tl): ?>
                <option value="<?= $tv ?>"><?= $tl ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="inc-field">
            <label>Fecha inicio *</label>
            <input type="date" name="inc_fecha_inicio" class="vf-inp" required value="<?= date('Y-m-d') ?>">
          </div>
          <div class="inc-field">
            <label>Fecha fin *</label>
            <input type="date" name="inc_fecha_fin" class="vf-inp" required value="<?= date('Y-m-d') ?>">
          </div>
          <div class="inc-field" style="grid-column:span 3;">
            <label>Descripción / Motivo</label>
            <input type="text" name="inc_descripcion" class="vf-inp" placeholder="Motivo o descripción de la incidencia…">
          </div>
          <div class="inc-field" style="display:flex;align-items:flex-end;">
            <button type="submit" class="btn btn-primary" style="width:100%;">💾 Registrar</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- Lista de incidencias -->
  <div class="card">
    <div class="card-header"><h2>Historial de incidencias</h2></div>
    <?php if (empty($incidencias)): ?>
      <div class="empty">No hay incidencias registradas.</div>
    <?php else: ?>
    <div class="tbl-wrap">
      <table>
        <thead><tr>
          <th>#</th><th>Empleado</th><th>Tipo</th>
          <th>Inicio</th><th>Fin</th><th>Días</th>
          <th>Descripción</th><th>Estado</th><th>Acciones</th>
        </tr></thead>
        <tbody>
        <?php foreach ($incidencias as $i): ?>
          <tr>
            <td style="color:var(--muted);font-size:12px;"><?= $i['id'] ?></td>
            <td>
              <strong style="font-size:13px;"><?= h($i['emp_nombre']) ?></strong>
              <div style="font-size:11px;color:var(--muted);"><?= h($i['numero_empleado']) ?></div>
            </td>
            <td><?= tbadge($i['tipo']) ?></td>
            <td style="font-size:12px;white-space:nowrap;"><?= fd($i['fecha_inicio']) ?></td>
            <td style="font-size:12px;white-space:nowrap;"><?= fd($i['fecha_fin']) ?></td>
            <td style="text-align:center;font-weight:700;"><?= $i['dias'] ?? '—' ?></td>
            <td style="font-size:12px;color:var(--n-600);max-width:200px;"><?= h($i['descripcion'] ?? '—') ?></td>
            <td><?= ibadge($i['estado']) ?></td>
            <td style="white-space:nowrap;">
              <?php if ($i['estado'] === 'pendiente'): ?>
                <form method="post" style="display:inline;">
                  <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                  <input type="hidden" name="action"     value="upd_incidencia">
                  <input type="hidden" name="id"         value="<?= (int)$i['id'] ?>">
                  <input type="hidden" name="estado"     value="aprobada">
                  <input type="hidden" name="back_view"  value="incidencias">
                  <button type="submit" class="btn btn-success">✓ Aprobar</button>
                </form>
                <form method="post" style="display:inline;margin-left:3px;">
                  <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                  <input type="hidden" name="action"     value="upd_incidencia">
                  <input type="hidden" name="id"         value="<?= (int)$i['id'] ?>">
                  <input type="hidden" name="estado"     value="rechazada">
                  <input type="hidden" name="back_view"  value="incidencias">
                  <button type="submit" class="btn btn-warning">✗ Rechazar</button>
                </form>
              <?php endif; ?>
              <form method="post" style="display:inline;margin-left:3px;">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action"     value="del_incidencia">
                <input type="hidden" name="id"         value="<?= (int)$i['id'] ?>">
                <input type="hidden" name="back_view"  value="incidencias">
                <button type="submit" class="btn btn-danger"
                        onclick="return confirm('¿Eliminar esta incidencia?')">🗑</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>

  <?php endif; ?>

</div><!-- /body -->

<script>
/* Ocultar campos de hora si el tipo no los necesita */
const tiposConHora = ['normal','permiso_goce','permiso_sin_goce'];
function toggleHoras(sel) {
  const row = sel.closest('tr');
  if (!row) return;
  row.querySelectorAll('.hora-field').forEach(function (c) {
    c.style.visibility = tiposConHora.includes(sel.value) ? 'visible' : 'hidden';
  });
}
document.querySelectorAll('.tipo-sel').forEach(function(sel) {
  toggleHoras(sel);
  sel.addEventListener('change', function() { toggleHoras(this); });
});
</script>
</body>
</html>
