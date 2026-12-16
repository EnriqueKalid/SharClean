<?php
/**
 * Sharclean Admin – Importar / actualizar empleados desde Excel (.xlsx)
 *  · Plantilla vacía o con los empleados actuales (para modificarlos y volver a subirla).
 *  · Departamento, puesto, centro de trabajo y opciones con listas desplegables (catálogos).
 *  · Número de empleado existente → se actualiza (las celdas vacías no borran datos).
 *  · Sigue aceptando el CSV anterior.
 */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
requirePermiso('empleados');
require_once __DIR__ . '/../db/csrf.php';
require_once __DIR__ . '/../db/xlsx.php';
require_once __DIR__ . '/../db/puestos.php';
require_once __DIR__ . '/../db/centros.php';

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function fetchAll($result): array {
    $rows = [];
    if ($result) while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}

/* Opciones con etiqueta legible (la plantilla muestra la etiqueta; se acepta también la clave) */
const OPC_SEXO     = ['M' => 'Masculino', 'F' => 'Femenino', 'NB' => 'No binario'];
const OPC_CIVIL    = ['soltero' => 'Soltero(a)', 'casado' => 'Casado(a)', 'union_libre' => 'Unión libre', 'divorciado' => 'Divorciado(a)', 'viudo' => 'Viudo(a)'];
const OPC_CONTRATO = ['indeterminado' => 'Tiempo indeterminado', 'determinado' => 'Tiempo determinado', 'por_obra' => 'Por obra o proyecto', 'confianza' => 'Confianza', 'honorarios' => 'Honorarios'];
const OPC_PERIODO  = ['semanal' => 'Semanal', 'quincenal' => 'Quincenal', 'mensual' => 'Mensual'];
const OPC_ESTATUS  = ['activo' => 'Activo', 'vacaciones' => 'Vacaciones', 'incapacidad' => 'Incapacidad', 'baja_temporal' => 'Baja temporal', 'baja_definitiva' => 'Baja definitiva'];

/* [clave, encabezado, formato, ancho, lista] — orden de la plantilla */
function columnasPlantilla(bool $conCentros): array
{
    $c = [
        ['numero_empleado',   'Número de empleado',   'texto', 16, null],
        ['nombre',            'Nombre *',             'texto', 18, null],
        ['apellido_paterno',  'Apellido paterno *',   'texto', 18, null],
        ['apellido_materno',  'Apellido materno',     'texto', 18, null],
        ['fecha_ingreso',     'Fecha de ingreso *',   'fecha', 14, null],
        ['departamento',      'Departamento',         'texto', 20, 'departamentos'],
        ['puesto',            'Puesto',               'texto', 24, 'puestos'],
        ['centro_trabajo',    'Centro de trabajo',    'texto', 24, 'centros'],
        ['tipo_contrato',     'Tipo de contrato',     'texto', 20, 'contrato'],
        ['fecha_fin_contrato','Fin de contrato',      'fecha', 14, null],
        ['salario_base',      'Salario mensual',      'moneda',14, null],
        ['periodo_pago',      'Periodo de pago',      'texto', 14, 'periodo'],
        ['estatus',           'Estatus',              'texto', 15, 'estatus'],
        ['fecha_nacimiento',  'Fecha de nacimiento',  'fecha', 14, null],
        ['sexo',              'Sexo',                 'texto', 12, 'sexo'],
        ['estado_civil',      'Estado civil',         'texto', 14, 'civil'],
        ['curp',              'CURP',                 'texto', 21, null],
        ['rfc',               'RFC',                  'texto', 15, null],
        ['nss',               'NSS',                  'texto', 13, null],
        ['telefono',          'Teléfono',             'texto', 13, null],
        ['email',             'Correo personal',      'texto', 26, null],
        ['email_corporativo', 'Correo corporativo',   'texto', 26, null],
        ['direccion',         'Calle y número',       'texto', 28, null],
        ['colonia',           'Colonia',              'texto', 18, null],
        ['ciudad',            'Ciudad / Alcaldía',    'texto', 18, null],
        ['estado_residencia', 'Estado',               'texto', 16, null],
        ['cp',                'C.P.',                 'texto',  8, null],
        ['banco',             'Banco',                'texto', 14, null],
        ['clabe_bancaria',    'CLABE',                'texto', 21, null],
        ['fecha_baja',        'Fecha de baja',        'fecha', 14, null],
        ['motivo_baja',       'Motivo de baja',       'texto', 22, null],
        ['notas',             'Notas',                'texto', 30, null],
    ];
    return $conCentros ? $c : array_values(array_filter($c, fn($x) => $x[0] !== 'centro_trabajo'));
}

