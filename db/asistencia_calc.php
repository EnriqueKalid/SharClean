<?php
/**
 * Sharclean – Cálculos de asistencia (horas trabajadas, extra, retardo)
 * Usado por admin/asistencia.php y portal/checkin_submit.php
 */

declare(strict_types=1);

function calcHorasTrabajadas(?string $entrada, ?string $salida): ?float {
    if (!$entrada || !$salida) return null;
    $e = strtotime("2000-01-01 $entrada");
    $s = strtotime("2000-01-01 $salida");
    return ($s > $e) ? round(($s - $e) / 3600, 2) : null;
}

function calcHorasExtra(?float $trabajadas, int $jornada): float {
    return ($trabajadas !== null) ? max(0, round($trabajadas - $jornada, 2)) : 0;
}

function calcRetardo(?string $hora_entrada, string $hora_base, int $tolerancia): array {
    if (!$hora_entrada) return [false, 0];
    $te = strtotime("2000-01-01 $hora_entrada");
    $tb = strtotime("2000-01-01 $hora_base") + ($tolerancia * 60);
    if ($te > $tb) {
        $min = (int)round(($te - strtotime("2000-01-01 $hora_base")) / 60);
        return [true, $min];
    }
    return [false, 0];
}

/**
 * Fecha en español sin depender de intl/locale del servidor.
 * Formatos de date() + 'l' (día), 'F' (mes) y 'M' (mes corto) traducidos.
 */
function fechaEs(string $formato, int $ts): string {
    static $dias  = ['domingo','lunes','martes','miércoles','jueves','viernes','sábado'];
    static $meses = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
    $out = '';
    $len = strlen($formato);
    for ($i = 0; $i < $len; $i++) {
        $c = $formato[$i];
        if ($c === '\\' && $i + 1 < $len) { $out .= $formato[++$i]; continue; }
        if ($c === 'l')      $out .= $dias[(int)date('w', $ts)];
        elseif ($c === 'F')  $out .= $meses[(int)date('n', $ts) - 1];
        elseif ($c === 'M')  $out .= mb_substr($meses[(int)date('n', $ts) - 1], 0, 3);
        else                 $out .= date($c, $ts);
    }
    return $out;
}
