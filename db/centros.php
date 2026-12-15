<?php
/**
 * Centros de trabajo y geocerca del check-in (admin/centros.php, ficha del empleado, portal).
 * Requiere db/migrate_centros_trabajo_v1.sql; sin ella todo se comporta como antes (sin restricción).
 */
declare(strict_types=1);

/** Margen máximo que se concede por imprecisión del GPS (metros). */
const GEOCERCA_MARGEN_MAX = 100;

function centrosDisponible(mysqli $db): bool
{
    static $ok = null;
    if ($ok === null) {
        $r  = $db->query("SHOW COLUMNS FROM empleados LIKE 'centro_trabajo_id'");
        $ok = $r && $r->num_rows > 0;
    }
    return $ok;
}

/** Distancia en metros entre dos coordenadas (fórmula de haversine). */
function distanciaMetros(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r  = 6371000.0;
    $dl = deg2rad($lat2 - $lat1);
    $dg = deg2rad($lng2 - $lng1);
    $a  = sin($dl / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dg / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

/** Centro activo y con ubicación del empleado, o null (= sin restricción). */
function centroDelEmpleado(mysqli $db, array $emp): ?array
{
    if (!centrosDisponible($db) || empty($emp['centro_trabajo_id'])) return null;
    $id = (int)$emp['centro_trabajo_id'];
    $c  = $db->query("SELECT id, nombre, direccion, lat, lng, radio_m FROM centros_trabajo
                      WHERE id=$id AND activo=1 AND lat IS NOT NULL AND lng IS NOT NULL LIMIT 1");
    return $c ? ($c->fetch_assoc() ?: null) : null;
}

/**
 * ¿La ubicación cae dentro del radio del centro?
 * Se concede como margen la precisión que reporta el teléfono, hasta GEOCERCA_MARGEN_MAX.
 * @return array{ok:bool, distancia:int, permitido:int}
 */
function evaluarGeocerca(array $centro, float $lat, float $lng, ?float $precision): array
{
    $dist   = distanciaMetros($lat, $lng, (float)$centro['lat'], (float)$centro['lng']);
    $margen = min(GEOCERCA_MARGEN_MAX, max(0.0, (float)($precision ?? 0)));
    $radio  = (int)$centro['radio_m'];
    return ['ok' => $dist - $margen <= $radio, 'distancia' => (int)round($dist), 'permitido' => $radio];
}

/** Interpreta "19.4326, -99.1332" o un enlace de Google Maps (…@19.43,-99.13… o ?q=19.43,-99.13). */
function parsearCoordenadas(string $s): ?array
{
    $s = trim($s);
    if ($s === '') return null;
    $pat = '/(-?\d{1,2}\.\d{3,})\s*,\s*(-?\d{1,3}\.\d{3,})/';
    if (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $s, $m) || preg_match('/!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)/', $s, $m)
        || preg_match($pat, $s, $m)) {
        $lat = (float)$m[1]; $lng = (float)$m[2];
        if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) return [$lat, $lng];
    }
    return null;
}
