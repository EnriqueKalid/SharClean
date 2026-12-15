# Sharclean – NewSharclean

Sitio web + panel admin para Sharclean (empresa de limpieza). PHP puro + MySQL, sin framework.
Single-tenant, solo uso interno.

## Stack
- PHP 8.x (sin mysqlnd — usar `fetchAll()` helper, NO `->fetch_all()` nativo)
- MySQL vía mysqli
- Sin Composer, sin framework
- Hosting cPanel en sharclean.com.mx

## Estructura clave

| Archivo | Rol |
|---|---|
| `admin/index.php` | Panel principal: Contactos, Cotizaciones, Candidatos (`?tab=aplicaciones`), Vacantes |
| `admin/empleados.php` | Directorio (búsqueda, avance de expediente) + ficha con pestañas: Datos personales, Laboral, Bancario, Portal y foto, Expediente |
| `admin/asistencia.php` | Módulo de asistencia (vista día, resumen mensual, incidencias) |
| `admin/login.php` | Login con credenciales desde `.env` |
| `admin/auth.php` | Guard de sesión + `getAdminDB()` |
| `admin/cv.php` | Descarga segura de CVs |
| `db/config.php` | Carga `.env`, define `getDB()` |
| `db/migrate_rrhh_v2.sql` | Migración v2: empleados, departamentos, puestos |
| `db/migrate_asistencia_v1.sql` | Migración v3: tablas asistencia e incidencias + columnas jornada en empleados |
| `admin/vacaciones.php` | Aprobación de vacaciones/permisos + auto-asistencia |
| `admin/finiquitos.php` | Finiquitos y liquidaciones LFT con documento imprimible |
| `admin/reportes.php` | Reportes RRHH: Empleados, Asistencia, Nómina, Incidencias + export CSV |
| `admin/configuracion.php` | Configuración del sistema: Empresa, Correo, Sistema |
| `solicitar.php` | Formulario público para solicitar vacaciones/permisos |
| `apply.php` | Handler público de postulaciones web |
| `db/app_config.php` | Helper `appConfig($key)` / `setAppConfig($key, $val)` — carga tabla config con caché estático |
| `db/asistencia_calc.php` | Helpers compartidos `calcHorasTrabajadas()`/`calcHorasExtra()`/`calcRetardo()` (admin + portal) |
| `portal/login.php` | Login de empleado para el portal de check-in (usuario+password o número de empleado+PIN) |
| `portal/checkin.php` | Pantalla de check-in/check-out: geolocalización + selfie + verificación facial en navegador |
| `portal/checkin_submit.php` | Handler POST que guarda el check-in/out en `asistencia` |
| `portal/mi_foto.php` | Sirve la foto de referencia del empleado logueado (para comparar en el navegador) |
| `admin/asistencia_foto.php` / `admin/empleado_foto.php` | Sirven selfies de check-in y foto de referencia al admin (protegidas) |
| `admin/cp_lookup.php` | Autocompleta Colonia/Ciudad/Estado desde el C.P. consultando la tabla local `codigos_postales` |
| `db/cp_import.php` | `importarCatalogoCP()` — carga el catálogo SEPOMEX (.zip/.txt) a `codigos_postales`; se usa desde Configuración → Códigos postales. Los datos NO van en el repo (licencia SEPOMEX prohíbe redistribuir) |
| `admin/_nav.php` + `admin/assets/admin.css` | Admin 2.0: menú lateral (foto del usuario arriba a la izquierda, contraíble, deslizable en móvil) + barra superior. Cada página enlaza `assets/admin.css` al final de su `<head>` |
| `admin/mi_perfil.php` | El usuario sube/quita su foto de perfil (cualquier usuario autenticado) |
| `admin/usuario_foto.php` | Sirve la foto de un usuario admin (la propia, u otras con permiso `usuarios`) |
| `db/security.php` | `startSecureSession()`, `sendSecurityHeaders()` (CSP, anti-clickjacking), `appBaseUrl()` (usa `APP_URL` del `.env`) |
| `db/foto_upload.php` | `procesarImagen()` (+ `procesarFotoPerfil`, `procesarFotoReferencia` 800 px, `procesarLogo`) — valida firma real y re-codifica con GD (quita EXIF/payloads, corrige rotación) |
| `admin/documentos_catalogo.php` | Catálogo configurable de documentos del expediente (categoría, obligatorio, orden, activo) |
| `admin/empleado_documento.php` | Sirve un documento del expediente (protegido, `?dl=1` descarga) |
| `db/expediente.php` | Helpers del expediente: guardar (PDF por firma `%PDF-`, imágenes re-codificadas ≤2000 px), listar, avance, eliminar |
| `admin/assets/img-compress.js` | Comprime imágenes en el navegador antes de subir (`data-compress="px"`, `data-autosubmit`) |
| `admin/assets/foto-referencia.js` | Cámara + validación facial (face-api del portal) de la foto de referencia del empleado |
| `portal/registro.php` | Liga general de autorregistro: número de empleado + tel/correo de la ficha → código por correo (si tiene) → datos, selfie y contraseña; queda pendiente de aprobación |
| `db/registro.php` | Helpers del autorregistro (liga/clave rotable, pendientes, normalizar teléfono, liga personal `?i=<clave>-<num>`, correos por destino) |
| `db/whatsapp.php` | WhatsApp Business Cloud API de Meta: `waEnviarPlantilla()` / `waEnviarInvitacion()` (plantilla aprobada con 3 variables + botón URL dinámica) |
| `db/zona_horaria.php` | Zonas de México: `zonaDefault()` (APP_TIMEZONE o CDMX, aplicada en `db/config.php` a PHP y a la sesión MySQL), `zonaEmpleado()`, `ahoraEn()`. El check-in usa la hora del servidor en la zona del EMPLEADO |
| `db/form_guard.php` | Anti-spam de formularios públicos: campo trampa, tiempo mínimo, dominio del correo con MX |
| `portal/_boot.php` / `portal/_head.php` | Arranque del portal (sesión segura, cabeceras con cámara+GPS) y `<head>` común (app instalable) |
| `portal/manifest.php` / `portal/icono.php` / `portal/sw.js` | Portal instalable como app (íconos desde el logo de Configuración; el SW no cachea nada) |
| `db/cp_lookup.php` | `buscarCodigoPostal()` compartido por `admin/cp_lookup.php` y `portal/cp_lookup.php` (este solo con registro en curso) |