/** Clave de comparación de textos (sin acentos/mayúsculas/signos). */
function claveTxt(string $s): string { return puestoClave(str_replace('*', '', $s)); }

/** Encabezado del archivo → clave de campo (acepta encabezado nuevo, clave o columnas del CSV anterior). */
function mapaEncabezados(array $encabezados, array $cols): array
{
    $alias = ['departamento_id' => 'departamento', 'puesto_id' => 'puesto', 'puesto_nombre' => 'puesto_nombre'];
    $porClave = [];
    foreach ($cols as [$k, $lbl]) { $porClave[claveTxt($k)] = $k; $porClave[claveTxt($lbl)] = $k; }
    foreach ($alias as $a => $k) $porClave[claveTxt($a)] = $k;
    $idx = [];
    foreach ($encabezados as $i => $hdr) {
        $k = $porClave[claveTxt((string)$hdr)] ?? null;
        if ($k !== null && !isset($idx[$k])) $idx[$k] = $i;
    }
    return $idx;
}

/** Valor de una lista: acepta la clave o la etiqueta. null = vacío, false = no válido. */
function valorOpcion(array $opc, string $raw)
{
    if ($raw === '') return null;
    $k = claveTxt($raw);
    foreach ($opc as $clave => $lbl) if (claveTxt((string)$clave) === $k || claveTxt($lbl) === $k) return $clave;
    return false;
}

/** Órdenes de fecha que puede tener el archivo (lo elige quien importa; nunca se adivina). */
const ORDENES_FECHA = [
    'dmy' => 'DD/MM/AAAA (México, ej. 25/03/1990)',
    'mdy' => 'MM/DD/AAAA (Estados Unidos, ej. 03/25/1990)',
];

/**
 * Fecha de una celda a 'Y-m-d' según el orden ELEGIDO ($orden = dmy | mdy).
 *  · Celda con formato de fecha en Excel = número de serie: no es ambigua, se ignora el orden.
 *  · AAAA-MM-DD siempre se acepta (no es ambigua).
 *  · Texto con / - o . y con o sin ceros: 5/3/1990, 05-03-1990, 5.3.1990 → según $orden.
 *  · Año de 2 dígitos: se rechaza (¿1990 o 2090?).
 * '' vacío, false inválida o contradice el orden elegido.
 */
function valorFecha(string $s, string $orden = 'dmy')
{
    $s = trim($s);
    if ($s === '') return '';
    if (is_numeric($s) && (float)$s > 1000 && (float)$s < 80000) return xlsxFecha((float)$s);
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?: \d{1,2}:\d{2}(?::\d{2})?)?$/', $s, $m)) {
        [$y, $mes, $dia] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})$/', $s, $m)) {
        [$a, $b, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        [$dia, $mes] = $orden === 'mdy' ? [$b, $a] : [$a, $b];
    } else {
        return false;
    }
    return checkdate($mes, $dia, $y) && $y >= 1900 ? sprintf('%04d-%02d-%02d', $y, $mes, $dia) : false;
}

/** "25 mar 1990": para mostrar en el resultado cómo se interpretó cada fecha. */
function fechaLegible(?string $ymd): string
{
    if (!$ymd) return '—';
    static $m = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    [$y, $mes, $d] = array_map('intval', explode('-', $ymd));
    return "$d {$m[$mes - 1]} $y";
}

/** Texto de celda numérica larga que Excel guardó como número (teléfono, CLABE…). */
function valorTextoNum(string $s): string
{
    $s = trim($s);
    if (preg_match('/^\d+(\.0+)?$/', $s)) return preg_replace('/\.0+$/', '', $s);
    if (preg_match('/^\d(\.\d+)?E\+\d+$/i', $s)) return number_format((float)$s, 0, '', '');
    return $s;
}

$db   = getAdminDB();
$csrf = generateCsrfToken();
$centrosOk = centrosDisponible($db);
$cols = columnasPlantilla($centrosOk);

