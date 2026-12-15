<?php
/**
 * Sharclean – Zonas horarias
 *
 * La HORA siempre la pone el reloj del servidor (no el celular: no se puede adelantar);
 * la ZONA la decide RRHH en la ficha del empleado (empleados.zona_horaria). Así un
 * check-in en Cancún queda con hora de Cancún y uno en Tijuana con hora de Tijuana.
 *
 * Zona por defecto del sistema: APP_TIMEZONE del .env, o America/Mexico_City.
 * db/config.php la aplica a PHP (date()) y a la sesión de MySQL (NOW()).
 */

declare(strict_types=1);

/** Zonas de México (identificadores IANA) con el nombre que entiende RRHH. */
const ZONAS_MX = [
    'America/Mexico_City'  => 'Centro — CDMX, Edomex, Jalisco, Nuevo León, Puebla, Querétaro… (la mayoría)',
    'America/Cancun'       => 'Sureste — Quintana Roo (Cancún, Playa del Carmen)',
    'America/Mazatlan'     => 'Pacífico — Sinaloa, Nayarit, Baja California Sur',
    'America/Hermosillo'   => 'Sonora',
    'America/Chihuahua'    => 'Chihuahua (excepto Cd. Juárez y frontera)',
    'America/Ciudad_Juarez'=> 'Ciudad Juárez',
    'America/Tijuana'      => 'Noroeste — Baja California (Tijuana, Mexicali, Ensenada)',
    'America/Matamoros'    => 'Frontera noreste — Matamoros, Reynosa, Nuevo Laredo',
];

/** Zona por defecto del sistema (validada). */
function zonaDefault(): string
{
    $z = (string)($_ENV['APP_TIMEZONE'] ?? getenv('APP_TIMEZONE') ?: '');
    return zonaValida($z) ? $z : 'America/Mexico_City';
}

/** true si PHP conoce la zona (servidores con tzdata viejo pueden no tener Ciudad_Juarez). */
function zonaValida(?string $z): bool
{
    static $todas = null;
    $todas ??= array_flip(timezone_identifiers_list());
    return $z !== null && $z !== '' && isset($todas[$z]);
}

/** Zonas de México que este servidor conoce, para los <select>. */
function zonasDisponibles(): array
{
    return array_filter(ZONAS_MX, fn($k) => zonaValida($k), ARRAY_FILTER_USE_KEY);
}

/** Zona de un empleado (fila de empleados); la del sistema si no tiene o no es válida. */
function zonaEmpleado(array $emp): string
{
    $z = (string)($emp['zona_horaria'] ?? '');
    return zonaValida($z) ? $z : zonaDefault();
}

/** Momento actual en la zona indicada. */
function ahoraEn(string $zona): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone(zonaValida($zona) ? $zona : zonaDefault()));
}

/** Diferencia en minutos entre dos zonas en este momento (0 = misma hora). */
function difMinutosZonas(string $a, string $b): int
{
    if (!zonaValida($a) || !zonaValida($b)) return 0;
    $t = new DateTimeImmutable('now');
    return intdiv((new DateTimeZone($a))->getOffset($t) - (new DateTimeZone($b))->getOffset($t), 60);
}

/** ¿Ya se ejecutó db/migrate_zona_horaria_v1.sql? */
function zonaHorariaDisponible(mysqli $db): bool
{
    static $ok = null;
    if ($ok === null) {
        $r  = $db->query("SHOW COLUMNS FROM empleados LIKE 'zona_horaria'");
        $ok = $r && $r->num_rows > 0;
    }
    return $ok;
}