## Reglas de seguridad del panel (Admin 2.0)

- `admin/auth.php` aplica a TODO el panel: sesión segura, cabeceras de seguridad, cierre por
  inactividad (2 h), revalidación del usuario en cada petición (desactivado → fuera) y **CSRF
  obligatorio en todo POST** (campo `csrf_token` o cabecera `X-CSRF-Token`). Todo formulario POST
  nuevo debe incluir `<input type="hidden" name="csrf_token" value="<?= h(generateCsrfToken()) ?>">`
  y todo `fetch` POST debe mandar el token.
- Archivos subidos: siempre en `uploads/` (bloqueado por `.htaccess`), nombre aleatorio, tipo
  validado por contenido real (`getimagesize`), servidos solo por scripts con `auth.php`. Nunca SVG.
- Texto dentro de JS inline (`onclick="confirm('…')"`): usar `h(json_encode($txt, JSON_HEX_QUOT|JSON_HEX_APOS|JSON_HEX_TAG|JSON_HEX_AMP))`,
  no `h()` solo (el navegador decodifica las entidades antes de ejecutar el JS).
- Enlaces en correos: `appBaseUrl()`, nunca `$_SERVER['HTTP_HOST']`. Definir `APP_URL` en el `.env` del servidor.
- Solo un `super_admin` puede crear/modificar cuentas `super_admin` (validado en servidor en `usuarios.php`).
- Login: máx. 5 fallos por IP+usuario / 20 por IP en 15 min (`admin_login_intentos`).

## Nota crítica — mysqli sin mysqlnd

El servidor NO tiene el driver `mysqlnd`, por lo que `mysqli_result::fetch_all()` no existe.
**Siempre** usar el helper local `fetchAll()` definido en cada archivo admin:

```php
function fetchAll($result): array {
    $rows = [];
    if ($result) while ($row = $result->fetch_assoc()) $rows[] = $row;
    return $rows;
}
// Uso: $rows = fetchAll($db->query('SELECT ...'));
```

Tampoco usar `$stmt->get_result()` en prepared statements — reemplazar con query directa + `real_escape_string()` cuando los valores ya están validados contra un allowlist.

## Base de datos

Nombre en servidor: `sharclea_dbapp` (ojo: diferente al `.env` local que dice `sharclean_db`).

### Tablas existentes
- `contactos` — formulario de contacto del sitio
- `cotizaciones` — solicitudes de cotización
- `vacantes` — ofertas de empleo activas/pausadas
- `aplicaciones_empleo` — candidatos (web + registro manual)
- `aplicacion_notas` — historial de notas por candidato
- `departamentos` — catálogo (Operaciones, Limpieza, Mantenimiento, Administración, Ventas)
- `puestos` — catálogo vinculado a departamentos
- `empleados` — expediente completo (datos personales, fiscales, laborales, bancarios);
  incluye credenciales del portal de check-in (`portal_username`, `portal_password_hash`,
  `portal_pin_hash`, `portal_activo`) y `foto_referencia` para verificación facial