/* ── Catálogos ─────────────────────────────────────────────── */
$deptos   = fetchAll($db->query('SELECT id, nombre FROM departamentos WHERE activo=1 ORDER BY nombre'));
$deptosTodos = fetchAll($db->query('SELECT id, nombre FROM departamentos'));
$catPuestos  = puestosCatalogo($db);
$centros  = $centrosOk ? fetchAll($db->query('SELECT id, nombre, activo FROM centros_trabajo ORDER BY nombre')) : [];

/* ── Descargas: plantilla vacía o empleados actuales ───────── */
$descarga = $_GET['descargar'] ?? '';
if ($descarga === 'plantilla' || $descarga === 'empleados') {
    $listas = [
        'departamentos' => array_column($deptos, 'nombre'),
        'puestos'       => array_values(array_map(fn($p) => $p['nombre'], array_filter($catPuestos, fn($p) => $p['activo']))),
        'centros'       => array_column(array_filter($centros, fn($c) => $c['activo']), 'nombre'),
        'contrato'      => array_values(OPC_CONTRATO),
        'periodo'       => array_values(OPC_PERIODO),
        'estatus'       => array_values(OPC_ESTATUS),
        'sexo'          => array_values(OPC_SEXO),
        'civil'         => array_values(OPC_CIVIL),
    ];
    $titulosListas = ['departamentos' => 'Departamentos', 'puestos' => 'Puestos', 'centros' => 'Centros de trabajo',
        'contrato' => 'Tipo de contrato', 'periodo' => 'Periodo de pago', 'estatus' => 'Estatus', 'sexo' => 'Sexo', 'civil' => 'Estado civil'];

    /* Hoja "Listas": una columna por catálogo */
    $claves = array_keys($listas);
    $max = max(array_map('count', $listas));
    $filasL = [array_map(fn($k) => $titulosListas[$k], $claves)];
    for ($i = 0; $i < $max; $i++) $filasL[] = array_map(fn($k) => $listas[$k][$i] ?? null, $claves);
    $colLista = array_flip($claves);

    $validaciones = [];
    foreach ($cols as $ci => [$k, , , , $lista]) {
        if ($lista === null || empty($listas[$lista])) continue;
        $L = xlsxCol($colLista[$lista]);
        $validaciones[] = ['rango' => xlsxCol($ci) . '2:' . xlsxCol($ci) . '3000',
                           'origen' => "Listas!\$$L\$2:\$$L\$" . (count($listas[$lista]) + 1)];
    }

    $filas = [array_column($cols, 1)];
    if ($descarga === 'empleados') {
        $depNom = array_column($deptosTodos, 'nombre', 'id');
        $cenNom = array_column($centros, 'nombre', 'id');
        $res = $db->query('SELECT * FROM empleados ORDER BY numero_empleado');
        while ($e = $res->fetch_assoc()) {
            $fila = [];
            foreach ($cols as [$k, , $fmt]) {
                $v = match ($k) {
                    'departamento'   => $depNom[(int)$e['departamento_id']] ?? '',
                    'puesto'         => $e['puesto_nombre'] ?? '',
                    'centro_trabajo' => $cenNom[(int)($e['centro_trabajo_id'] ?? 0)] ?? '',
                    'tipo_contrato'  => OPC_CONTRATO[$e['tipo_contrato']] ?? '',
                    'periodo_pago'   => OPC_PERIODO[$e['periodo_pago']] ?? '',
                    'estatus'        => OPC_ESTATUS[$e['estatus']] ?? '',
                    'sexo'           => OPC_SEXO[$e['sexo']] ?? '',
                    'estado_civil'   => OPC_CIVIL[$e['estado_civil']] ?? '',
                    default          => $e[$k] ?? '',
                };
                if ($fmt === 'fecha')  $v = ($v && $v !== '0000-00-00') ? ['fecha' => substr((string)$v, 0, 10)] : null;
                elseif ($fmt === 'moneda') $v = ($v !== '' && $v !== null) ? (float)$v : null;
                else $v = (string)$v;
                $fila[] = $v;
            }
            $filas[] = $fila;
        }
    } else {
        $ej = ['nombre' => 'Juan', 'apellido_paterno' => 'Pérez', 'apellido_materno' => 'García',
               'fecha_ingreso' => ['fecha' => date('Y-m-d')], 'departamento' => $listas['departamentos'][0] ?? '',
               'tipo_contrato' => OPC_CONTRATO['indeterminado'], 'periodo_pago' => OPC_PERIODO['quincenal'],
               'estatus' => OPC_ESTATUS['activo'], 'telefono' => '5512345678', 'notas' => 'Fila de ejemplo: bórrala o sobrescríbela'];
        $filas[] = array_map(fn($c) => $ej[$c[0]] ?? null, $cols);
    }

    $instr = [
        ['Cómo llenar la plantilla'],
        ['• Un empleado por fila en la hoja "Empleados". Obligatorios: Nombre, Apellido paterno y Fecha de ingreso.'],
        ['• Número de empleado vacío = empleado nuevo (se genera EMP-XXXX). Si el número ya existe, se ACTUALIZA ese empleado.'],
        ['• Al actualizar, las celdas vacías no borran nada: solo se cambian las celdas con valor.'],
        ['• Departamento, Puesto, Centro de trabajo y las opciones se eligen de la lista desplegable de cada celda.'],
        ['  Con Puesto, el departamento se toma del catálogo de puestos (la columna Departamento es para quien no tiene puesto).'],
        ['  Si falta un puesto, agrégalo primero en el panel: Empleados → Puestos, y vuelve a descargar la plantilla.'],
        ['• Fechas: en la plantilla las columnas de fecha ya tienen formato de fecha (31/12/2024). Si las escribes como texto o subes un CSV, al subirlo elige si vienen como DD/MM/AAAA o MM/DD/AAAA. Teléfono, CURP, NSS, C.P. y CLABE ya están como texto (no pierden ceros).'],
        ['• No cambies los títulos de la primera fila ni el nombre de la hoja "Empleados".'],
    ];

    $nombre = $descarga === 'empleados' ? 'empleados_' . date('Y-m-d') . '.xlsx' : 'plantilla_empleados.xlsx';
    $bin = xlsxCrear([
        ['nombre' => 'Empleados', 'encabezado' => true, 'filas' => $filas,
         'columnas' => array_map(fn($c) => ['ancho' => $c[3], 'formato' => $c[2]], $cols), 'listas' => $validaciones],
        ['nombre' => 'Instrucciones', 'filas' => $instr, 'columnas' => [['ancho' => 110]]],
        ['nombre' => 'Listas', 'encabezado' => true, 'filas' => $filasL, 'oculta' => true,
         'columnas' => array_map(fn() => ['ancho' => 28], $claves)],
    ]);
    $db->close();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nombre . '"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

$resultado = null; // ['nuevos','actualizados','omitidos','errores'] o ['error'=>string]

/* ── POST: procesar archivo ───────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'importar') {
    $ordenFechas = array_key_exists($_POST['orden_fechas'] ?? '', ORDENES_FECHA) ? $_POST['orden_fechas'] : 'dmy';
    $fmtTxt      = $ordenFechas === 'mdy' ? 'MM/DD/AAAA' : 'DD/MM/AAAA';
    $muestras    = [];   // cómo se interpretaron las fechas escritas como texto, para revisarlas
    $f   = $_FILES['archivo'] ?? null;
    $ext = $f ? strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) : '';
    $filas = null;

    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        $resultado = ['error' => 'No se pudo subir el archivo. Intenta de nuevo.'];
    } elseif ($f['size'] > 8 * 1024 * 1024) {
        $resultado = ['error' => 'El archivo pesa más de 8 MB.'];
    } elseif ($ext === 'xlsx') {
        try { $filas = xlsxLeer($f['tmp_name'], 'Empleados'); }
        catch (RuntimeException $e) { $resultado = ['error' => $e->getMessage()]; }
    } elseif ($ext === 'csv') {
        $raw = (string)file_get_contents($f['tmp_name']);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        $lineas = preg_split('/\r\n|\n|\r/', $raw);
        $delim  = substr_count($lineas[0] ?? '', ';') > substr_count($lineas[0] ?? '', ',') ? ';' : ',';
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $raw); rewind($fh);
        $filas = []; $n = 0;
        while (($c = fgetcsv($fh, 0, $delim, '"', '')) !== false) $filas[++$n] = $c;
        fclose($fh);
    } elseif ($ext === 'xls') {
        $resultado = ['error' => 'Es un Excel antiguo (.xls). En Excel usa "Guardar como" → Libro de Excel (.xlsx) y súbelo de nuevo.'];
    } else {
        $resultado = ['error' => 'Sube la plantilla de Excel (.xlsx).'];
    }

    if ($filas !== null) {
        $encRow = array_key_first($filas);
        $enc    = $encRow !== null ? $filas[$encRow] : [];
        unset($filas[$encRow]);
        $idx = mapaEncabezados($enc, $cols);
        $faltan = array_diff(['nombre', 'apellido_paterno', 'fecha_ingreso'], array_keys($idx));

        if (!$enc) {
            $resultado = ['error' => 'El archivo está vacío.'];
        } elseif ($faltan) {
            $resultado = ['error' => 'No se encontraron las columnas: ' . implode(', ', $faltan) . '. Usa la plantilla sin cambiar los títulos de la primera fila.'];
        } else {
            $depPorId = array_column($deptosTodos, 'nombre', 'id');
            $cenPorClave = [];
            foreach ($centros as $c) $cenPorClave[claveTxt($c['nombre'])] = (int)$c['id'];

            $nuevos = 0; $actualizados = 0; $sinCambios = 0; $omitidos = []; $errores = [];
            $get = fn(array $fila, string $k) => isset($idx[$k]) ? trim((string)($fila[$idx[$k]] ?? '')) : '';

            foreach ($filas as $numFila => $fila) {
                if (count(array_filter($fila, fn($c) => trim((string)$c) !== '')) === 0) continue;

                $err = [];
                $nombre = $get($fila, 'nombre');
                $ap_pat = $get($fila, 'apellido_paterno');
                $quien  = trim("$nombre $ap_pat") ?: "(sin nombre)";
                $numero = valorTextoNum($get($fila, 'numero_empleado'));

                /* ¿Existe? → actualizar; si no → alta */
                $existente = null;
                if ($numero !== '') {
                    $nE = $db->real_escape_string($numero);
                    $existente = $db->query("SELECT id FROM empleados WHERE numero_empleado='$nE' LIMIT 1")->fetch_assoc();
                }
                if (!$existente && ($nombre === '' || $ap_pat === '' || $get($fila, 'fecha_ingreso') === '')) {
                    $errores[] = "Fila $numFila — $quien: para un empleado nuevo, Nombre, Apellido paterno y Fecha de ingreso son obligatorios.";
                    continue;
                }

                $v = [];   // campo => valor a guardar (solo celdas con dato)
                foreach (['nombre', 'apellido_paterno', 'apellido_materno', 'email', 'email_corporativo', 'direccion',
                          'colonia', 'ciudad', 'estado_residencia', 'banco', 'motivo_baja', 'notas'] as $k) {
                    $x = $get($fila, $k);
                    if ($x !== '') $v[$k] = $x;
                }
                foreach (['curp', 'rfc'] as $k) { $x = strtoupper($get($fila, $k)); if ($x !== '') $v[$k] = $x; }
                foreach (['nss', 'telefono', 'cp', 'clabe_bancaria'] as $k) { $x = valorTextoNum($get($fila, $k)); if ($x !== '') $v[$k] = $x; }

                foreach (['fecha_ingreso' => 'Fecha de ingreso', 'fecha_nacimiento' => 'Fecha de nacimiento',
                          'fecha_fin_contrato' => 'Fin de contrato', 'fecha_baja' => 'Fecha de baja'] as $k => $lbl) {
                    $crudo = $get($fila, $k);
                    $x = valorFecha($crudo, $ordenFechas);
                    if ($x === false) $err[] = "$lbl \"$crudo\" no es una fecha válida en formato $fmtTxt (o AAAA-MM-DD). Revisa el formato elegido al subir";
                    elseif ($x !== '') {
                        $v[$k] = $x;
                        // Solo las fechas escritas como texto dependen del formato elegido: se muestran para revisarlas
                        if (!is_numeric(trim($crudo)) && preg_match('#^\d{1,2}[/.\-]\d{1,2}[/.\-]\d{4}$#', trim($crudo)) && count($muestras) < 10) {
                            $muestras[] = "Fila $numFila — $quien: $lbl \"$crudo\" → " . fechaLegible($x);
                        }
                    }
                }

                foreach (['sexo' => [OPC_SEXO, 'Sexo'], 'estado_civil' => [OPC_CIVIL, 'Estado civil'],
                          'tipo_contrato' => [OPC_CONTRATO, 'Tipo de contrato'], 'periodo_pago' => [OPC_PERIODO, 'Periodo de pago'],
                          'estatus' => [OPC_ESTATUS, 'Estatus']] as $k => [$opc, $lbl]) {
                    $raw = $get($fila, $k);
                    $x = valorOpcion($opc, $raw);
                    if ($x === false) $err[] = "$lbl \"$raw\" no está en la lista";
                    elseif ($x !== null) $v[$k] = $x;
                }

                $sal = str_replace([',', ' ', '$'], '', $get($fila, 'salario_base'));
                if ($sal !== '') { if (is_numeric($sal)) $v['salario_base'] = (string)(float)$sal; else $err[] = "Salario \"$sal\" no es un número"; }

                /* Departamento (nombre o id del CSV anterior) */
                $dRaw = $get($fila, 'departamento');
                if ($dRaw !== '') {
                    $did = null;
                    if (ctype_digit($dRaw) && isset($depPorId[(int)$dRaw])) $did = (int)$dRaw;
                    else foreach ($depPorId as $i => $dn) if (claveTxt($dn) === claveTxt($dRaw)) $did = (int)$i;
                    if ($did === null) $err[] = "Departamento \"$dRaw\" no existe en el catálogo";
                    else $v['departamento_id'] = $did;
                }

                /* Puesto: debe existir en el catálogo (nombre, o id/puesto_nombre del CSV anterior) */
                $pRaw = $get($fila, 'puesto');
                if ($pRaw === '' && isset($idx['puesto_nombre'])) $pRaw = $get($fila, 'puesto_nombre');
                if ($pRaw !== '') {
                    $p = ctype_digit($pRaw) ? ($catPuestos[(int)$pRaw] ?? null) : puestoPorTexto($catPuestos, $pRaw);
                    if (!$p) {
                        $sug = puestoSugerencia($catPuestos, $pRaw);
                        $err[] = "Puesto \"$pRaw\" no existe en el catálogo" . ($sug ? " (¿quisiste decir \"{$sug['nombre']}\"?)" : ' — agrégalo en Empleados → Puestos');
                    } else {
                        $v['puesto_id'] = (int)$p['id'];
                        $v['puesto_nombre'] = $p['nombre'];
                        $v['departamento_id'] = (int)$p['departamento_id'];   // el puesto define el departamento
                    }
                }

                /* Centro de trabajo */
                $cRaw = $get($fila, 'centro_trabajo');
                if ($cRaw !== '' && $centrosOk) {
                    $cid = $cenPorClave[claveTxt($cRaw)] ?? null;
                    if ($cid === null) $err[] = "Centro de trabajo \"$cRaw\" no existe";
                    else $v['centro_trabajo_id'] = $cid;
                }

                if ($err) { $errores[] = "Fila $numFila — $quien: " . implode('; ', $err) . '.'; continue; }

                /* CURP/RFC que pertenezcan a OTRO empleado */
                $idPropio = $existente ? (int)$existente['id'] : 0;
                $choque = null;
                foreach (['curp' => 'CURP', 'rfc' => 'RFC'] as $k => $lbl) {
                    if (empty($v[$k])) continue;
                    $x = $db->real_escape_string($v[$k]);
                    $o = $db->query("SELECT numero_empleado FROM empleados WHERE $k='$x' AND id<>$idPropio LIMIT 1")->fetch_assoc();
                    if ($o) { $choque = "$lbl ya registrado en el empleado {$o['numero_empleado']}"; break; }
                }
                /* Sin número: misma persona (nombre, apellidos y fecha de ingreso) = archivo subido dos veces */
                if (!$choque && !$existente && $numero === '') {
                    $apM = isset($v['apellido_materno']) ? "='" . $db->real_escape_string($v['apellido_materno']) . "'" : ' IS NULL';
                    $o = $db->query("SELECT numero_empleado FROM empleados
                        WHERE nombre='" . $db->real_escape_string($nombre) . "' AND apellido_paterno='" . $db->real_escape_string($ap_pat) . "'
                          AND (apellido_materno$apM OR apellido_materno='') AND fecha_ingreso='" . $db->real_escape_string($v['fecha_ingreso']) . "' LIMIT 1")->fetch_assoc();
                    if ($o) $choque = "ya existe como {$o['numero_empleado']} (mismo nombre y fecha de ingreso); para modificarlo escribe ese número en la fila";
                }
                if ($choque) { $omitidos[] = "Fila $numFila — $quien: $choque."; continue; }

                $sqlVal = fn($x) => "'" . $db->real_escape_string((string)$x) . "'";
                if ($existente) {
                    if (!$v) { $sinCambios++; continue; }
                    $set = implode(', ', array_map(fn($k) => "`$k`=" . $sqlVal($v[$k]), array_keys($v)));
                    if (!$db->query("UPDATE empleados SET $set WHERE id=$idPropio")) $errores[] = "Fila $numFila — $quien: no se pudo actualizar.";
                    elseif ($db->affected_rows > 0) $actualizados++;
                    else $sinCambios++;
                } else {
                    $v += ['ciudad' => 'CDMX', 'tipo_contrato' => 'indeterminado', 'periodo_pago' => 'quincenal', 'estatus' => 'activo'];
                    $v['numero_empleado'] = $numero !== '' ? $numero : 'TMP-' . bin2hex(random_bytes(6));
                    $campos = implode(', ', array_map(fn($k) => "`$k`", array_keys($v)));
                    $vals   = implode(', ', array_map($sqlVal, array_values($v)));
                    if ($db->query("INSERT INTO empleados ($campos) VALUES ($vals)")) {
                        $newId = (int)$db->insert_id;
                        if ($numero === '') {
                            $db->query("UPDATE empleados SET numero_empleado='EMP-" . str_pad((string)$newId, 4, '0', STR_PAD_LEFT) . "' WHERE id=$newId");
                        }
                        $nuevos++;
                    } else {
                        error_log('[Sharclean importar] ' . $db->error);
                        $errores[] = "Fila $numFila — $quien: no se pudo guardar.";
                    }
                }
            }
            $resultado = ['nuevos' => $nuevos, 'actualizados' => $actualizados, 'sin_cambios' => $sinCambios, 'omitidos' => $omitidos, 'errores' => $errores,
                          'muestras' => $muestras, 'formato' => ORDENES_FECHA[$ordenFechas]];
        }
    }
}

