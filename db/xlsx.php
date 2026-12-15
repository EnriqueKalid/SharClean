<?php
/**
 * Lectura y escritura mínima de Excel .xlsx sin librerías (ZipArchive + SimpleXML).
 * Suficiente para plantillas de importación: texto, números, fechas, encabezado fijo,
 * anchos/formatos por columna, listas desplegables y hojas ocultas.
 */
declare(strict_types=1);

/** Letra(s) de columna a partir de índice 0 (0 → A, 26 → AA). */
function xlsxCol(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

/** Fecha 'Y-m-d' → número de serie de Excel. */
function xlsxSerial(string $ymd): ?int
{
    $d = DateTime::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC'));
    return $d ? (int)round($d->getTimestamp() / 86400) + 25569 : null;
}

/** Número de serie de Excel → 'Y-m-d'. */
function xlsxFecha(float $serial): string
{
    return gmdate('Y-m-d', (int)round(($serial - 25569) * 86400));
}

/**
 * Genera el .xlsx y devuelve su contenido binario.
 * $hojas: lista de [
 *   'nombre' => 'Empleados',
 *   'filas' => [[...], ...]          // string, int/float, ['fecha'=>'Y-m-d'] o null
 *   'columnas' => [['ancho'=>20, 'formato'=>'texto'|'fecha'|'moneda'|null], ...],
 *   'encabezado' => true,            // primera fila en negritas, fija al desplazar
 *   'oculta' => false,
 *   'listas' => [['rango'=>'F2:F2000', 'origen'=>'Listas!$A$2:$A$5'], ...],
 * ]
 */
function xlsxCrear(array $hojas): string
{
    $esc   = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    // Estilos: 0 normal · 1 encabezado · 2 texto (@) · 3 fecha dd/mm/aaaa · 4 moneda
    $estilo = ['texto' => 2, 'fecha' => 3, 'moneda' => 4];

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);

    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wbSheets = $wbRels = '';
    foreach ($hojas as $n => $h) {
        $i = $n + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wbSheets .= '<sheet name="' . $esc($h['nombre']) . '" sheetId="' . $i . '"' . (!empty($h['oculta']) ? ' state="hidden"' : '') . ' r:id="rId' . $i . '"/>';
        $wbRels   .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
    }
    $ct .= '</Types>';
    $nStyles = count($hojas) + 1;

    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets>' . $wbSheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels
        . '<Relationship Id="rId' . $nStyles . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/></numFmts>'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F5F8C"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1"><alignment vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');

    foreach ($hojas as $n => $h) {
        $cols  = $h['columnas'] ?? [];
        $head  = !empty($h['encabezado']);
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        if ($head) $x .= '<sheetViews><sheetView workbookViewId="0"' . ($n === 0 ? ' tabSelected="1"' : '') . '><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        if ($cols) {
            $x .= '<cols>';
            foreach ($cols as $ci => $c) {
                $st = $estilo[$c['formato'] ?? ''] ?? 0;
                $x .= '<col min="' . ($ci + 1) . '" max="' . ($ci + 1) . '" width="' . (float)($c['ancho'] ?? 14) . '" customWidth="1"' . ($st ? ' style="' . $st . '"' : '') . '/>';
            }
            $x .= '</cols>';
        }
        $x .= '<sheetData>';
        foreach ($h['filas'] as $ri => $fila) {
            $r = $ri + 1;
            $x .= '<row r="' . $r . '"' . ($head && $ri === 0 ? ' ht="30" customHeight="1"' : '') . '>';
            foreach ($fila as $ci => $v) {
                if ($v === null || $v === '') continue;
                $ref = xlsxCol($ci) . $r;
                $fmt = $cols[$ci]['formato'] ?? null;
                if ($head && $ri === 0) {
                    $x .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t>' . $esc($v) . '</t></is></c>';
                } elseif (is_array($v) && isset($v['fecha'])) {
                    $sv = xlsxSerial((string)$v['fecha']);
                    if ($sv !== null) $x .= '<c r="' . $ref . '" s="3"><v>' . $sv . '</v></c>';
                } elseif ((is_int($v) || is_float($v)) && $fmt !== 'texto') {
                    $x .= '<c r="' . $ref . '"' . ($fmt === 'moneda' ? ' s="4"' : '') . '><v>' . $v . '</v></c>';
                } else {
                    $x .= '<c r="' . $ref . '"' . ($fmt === 'texto' ? ' s="2"' : '') . ' t="inlineStr"><is><t xml:space="preserve">' . $esc($v) . '</t></is></c>';
                }
            }
            $x .= '</row>';
        }
        $x .= '</sheetData>';
        if ($head && !empty($h['filas'][0])) {
            $x .= '<autoFilter ref="A1:' . xlsxCol(count($h['filas'][0]) - 1) . '1"/>';
        }
        if (!empty($h['listas'])) {
            $x .= '<dataValidations count="' . count($h['listas']) . '">';
            foreach ($h['listas'] as $l) {
                $x .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorStyle="warning"'
                    . ' errorTitle="Valor fuera de la lista" error="Elija un valor de la lista desplegable." sqref="' . $esc($l['rango']) . '">'
                    . '<formula1>' . $esc($l['origen']) . '</formula1></dataValidation>';
            }
            $x .= '</dataValidations>';
        }
        $x .= '</worksheet>';
        $zip->addFromString('xl/worksheets/sheet' . ($n + 1) . '.xml', $x);
    }
    $zip->close();
    $bin = (string)file_get_contents($tmp);
    unlink($tmp);
    return $bin;
}

