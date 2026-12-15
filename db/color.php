<?php
/**
 * Color de marca accesible.
 *
 * El color primario se elige libremente en Configuración → Sistema, pero se usa
 * como fondo de botones/encabezados con texto blanco y como color de títulos sobre
 * blanco. colorTinta() lo oscurece lo mínimo necesario (conservando el tono, en
 * OKLCH) para que esas combinaciones cumplan WCAG AA (4.5:1).
 *
 *   marcaColores(appConfig('sistema_color', '#0284C7'))
 *     → ['base' => color tal cual (decoración, theme-color),
 *        'tinta' => versión para texto y fondos con texto blanco]
 */
declare(strict_types=1);

const COLOR_MARCA_DEFAULT = '#0284C7';

function colorHexValido(?string $hex, string $fallback = COLOR_MARCA_DEFAULT): string
{
    $hex = trim((string)$hex);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $hex) ? strtoupper($hex) : $fallback;
}

/** Luminancia relativa WCAG de un #RRGGBB. */
function colorLuminancia(string $hex): float
{
    $c = array_map(static function (string $p): float {
        $v = hexdec($p) / 255;
        return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, str_split(ltrim($hex, '#'), 2));
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}

function colorContraste(string $a, string $b): float
{
    $la = colorLuminancia($a);
    $lb = colorLuminancia($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/** #RRGGBB → [L, C, h] en OKLCH. */
function colorAOklch(string $hex): array
{
    [$r, $g, $b] = array_map(static function (string $p): float {
        $v = hexdec($p) / 255;
        return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, str_split(ltrim($hex, '#'), 2));

    $l = 0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b;
    $m = 0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b;
    $s = 0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b;
    [$l, $m, $s] = [$l ** (1 / 3), $m ** (1 / 3), $s ** (1 / 3)];

    $L  = 0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s;
    $A  = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
    $B  = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;
    return [$L, sqrt($A * $A + $B * $B), atan2($B, $A)];
}

/** [L, C, h] → #RRGGBB, o null si queda fuera de sRGB. */
function colorDesdeOklch(float $L, float $C, float $h): ?string
{
    $A = $C * cos($h);
    $B = $C * sin($h);
    $l = ($L + 0.3963377774 * $A + 0.2158037573 * $B) ** 3;
    $m = ($L - 0.1055613458 * $A - 0.0638541728 * $B) ** 3;
    $s = ($L - 0.0894841775 * $A - 1.2914855480 * $B) ** 3;

    $rgb = [
        4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
        -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
        -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
    ];
    $out = '#';
    foreach ($rgb as $v) {
        if ($v < -0.0005 || $v > 1.0005) return null;
        $v = max(0.0, min(1.0, $v));
        $v = $v <= 0.0031308 ? 12.92 * $v : 1.055 * $v ** (1 / 2.4) - 0.055;
        $out .= sprintf('%02X', (int)round($v * 255));
    }
    return $out;
}

/**
 * Versión del color apta para texto blanco encima (y para texto sobre blanco):
 * baja la luminosidad OKLCH paso a paso hasta alcanzar $min; si el tono deja de
 * caber en sRGB, reduce un poco la saturación. Si ya cumple, lo devuelve igual.
 */
function colorTinta(string $hex, float $min = 4.5): string
{
    $hex = colorHexValido($hex);
    if (colorContraste($hex, '#FFFFFF') >= $min) return $hex;

    [$L, $C, $h] = colorAOklch($hex);
    for ($i = 0; $i < 200 && $L > 0; $i++) {
        $L -= 0.005;
        $c = $C;
        while (($cand = colorDesdeOklch($L, $c, $h)) === null && $c > 0) $c -= 0.005;
        if ($cand !== null && colorContraste($cand, '#FFFFFF') >= $min) return $cand;
    }
    return '#1E293B';
}

/** ['base' => color configurado (validado), 'tinta' => versión accesible]. */
function marcaColores(?string $configurado): array
{
    $base = colorHexValido($configurado);
    return ['base' => $base, 'tinta' => colorTinta($base)];
}