$db->close();
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Importar empleados – Sharclean Admin</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:var(--n-100);color:var(--n-800);font-size:14px;}
a{color:inherit;text-decoration:none;}
.body{max-width:900px;margin:0 auto;padding:24px 16px;}
.card{overflow:hidden;margin-bottom:20px}
.card-header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;border-bottom:1px solid var(--n-100);flex-wrap:wrap}
.card-header h2{font-size:15px;font-weight:700;color:var(--n-800);}
.card-body{padding:20px;}
.hint{font-size:13px;color:var(--n-600);line-height:1.6;margin-bottom:16px;}
.hint ul{margin:6px 0 6px 20px;}
.fmt-fecha{font-size:13px;color:var(--n-700)}
.up select{padding:8px 10px;border:1.5px solid var(--n-200);border-radius:var(--r-ctl,8px);font:inherit;font-size:13px;background:var(--n-0)}
.dl{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}
.dl small{display:block;font-size:12px;color:var(--muted);font-weight:400;margin-top:2px}
.dl a{flex:1;min-width:230px;display:block;padding:12px 14px;border:1px solid var(--line,var(--n-200));border-radius:var(--r-ctl);font-weight:600;background:var(--n-0)}
.dl a:hover{border-color:var(--brand)}
.up{display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding-top:16px;border-top:1px solid var(--n-100)}
.up input[type=file]{flex:1;min-width:220px;font-size:13px}
.summary{display:flex;gap:14px;margin-bottom:16px;flex-wrap:wrap;}
.summary div{flex:1;min-width:120px;background:var(--n-50);border-radius:8px;padding:14px;text-align:center;}
.summary .num{font-size:26px;font-weight:800;font-variant-numeric:tabular-nums}
.summary .lbl{font-size:12px;color:var(--n-500);margin-top:2px;}
.c-ok{color:var(--green-ink)}.c-warn{color:var(--amber-ink)}.c-err{color:var(--red-ink)}
.detail-list{font-size:12.5px;color:var(--n-600);background:var(--n-50);border-radius:8px;padding:12px 16px 12px 30px;margin-top:8px;max-height:300px;overflow-y:auto;}
.detail-list li{margin-bottom:5px;}
.detail-title{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;margin-top:14px;}
</style>
<link rel="stylesheet" href="assets/admin.css?v=<?= @filemtime(__DIR__ . '/assets/admin.css') ?>">
</head>
<body>