/**
 * Lee una hoja del .xlsx (por nombre, o la primera) y devuelve sus filas como arrays de texto
 * indexados por columna (0 = A). Los números se devuelven tal cual (las fechas llegan como
 * número de serie: conviértalas con xlsxFecha() donde corresponda). Lanza RuntimeException.
 */
function xlsxLeer(string $ruta, ?string $hoja = null): array
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('El servidor no tiene la extensión ZIP de PHP.');
    $zip = new ZipArchive();
    if ($zip->open($ruta) !== true) throw new RuntimeException('El archivo no es un Excel (.xlsx) válido.');

    $leer = function (string $nombre) use ($zip): ?string {
        $st = $zip->statName($nombre);
        if (!$st) return null;
        if ($st['size'] > 60 * 1024 * 1024) throw new RuntimeException('El archivo es demasiado grande.');
        $c = $zip->getFromName($nombre);
        return $c === false ? null : $c;
    };
    $xml = function (?string $s) {
        if ($s === null) return null;
        $x = @simplexml_load_string($s, 'SimpleXMLElement', LIBXML_NONET);
        if ($x === false) throw new RuntimeException('El archivo está dañado.');
        return $x;
    };

    $wb   = $xml($leer('xl/workbook.xml'));
    $rels = $xml($leer('xl/_rels/workbook.xml.rels'));
    if (!$wb || !$rels) throw new RuntimeException('El archivo no es un Excel (.xlsx) válido.');

    $relId = null;
    foreach ($wb->sheets->sheet as $s) {
        $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        if ($relId === null) $relId = $rid;                       // primera hoja por omisión
        if ($hoja !== null && mb_strtolower((string)$s['name']) === mb_strtolower($hoja)) { $relId = $rid; break; }
    }
    $destino = null;
    foreach ($rels->Relationship as $r) if ((string)$r['Id'] === $relId) $destino = (string)$r['Target'];
    if ($destino === null) throw new RuntimeException('No se encontró la hoja de datos.');
    $destino = str_starts_with($destino, '/') ? ltrim($destino, '/') : 'xl/' . $destino;

    $shared = [];
    if ($ss = $xml($leer('xl/sharedStrings.xml'))) {
        foreach ($ss->si as $si) {
            $t = isset($si->t) ? (string)$si->t : '';
            if ($t === '' && isset($si->r)) foreach ($si->r as $run) $t .= (string)$run->t;
            $shared[] = $t;
        }
    }

    $sheet = $xml($leer($destino));
    if (!$sheet) throw new RuntimeException('No se encontró la hoja de datos.');
    $filas = [];
    foreach ($sheet->sheetData->row as $row) {
        $fila = [];
        $auto = 0;
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            if ($ref !== '' && preg_match('/^([A-Z]+)/', $ref, $m)) {
                $ci = 0;
                foreach (str_split($m[1]) as $ch) $ci = $ci * 26 + (ord($ch) - 64);
                $ci--;
            } else {
                $ci = $auto;
            }
            $auto = $ci + 1;
            $t = (string)$c['t'];
            if ($t === 's')             $v = $shared[(int)$c->v] ?? '';
            elseif ($t === 'inlineStr') { $v = isset($c->is->t) ? (string)$c->is->t : ''; if ($v === '' && isset($c->is->r)) foreach ($c->is->r as $run) $v .= (string)$run->t; }
            elseif ($t === 'b')         $v = ((string)$c->v) === '1' ? 'VERDADERO' : 'FALSO';
            else                        $v = (string)$c->v;
            $fila[$ci] = $v;
        }
        $filas[(int)$row['r'] ?: count($filas) + 1] = $fila;
    }
    $zip->close();
    return $filas;   // clave = número de fila de Excel
}