- `asistencia` — registro diario con UNIQUE(empleado_id, fecha); incluye columnas de
  check-in/out propio (`checkin_lat/lng`, `checkout_lat/lng`, `checkin_foto`,
  `checkout_foto`, `checkin_face_score`, `checkout_face_score`, `revision_manual`)
- `incidencias` — faltas, permisos, vacaciones con flujo de aprobación
- `nomina_periodos` — períodos de nómina (semanal/quincenal)
- `nomina_lineas` — líneas de nómina por empleado
- `finiquitos` — finiquitos y liquidaciones LFT

## Migraciones ejecutadas en servidor

1. `db/migrate_rrhh_v2.sql` ✅
2. `db/migrate_asistencia_v1.sql` ✅
3. `db/migrate_vacaciones_v1.sql` ✅
4. `db/migrate_nomina_v1.sql` ✅
5. `db/migrate_finiquitos_v1.sql` ✅
6. `db/migrate_config_v1.sql` ✅
7. `db/migrate_chatbot_v1.sql` ✅
8. `db/migrate_usuarios_v1.sql` ✅
9. `db/migrate_reset_tokens_v1.sql` ✅
10. `db/migrate_checkin_v1.sql` ✅
11. `db/migrate_codigos_postales_v1.sql` ⏳ pendiente — luego importar el catálogo desde Configuración → Códigos postales
12. `db/migrate_admin_v2.sql` ✅
13. `db/migrate_expediente_v1.sql` ⏳ pendiente (`documento_tipos` con catálogo base + `empleado_documentos`)
14. `db/migrate_registro_v1.sql` ⏳ pendiente (`empleados.registro_*`, `intentos_acceso`, config de la liga)
15. `db/migrate_invitaciones_v1.sql` ⏳ pendiente (opcional: fecha/canal de invitaciones de autorregistro; requiere la 14)
16. `db/migrate_whatsapp_v1.sql` ⏳ pendiente (Configuración → WhatsApp: credenciales de WhatsApp Business Cloud API)
17. `db/migrate_zona_horaria_v1.sql` ⏳ pendiente (`empleados.zona_horaria`, `asistencia.check{in,out}_tz_dispositivo`)

## Estado de módulos RRHH

| Módulo | Archivo | Estado |
|---|---|---|
| Reclutamiento (vacantes + candidatos) | `admin/index.php` tabs Vacantes y Aplicaciones | ✅ Completo |
| Expediente empleados | `admin/empleados.php` | ✅ Completo — expediente digital pendiente de `migrate_expediente_v1.sql` |
| Asistencia | `admin/asistencia.php` | ✅ Completo |
| Nómina | `admin/nomina.php` | ✅ Completo |
| Vacaciones y Permisos | `admin/vacaciones.php` + `solicitar.php` | ✅ Completo |
| Finiquitos y Liquidaciones (LFT) | `admin/finiquitos.php` | ✅ Completo |
| Reportes | `admin/reportes.php` | ✅ Completo |
| Configuración | `admin/configuracion.php` | ✅ Completo |
| Usuarios y Perfiles | `admin/usuarios.php` | ✅ Completo (requiere ejecutar migrate_usuarios_v1.sql) |
| Autorregistro + invitaciones (correo/WhatsApp, contraseña y/o PIN) | `portal/registro.php` + `admin/empleados.php` (📨 Invitar) + `db/registro.php` | ✅ Completo |
| Check-in de empleados (portal self-service) | `portal/*` + `admin/empleados.php` (foto/credenciales) + `admin/asistencia.php` (auditoría) | ✅ Completo — autorregistro por liga (`portal/registro.php`) pendiente de `migrate_registro_v1.sql` |

## Siguiente módulo a desarrollar: Portal de vacaciones/incapacidades/permisos

Con el login de empleado ya existente (`portal/auth.php`), migrar `solicitar.php` para que
use ese login en vez de solo el número de empleado, y agregar ahí mismo las solicitudes de
vacaciones/incapacidades/permisos directamente desde el portal (hoy siguen siendo un
formulario público aparte). Fuera de ese alcance también queda el geofencing (restringir el
check-in a un radio permitido alrededor de la oficina/sitio de trabajo).

## Notas del módulo Nómina

- Tablas: `nomina_periodos`, `nomina_lineas`
- Tipos: semanal y quincenal
- Cálculos: IMSS obrero (2025), ISR Art.96 LISR + subsidio al empleo (proyección mensual)
- Horas extra al 200% (dobles)
- Exporta CSV con BOM UTF-8 para Excel
- Constantes fiscales (UMA, tasas IMSS, tablas ISR) están en `admin/nomina.php` — actualizar cada año

