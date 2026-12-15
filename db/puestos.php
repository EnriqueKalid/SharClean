<?php
/**
 * Catálogo de puestos — helpers compartidos (ficha de empleado, importador, admin/puestos.php).
 *
 * Regla: el puesto de un empleado es `empleados.puesto_id`. La columna `puesto_nombre` se
 * conserva como copia del nombre del catálogo (la leen finiquitos, reportes, solicitar.php…)
 * y solo queda con texto "suelto" en registros anteriores a la normalización.
 */
declare(strict_types=1);

/** Clave de comparación: minúsculas, sin acentos, sin "(a)", sin signos, espacios simples. */
function puestoClave(string $s): string
{
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
    $s = preg_replace('/\((a|as|os|o)\)/u', '', $s);
    $s = preg_replace('/[^a-z0-9]+/u', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

/** Limpia el nombre que se guardará: espacios simples, primera letra en mayúscula. */
function puestoLimpiarNombre(string $s): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return $s === '' ? '' : mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($s, 1, null, 'UTF-8');
}

/** Catálogo completo: [id => ['id','nombre','departamento_id','activo']]. */
function puestosCatalogo(mysqli $db, bool $soloActivos = false): array
{
    $rows = [];
    $res  = $db->query('SELECT id, nombre, departamento_id, activo FROM puestos'
        . ($soloActivos ? ' WHERE activo=1' : '') . ' ORDER BY nombre');
    if ($res) while ($r = $res->fetch_assoc()) $rows[(int)$r['id']] = $r;
    return $rows;
}

/** Puesto del catálogo cuyo nombre equivale al texto (ignora mayúsculas, acentos, "(a)"). */
function puestoPorTexto(array $catalogo, string $texto): ?array
{
    $k = puestoClave($texto);
    if ($k === '') return null;
    foreach ($catalogo as $p) {
        if (puestoClave($p['nombre']) === $k) return $p;
    }
    return null;
}

/** Mejor sugerencia para un texto libre (coincidencia exacta, contenido o ≥70 % parecido). */
function puestoSugerencia(array $catalogo, string $texto): ?array
{
    if ($exacto = puestoPorTexto($catalogo, $texto)) return $exacto;
    $k = puestoClave($texto);
    if ($k === '') return null;
    $mejor = null; $mejorPct = 0.0;
    foreach ($catalogo as $p) {
        if (!$p['activo']) continue;
        $c = puestoClave($p['nombre']);
        if ($c === '') continue;
        similar_text($k, $c, $pct);
        if (str_contains($k, $c) || str_contains($c, $k)) $pct = max($pct, 80.0);
        if ($pct > $mejorPct) { $mejorPct = $pct; $mejor = $p; }
    }
    return $mejorPct >= 70 ? $mejor : null;
}
