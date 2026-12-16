<?php
/**
 * Bot de atención — una sola base de conocimiento y un solo motor para el chat del sitio
 * (bot.php) y para WhatsApp (whatsapp/webhook.php).
 *
 * Para agregar o corregir respuestas: editar botIntenciones(). Cada intención tiene
 *   'claves'  palabras o frases que la activan (sin acentos ni mayúsculas, se toleran faltas de ortografía)
 *   'texto'   respuesta (puede usar {empresa} {email} {telefono} {horario} {whatsapp})
 *   'sug'     sugerencias (botones en el sitio)
 *   'enlaces' [['texto','url']] (botones en el sitio; en WhatsApp se agregan como texto)
 *   'accion'  opcional para el sitio: cotizar | reclutamiento | vacantes
 * Requiere db/config.php, db/app_config.php y db/whatsapp.php.
 */
declare(strict_types=1);

function botNormalizar(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n','¿'=>' ','¡'=>' ']);
    $s = preg_replace('/[^a-z0-9@.+ ]+/u', ' ', $s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

function botIntenciones(): array
{
    $sug = ['¿Qué servicios ofrecen?', '¿Cómo cotizo?', '¿Zona de cobertura?'];
    $cot = ['¿Cómo cotizo?', 'Contactar asesor'];
    return [
        'saludo' => ['claves' => ['hola', 'buenos dias', 'buenas tardes', 'buenas noches', 'buenas', 'saludos', 'que tal', 'hey'],
            'texto' => "¡Hola! Bienvenido(a) a {empresa}. Puedo ayudarte con información de nuestros servicios de limpieza, cotizaciones, cobertura, horarios o vacantes. ¿En qué te ayudo?",
            'sug' => ['¿Qué servicios ofrecen?', '¿Cómo cotizo?', '¿Zona de cobertura?', 'Busco trabajo']],
        'gracias' => ['claves' => ['gracias', 'muchas gracias', 'excelente', 'perfecto', 'muy bien', 'listo', 'entendido', 'ok gracias', 'adios', 'hasta luego', 'bye'],
            'texto' => "¡Con mucho gusto! Si necesitas algo más o quieres una cotización sin costo, aquí estoy. ¡Que tengas un excelente día!",
            'sug' => $sug],
        'servicios' => ['claves' => ['servicios', 'que ofrecen', 'que hacen', 'a que se dedican', 'catalogo', 'que limpian', 'tipos de limpieza', 'opciones', 'servicio'],
            'texto' => "En {empresa} ofrecemos:\n\n• Limpieza de oficinas\n• Limpieza industrial\n• Limpieza comercial\n• Limpieza residencial (condominios)\n• Limpieza de gimnasios\n• Lavado de alfombras\n• Lavado correctivo de pisos\n• Limpieza en alturas (fachadas y vidrios)\n• Pulido y encerado de pisos\n• Personal para eventos sociales\n\n¿Sobre cuál te gustaría saber más?",
            'sug' => ['Limpieza de oficinas', 'Limpieza industrial', 'Limpieza en alturas', '¿Cómo cotizo?']],
        'oficinas' => ['claves' => ['oficina', 'oficinas', 'corporativo', 'escritorio', 'despacho', 'consultorio'],
            'texto' => "Limpieza de oficinas: asignamos personal capacitado para mantener tus espacios de trabajo impecables, con rutinas de limpieza profesional adaptadas a tus horarios.\n\nIncluye áreas de trabajo, baños y cocinas, pisos, recolección de basura y sanitización de superficies de contacto.",
            'sug' => $cot],
        'industrial' => ['claves' => ['industrial', 'nave', 'naves', 'planta', 'bodega', 'bodegas', 'fabrica', 'almacen', 'maquila'],
            'texto' => "Limpieza industrial: personal calificado para limpieza profunda de plantas, naves industriales y bodegas, con equipos de alta presión, aspirado industrial y productos químicos certificados.",
            'sug' => $cot],
        'comercial' => ['claves' => ['comercial', 'tienda', 'tiendas', 'plaza', 'centro comercial', 'local', 'negocio', 'restaurante', 'sucursal'],
            'texto' => "Limpieza comercial: personal dedicado para dar servicio continuo a tiendas, plazas y centros comerciales. Pisos, vitrinas, baños y áreas comunes siempre presentables para tus clientes.",
            'sug' => $cot],
        'residencial' => ['claves' => ['residencial', 'condominio', 'condominios', 'fraccionamiento', 'edificio', 'areas comunes', 'casa', 'departamento', 'hogar', 'jardin', 'alberca'],
            'texto' => "Limpieza residencial: cuidamos las áreas comunes de tu condominio con el mismo profesionalismo que a una empresa. Jardines, canchas, pasillos y salones, con personal de confianza y verificado.",
            'sug' => $cot],
        'gimnasios' => ['claves' => ['gimnasio', 'gimnasios', 'gym', 'vestidor', 'vestidores', 'regaderas', 'club deportivo'],
            'texto' => "Limpieza de gimnasios: personal certificado para limpiar y cuidar equipos, vestidores, albercas y áreas de entrenamiento, con protocolos de higiene rigurosos para la salud de tus usuarios.",
            'sug' => $cot],
        'alfombras' => ['claves' => ['alfombra', 'alfombras', 'tapete', 'tapetes', 'moqueta', 'tapiceria', 'manchas', 'acaros'],
            'texto' => "Lavado de alfombras: eliminamos manchas, bacterias y ácaros con equipos de inyección/succión y productos especializados que prolongan la vida de tus alfombras.",
            'sug' => $cot],
        'correctivo' => ['claves' => ['lavado correctivo', 'correctivo', 'concreto', 'incrustaciones', 'estacionamiento', 'grandes superficies'],
            'texto' => "Lavado correctivo: lavado profundo de grandes superficies de concreto, mármol y loseta. Removemos incrustaciones y devolvemos el aspecto original con maquinaria industrial especializada.",
            'sug' => $cot],
        'alturas' => ['claves' => ['alturas', 'altura', 'fachada', 'fachadas', 'vidrios', 'ventanas', 'cristales', 'rapel', 'rappel', 'exterior', 'ventanales'],
            'texto' => "Limpieza en alturas: limpieza de fachadas, vidrios y estructuras exteriores con rapelistas certificados y equipo de elevación, asegurando resultados sin riesgo.",
            'sug' => $cot],
        'pisos' => ['claves' => ['pulido', 'pulir', 'encerado', 'encerar', 'cristalizado', 'cristalizar', 'marmol', 'granito', 'loseta', 'brillo', 'pisos', 'piso'],
            'texto' => "Pulido y encerado de pisos: cristalización, pulido y encerado para restaurar el brillo y proteger la superficie. Resultados visibles desde la primera sesión.",
            'sug' => $cot],
        'eventos' => ['claves' => ['evento', 'eventos', 'fiesta', 'boda', 'concierto', 'congreso', 'personal eventual', 'feria'],
            'texto' => "Personal para eventos: asignamos personal eventual para atender tus espacios durante eventos sociales, culturales y de entretenimiento.",
            'sug' => $cot],
        'cotizar' => ['claves' => ['cotizar', 'cotizacion', 'presupuesto', 'precio', 'precios', 'costo', 'cuesta', 'cuanto cobran', 'tarifa', 'cuanto', 'gratis', 'propuesta'],
            'texto' => "Nuestras cotizaciones son sin costo y sin compromiso. El precio depende del tipo de servicio, los metros cuadrados, la frecuencia y la ubicación del inmueble.\n\nLlena el formulario de cotización y un asesor te contactará en menos de 24 horas con una propuesta personalizada.",
            'sug' => ['Ir al formulario de cotización', 'Contactar asesor'], 'accion' => 'cotizar'],
        'cobertura' => ['claves' => ['cobertura', 'zona', 'zonas', 'donde trabajan', 'ciudades', 'estados', 'cdmx', 'ciudad de mexico', 'edomex', 'estado de mexico', 'puebla', 'morelos', 'cuernavaca', 'toluca', 'veracruz', 'pachuca', 'hidalgo', 'queretaro', 'san luis potosi', 'potosi', 'llegan', 'foraneo'],
            'texto' => "Damos servicio en:\n\n• Ciudad de México\n• Estado de México (incluida Toluca)\n• San Luis Potosí\n• Querétaro\n• Puebla\n• Morelos\n• Veracruz\n• Pachuca\n\nSi tu inmueble está en otra ciudad, consúltanos.",
            'sug' => $cot],
        'horario' => ['claves' => ['horario', 'horarios', 'a que hora', 'que dias', 'abren', 'cierran', 'atienden', 'nocturno', 'fin de semana', 'sabado', 'domingo'],
            'texto' => "Horario de atención: {horario}.\n\nLos servicios de limpieza se programan en el horario que mejor convenga a tu empresa, incluso nocturno.",
            'sug' => $cot],
        'contacto' => ['claves' => ['contacto', 'contactar', 'asesor', 'llamar', 'telefono', 'numero', 'correo', 'email', 'whatsapp', 'hablar con alguien', 'atencion', 'ejecutivo'],
            'texto' => "Puedes contactarnos por:\n\n📞 Teléfono: {telefono}\n📧 Correo: {email}{whatsapp_linea}\n\nHorario: {horario}. Respondemos en menos de 2 horas en horario de atención.",
            'sug' => ['¿Cómo cotizo?', '¿Dónde están?'], 'enlaces' => '{enlaces_contacto}'],
        'ubicacion' => ['claves' => ['donde estan', 'direccion', 'ubicacion', 'oficinas', 'domicilio', 'sucursales', 'ixtapaluca', 'polanco', 'visitarlos'],
            'texto' => "Nuestras oficinas:\n\n• Oficina central: Ixtapaluca, Estado de México\n• Oficina de reclutamiento: Polanco, CDMX",
            'sug' => ['Contactar asesor', '¿Zona de cobertura?']],
        'empresa' => ['claves' => ['quienes son', 'quienes somos', 'experiencia', 'anos', 'trayectoria', 'empresa', 'confianza', 'clientes', 'referencias', 'por que elegirlos'],
            'texto' => "{empresa} es una empresa mexicana con más de 10 años de experiencia en limpieza integral de inmuebles.\n\n• Más de 130 clientes activos\n• Más de 250 empleados\n• 98 % de satisfacción\n• Acreditación REPSE\n\nTrabajamos con altos estándares de calidad, tecnología de punta y personal altamente capacitado.",
            'sug' => ['¿Qué servicios ofrecen?', '¿Cómo cotizo?']],
        'repse' => ['claves' => ['repse', 'registro', 'legal', 'outsourcing', 'subcontratacion', 'cumplimiento', 'imss', 'stps', 'certificacion', 'certificados'],
            'texto' => "Contamos con acreditación REPSE (Registro de Prestadoras de Servicios Especializados de la STPS) y cumplimos con la ley en la prestación de servicios especializados de limpieza.",
            'sug' => $cot],
        'personal' => ['claves' => ['personal', 'empleados', 'confiable', 'antecedentes', 'seguridad', 'uniformado', 'capacitado', 'supervision', 'supervisor'],
            'texto' => "Nuestro personal está capacitado y certificado, con verificación de antecedentes. Supervisamos la calidad del servicio de forma constante.",
            'sug' => $cot],
        'productos' => ['claves' => ['productos', 'quimicos', 'ecologicos', 'biodegradables', 'maquinaria', 'equipo', 'equipos', 'mascotas', 'toxicos'],
            'texto' => "Usamos productos ecológicos y biodegradables de alta eficacia, y equipo y maquinaria de última generación aptos para limpieza industrial.",
            'sug' => $cot],
        'garantia' => ['claves' => ['garantia', 'calidad', 'seguro', 'responsabilidad', 'satisfaccion', 'queja', 'no quede satisfecho'],
            'texto' => "Respaldamos cada servicio:\n\n✅ Garantía de satisfacción\n✅ Personal verificado con antecedentes\n✅ Seguro de responsabilidad civil\n✅ Supervisión de calidad\n✅ Revisión sin costo si algo no quedó bien",
            'sug' => $cot],
        'frecuencia' => ['claves' => ['contrato', 'contratos', 'mensual', 'quincenal', 'semanal', 'diario', 'frecuencia', 'periodico', 'recurrente', 'una sola vez', 'eventual'],
            'texto' => "Ofrecemos servicio diario, semanal, quincenal, mensual o eventual (una sola vez). Los contratos incluyen supervisión y reportes.",
            'sug' => $cot],
        'emergencia' => ['claves' => ['emergencia', 'urgente', 'urgencia', 'inmediato', 'hoy mismo', 'lo antes posible'],
            'texto' => "Atendemos emergencias: evaluamos cada caso y enviamos personal en el menor tiempo posible. Llámanos al {telefono}{whatsapp_corto}.",
            'sug' => ['Contactar asesor']],
        'empleo' => ['claves' => ['trabajo', 'empleo', 'vacante', 'vacantes', 'postular', 'postularme', 'contratan', 'busco trabajo', 'solicito empleo', 'sueldo', 'salario', 'prestaciones', 'reclutamiento', 'entrevista', 'bolsa de trabajo'],
            'texto' => "¡Qué gusto que quieras unirte a {empresa}! Ofrecemos salario competitivo, prestaciones de ley, capacitación constante y un excelente ambiente de trabajo.",
            'sug' => ['💼 Quiero postularme'], 'accion' => 'reclutamiento', 'enlaces' => '{enlaces_empleo}'],
        'colaborador' => ['claves' => ['soy empleado', 'ya trabajo', 'checar', 'check in', 'checkin', 'asistencia', 'portal', 'nomina', 'recibo', 'vacaciones', 'permiso', 'incapacidad', 'mi cuenta'],
            'texto' => "Si ya trabajas con nosotros:\n\n• Para marcar entrada y salida, usa el portal de empleados.\n• Para solicitar vacaciones o permisos, usa el formulario de solicitudes.\n\nPara dudas de nómina, comunícate con Recursos Humanos.",
            'sug' => ['Contactar asesor'], 'enlaces' => '{enlaces_colaborador}'],
        'privacidad' => ['claves' => ['privacidad', 'datos personales', 'aviso de privacidad', 'terminos', 'condiciones'],
            'texto' => "Puedes consultar nuestro Aviso de privacidad y los Términos y condiciones al pie de la página del sitio.",
            'sug' => $sug],
    ];
}

/** Puntaje de coincidencia de una intención con el mensaje normalizado. */
function botPuntaje(string $msg, array $palabras, array $claves): int
{
    $p = 0;
    foreach ($claves as $c) {
        if (str_contains($c, ' ')) {                      // frase
            if (str_contains(" $msg ", " $c ")) $p += 4;
            continue;
        }
        foreach ($palabras as $w) {
            if ($w === $c) { $p += 3; break; }
            $lc = strlen($c);
            if ($lc >= 5 && strlen($w) >= 5) {
                // tolera faltas: 1 letra (palabras ≥5) o 2 (≥8); y plurales/derivados por raíz común
                $tol = $lc >= 8 ? 2 : 1;
                if (abs(strlen($w) - $lc) <= $tol && levenshtein($w, $c) <= $tol) { $p += 2; break; }
                if (substr($w, 0, 5) === substr($c, 0, 5) && min(strlen($w), $lc) >= 6) { $p += 2; break; }
            }
        }
    }
    return $p;
}

/**
 * Responde un mensaje. $canal = 'web' | 'whatsapp'.
 * @return array{texto:string, sugerencias:array, enlaces:array, accion:?string, intencion:?string}
 */
function botResponder(string $mensaje, string $canal = 'web'): array
{
    static $stop = ['de','la','el','los','las','un','una','en','y','o','a','su','sus','me','se','te','le','mi','que','con','por','para','es','son','al','del','lo','como','hay','tienen','ustedes','quiero','saber','informacion','favor','puede','pueden'];
    $msg = botNormalizar(mb_substr($mensaje, 0, 500));
    $palabras = array_values(array_filter(explode(' ', $msg), fn($w) => strlen($w) >= 3 && !in_array($w, $stop, true)));

    $mejor = null; $mejorP = 0;
    foreach (botIntenciones() as $id => $int) {
        $p = botPuntaje($msg, $palabras, $int['claves']);
        // Un saludo solo gana si no hay otra cosa en el mensaje ("hola, cuánto cuesta…")
        if ($id === 'saludo' && $p > 0) $p = 1;
        if ($p > $mejorP) { $mejorP = $p; $mejor = $id; }
    }
    if ($mejor === 'saludo' || ($mejorP === 0 && preg_match('/^(hola|buenas|hey|saludos)\b/', $msg))) $mejor = 'saludo';
    elseif ($mejorP < 2) $mejor = null;

    $int = $mejor ? botIntenciones()[$mejor] : [
        'texto' => "No encontré una respuesta específica a tu pregunta. Un asesor puede ayudarte:\n\n📞 {telefono}\n📧 {email}{whatsapp_linea}",
        'sug' => ['¿Qué servicios ofrecen?', '¿Cómo cotizo?', 'Contactar asesor'], 'enlaces' => '{enlaces_contacto}',
    ];

    $wa  = waLink('clientes');
    $waR = waLink('reclutamiento');
    $vars = [
        '{empresa}'  => appConfig('empresa_nombre', 'Sharclean'),
        '{email}'    => appConfig('empresa_email_info', 'informacion@sharclean.com.mx'),
        '{telefono}' => appConfig('empresa_telefono', '+52 55-8945-4415'),
        '{horario}'  => appConfig('empresa_horario', 'Lunes – Viernes: 9:00 am – 6:00 pm'),
        '{whatsapp_linea}' => ($wa && $canal === 'web') ? "\n💬 WhatsApp: con el botón de abajo" : '',
        '{whatsapp_corto}' => ($wa && $canal === 'web') ? ' o escríbenos por WhatsApp' : '',
    ];
    $base = rtrim(appBaseUrlSeguro(), '/');
    $enlacesPorClave = [
        '{enlaces_contacto}'    => array_values(array_filter([$wa && $canal === 'web' ? ['Escribir por WhatsApp', $wa] : null])),
        '{enlaces_empleo}'      => array_values(array_filter([['Ver vacantes', $base . '/vacantes.php'], $waR ? ['WhatsApp de reclutamiento', $waR] : null])),
        '{enlaces_colaborador}' => [['Portal de empleados', $base . '/portal/login.php'], ['Solicitar vacaciones o permiso', $base . '/solicitar.php']],
    ];
    $enlaces = isset($int['enlaces']) ? ($enlacesPorClave[$int['enlaces']] ?? []) : [];

    $texto = strtr($int['texto'], $vars);
    if ($canal === 'whatsapp') {
        // En WhatsApp no hay botones: los enlaces van en el texto y las sugerencias como pistas
        foreach ($enlaces as [$t, $u]) $texto .= "\n\n$t: $u";
        if ($mejor === 'cotizar') $texto .= "\n\nFormulario de cotización: $base/#cotizacion";
        $sugs = array_filter($int['sug'] ?? [], fn($s) => !preg_match('/^(💼|Ir al|Ver vacantes)/u', $s));
        if ($sugs) $texto .= "\n\nTambién puedes preguntarme: " . implode(' · ', array_slice($sugs, 0, 3));
    }
    return [
        'texto'       => $texto,
        'sugerencias' => $int['sug'] ?? [],
        'enlaces'     => array_map(fn($e) => ['texto' => $e[0], 'url' => $e[1]], $enlaces),
        'accion'      => $int['accion'] ?? null,
        'intencion'   => $mejor,
    ];
}

/** URL base del sitio sin depender de la sesión del panel (APP_URL del .env; si no, relativa). */
function appBaseUrlSeguro(): string
{
    if (function_exists('appBaseUrl')) return appBaseUrl();
    return rtrim((string)($_ENV['APP_URL'] ?? ''), '/');
}