## Notas del módulo Finiquitos

- Tabla: `finiquitos`
- Cálcula finiquito (renuncia, fin contrato, despido justificado, acuerdo mutuo, defunción) y liquidación (despido injustificado)
- Componentes: días pendientes, aguinaldo prop., vacaciones prop., prima vacacional, prima antigüedad (Art. 162)
- Liquidación agrega: 3 meses SDI + 20 días/año × SDI
- SDI = salario_diario × factor_integracion; salario_diario = salario_base / 30
- Constante SM_DIARIO_2025 = 278.80 — actualizar cada año para prima antigüedad
- Vista detalle genera documento imprimible con sección de firmas
- Estados: borrador → firmado → pagado
- Checkbox opcional para marcar empleado como baja_definitiva al guardar

## Notas del módulo Check-in de empleados

- Login de empleado independiente del login admin: usuario+password (`portal_username`/
  `portal_password_hash` en `empleados`) como método estándar, PIN+número de empleado
  (`portal_pin_hash`) como alternativa para quien tenga impedimento. Lo administra el admin
  desde `admin/empleados.php`, sección ⑥ "Portal del empleado — check-in".
- Verificación facial 100% en el navegador con `face-api.js` (auto-hospedado en
  `portal/assets/face-api/`, sin llamadas a servicios de terceros): compara la selfie
  contra la `foto_referencia` del empleado. Validación ESTRICTA: si el rostro no coincide
  (distancia > 0.55, score < 45) no se puede registrar; el servidor también rechaza score < 45
  (`FACE_MIN_SCORE`). Solo si el dispositivo no puede verificar o no hay foto de referencia
  válida se acepta con `revision_manual=1`. El servidor nunca hace la comparación.
- Los modelos (`portal/assets/face-api/weights/*-shard*`) son binarios sin extensión: subirlos
  por FTP en modo BINARIO (en modo texto pierden bytes y el reconocimiento no carga).
- `getUserMedia` (cámara) y `navigator.geolocation` requieren contexto seguro (HTTPS o
  localhost) — probar siempre en el dominio real, no funciona en `http://`.
- Las fórmulas de horas trabajadas/extra/retardo viven en `db/asistencia_calc.php`
  (extraídas de `admin/asistencia.php` para no duplicarlas en `portal/checkin_submit.php`).
- Filas creadas por el propio empleado se guardan con `asistencia.capturado_por='Empleado'`,
  distinguibles de `'Admin'`/`'Bulk-Admin'`/`'Sistema'`.
- Selfies y foto de referencia se sirven solo vía scripts protegidos (nunca acceso directo
  a `/uploads/` — bloqueado por `uploads/.htaccess`), mismo patrón que `admin/cv.php`.

## Notas del expediente digital

- Archivos en `uploads/expedientes/{empleado_id}/doc_<aleatorio>.{pdf,jpg}`; nunca acceso directo.
  Al eliminar un empleado (solo en baja definitiva) se borran su foto de referencia y su expediente.
- Varios archivos por tipo (ej. INE frente/reverso). Tipo NULL = "documento adicional" con nombre libre.
- Avance = tipos **obligatorios y activos** con al menos un archivo.
- Foto de referencia: se captura con cámara en la ficha (pestaña "Portal y foto"), face-api exige
  exactamente un rostro ≥20% del ancho y score ≥0.7; se sube a ≤800 px (~100 KB). Requiere HTTPS
  (Permissions-Policy `camera=(self)` en el panel).
- Logo del sistema: `images/brand/` (público, solo imágenes por `.htaccess`), NO en `uploads/`.

## Notas del autorregistro de empleados

- RRHH da de alta al empleado (al menos nombre, número y teléfono y/o correo). Luego le comparte la
  liga general (Empleados → "Liga de registro": activar, copiar, WhatsApp, generar nueva = invalida la anterior).
- Identificación: número de empleado + teléfono (últimos 10 dígitos) o correo de su ficha, ambos del
  mismo registro. Si la ficha tiene correo, se envía código de 6 dígitos (15 min, 5 intentos, máx. 3 envíos;
  el correo NO lleva enlaces). Solo cuentas sin contraseña ni PIN de portal.
- Queda `registro_estado='pendiente'` (no puede entrar al portal) hasta que RRHH aprueba la selfie en la
  ficha; rechazar borra selfie y credenciales y permite reintentar.
- Límite de intentos del portal en BD (`intentos_acceso`): login 20/IP y 5/cuenta en 15 min; registro 10/IP.
- Acceso público al portal: liga "Acceso empleados" en el pie del sitio (`index.php`, `vacantes.php`).