<?php $navTitle = 'Importar empleados'; $activeModule = 'empleados'; require __DIR__ . '/_nav.php'; ?>

<div class="body" role="main" id="contenido" tabindex="-1">

  <div class="card">
    <div class="card-header">
      <h2>Importar o actualizar empleados con Excel</h2>
      <a href="empleados.php" class="btn btn-outline btn-sm">← Empleados</a>
    </div>
    <div class="card-body">
      <div class="dl">
        <a href="?descargar=plantilla">⬇ Plantilla vacía<small>Para dar de alta empleados nuevos</small></a>
        <a href="?descargar=empleados">⬇ Empleados actuales<small>Para corregir datos o agregar más, y volver a subirla</small></a>
      </div>
      <div class="hint">
        <ul>
          <li>Obligatorios para empleados nuevos: <strong>Nombre, Apellido paterno y Fecha de ingreso</strong>.</li>
          <li>Si el <strong>Número de empleado</strong> ya existe, ese empleado se actualiza; las celdas vacías no borran datos.
              Sin número, se da de alta y se le asigna uno (EMP-XXXX).</li>
          <li>Departamento, Puesto<?= $centrosOk ? ', Centro de trabajo' : '' ?> y las opciones se eligen de la lista de cada celda.
              Si falta un puesto, <a href="puestos.php" style="color:var(--brand-ink);text-decoration:underline">agrégalo al catálogo</a> y descarga de nuevo.</li>
          <li>Las filas con errores no se guardan; se listan al final con el motivo.</li>
        </ul>
      </div>

      <form method="post" enctype="multipart/form-data" class="up">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="importar">
        <label class="sr-only" for="archivo">Archivo de Excel</label>
        <input type="file" id="archivo" name="archivo" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
        <label class="fmt-fecha" for="orden_fechas">Fechas escritas a mano vienen como:</label>
        <select id="orden_fechas" name="orden_fechas">
          <?php foreach (ORDENES_FECHA as $k => $l): ?>
            <option value="<?= $k ?>" <?= ($_POST['orden_fechas'] ?? 'dmy') === $k ? 'selected' : '' ?>><?= h($l) ?></option>
          <?php endforeach ?>
        </select>
        <button type="submit" class="btn btn-primary">Subir y procesar</button>
      </form>
    </div>
  </div>

  <?php if ($resultado !== null): ?>
  <div class="card" id="resultado">
    <div class="card-header"><h2>Resultado</h2></div>
    <div class="card-body">
      <?php if (isset($resultado['error'])): ?>
        <div class="alert alert-error" role="alert"><?= h($resultado['error']) ?></div>
      <?php else: ?>
        <div class="summary" role="status">
          <div><div class="num c-ok"><?= $resultado['nuevos'] ?></div><div class="lbl">Nuevos</div></div>
          <div><div class="num c-ok"><?= $resultado['actualizados'] ?></div><div class="lbl">Actualizados</div></div>
          <div><div class="num"><?= $resultado['sin_cambios'] ?></div><div class="lbl">Sin cambios</div></div>
          <div><div class="num c-warn"><?= count($resultado['omitidos']) ?></div><div class="lbl">Omitidos (ya existían)</div></div>
          <div><div class="num c-err"><?= count($resultado['errores']) ?></div><div class="lbl">Con error</div></div>
        </div>

        <?php if (!empty($resultado['muestras'])): ?>
          <div class="detail-title">Revisa que las fechas se leyeron bien (formato elegido: <?= h($resultado['formato']) ?>)</div>
          <ul class="detail-list"><?php foreach ($resultado['muestras'] as $msg): ?><li><?= h($msg) ?></li><?php endforeach ?></ul>
          <p class="hint" style="margin-top:6px">Si salen al revés (día y mes cambiados), corrige esos empleados en su ficha o vuelve a subir el archivo eligiendo el otro formato: los empleados con número se actualizan.</p>
        <?php endif ?>
        <?php if ($resultado['omitidos']): ?>
          <div class="detail-title">Omitidos</div>
          <ul class="detail-list"><?php foreach ($resultado['omitidos'] as $msg): ?><li><?= h($msg) ?></li><?php endforeach ?></ul>
        <?php endif ?>
        <?php if ($resultado['errores']): ?>
          <div class="detail-title">Filas con error (no se guardaron)</div>
          <ul class="detail-list"><?php foreach ($resultado['errores'] as $msg): ?><li><?= h($msg) ?></li><?php endforeach ?></ul>
        <?php endif ?>
      <?php endif ?>
    </div>
  </div>
  <?php endif ?>

</div>
</body>
</html>
