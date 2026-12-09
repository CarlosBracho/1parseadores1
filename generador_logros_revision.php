<?php

declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

/**
 * Generador de logros · revisión rápida (solo lectura).
 *
 * Lo importante arriba: qué fuente genera, quién crea juegos y cuándo se
 * entregó el último logro (se haya usado o no). El inventario queda plegado.
 */

if (isset($_COOKIE[session_name()]) && session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/Connections/conexionbanca.php';
require_once __DIR__ . '/logros/ia_equipos_lib.php';

$glEsAdmin = isset($_SESSION['MM_Username']) && (($_SESSION['MM_UserGroup'] ?? '') === 'A');

function gl_h(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** @return array{txt:string,cls:string} */
function gl_age(?int $seconds): array
{
    if ($seconds === null) {
        return ['txt' => 'sin datos', 'cls' => 'muted'];
    }
    $s = max(0, $seconds);
    if ($s < 60) {
        return ['txt' => 'hace ' . $s . ' s', 'cls' => 'ok'];
    }
    if ($s < 600) {
        return ['txt' => 'hace ' . (int) round($s / 60) . ' min', 'cls' => 'ok'];
    }
    if ($s < 3600) {
        return ['txt' => 'hace ' . (int) round($s / 60) . ' min', 'cls' => 'warn'];
    }
    if ($s < 86400) {
        return ['txt' => 'hace ' . (int) round($s / 3600) . ' h', 'cls' => 'warn'];
    }
    return ['txt' => 'hace ' . (int) round($s / 86400) . ' d', 'cls' => 'bad'];
}

/** Duración sin redondear hacia arriba: "5 d 17 h", "17 h 3 min", "3 min". */
function gl_span(?int $seconds): string
{
    if ($seconds === null) {
        return 'sin datos';
    }
    $s = max(0, $seconds);
    $d = intdiv($s, 86400);
    $h = intdiv($s % 86400, 3600);
    $m = intdiv($s % 3600, 60);
    if ($d > 0) {
        return $d . ' d' . ($h > 0 ? ' ' . $h . ' h' : '');
    }
    if ($h > 0) {
        return $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : '');
    }
    if ($m > 0) {
        return $m . ' min';
    }
    return $s . ' s';
}

/**
 * Fecha/hora VET a partir de un timestamp UTC real (exported_at y otros JSON).
 * VET = UTC − 4 h; no usar gl_vet_* porque esas asumen horas de la BD en HST.
 */
function gl_vet_from_utc(int $utcTs, bool $withTime = true): string
{
    $months = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $vet = $utcTs - 4 * 3600;
    $txt = (int) gmdate('j', $vet) . ' ' . ($months[(int) gmdate('n', $vet)] ?? '');
    return $withTime ? $txt . ' ' . gmdate('H:i', $vet) : $txt;
}

// La BD guarda HST; Venezuela es HST + 6 h.
const GL_VET_OFFSET = 6 * 3600;

/** Convierte una fecha/hora de la BD (HST) a timestamp VET. */
function gl_vet_ts(?string $dbDateTime): ?int
{
    if ($dbDateTime === null || $dbDateTime === '' || str_starts_with($dbDateTime, '0000')) {
        return null;
    }
    $ts = strtotime($dbDateTime . ' UTC');
    return $ts !== false ? $ts + GL_VET_OFFSET : null;
}

function gl_vet_time(?int $vetTs): string
{
    return $vetTs !== null ? gmdate('H:i:s', $vetTs) : '—';
}

function gl_vet_full(?int $vetTs): string
{
    return $vetTs !== null ? gmdate('Y-m-d H:i:s', $vetTs) : '—';
}

/** Hoy / Ayer / 4 dic 2026, en VET. */
function gl_vet_label(?int $vetTs, string $todayVet, string $yesterdayVet): string
{
    if ($vetTs === null) {
        return '—';
    }
    $date = gmdate('Y-m-d', $vetTs);
    if ($date === $todayVet) {
        return 'Hoy';
    }
    if ($date === $yesterdayVet) {
        return 'Ayer';
    }
    $months = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    return (int) gmdate('j', $vetTs) . ' ' . ($months[(int) gmdate('n', $vetTs)] ?? '') . ' ' . gmdate('Y', $vetTs);
}

/** @param list<int> $vals */
function gl_median(array $vals): ?float
{
    if ($vals === []) {
        return null;
    }
    sort($vals);
    $n = count($vals);
    $mid = intdiv($n, 2);
    return $n % 2 === 1 ? (float) $vals[$mid] : ($vals[$mid - 1] + $vals[$mid]) / 2;
}

// La normalización, el cruce con p2juegos y la caché de IA viven en
// logros/ia_equipos_lib.php (compartido con la herramienta del admin).

function gl_fuente(string $name): string
{
    $n = strtolower($name);
    foreach (['sella' => 'Sella', 'parley' => 'Parley.la', 'wining' => 'WiningBet', 'mara' => 'MeraDeportes', 'facilito' => 'Facilito', 'wuao' => 'Wuao', 'nba' => 'Wuao'] as $needle => $label) {
        if (str_contains($n, $needle)) {
            return $label;
        }
    }
    return 'Utilidad';
}

function gl_tipo(string $path): string
{
    $src = @file_get_contents($path);
    if (!is_string($src) || $src === '') {
        return 'Vacío';
    }
    if (!str_contains($src, '<?php')) {
        return 'Fragmento';
    }
    if (!preg_match('/curl_init|file_get_contents|fopen\s*\(/i', $src)) {
        return (str_contains($src, '<html') || str_contains($src, '<!DOCTYPE')) ? 'Panel' : 'Vista';
    }
    if (str_contains($src, '<html') || str_contains($src, '<!DOCTYPE')) {
        return 'Panel';
    }
    return 'Generador';
}

function gl_estado(string $name, int $size = 0): array
{
    if ($size < 20) {
        return ['key' => 'off', 'label' => 'Vacío'];
    }
    $n = strtolower($name);
    foreach (['--', 'respaldo', 'deshabilitado', 'malo', 'sin agregar', 'sin agrega', 'enprueba', 'prueba', ' version nueva', '.phpx', '.php-', '.bak', '.tmp', 'copia'] as $marca) {
        if (str_contains($n, $marca)) {
            return ['key' => 'off', 'label' => 'Deshabilitado'];
        }
    }
    return ['key' => 'on', 'label' => 'Activo'];
}

/**
 * Diagnóstico probable de un generador.
 *
 * @return array{cls:string,txt:string,tip:string}
 */
function gl_diagnostico(array $it, array $ctx): array
{
    $name = strtolower($it['name']);

    if ($it['estado'] !== 'on') {
        return ['cls' => 'muted', 'txt' => $it['estado_label'], 'tip' => 'Archivo vacío o deshabilitado.'];
    }
    if ($it['tipo'] === 'Vista' || $it['tipo'] === 'Fragmento') {
        return ['cls' => 'muted', 'txt' => 'No descarga datos (vista)', 'tip' => 'Consulta la BD y pinta; no es un generador.'];
    }

    // Si una alerta lo ejecuta, esa es la señal real de "está trabajando".
    $alerta = $ctx['alertas'][$it['name']] ?? null;
    if (is_array($alerta)) {
        $motivos = [];
        $cls = 'ok';
        $pausa = (int) ($alerta['pausa'] ?? 0);
        $activo = (int) ($alerta['activo_archivo'] ?? 0);
        $age = isset($alerta['age_s']) && $alerta['age_s'] !== null ? (int) $alerta['age_s'] : null;

        if ($pausa === 1) {
            $motivos[] = 'alerta pausada';
            $cls = 'bad';
        }
        if ($activo !== 0) {
            $motivos[] = 'alerta inactiva';
            $cls = $cls === 'bad' ? 'bad' : 'warn';
        }
        if ($age === null) {
            $motivos[] = 'alerta sin ejecución';
            $cls = 'bad';
        } else {
            $motivos[] = 'alerta #' . (int) $alerta['Idalertas'] . ' ' . gl_age($age)['txt'];
            if ($age > 3600) {
                $cls = 'bad';
            } elseif ($age > 900 && $cls !== 'bad') {
                $cls = 'warn';
            }
        }
        if (str_contains($name, 'parley') && str_contains($it['fuente_datos'], 'parseadores1.us.to')) {
            $motivos[] = 'copia local 404; la activa usa parseadores2/autosave';
        }
        if (str_contains($name, 'wining')) {
            $motivos[] = 'localhost 404';
        }
        return [
            'cls' => $cls,
            'txt' => implode(' · ', $motivos),
            'tip' => 'Estado según la tabla alertas: es el proceso que realmente ejecuta el generador.',
        ];
    }

    if (str_contains($name, 'sella_2027')) {
        $motivos = [];
        $cls = 'ok';
        if (str_contains($ctx['base'], 'sellatuparley.com') && !str_contains($ctx['base'], 'old.')) {
            $motivos[] = 'base nueva: byleague 404';
            $cls = 'warn';
        }
        if (!$ctx['session_exists']) {
            $motivos[] = 'sin sesión local (runner en pc01)';
            $cls = 'bad';
        }
        if ($ctx['session_exists'] && is_array($ctx['session_info'] ?? null)) {
            $ses = $ctx['session_info'];
            if ((int) $ses['remaining_s'] > 0) {
                $motivos[] = 'sesión activa ' . gl_span((int) $ses['age_s'])
                    . ' · vence ' . gl_vet_from_utc((int) $ses['expiry_ts']) . ' VET';
                if ((int) $ses['remaining_s'] < 86400) {
                    $motivos[] = 'renovar sesión en ' . gl_span((int) $ses['remaining_s']);
                    if ($cls !== 'bad') {
                        $cls = 'warn';
                    }
                }
            } else {
                $motivos[] = 'sesión vencida hace ' . gl_span(abs((int) $ses['remaining_s'])) . ': renueva en pc01';
                $cls = 'bad';
            }
        }
        if ($ctx['id2'] !== 3) {
            $motivos[] = 'no es el creador oficial (id2=' . $ctx['id2'] . ')';
        }
        if ($ctx['id2'] === 3 && $ctx['last_age'] !== null) {
            $a = gl_age($ctx['last_age']);
            $motivos[] = 'última entrega ' . $a['txt'];
            if ($ctx['last_age'] > 900) {
                $cls = $cls === 'bad' ? 'bad' : 'warn';
            }
        }
        if ($motivos === []) {
            $motivos[] = 'sesión y base listas';
        }
        return ['cls' => $cls, 'txt' => implode(' · ', $motivos), 'tip' => 'Sella 2027: revisa base, sesión y si es el creador oficial.'];
    }

    if (str_contains($name, 'sella')) {
        return [
            'cls' => 'bad',
            'txt' => 'byleague eliminada / requiere login',
            'tip' => 'La ruta vieja ya no existe en el sitio nuevo. Usar logros_sella_2027.php con sesión de old.sellatuparley.com.',
        ];
    }

    if (str_contains($name, 'parley')) {
        $motivos = [];
        $cls = 'ok';
        if (str_contains($it['fuente_datos'], 'parseadores1.us.to')) {
            $motivos[] = 'URL apunta a parseadores1 (404)';
            $cls = 'bad';
        }
        if (!is_file($ctx['autosave'])) {
            $motivos[] = 'sin logros/autosave.html en este servidor';
            $cls = 'bad';
        } else {
            $age = max(0, time() - (int) filemtime($ctx['autosave']));
            $a = gl_age($age);
            $motivos[] = 'snapshot ' . ($age <= 900 ? 'fresco ' : 'viejo ') . $a['txt'];
            if ($age > 900 && $cls !== 'bad') {
                $cls = 'warn';
            }
        }
        if ($ctx['last_age'] !== null) {
            $motivos[] = 'última entrega global ' . gl_age($ctx['last_age'])['txt'] . ($cls === 'bad' ? ' (otro proceso)' : '');
        }
        return ['cls' => $cls, 'txt' => implode(' · ', $motivos), 'tip' => 'Parley.la lee un snapshot HTML; debe apuntar al servidor donde el archivo está fresco.'];
    }

    if (str_contains($name, 'wining')) {
        $age = is_file($ctx['new_autosave']) ? max(0, time() - (int) filemtime($ctx['new_autosave'])) : null;
        $txt = 'localhost 404 · snapshot ausente';
        if ($age !== null) {
            $txt = 'localhost 404 · snapshot de ' . gl_age($age)['txt'] . ' (es Parley, no WiningBet)';
        }
        return ['cls' => 'bad', 'txt' => $txt, 'tip' => 'WiningBet.php lee http://localhost/new/logros/autosave.html y ese archivo no es de WiningBet.'];
    }

    if (str_contains($name, 'wuao.site.php')) {
        $age = is_file($ctx['vendedor']) ? max(0, time() - (int) filemtime($ctx['vendedor'])) : null;
        $txt = 'localhost 404 · Vendedor.html ausente';
        if ($age !== null) {
            $txt = 'localhost 404 · Vendedor.html de ' . gl_age($age)['txt'];
        }
        return ['cls' => 'bad', 'txt' => $txt, 'tip' => 'wuao.site.php lee http://localhost/gacetas/Vendedor.html, que no responde; el archivo existe pero está viejo.'];
    }

    return ['cls' => 'muted', 'txt' => 'Sin diagnóstico', 'tip' => ''];
}

/**
 * Actor probable de una corrida, deducido por el patrón de horario del cron.
 *
 * @return array{cls:string,txt:string}
 */
function gl_actor_run(array $run): array
{
    $ini = (string) ($run['ini'] ?? '');
    $parts = explode(':', substr($ini, 11, 8));
    $min = (int) ($parts[1] ?? 0);
    $sec = (int) ($parts[2] ?? 0);

    if ($min % 5 === 0 && $sec >= 45) {
        return ['cls' => 'ok', 'txt' => 'Parley.la · cron */5 (alerta #10)'];
    }
    if ($min % 10 === 0 && $sec >= 25 && $sec <= 40) {
        return ['cls' => 'warn', 'txt' => 'Facilito · cron */10'];
    }
    return ['cls' => 'muted', 'txt' => 'No identificado'];
}

/** ¿El script escribe en p3logros/p2juegos/p7histolg? */
function gl_escribe(string $path): bool
{
    $src = @file_get_contents($path);
    if (!is_string($src) || $src === '') {
        return false;
    }
    return (bool) preg_match('/INSERT\s+INTO\s+p3logros|UPDATE\s+p3logros|INSERT\s+INTO\s+p2juegos|UPDATE\s+p2juegos|INSERT\s+INTO\s+p7histolg/i', $src);
}

/**
 * Modo del generador: Producción / Auditoría / Solo auditoría.
 *
 * @return array{cls:string,txt:string}
 */
function gl_modo(array $it): array
{
    if ($it['tipo'] === 'Vista') {
        return ['cls' => 'muted', 'txt' => 'Vista'];
    }
    if ($it['estado'] !== 'on') {
        return ['cls' => 'muted', 'txt' => $it['estado_label']];
    }
    if ($it['prod']) {
        return ['cls' => 'on', 'txt' => 'Producción'];
    }
    if ($it['revision'] && $it['writes']) {
        return ['cls' => 'rev', 'txt' => 'Auditoría'];
    }
    if ($it['revision'] && !$it['writes']) {
        return ['cls' => 'rev', 'txt' => 'Solo auditoría'];
    }
    if ($it['writes']) {
        return ['cls' => 'rev', 'txt' => 'Auditoría'];
    }
    return ['cls' => 'muted', 'txt' => 'Solo lectura'];
}

function gl_modo_pill(string $txt): string
{
    return match ($txt) {
        'Producción' => 'pill-on',
        'Auditoría' => 'pill-rev',
        'Solo auditoría' => 'pill-proc',
        default => 'pill-off',
    };
}

/** Primera fuente de datos declarada en el script (URL o ruta). */
function gl_fuente_datos(string $path): string
{
    $src = @file_get_contents($path);
    if (!is_string($src) || $src === '') {
        return '';
    }
    foreach (preg_split('/\R/', $src) ?: [] as $line) {
        $trim = ltrim($line);
        if ($trim === '' || str_starts_with($trim, '//') || str_starts_with($trim, '#')) {
            continue;
        }
        if (preg_match('/(?:CURLOPT_URL\s*,\s*["\']|\$(?:url|urlayer|url2|link)\s*=\s*["\'])([^"\']+)/i', $line, $m)) {
            if (stripos($m[1], 'api.telegram.org') === false) {
                return $m[1];
            }
        }
        if (preg_match('/file_get_contents\s*\(\s*["\']([^"\']+)/i', $line, $m)) {
            return $m[1];
        }
    }
    return '';
}

/** @return list<string> */
function gl_cookie_names(string $cookie): array
{
    $names = [];
    foreach (explode(';', $cookie) as $part) {
        $kv = explode('=', trim($part), 2);
        if ($kv[0] !== '') {
            $names[] = $kv[0];
        }
    }
    return $names;
}

function gl_cf_ts(string $cookie): ?int
{
    if (preg_match('/cf_clearance=[^;]*-(\d{10})-/i', $cookie, $m)) {
        return (int) $m[1];
    }
    return null;
}

// ---------------------------------------------------------------------------
// Conexión y consultas
// ---------------------------------------------------------------------------
$dbOk = isset($conexionbanca) && $conexionbanca instanceof mysqli;
if (!$dbOk) {
    require_once __DIR__ . '/Connections/conexionbancaprueba.php';
    $dbOk = isset($conexionbanca) && $conexionbanca instanceof mysqli;
}

$q = static function (string $sql) use ($dbOk): ?array {
    if (!$dbOk) {
        return null;
    }
    global $conexionbanca;
    $res = @mysqli_query($conexionbanca, $sql);
    if (!$res) {
        return null;
    }
    $row = mysqli_fetch_assoc($res);
    return is_array($row) ? $row : null;
};

$qa = static function (string $sql) use ($dbOk): array {
    if (!$dbOk) {
        return [];
    }
    global $conexionbanca;
    $res = @mysqli_query($conexionbanca, $sql);
    if (!$res) {
        return [];
    }
    $out = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $out[] = $row;
    }
    return $out;
};

$opciones = [];
foreach ($qa("/* Origen: generador_logros_revision.php / opciones */ SELECT id_opcionp, nom_opcion, Swicht, LENGTH(parseo_sella) AS links_len FROM opciones_parley ORDER BY id_opcionp") as $row) {
    $opciones[(int) $row['id_opcionp']] = $row;
}
$sellaCookie = $q("/* Origen: generador_logros_revision.php / cookie sella */ SELECT id_cookie, cookinombre, errorcookie, LENGTH(cookiefull) AS len, cookiefull FROM cookies WHERE id_cookie=3 LIMIT 1");

// Alertas que ejecutan generadores (la tabla alertas es el "quién lo llama" real).
$alertas = [];
$resAlertas = @mysqli_query($conexionbanca, "/* Origen: generador_logros_revision.php / alertas */ SELECT Idalertas, nombrealerta, link_principal, activo_archivo, pausa, ultima_bien, mini_para_repetir, TIMESTAMPDIFF(SECOND, ultima_bien, NOW()) AS age_s FROM alertas WHERE link_principal LIKE '%logro%' OR link_principal LIKE '%parley%' OR link_principal LIKE '%wuao%' OR link_principal LIKE '%wining%'");
if ($resAlertas) {
    while ($row = mysqli_fetch_assoc($resAlertas)) {
        $path = parse_url((string) $row['link_principal'], PHP_URL_PATH);
        $base = is_string($path) && $path !== '' ? basename($path) : '';
        if ($base === '') {
            continue;
        }
        $age = isset($row['age_s']) && $row['age_s'] !== null ? (int) $row['age_s'] : null;
        $prevAge = isset($alertas[$base]['age_s']) && $alertas[$base]['age_s'] !== null ? (int) $alertas[$base]['age_s'] : null;
        if (!isset($alertas[$base]) || ($age !== null && ($prevAge === null || $age < $prevAge))) {
            $alertas[$base] = $row;
        }
    }
}

// Cobertura de Sella contra los juegos ya creados en p2juegos.
$coberturaSella = gl_cobertura_sella(
    $qa,
    __DIR__ . '/logros/sella_2027_games.json',
    'https://parseadores2.us.to/logros/sella_2027_games.json'
);

// FacilitoBet sportbook: resumen y cobertura calculados en parseadores2.
$facilito = null;
$facilitoUrl = 'https://parseadores2.us.to/logros/facilito_sportbook_coverage.json';
$facilitoCtx = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
$facilitoRaw = @file_get_contents($facilitoUrl, false, $facilitoCtx);
if (is_string($facilitoRaw) && $facilitoRaw !== '') {
    $tmp = json_decode($facilitoRaw, true);
    if (is_array($tmp) && (int) ($tmp['v'] ?? 0) >= 3 && is_array($tmp['overall'] ?? null)) {
        $facilito = $tmp;
    }
}
$facToday = is_array($facilito['today'] ?? null) ? $facilito['today'] : [];
$facTodayTotal = (int) ($facToday['total'] ?? 0);
$facTodayCovered = (int) ($facToday['covered'] ?? 0);
$facTodayPct = (float) ($facToday['pct'] ?? 0.0);
$facParleyTotal = (int) ($facilito['parley_total'] ?? 0);
$facParleyCovered = (int) ($facilito['parley_covered'] ?? 0);
$facParleyPct = (float) ($facilito['parley_pct'] ?? 0.0);

// Herramienta IA (solo admin): nombres sin mapear y candidatos.
$iaAdmin = $glEsAdmin;
$iaCsrf = '';
$iaFaltan = [];
$iaCands = [];
$iaFuentes = [];
$iaCache = [];
$iaTotal = 0;
$iaConCands = 0;
if ($iaAdmin) {
    if (empty($_SESSION['ia_csrf'])) {
        $_SESSION['ia_csrf'] = bin2hex(random_bytes(32));
    }
    $iaCsrf = (string) $_SESSION['ia_csrf'];
    $iaLocalSnap = __DIR__ . '/logros/sella_2027_games.json';
    $iaRemoteUrl = 'https://parseadores2.us.to/logros/sella_2027_games.json';
    $iaFaltan = gl_nombres_sin_mapear($qa, $iaLocalSnap, $iaRemoteUrl);
    $iaP2 = gl_p2_equipos($qa, 7);
    $iaCatalogo = gl_catalogo_equipos($qa);
    $iaEsc = static fn(string $s): string => mysqli_real_escape_string($conexionbanca, $s);
    foreach ($iaFaltan as $i => $f) {
        $cands = gl_candidatos_para($f['nombre'], $f['deporte'], $iaP2[$f['deporte']] ?? [], 8);
        $fuente = 'producción';
        if ($cands === []) {
            $cands = gl_candidatos_catalogo($qa, $f['nombre'], $f['deporte'], 8, $iaCatalogo);
            $fuente = 'catálogo';
        }
        $iaCands[$i] = $cands;
        $iaFuentes[$i] = $fuente;
        if ($cands !== []) {
            $iaConCands++;
        }
    }
    foreach ($iaFaltan as $f) {
        $rows = $qa("SELECT id, id_p1equipo, confianza, estado FROM ia_equipos_cache WHERE nombre_norm='" . $iaEsc($f['norm']) . "' AND deporte='" . $iaEsc($f['deporte']) . "' LIMIT 1");
        $iaCache[$f['deporte'] . '|' . $f['norm']] = $rows[0] ?? null;
    }
    $iaTotal = count($iaFaltan);
}

$p3total = (int) ($q("/* Origen: generador_logros_revision.php / p3logros total */ SELECT COUNT(*) AS n FROM p3logros")['n'] ?? 0);
$p3hoy = (int) ($q("/* Origen: generador_logros_revision.php / p3logros hoy */ SELECT COUNT(*) AS n FROM p3logros WHERE logrodtp3 >= CURDATE()")['n'] ?? 0);
$p3actualHoy = (int) ($q("/* Origen: generador_logros_revision.php / actualizados hoy */ SELECT COUNT(*) AS n FROM p3logros WHERE logroactualdt >= CURDATE()")['n'] ?? 0);
$p3maxProgramado = (string) ($q("/* Origen: generador_logros_revision.php / max programado */ SELECT MAX(logrodtp3) AS m FROM p3logros")['m'] ?? '');

$nowDb = (string) ($q("/* Origen: generador_logros_revision.php / now */ SELECT NOW() AS now_db")['now_db'] ?? '');
$nowTs = $nowDb !== '' ? (strtotime($nowDb . ' UTC') ?: time()) : time();
$nowVetTs = $nowTs + GL_VET_OFFSET;
$todayVet = gmdate('Y-m-d', $nowVetTs);
$yesterdayVet = gmdate('Y-m-d', $nowVetTs - 86400);
$p2hoy = (int) ($q("/* Origen: generador_logros_revision.php / p2juegos hoy */ SELECT COUNT(*) AS n FROM p2juegos WHERE iniciodtp2 >= CURDATE()")['n'] ?? 0);
$p1total = (int) ($q("/* Origen: generador_logros_revision.php / equipos */ SELECT COUNT(*) AS n FROM p1equipos")['n'] ?? 0);

// Cobertura por día (hoy/ayer) para la columna "Ya en sistema".
$vetBase = strtotime($todayVet . ' 00:00:00 UTC') ?: time();
$vetYesterdayStart = gmdate('Y-m-d H:i:s', $vetBase - 86400 - 6 * 3600);
$vetTodayStart = gmdate('Y-m-d H:i:s', $vetBase - 6 * 3600);
$vetTomorrowStart = gmdate('Y-m-d H:i:s', $vetBase + 86400 - 6 * 3600);
$creadorGames = $qa("/* Origen: generador_logros_revision.php / p2juegos lista dia VET */ SELECT
    j.Id_p2juegosp2, j.idequipo1p2, j.idequipo2p2, j.iniciodtp2, j.competicionp2, j.deportep2,
    e1.nomequipop1 AS t1, e2.nomequipop1 AS t2
    FROM p2juegos j
    LEFT JOIN p1equipos e1 ON e1.Id_p1equiposp1 = j.idequipo1p2
    LEFT JOIN p1equipos e2 ON e2.Id_p1equiposp1 = j.idequipo2p2
    WHERE j.iniciodtp2 >= '$vetTodayStart' AND j.iniciodtp2 < '$vetTomorrowStart'
    ORDER BY j.iniciodtp2");
$creadorAyer = (int) ($q("/* Origen: generador_logros_revision.php / p2juegos ayer VET */ SELECT COUNT(*) AS n
    FROM p2juegos
    WHERE iniciodtp2 >= '$vetYesterdayStart' AND iniciodtp2 < '$vetTodayStart'")['n'] ?? 0);
$creadorHoy = count($creadorGames);
$creadorDias = [
    'hoy' => $creadorHoy > 0 ? ['ok' => $creadorHoy, 'total' => $creadorHoy, 'pct' => 100.0] : null,
    'ayer' => $creadorAyer > 0 ? ['ok' => $creadorAyer, 'total' => $creadorAyer, 'pct' => 100.0] : null,
];

// Juegos de la BD que no están en cada página (para el modal de la columna).
$sellaMatchedSet = [];
foreach ((array) ($coberturaSella['matched_ids'] ?? []) as $mid) {
    $sellaMatchedSet[(int) $mid] = true;
}
$facMatchedSet = is_array($facilito['parley_matched'] ?? null) ? [] : null;
if ($facMatchedSet !== null) {
    foreach ($facilito['parley_matched'] as $mid) {
        $facMatchedSet[(int) $mid] = true;
    }
}
$missingSella = [];
$missingFacilito = $facMatchedSet === null ? null : [];
foreach ($creadorGames as $g) {
    $gid = (int) ($g['Id_p2juegosp2'] ?? 0);
    $ts = strtotime((string) ($g['iniciodtp2'] ?? '') . ' UTC');
    $sportRaw = strtolower((string) ($g['deportep2'] ?? ''));
    $sport = match ($sportRaw) {
        'futbol' => 'Fútbol',
        'baloncesto' => 'Baloncesto',
        'beisbol' => 'Béisbol',
        'hockey' => 'Hockey',
        'futbol americano' => 'Fútbol Americano',
        'tenis' => 'Tenis',
        default => (string) ($g['deportep2'] ?? ''),
    };
    $item = [
        'time' => $ts !== false ? gmdate('H:i', $ts + 6 * 3600) : '',
        'sport' => $sport,
        'league' => (string) ($g['competicionp2'] ?? ''),
        't1' => (string) ($g['t1'] ?? '?'),
        't2' => (string) ($g['t2'] ?? '?'),
    ];
    if (!isset($sellaMatchedSet[$gid])) {
        $missingSella[] = $item;
    }
    if ($missingFacilito !== null && !isset($facMatchedSet[$gid])) {
        $missingFacilito[] = $item;
    }
}

// Archivos diarios de ayer (Sella y Facilito). Se empiezan a guardar hoy.
$archivoCtx = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);

$sellaAyer = null;
$sellaAyerUrl = 'https://parseadores2.us.to/logros/sella_2027_games-' . $yesterdayVet . '.json';
$sellaAyerRaw = @file_get_contents($sellaAyerUrl, false, $archivoCtx);
if (is_string($sellaAyerRaw) && $sellaAyerRaw !== '') {
    $sellaAyerSnap = json_decode($sellaAyerRaw, true);
    if (is_array($sellaAyerSnap) && is_array($sellaAyerSnap['games'] ?? null) && $sellaAyerSnap['games'] !== []) {
        // Solo los juegos del día de ayer (el archivo puede incluir el día siguiente).
        $ayerGames = array_values(array_filter(
            $sellaAyerSnap['games'],
            static fn(mixed $g): bool => is_array($g) && substr((string) ($g['time'] ?? ''), 0, 10) === $yesterdayVet
        ));
        if ($ayerGames !== []) {
            $sellaAyerSnap['games'] = $ayerGames;
            $tmp = gl_cobertura_sella_snap($qa, $sellaAyerSnap, 'archivo ' . $yesterdayVet, null);
            if ($tmp['total'] > 0) {
                $sellaAyer = $tmp;
            }
        }
    }
}

$facAyer = null;
$facAyerUrl = 'https://parseadores2.us.to/logros/facilito_sportbook_coverage-' . $yesterdayVet . '.json';
$facAyerRaw = @file_get_contents($facAyerUrl, false, $archivoCtx);
if (is_string($facAyerRaw) && $facAyerRaw !== '') {
    $facAyerJson = json_decode($facAyerRaw, true);
    $facAyerToday = is_array($facAyerJson['today'] ?? null) ? $facAyerJson['today'] : [];
    if ((int) ($facAyerToday['total'] ?? 0) > 0) {
        $facAyer = [
            'ok' => (int) ($facAyerToday['covered'] ?? 0),
            'total' => (int) ($facAyerToday['total'] ?? 0),
            'pct' => (float) ($facAyerToday['pct'] ?? 0.0),
            'parley_covered' => (int) ($facAyerJson['parley_covered'] ?? 0),
            'parley_total' => (int) ($facAyerJson['parley_total'] ?? 0),
        ];
    }
}

// Ventana reciente: juegos de los últimos 7 días y próximos. Evita escanear 1.9M filas.
$recent = "logrodtp3 >= CURDATE() - INTERVAL 7 DAY";
$lastDelivered = $q("/* Origen: generador_logros_revision.php / ultimo entregado */ SELECT Id_p3logrosp3, idjuegop3, logrop3, logrodtp3, logroactualdt, actxp3, TIMESTAMPDIFF(SECOND, logroactualdt, NOW()) AS age_s FROM p3logros WHERE $recent ORDER BY logroactualdt DESC LIMIT 1");

// Últimas 100 corridas: agrupa segundos consecutivos (gap <= 30 s) y suma los logros de cada corrida.
$runs = $qa("/* Origen: generador_logros_revision.php / corridas */ WITH secs AS (
        SELECT logroactualdtp7 AS dt, COUNT(*) AS n, MIN(idjuegop7) AS min_j, MAX(idjuegop7) AS max_j
        FROM p7histolg
        WHERE Id_p7logrosp7 > (SELECT MAX(Id_p7logrosp7) FROM p7histolg) - 200000
        GROUP BY logroactualdtp7
    ), gaps AS (
        SELECT dt, n, min_j, max_j,
            TIMESTAMPDIFF(SECOND, LAG(dt) OVER (ORDER BY dt), dt) AS gap_s
        FROM secs
    ), marked AS (
        SELECT dt, n, min_j, max_j,
            SUM(CASE WHEN gap_s IS NULL OR gap_s > 30 THEN 1 ELSE 0 END) OVER (ORDER BY dt ROWS UNBOUNDED PRECEDING) AS run_id
        FROM gaps
    )
    SELECT MIN(dt) AS ini, MAX(dt) AS fin, SUM(n) AS total, COUNT(*) AS segundos,
           MIN(min_j) AS min_j, MAX(max_j) AS max_j,
           TIMESTAMPDIFF(SECOND, MIN(dt), NOW()) AS age_s
    FROM marked
    GROUP BY run_id
    ORDER BY ini DESC
    LIMIT 100");

$rank3d = $q("/* Origen: generador_logros_revision.php / ranking 3d */ SELECT COUNT(*) AS updates, COUNT(DISTINCT idjuegop7) AS juegos, COUNT(DISTINCT tipojugadap7) AS tipos, MIN(logroactualdtp7) AS desde, MAX(logroactualdtp7) AS hasta FROM p7histolg WHERE Id_p7logrosp7 > (SELECT MAX(Id_p7logrosp7) FROM p7histolg) - 500000 AND logroactualdtp7 >= CURDATE() - INTERVAL 3 DAY");

$cadaByIni = [];
$runIntervals = [];
$prevIni = null;
foreach (array_reverse($runs) as $r) {
    $cadaByIni[$r['ini']] = $prevIni !== null ? max(0, strtotime($r['ini']) - strtotime($prevIni)) : null;
    if ($prevIni !== null && $cadaByIni[$r['ini']] > 0) {
        $runIntervals[] = $cadaByIni[$r['ini']];
    }
    $prevIni = $r['ini'];
}
$avgInterval = $runIntervals !== [] ? array_sum($runIntervals) / count($runIntervals) : null;
$minInterval = $runIntervals !== [] ? min($runIntervals) : null;
$maxInterval = $runIntervals !== [] ? max($runIntervals) : null;

// Cadencia actual: las últimas 20 corridas (evita que un hueco nocturno distorsione la media).
$recentIntervals = $runIntervals !== [] ? array_slice($runIntervals, -20) : [];
$avgRecent = $recentIntervals !== [] ? array_sum($recentIntervals) / count($recentIntervals) : null;
$medRecent = gl_median($recentIntervals);
$minRecent = $recentIntervals !== [] ? min($recentIntervals) : null;
$maxRecent = $recentIntervals !== [] ? max($recentIntervals) : null;
$lastRun = $runs[0] ?? null;
$lastRunTs = is_array($lastRun) ? gl_vet_ts((string) $lastRun['ini']) : null;
$lastRunTime = gl_vet_time($lastRunTs);
$lastRunLabel = gl_vet_label($lastRunTs, $todayVet, $yesterdayVet);
$lastRunActor = is_array($lastRun) ? gl_actor_run($lastRun) : ['cls' => 'muted', 'txt' => '—'];
$lastRunAge = gl_age(is_array($lastRun) && isset($lastRun['age_s']) ? (int) $lastRun['age_s'] : null);

$lastDeliveredVet = is_array($lastDelivered) ? gl_vet_ts((string) $lastDelivered['logroactualdt']) : null;
$lastDeliveredProgVet = is_array($lastDelivered) ? gl_vet_ts((string) $lastDelivered['logrodtp3']) : null;
$p3maxProgramadoVet = gl_vet_ts($p3maxProgramado !== '' ? $p3maxProgramado : null);

$id1 = isset($opciones[1]) ? (int) $opciones[1]['Swicht'] : -1;
$id2 = isset($opciones[2]) ? (int) $opciones[2]['Swicht'] : -1;
$linksCount = isset($opciones[3]) ? (int) ($opciones[3]['links_len'] ?? 0) : 0;
$label1 = match ($id1) { 0 => 'Parley.la', 1 => 'MARADEPORTES', default => '—' };
$label2 = match ($id2) { 1 => 'MARADEPORTES', 2 => 'Parley.la', 3 => 'SELLATUPARLEY', default => '—' };
$generadorOficial = match ($id1) { 0 => 'parley.la_logros.php', 1 => 'logrosmaradeportes.php (archivado)', default => '' };
$creadorOficial = match ($id2) { 1 => 'logrosmaradeportes.php (archivado)', 2 => 'parley.la_logros.php', 3 => 'logros_sella.php (archivado)', default => '' };

$lastAge = gl_age(isset($lastDelivered['age_s']) ? (int) $lastDelivered['age_s'] : null);
$dataOk = isset($lastDelivered['age_s']) && (int) $lastDelivered['age_s'] <= 600;

// Quién ejecuta realmente al generador oficial (según la tabla alertas).
$ejecutor = $generadorOficial !== '' ? ($alertas[$generadorOficial] ?? null) : null;
$ejecutorAge = is_array($ejecutor) && isset($ejecutor['age_s']) && $ejecutor['age_s'] !== null ? (int) $ejecutor['age_s'] : null;
$ejecutorTxt = is_array($ejecutor)
    ? 'alerta #' . (int) $ejecutor['Idalertas'] . ' · ' . (string) $ejecutor['nombrealerta'] . ' · ' . gl_age($ejecutorAge)['txt']
    : 'sin alerta asociada';
$cookieText = is_array($sellaCookie) ? (string) ($sellaCookie['cookiefull'] ?? '') : '';
$cookieNames = gl_cookie_names($cookieText);
$cfTs = gl_cf_ts($cookieText);
$cfAge = $cfTs !== null ? max(0, time() - $cfTs) : null;
$cfAgeTxt = '—';
$cfAgeCls = 'muted';
if ($cfAge !== null) {
    if ($cfAge < 86400) {
        $cfAgeTxt = (int) round($cfAge / 3600) . ' h';
        $cfAgeCls = 'ok';
    } elseif ($cfAge < 7 * 86400) {
        $cfAgeTxt = (int) round($cfAge / 86400) . ' d';
        $cfAgeCls = 'warn';
    } else {
        $cfAgeTxt = (int) round($cfAge / 86400) . ' d';
        $cfAgeCls = 'bad';
    }
}

// Config/sesión Sella 2027
$sellaCfg = null;
$sellaCfgError = '';
$sellaCfgPath = __DIR__ . '/logros/sella_2027_config.local.php';
if (is_file($sellaCfgPath)) {
    try {
        $own = require $sellaCfgPath;
        if (is_array($own)) {
            $sellaCfg = $own;
        }
    } catch (Throwable $e) {
        $sellaCfgError = $e->getMessage();
    }
}
$sellaSessionPath = __DIR__ . '/logros/sella_2027_session.json';
if (is_array($sellaCfg) && !empty($sellaCfg['cookie_file']) && is_string($sellaCfg['cookie_file'])) {
    $sellaSessionPath = $sellaCfg['cookie_file'];
}
$sellaSession = null;
if (is_file($sellaSessionPath)) {
    $raw = (string) @file_get_contents($sellaSessionPath);
    if ($raw !== '' && $raw[0] === '{') {
        $tmp = json_decode($raw, true);
        if (is_array($tmp)) {
            $sellaSession = $tmp;
        }
    }
}
$sellaReadonly = is_array($sellaCfg) ? (bool) ($sellaCfg['readonly'] ?? true) : true;
$sellaProxyOn = is_array($sellaCfg) ? (bool) ($sellaCfg['proxy']['enabled'] ?? false) : false;
$sellaProxyUrl = is_array($sellaCfg) ? (string) ($sellaCfg['proxy']['url'] ?? '') : '';
$sellaBase = is_array($sellaCfg) ? (string) ($sellaCfg['base'] ?? '') : '';
$sellaByLeague = is_array($sellaCfg) ? (string) ($sellaCfg['endpoints']['byleague'] ?? '') : '';
$sellaSessionNames = [];
if (is_array($sellaSession)) {
    if (is_array($sellaSession['cookies'] ?? null)) {
        $sellaSessionNames = array_values(array_filter(array_map('strval', $sellaSession['cookies'])));
    } elseif (is_string($sellaSession['cookie'] ?? null)) {
        $sellaSessionNames = gl_cookie_names((string) $sellaSession['cookie']);
    }
}

// Vigencia real de la sesión de pc01: 7 días desde exported_at (UTC).
$sellaSessionInfo = null;
if (is_array($sellaSession) && !empty($sellaSession['exported_at'])) {
    $exportedTs = strtotime((string) $sellaSession['exported_at']);
    if ($exportedTs !== false) {
        $expiryTs = $exportedTs + 7 * 86400;
        $sellaSessionInfo = [
            'exported_ts' => $exportedTs,
            'expiry_ts' => $expiryTs,
            'age_s' => max(0, time() - $exportedTs),
            'remaining_s' => $expiryTs - time(),
        ];
    }
}

// Inventario
// Solo el generador que está en producción ahora. El resto queda en auditoría.
const GL_PROD = ['parley.la_logros.php'];
const GL_REVIEW = ['logros_sella_2027.php'];
$items = [];
foreach ((array) glob(__DIR__ . '/logros/*.php') as $path) {
    if (!is_file($path)) {
        continue;
    }
    $name = basename($path);
    $lower = strtolower($name);
    if (str_contains($lower, 'config') || str_contains($lower, 'cookie') || str_contains($lower, 'session')) {
        continue;
    }
    // Lista blanca: solo producción Parley y la auditoría Sella 2027.
    if (!in_array($lower, ['parley.la_logros.php', 'logros_sella_2027.php'], true)) {
        continue;
    }
    $size = (int) @filesize($path);
    $estado = gl_estado($name, $size);
    $writes = str_contains($lower, 'sella_2027')
        ? (!$sellaReadonly && $id2 === 3)
        : gl_escribe($path);
    $item = [
        'name' => $name,
        'fuente' => gl_fuente($name),
        'tipo' => gl_tipo($path),
        'fuente_datos' => gl_fuente_datos($path),
        'estado' => $estado['key'],
        'estado_label' => $estado['label'],
        'size' => $size,
        'mtime' => (int) @filemtime($path),
        'prod' => in_array(strtolower($name), GL_PROD, true),
        'revision' => in_array(strtolower($name), GL_REVIEW, true),
        'writes' => $writes,
        'url' => '/logros/' . rawurlencode($name),
    ];
    $item['modo'] = gl_modo($item);
    $items[] = $item;
}
usort($items, static fn(array $a, array $b): int => [$a['fuente'], $a['name']] <=> [$b['fuente'], $b['name']]);

foreach ($items as &$it) {
    if ($it['name'] === 'logros_sella_2027.php') {
        $it['fuente_datos'] = $sellaBase !== ''
            ? $sellaBase . ($sellaByLeague !== '' ? ' · ' . $sellaByLeague : '')
            : '(config)';
    }
}
unset($it);

$ctx = [
    'last_age' => isset($lastDelivered['age_s']) ? (int) $lastDelivered['age_s'] : null,
    'session_exists' => is_file($sellaSessionPath),
    'session_age' => is_file($sellaSessionPath) ? max(0, time() - (int) filemtime($sellaSessionPath)) : null,
    'session_count' => count($sellaSessionNames),
    'session_info' => $sellaSessionInfo,
    'readonly' => $sellaReadonly,
    'base' => $sellaBase,
    'byleague' => $sellaByLeague,
    'id2' => $id2,
    'autosave' => __DIR__ . '/logros/autosave.html',
    'new_autosave' => __DIR__ . '/new/logros/autosave.html',
    'vendedor' => __DIR__ . '/gacetas/Vendedor.html',
    'alertas' => $alertas,
];

$diagOk = 0;
$diagBad = 0;
$modoProd = 0;
$modoAud = 0;
$modoSolo = 0;
foreach ($items as &$it) {
    $it['diag'] = gl_diagnostico($it, $ctx);
    if ($it['diag']['cls'] === 'ok') {
        $diagOk++;
    } elseif (in_array($it['diag']['cls'], ['bad', 'warn'], true)) {
        $diagBad++;
    }
    if ($it['modo']['txt'] === 'Producción') {
        $modoProd++;
    } elseif ($it['modo']['txt'] === 'Auditoría') {
        $modoAud++;
    } elseif ($it['modo']['txt'] === 'Solo auditoría') {
        $modoSolo++;
    }
}
unset($it);

// Ranking comparativo (misma idea que cerradores_en_revision.php).
$ranking = [];
foreach ($items as $it) {
    $name = $it['name'];
    $modo = $it['modo']['txt'];
    $diagCls = $it['diag']['cls'];
    $esOficial = $name === $generadorOficial || $name === $creadorOficial;

    $nota = 0;
    if ($modo === 'Producción') {
        $nota += 40;
    } elseif ($modo === 'Auditoría') {
        $nota += 25;
    } elseif ($modo === 'Solo auditoría') {
        $nota += 20;
    }
    if ($diagCls === 'ok') {
        $nota += 30;
    } elseif ($diagCls === 'warn') {
        $nota += 15;
    }
    if ($esOficial) {
        $nota += 10;
        if ($lastRunAge['cls'] === 'ok') {
            $nota += 20;
        } elseif ($lastRunAge['cls'] === 'warn') {
            $nota += 10;
        }
    } elseif ($modo === 'Solo auditoría' && is_array($sellaSession)) {
        $nota += 10;
    }
    $nota = max(0, min(100, $nota));

    $updates = $esOficial && is_array($rank3d) ? (int) $rank3d['updates'] : null;
    $juegos = $esOficial && is_array($rank3d) ? (int) $rank3d['juegos'] : null;
    $juegosTip = '';
    $days = null;
    $daysTip = '';
    $missing = null;
    $cada = $esOficial && $avgRecent !== null ? $avgRecent / 60 : null;

    $ultima = '—';
    if ($esOficial) {
        $ultima = $lastRunLabel . ' ' . $lastRunTime;
    } elseif ($name === 'logros_sella_2027.php') {
        $snapAge = $coberturaSella['age_s'] ?? null;
        $ultima = $snapAge !== null ? 'corrida ' . gl_age((int) $snapAge)['txt'] : 'sin corrida';
    } else {
        $al = $alertas[$name] ?? null;
        if (is_array($al) && isset($al['age_s']) && $al['age_s'] !== null) {
            $ultima = 'alerta #' . (int) $al['Idalertas'] . ' ' . gl_age((int) $al['age_s'])['txt'];
        }
    }

    $cobertura = null;
    $coberturaTxt = '—';
    $coberturaSrc = '';
    $coberturaTip = 'No aplica: no hay snapshot de juegos de esta fuente.';
    if ($name === 'parley.la_logros.php') {
        $creados = is_array($creadorDias['hoy'] ?? null) ? (int) $creadorDias['hoy']['total'] : 0;
        $ayer = is_array($creadorDias['ayer'] ?? null) ? (int) $creadorDias['ayer']['total'] : 0;
        $juegos = $creados > 0 ? $creados : null;
        $days = $creadorDias;
        $missing = [];
        $daysTip = 'Producción: hoy ' . number_format($creados) . '/' . number_format($creados)
            . ' · ayer ' . ($ayer > 0 ? number_format($ayer) . '/' . number_format($ayer) : 'sin juegos')
            . ' (p2juegos por día VET).';
        if ($creados > 0) {
            $cobertura = ['ok' => $creados, 'total' => $creados, 'pct' => 100.0, 'bySport' => [], 'sinEquipo' => 0, 'source' => 'p2juegos', 'age_s' => 0];
            $coberturaTxt = '100%';
            $coberturaSrc = 'producción';
            $coberturaTip = $daysTip;
            $juegosTip = $daysTip . ' · 3 días: ' . number_format((int) ($rank3d['juegos'] ?? 0)) . ' juegos distintos.';
        } else {
            $coberturaTip = $daysTip;
        }
    } elseif ($name === 'logros_sella_2027.php' && $coberturaSella['total'] > 0) {
        $cobertura = $coberturaSella;
        $coberturaTxt = number_format((float) $coberturaSella['pct'], 1) . '%';
        $coberturaSrc = 'snapshot Sella';
        $juegos = (int) $coberturaSella['total'];
        $juegosTip = 'Snapshot de hoy: ' . number_format($juegos) . ' juegos.';
        $sellaHoyOk = (int) ($coberturaSella['parley_covered'] ?? 0);
        $sellaAyerOk = $sellaAyer !== null ? (int) ($sellaAyer['parley_covered'] ?? 0) : 0;
        $days = [
            'hoy' => $creadorHoy > 0 ? [
                'ok' => $sellaHoyOk,
                'total' => $creadorHoy,
                'pct' => $sellaHoyOk * 100 / $creadorHoy,
            ] : null,
            'ayer' => $creadorAyer > 0 && $sellaAyer !== null ? [
                'ok' => $sellaAyerOk,
                'total' => $creadorAyer,
                'pct' => $sellaAyerOk * 100 / $creadorAyer,
            ] : null,
        ];
        $missing = $missingSella;
        $daysTip = 'Sella: hoy ' . number_format($sellaHoyOk) . '/' . number_format($creadorHoy)
            . ' juegos de la BD (Sella tiene ' . number_format((int) $coberturaSella['total']) . ')'
            . ' · ayer ' . ($sellaAyer !== null && $creadorAyer > 0
                ? number_format($sellaAyerOk) . '/' . number_format($creadorAyer)
                    . ' (Sella tenía ' . number_format((int) $sellaAyer['total']) . ')'
                : 'sin datos (archivo diario desde hoy)');
        $partes = [];
        foreach ($coberturaSella['bySport'] as $dep => $val) {
            $partes[] = $dep . ' ' . (int) $val['ok'] . '/' . (int) $val['total'];
        }
        $coberturaTip = 'Juegos del snapshot que ya existen en p2juegos (creados por producción): '
            . implode(' · ', $partes)
            . ($coberturaSella['sinEquipo'] > 0 ? ' · ' . (int) $coberturaSella['sinEquipo'] . ' juegos con equipos sin mapear' : '')
            . ($coberturaSella['ia'] > 0 ? ' · ' . (int) $coberturaSella['ia'] . ' juegos con nombre resuelto por IA' : '')
            . ' · Parley ' . (int) ($coberturaSella['parley_covered'] ?? 0) . '/' . (int) ($coberturaSella['parley_total'] ?? 0)
            . ' · snapshot ' . ($coberturaSella['age_s'] !== null ? gl_age((int) $coberturaSella['age_s'])['txt'] : 'sin fecha')
            . ' (' . $coberturaSella['source'] . ')';
    }

    $salud = match ($diagCls) {
        'ok' => ['cls' => 'ok', 'txt' => 'OK'],
        'warn' => ['cls' => 'warn', 'txt' => 'Revisar'],
        'bad' => ['cls' => 'bad', 'txt' => 'Falla'],
        default => ['cls' => 'muted', 'txt' => '—'],
    };

    $dictamen = 'NO APLICA';
    $dictamenCls = 'muted';
    if ($modo === 'Producción') {
        if ($nota >= 90) {
            $dictamen = 'APTO producción';
            $dictamenCls = 'ok';
        } elseif ($nota >= 60) {
            $dictamen = 'REVISAR';
            $dictamenCls = 'warn';
        } else {
            $dictamen = 'NO APTO';
            $dictamenCls = 'bad';
        }
    } elseif ($modo === 'Auditoría' || $modo === 'Solo auditoría') {
        if ($nota >= 60) {
            $dictamen = 'APTO auditoría';
            $dictamenCls = 'ok';
        } elseif ($nota >= 30) {
            $dictamen = 'REVISAR';
            $dictamenCls = 'warn';
        } else {
            $dictamen = 'NO APTO';
            $dictamenCls = 'bad';
        }
    }

    $si = [];
    $no = [];
    if ($it['tipo'] === 'Vista') {
        $no[] = 'No es generador';
    } elseif ($it['estado'] !== 'on') {
        $no[] = 'Archivo vacío';
    } elseif ($esOficial) {
        $si[] = 'Oficial (id1/id2)';
        $si[] = 'Alerta #10 activa';
        $si[] = 'Snapshot Parley.com.ve';
        $si[] = 'Cada ~' . number_format($cada ?? 5, 1) . ' min';
        $no[] = 'Depende de autosave.html';
        $no[] = 'Copia local en parseadores1 404';
    } elseif ($name === 'logros_sella_2027.php') {
        $si[] = 'Solo lectura';
        if ($sellaSessionInfo !== null && $sellaSessionInfo['remaining_s'] > 0) {
            $si[] = 'Sesión activa: ' . gl_span($sellaSessionInfo['age_s'])
                . ' · vence ' . gl_vet_from_utc($sellaSessionInfo['expiry_ts']) . ' VET';
        } elseif ($sellaSessionInfo === null) {
            $no[] = 'Sesión sin fecha de exportación: renueva en pc01';
        }
        $si[] = 'old.sellatuparley.com responde JSON';
        $si[] = 'Fútbol y hockey prioritarios habilitados';
        $no[] = 'No crea juegos (id2=' . $id2 . ')';
        if ($sellaSessionInfo !== null && $sellaSessionInfo['remaining_s'] <= 0) {
            $no[] = 'Sesión vencida: renueva en pc01';
        } elseif ($sellaSessionInfo !== null && $sellaSessionInfo['remaining_s'] < 86400) {
            $no[] = 'Renovar sesión: vence en ' . gl_span($sellaSessionInfo['remaining_s'])
                . ' (' . gl_vet_from_utc($sellaSessionInfo['expiry_ts']) . ' VET)';
        }
        $no[] = 'La ejecuta un timer, no la alerta de la BD';
        if ($coberturaSella['total'] > 0) {
            $no[] = (int) ($coberturaSella['total'] - $coberturaSella['ok']) . ' juegos del snapshot no están en la BD';
        }
    } elseif (str_contains(strtolower($name), 'sella')) {
        $no[] = 'byleague eliminada';
        $no[] = 'Requiere login viejo';
    } elseif (str_contains(strtolower($name), 'wining')) {
        $no[] = 'localhost 404';
        $no[] = 'Snapshot es Parley, no WiningBet';
    } elseif (str_contains(strtolower($name), 'wuao')) {
        $no[] = 'localhost 404';
        $no[] = 'Snapshot viejo';
    } elseif (str_contains(strtolower($name), 'parley')) {
        $no[] = 'URL parseadores1 404';
        $no[] = 'Duplicado del oficial';
    } else {
        $no[] = 'Sin diagnóstico';
    }

    $pageNames = [
        'logros_sella_2027.php' => 'logros_sella_2027_solo_visual.php',
    ];
    $pageName = $pageNames[strtolower($name)] ?? $name;

    $ranking[] = [
        'name' => $name,
        'page_name' => $pageName,
        'modo' => $modo,
        'nota' => $nota,
        'updates' => $updates,
        'juegos' => $juegos,
        'juegos_tip' => $juegosTip,
        'cobertura' => $cobertura,
        'cobertura_txt' => $coberturaTxt,
        'cobertura_src' => $coberturaSrc,
        'cobertura_tip' => $coberturaTip,
        'days' => $days,
        'days_tip' => $daysTip,
        'missing' => $missing,
        'cada' => $cada,
        'ultima' => $ultima,
        'salud' => $salud,
        'dictamen' => $dictamen,
        'dictamen_cls' => $dictamenCls,
        'si' => $si,
        'no' => $no,
    ];
}

// FacilitoBet sportbook: auditoria externa, no es un generador local.
$facOverall = is_array($facilito['overall'] ?? null) ? $facilito['overall'] : [];
$facTotal = (int) ($facOverall['total'] ?? 0);
$facCovered = (int) ($facOverall['covered'] ?? 0);
$facPct = (float) ($facOverall['pct'] ?? 0.0);
$facErrors = (int) ($facilito['errors'] ?? 0);
$facAge = null;
if (is_array($facilito) && !empty($facilito['updated_utc'])) {
    $facTs = strtotime((string) $facilito['updated_utc'] . ' UTC');
    if ($facTs !== false) {
        $facAge = max(0, time() - $facTs);
    }
}
$facHealth = ['cls' => 'bad', 'txt' => 'Sin datos'];
$facDictamen = 'NO APTO';
$facDictamenCls = 'bad';
if (is_array($facilito) && $facTotal > 0) {
    if ($facErrors === 0 && $facAge !== null && $facAge < 3600) {
        $facHealth = ['cls' => 'ok', 'txt' => 'OK'];
        $facDictamen = 'APTO auditoría';
        $facDictamenCls = 'ok';
    } elseif ($facAge !== null && $facAge < 86400) {
        $facHealth = ['cls' => 'warn', 'txt' => 'Revisar'];
        $facDictamen = 'REVISAR';
        $facDictamenCls = 'warn';
    } else {
        $facHealth = ['cls' => 'bad', 'txt' => 'Falla'];
    }
}
$facCobertura = is_array($facilito) && $facTodayTotal > 0
    ? ['ok' => $facTodayCovered, 'total' => $facTodayTotal, 'pct' => $facTodayPct, 'bySport' => [], 'sinEquipo' => 0, 'source' => 'facilito', 'age_s' => $facAge]
    : null;
$facCoberturaTxt = $facCobertura !== null ? number_format($facTodayPct, 1) . '%' : '—';
$facHoyOk = (int) $facParleyCovered;
$facAyerOk = $facAyer !== null ? (int) ($facAyer['parley_covered'] ?? 0) : 0;
$facDays = [
    'hoy' => $creadorHoy > 0 && $facCobertura !== null ? [
        'ok' => $facHoyOk,
        'total' => $creadorHoy,
        'pct' => $facHoyOk * 100 / $creadorHoy,
    ] : null,
    'ayer' => $creadorAyer > 0 && $facAyer !== null ? [
        'ok' => $facAyerOk,
        'total' => $creadorAyer,
        'pct' => $facAyerOk * 100 / $creadorAyer,
    ] : null,
];
$facCovBuilt = (int) ($facilito['built_at'] ?? 0);
$facCovAge = $facCovBuilt > 0 ? max(0, time() - $facCovBuilt) : null;
$facDaysTip = 'Facilito: hoy ' . number_format($facHoyOk) . '/' . number_format($creadorHoy)
    . ' juegos de la BD (Facilito tiene ' . number_format($facTodayTotal) . ')'
    . ' · ayer ' . ($facAyer !== null && $creadorAyer > 0
        ? number_format($facAyerOk) . '/' . number_format($creadorAyer)
            . ' (Facilito tenía ' . number_format((int) $facAyer['total']) . ')'
        : 'sin datos (archivo diario desde hoy)')
    . ($facCovAge !== null ? ' · cobertura ' . gl_age($facCovAge)['txt'] : '');
$facCoberturaTip = $facCobertura !== null
    ? $facDaysTip . ' · 3d ' . number_format($facCovered) . '/' . number_format($facTotal) . ' · Parley ' . number_format($facParleyCovered) . '/' . number_format($facParleyTotal) . ' · última corrida ' . ($facAge !== null ? gl_age($facAge)['txt'] : 'sin fecha')
    : 'Sin datos de cobertura de FacilitoBet.';
$ranking[] = [
    'name' => 'FacilitoBet sportbook',
    'page_name' => 'facilito_sportbook_solo_visual.php',
    'externo' => true,
    'modo' => 'Solo auditoría',
    'nota' => $facCobertura !== null ? 60 : 20,
    'updates' => null,
    'juegos' => $facCobertura !== null ? $facTodayTotal : null,
    'juegos_tip' => 'Hoy: ' . number_format($facTodayTotal) . ' · 3 días: ' . number_format($facTotal) . ' juegos auditados (no salen de p7histolg)',
    'cobertura' => $facCobertura,
    'cobertura_txt' => $facCoberturaTxt,
    'cobertura_src' => 'hoy Facilito',
    'cobertura_tip' => $facCoberturaTip,
    'days' => $facDays,
    'days_tip' => $facDaysTip,
    'missing' => $missingFacilito,
    'cada' => 15.0,
    'ultima' => $facAge !== null ? gl_age($facAge)['txt'] : 'sin datos',
    'salud' => $facHealth,
    'dictamen' => $facDictamen,
    'dictamen_cls' => $facDictamenCls,
    'si' => $facCobertura !== null
        ? ['Fuente pública Altenar', 'Solo lectura', 'Hoy ' . number_format($facParleyCovered) . '/' . number_format($creadorHoy) . ' en BD · Facilito ' . number_format($facTodayTotal), '3d ' . number_format($facCovered) . '/' . number_format($facTotal), 'Parley ' . number_format($facParleyCovered) . '/' . number_format($facParleyTotal)]
        : ['Fuente externa en parseadores2'],
    'no' => $facCobertura !== null
        ? ['No crea juegos', 'No escribe en p7histolg', 'Días futuros pendientes en Parley']
        : ['Sin datos de cobertura', 'Revisar parseadores2'],
];
usort($ranking, static fn(array $a, array $b): int => [$b['nota'], $a['name']] <=> [$a['nota'], $b['name']]);

?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Generador de logros · revisión rápida</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1120px; margin: 0 auto; padding: 22px 16px 40px; }
    h1 { font-size: 20px; margin: 0 0 2px; }
    h2 { font-size: 13px; margin: 22px 0 8px; color: #cfe0f7; }
    .sub { color: #8ba0bd; font-size: 12px; margin-bottom: 14px; }
    .fac-banner { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; background: linear-gradient(90deg, #0f766e, #7c3aed); color: #fff; text-decoration: none; border-radius: 11px; padding: 12px 16px; margin: 0 0 14px; box-shadow: 0 2px 8px rgba(0,0,0,.25); }
    .fac-banner:hover { filter: brightness(1.08); }
    .fac-banner .t { font-size: 15px; font-weight: 800; }
    .fac-banner .d { font-size: 12px; opacity: .95; }
    .fac-banner .a { font-size: 12px; font-weight: 700; white-space: nowrap; }
    .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 9px; margin: 12px 0 16px; }
    .card { background: #121c2e; border: 1px solid #1f2d45; border-radius: 11px; padding: 10px 12px; }
    .card .l { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .7px; }
    .card .v { font-size: 18px; font-weight: 700; margin-top: 3px; }
    .card .s { color: #8ba0bd; font-size: 11px; margin-top: 3px; }
    .card.big .v { font-size: 22px; }
    table { width: 100%; border-collapse: collapse; background: #121c2e; border: 1px solid #1f2d45; border-radius: 11px; overflow: hidden; }
    th, td { padding: 7px 9px; text-align: left; font-size: 12px; border-bottom: 1px solid #1b2940; vertical-align: top; }
    th { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .5px; }
    tr:last-child td { border-bottom: 0; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .ok { color: #4ade80; } .bad { color: #f87171; } .warn { color: #fbbf24; } .muted { color: #8ba0bd; }
    .pill { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 10px; font-weight: 700; text-transform: uppercase; border: 1px solid; }
    .pill-on { background: #0f2a1a; color: #4ade80; border-color: #1d4b31; }
    .pill-off { background: #3a1a1a; color: #f87171; border-color: #6b2f2f; }
    .pill-rev { background: #0f2a4a; color: #60a5fa; border-color: #1d4b7a; }
    .pill-oficial { background: #2a2410; color: #fbbf24; border-color: #6b5a1d; }
    .pill-creador { background: #1a2a10; color: #a3e635; border-color: #4a6b1d; }
    .fuente { color: #cfe0f7; font-weight: 600; }
    a.open { color: #60a5fa; text-decoration: none; white-space: nowrap; }
    a.open:hover { text-decoration: underline; }
    .scroll { overflow-x: auto; }
    .note { color: #8ba0bd; font-size: 12px; line-height: 1.55; margin-top: 12px; }
    .note b { color: #cfe0f7; }
    code { background: #0a1120; border: 1px solid #1c2a42; padding: 1px 5px; border-radius: 5px; font-size: 11px; }
    details { margin-top: 18px; }
    summary { cursor: pointer; color: #cfe0f7; font-size: 13px; font-weight: 700; padding: 7px 0; }
    .tools { display: flex; flex-wrap: wrap; gap: 7px; align-items: center; margin: 6px 0 10px; }
    input[type="search"] { flex: 1 1 220px; min-width: 180px; background: #101a2b; border: 1px solid #1f2d45; color: #e6edf7; border-radius: 8px; padding: 7px 10px; font-size: 12px; }
    .chip-btn { background: #101a2b; border: 1px solid #1f2d45; color: #8ba0bd; border-radius: 999px; padding: 5px 10px; font-size: 11px; font-weight: 600; cursor: pointer; }
    .chip-btn.active { background: #16233a; color: #e6edf7; border-color: #2c3f5e; }
    .count { color: #8ba0bd; font-size: 11px; margin-left: auto; }
    .tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 18px 0 10px; border-bottom: 1px solid #1f2d45; }
    .tab-btn { background: #101a2b; border: 1px solid #1f2d45; border-bottom: 0; color: #8ba0bd; border-radius: 9px 9px 0 0; padding: 9px 14px; font-size: 12px; font-weight: 700; cursor: pointer; }
    .tab-btn:hover { color: #cfe0f7; }
    .tab-btn.active { background: #121c2e; color: #e6edf7; border-color: #2c3f5e; }
    .tab-panel[hidden] { display: none; }
    .rank-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 8px; margin: 4px 0 10px; }
    .rank-best { font-size: 14px; }
    .rank-best .score { display: inline; font-size: 17px; }
    .score { font-size: 19px; font-weight: 800; font-variant-numeric: tabular-nums; line-height: 1.1; }
    .score.good { color: #4ade80; } .score.mid { color: #fbbf24; } .score.low { color: #fb923c; } .score.bad { color: #f87171; }
    .bar { height: 7px; width: 92px; background: #0b1220; border: 1px solid #1f2d45; border-radius: 999px; overflow: hidden; margin-top: 4px; }
    .bar > i { display: block; height: 100%; background: linear-gradient(90deg, #2563eb, #4ade80); }
    .rank td { vertical-align: top; }
    .rank .why { font-size: 11px; line-height: 1.45; }
    .rank .why span { display: block; }
    tr.hidden { display: none; }
    .ia-btn { background: #7c3aed; color: #fff; border: 0; border-radius: 7px; padding: 7px 12px; font-size: 12px; font-weight: 700; cursor: pointer; }
    .ia-btn:disabled { background: #4b5563; cursor: wait; }
    .ia-pill { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 10px; font-weight: 700; border: 1px solid; }
    .ia-ok { background: #0f2a1a; color: #4ade80; border-color: #1d4b31; }
    .ia-warn { background: #2a2410; color: #fbbf24; border-color: #6b5a1d; }
    .ia-bad { background: #3a1a1a; color: #f87171; border-color: #6b2f2f; }
    .ia-cand { font-size: 11px; line-height: 1.45; }
    .ia-cand b { color: #e6edf7; }
    .ia-result table { margin-top: 8px; }
    .ia-result pre { background: #0a1120; border: 1px solid #1c2a42; padding: 8px; border-radius: 6px; font-size: 10px; overflow: auto; }
    .cov-open { display:block; width:100%; margin:0; padding:0; border:0; background:none; color:inherit; font:inherit; text-align:left; cursor:pointer; }
    .cov-open:hover b { text-decoration:underline; }
    .cov-open:focus-visible { outline:1px solid #60a5fa; outline-offset:2px; border-radius:4px; }
    .modal[hidden] { display:none; }
    .modal { position:fixed; inset:0; z-index:9999; display:flex; align-items:center; justify-content:center; padding:18px; background:rgba(2,6,23,.78); }
    .modal-box { width:min(920px,100%); max-height:82vh; display:flex; flex-direction:column; background:#111a2b; border:1px solid #2a3b57; border-radius:12px; box-shadow:0 20px 60px rgba(0,0,0,.45); }
    .modal-head { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 14px; border-bottom:1px solid #1f2d45; }
    .modal-body { padding:12px 14px; overflow:auto; }
    .modal-body table { width:100%; border-collapse:collapse; }
    .modal-body th, .modal-body td { padding:6px 8px; border-bottom:1px solid #1b2940; text-align:left; font-size:12px; }
    .modal-body th { color:#8ba0bd; font-weight:600; }
    .modal-close { padding:0 4px; border:0; background:none; color:#e6edf7; font-size:22px; line-height:1; cursor:pointer; }
</style>
</head>
<body>
<div class="wrap">
    <h1>Generador de logros · revisión rápida</h1>
    <div class="sub">Solo lectura. Lo importante arriba; el inventario queda plegado.</div>

    <a class="fac-banner" href="#facilito">
        <span class="t">FacilitoBet · sportbook</span>
        <span class="d"><?= $facilito ? 'Hoy ' . number_format($facTodayPct, 1) . '% · ' . number_format($facTodayCovered) . '/' . number_format($facTodayTotal) . ' · 3d ' . number_format((float) ($facilito['overall']['pct'] ?? 0), 1) . '% · ' . number_format((int) ($facilito['overall']['covered'] ?? 0)) . '/' . number_format((int) ($facilito['overall']['total'] ?? 0)) . ' · Parley ' . number_format($facParleyCovered) . '/' . number_format($facParleyTotal) : 'Sin datos de cobertura' ?></span>
        <span class="a">Ver auditoría →</span>
    </a>

    <div class="cards">
        <a class="card" href="#facilito" style="text-decoration:none;color:inherit">
            <div class="l">FacilitoBet · Hoy en Parley</div>
            <div class="v"><?= $facilito ? number_format($facTodayPct, 1) . '%' : '—' ?></div>
            <div class="s"><?= $facilito ? '3d ' . number_format((float) ($facilito['overall']['pct'] ?? 0), 1) . '% · ' . number_format((int) ($facilito['overall']['covered'] ?? 0)) . '/' . number_format((int) ($facilito['overall']['total'] ?? 0)) . ' · Parley ' . number_format($facParleyCovered) . '/' . number_format($facParleyTotal) : 'sin datos' ?></div>
        </a>
        <div class="card big">
            <div class="l">Última corrida</div>
            <div class="v"><?= gl_h($lastRunTime) ?> <span class="muted" style="font-size:12px">VET</span></div>
            <div class="s">
                <?php if (is_array($lastRun)): ?>
                    <span class="pill pill-on"><?= number_format((int) $lastRun['total']) ?> logros</span>
                    <?= gl_h($lastRunLabel) ?>
                    · <span class="<?= gl_h($lastRunAge['cls']) ?>"><?= gl_h($lastRunAge['txt']) ?></span>
                    · <?= gl_h($lastRunActor['txt']) ?>
                <?php else: ?>
                    <span class="muted">sin datos</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="card"><div class="l">Generando logros</div><div class="v"><?= gl_h($label1) ?></div><div class="s"><?= gl_h($generadorOficial !== '' ? $generadorOficial : '—') ?></div></div>
        <div class="card"><div class="l">Creando juegos</div><div class="v"><?= gl_h($label2) ?></div><div class="s"><?= gl_h($creadorOficial !== '' ? $creadorOficial : '—') ?></div></div>
        <div class="card"><div class="l">Logros hoy</div><div class="v"><?= number_format($p3hoy) ?></div><div class="s">programados para hoy</div></div>
        <div class="card"><div class="l">Actualizados hoy</div><div class="v"><?= number_format($p3actualHoy) ?></div><div class="s">filas tocadas por el generador</div></div>
        <div class="card"><div class="l">p2juegos hoy</div><div class="v"><?= number_format($p2hoy) ?></div><div class="s"><?= number_format($p1total) ?> equipos mapeados</div></div>
        <div class="card"><div class="l">Scripts OK / falla</div><div class="v"><span class="ok"><?= (int) $diagOk ?></span> / <span class="bad"><?= (int) $diagBad ?></span></div><div class="s">según fuente y sesión</div></div>
    </div>

    <?php if ($ranking !== []): $best = $ranking[0]; ?>
    <h2>Ranking de generadores · últimos 3 días</h2>
    <div class="rank-head">
        <div class="rank-best">
            Mejor ahora: <b><?= gl_h($best['page_name'] ?? $best['name']) ?></b>
            <span class="score <?= $best['nota'] >= 85 ? 'good' : ($best['nota'] >= 60 ? 'mid' : ($best['nota'] >= 30 ? 'low' : 'bad')) ?>"><?= (int) $best['nota'] ?>/100</span>
            <span class="muted">· <?= gl_h(implode('; ', $best['si'])) ?></span>
        </div>
        <div class="muted">
            Ventana: <?= gl_h(gl_vet_full(gl_vet_ts((string) ($rank3d['desde'] ?? '')))) ?> → <?= gl_h(gl_vet_full(gl_vet_ts((string) ($rank3d['hasta'] ?? '')))) ?> VET
            · <?= number_format((int) ($rank3d['updates'] ?? 0)) ?> actualizaciones · <?= number_format((int) ($rank3d['juegos'] ?? 0)) ?> juegos
        </div>
    </div>
    <div class="scroll">
    <table class="rank">
        <tr>
            <th>#</th><th>Generador</th><th>Modo</th><th>Nota</th>
            <th class="num">Actualiz. 3 d</th><th class="num">Juegos</th><th class="num" title="Hoy y ayer: juegos de la BD del día que también están en esta página / total de juegos de la BD de ese día.">Ya en sistema</th><th class="num">Cada</th>
            <th>Última</th><th>Salud</th><th>Dictamen</th><th>Por qué usarlo</th><th>Por qué no</th>
        </tr>
        <?php foreach ($ranking as $i => $r): ?>
            <?php $scoreCls = $r['nota'] >= 85 ? 'good' : ($r['nota'] >= 60 ? 'mid' : ($r['nota'] >= 30 ? 'low' : 'bad')); ?>
            <tr>
                <td class="num"><?= $i + 1 ?></td>
                <td class="file"><b title="<?= gl_h($r['name']) ?>"><?= gl_h($r['page_name'] ?? $r['name']) ?></b><?php if (!empty($r['externo'])): ?> <span class="pill pill-rev">externo</span><?php endif; ?></td>
                <td><span class="pill <?= gl_h(gl_modo_pill($r['modo'])) ?>"><?= gl_h($r['modo']) ?></span></td>
                <td>
                    <div class="score <?= $scoreCls ?>"><?= (int) $r['nota'] ?></div>
                    <div class="bar"><i style="width: <?= (int) $r['nota'] ?>%"></i></div>
                </td>
                <td class="num"><?= $r['updates'] === null ? '<span class="muted">—</span>' : number_format((int) $r['updates']) ?></td>
                <td class="num"<?= !empty($r['juegos_tip']) ? ' title="' . gl_h($r['juegos_tip']) . '"' : '' ?>><?= $r['juegos'] === null ? '<span class="muted">—</span>' : number_format((int) $r['juegos']) ?></td>
                <td class="num">
                    <?php if (is_array($r['days'] ?? null)): ?>
                        <?php
                        $hoyCov = is_array($r['days']['hoy'] ?? null) ? $r['days']['hoy'] : null;
                        $ayerCov = is_array($r['days']['ayer'] ?? null) ? $r['days']['ayer'] : null;
                        $pct = $hoyCov !== null ? (float) $hoyCov['pct'] : 0.0;
                        $tip = (string) (($r['days_tip'] ?? '') !== '' ? $r['days_tip'] : $r['cobertura_tip']);
                        $missingCount = is_array($r['missing'] ?? null) ? count($r['missing']) : null;
                        $hoyTotal = $hoyCov !== null ? (int) $hoyCov['total'] : 0;
                        $covTitle = ($r['page_name'] ?? $r['name']) . ' · Hoy · faltan '
                            . ($missingCount === null ? '?' : $missingCount) . ' de ' . number_format($hoyTotal);
                        $covMissing = is_array($r['missing'] ?? null)
                            ? json_encode($r['missing'], JSON_UNESCAPED_UNICODE)
                            : 'null';
                        if (!is_string($covMissing)) {
                            $covMissing = 'null';
                        }
                        ?>
                        <div class="<?= $pct >= 80 ? 'ok' : ($pct >= 40 ? 'warn' : 'bad') ?>" title="<?= gl_h($tip) ?>">
                            <button type="button" class="cov-open" title="Ver los juegos que faltan"
                                data-cov-title="<?= gl_h($covTitle) ?>"
                                data-cov-missing="<?= gl_h($covMissing) ?>">
                                <span class="muted">Hoy</span>
                                <?php if (is_array($hoyCov) && (int) $hoyCov['total'] > 0): ?>
                                    <b><?= number_format((int) $hoyCov['ok']) ?>/<?= number_format((int) $hoyCov['total']) ?></b>
                                    <span class="muted" style="font-size:10px"><?= number_format((float) $hoyCov['pct'], 1) ?>%</span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </button>
                            <div>
                                <span class="muted">Ayer</span>
                                <?php if (is_array($ayerCov) && (int) $ayerCov['total'] > 0): ?>
                                    <b><?= number_format((int) $ayerCov['ok']) ?>/<?= number_format((int) $ayerCov['total']) ?></b>
                                    <span class="muted" style="font-size:10px"><?= number_format((float) $ayerCov['pct'], 1) ?>%</span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php elseif (is_array($r['cobertura'])): ?>
                        <?php $pct = (float) $r['cobertura']['pct']; ?>
                        <div class="<?= $pct >= 80 ? 'ok' : ($pct >= 40 ? 'warn' : 'bad') ?>" title="<?= gl_h($r['cobertura_tip']) ?>">
                            <b><?= number_format((int) $r['cobertura']['ok']) ?>/<?= number_format((int) $r['cobertura']['total']) ?></b>
                            <div class="muted" style="font-size:10px">
                                <?= gl_h($r['cobertura_txt']) ?><?php if (($r['cobertura_src'] ?? '') !== ''): ?> · <?= gl_h($r['cobertura_src']) ?><?php endif; ?>
                            </div>
                        </div>
                    <?php else: ?>
                        <span class="muted" title="<?= gl_h($r['cobertura_tip']) ?>">—</span>
                    <?php endif; ?>
                </td>
                <td class="num"><?= $r['cada'] === null ? '<span class="muted">—</span>' : number_format((float) $r['cada'], 1) . ' min' ?></td>
                <td class="muted"><?= gl_h($r['ultima']) ?></td>
                <td class="<?= gl_h($r['salud']['cls']) ?>"><?= gl_h($r['salud']['txt']) ?></td>
                <td class="<?= gl_h($r['dictamen_cls']) ?>"><b><?= gl_h($r['dictamen']) ?></b></td>
                <td class="why"><?php foreach ($r['si'] as $x): ?><span>✔ <?= gl_h($x) ?></span><?php endforeach; ?></td>
                <td class="why"><?php foreach ($r['no'] as $x): ?><span>✖ <?= gl_h($x) ?></span><?php endforeach; ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="note">
        <b>Nota 0–100</b> comparativa: 40 modo, 30 diagnóstico/fuente, 10 oficial, 20 frescura.
        El volumen de 3 días solo se atribuye al generador en producción; la BD no guarda el origen por fila.
        Ventana en VET.
        FacilitoBet sportbook es una auditoría externa: “Juegos” son juegos auditados y “Actualiz. 3 d” no aplica.<br>
        En Sella 2027, <b>Última</b> es la edad de la última corrida (snapshot), no la edad de la sesión;
        la sesión de pc01 se muestra aparte con su vencimiento (7 días desde <code>exported_at</code>).<br>
        <b>Ya en sistema</b>: de los juegos de la BD de ese día, cuántos también están en esta página / total de juegos de la BD. El denominador es el mismo en todas las filas: el total de la BD de ese día. Muestra <b>Hoy</b> y <b>Ayer</b> (días VET).
        Sella y Facilito guardan un archivo diario desde hoy, por eso <b>Ayer</b> mostrará datos a partir de mañana.<br>
        <b>Juegos</b> es el total propio de cada página (producción, Facilito o snapshot Sella); <b>Actualiz. 3 d</b> sigue midiendo la ventana de 3 días.<br>
        Se compara por par de equipos (±3 h) y por deporte; la hora de Sella (VET) se convierte a HST (−6 h).
        Un porcentaje bajo no es falla del script: puede significar que producción no ofrece esa liga o que aún no ha creado los juegos de hoy.
    </div>
    <?php endif; ?>

    <h2>Resumen</h2>
    <div class="scroll">
    <table>
        <tr><th>Dato</th><th>Valor</th></tr>
        <tr>
            <td class="fuente">Último logro entregado</td>
            <td>
                <?php if ($lastDelivered): ?>
                    <b><?= gl_h(gl_vet_full($lastDeliveredVet)) ?> VET</b>
                    <span class="<?= gl_h($lastAge['cls']) ?>">(<?= gl_h($lastAge['txt']) ?>)</span>
                    · juego <b><?= (int) $lastDelivered['idjuegop3'] ?></b>
                    · logro <b><?= gl_h((string) $lastDelivered['logrop3']) ?></b>
                    · programado <?= gl_h(gl_vet_full($lastDeliveredProgVet)) ?> VET
                    · <span class="<?= (int) $lastDelivered['actxp3'] === 1 ? 'ok' : 'muted' ?>"><?= (int) $lastDelivered['actxp3'] === 1 ? 'usado' : 'no usado' ?></span>
                <?php else: ?>
                    <span class="muted">Sin entregas en los últimos 7 días</span>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <td class="fuente">Ejecutor actual</td>
            <td>
                <b><?= gl_h($generadorOficial !== '' ? $generadorOficial : '—') ?></b>
                <?php if (is_array($ejecutor)): ?>
                    · <?= gl_h($ejecutorTxt) ?>
                <?php else: ?>
                    · <span class="muted">sin alerta asociada</span>
                <?php endif; ?>
            </td>
        </tr>
        <tr><td class="fuente">Último logro programado</td><td><b><?= gl_h(gl_vet_full($p3maxProgramadoVet)) ?> VET</b></td></tr>
        <tr>
            <td class="fuente">Frecuencia de actualización</td>
            <td>
                <?php if ($avgRecent !== null): ?>
                    cada <b>~<?= number_format($avgRecent / 60, 1) ?> min</b>
                    <span class="muted">(últimas <?= count($recentIntervals) ?> corridas)</span>
                    · mediana <?= number_format(($medRecent ?? 0) / 60, 1) ?> min
                    · mínimo <?= number_format(($minRecent ?? 0) / 60, 1) ?> / máximo <?= number_format(($maxRecent ?? 0) / 60, 1) ?> min
                    · ventana <?= count($runIntervals) ?> intervalos
                <?php else: ?>
                    <span class="muted">—</span>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <td class="fuente">Modos</td>
            <td>
                <b class="ok"><?= (int) $modoProd ?></b> producción ·
                <b class="conn"><?= (int) $modoAud ?></b> auditoría ·
                <b class="warn"><?= (int) $modoSolo ?></b> solo auditoría
            </td>
        </tr>
        <tr><td class="fuente">Logros hoy / actualizados hoy / total</td><td><b><?= number_format($p3hoy) ?></b> / <b><?= number_format($p3actualHoy) ?></b> / <?= number_format($p3total) ?></td></tr>
        <tr><td class="fuente">Links de Sella (id 3)</td><td><b><?= number_format($linksCount) ?></b> caracteres</td></tr>
        <tr>
            <td class="fuente">Cookie Sella</td>
            <td>
                <b><?= count($cookieNames) ?></b> cookies
                <?php if ($cfAge !== null): ?> · cf_clearance <span class="<?= gl_h($cfAgeCls) ?>"><?= gl_h($cfAgeTxt) ?></span><?php else: ?> · <span class="muted">sin cf_clearance</span><?php endif; ?>
                <?php if (is_array($sellaCookie) && (int) $sellaCookie['errorcookie'] === 1): ?> · <span class="bad">marcada con error</span><?php endif; ?>
                <br><span class="muted"><?= $cookieNames === [] ? 'Sin cookie guardada' : gl_h(implode(', ', $cookieNames)) ?></span>
            </td>
        </tr>
        <tr>
            <td class="fuente">Sella 2027</td>
            <td>
                <?php if (!$sellaCfg): ?>
                    <span class="muted">Sin configuración local</span>
                <?php elseif ($sellaReadonly): ?>
                    <span class="pill pill-rev">solo lectura</span>
                <?php else: ?>
                    <span class="pill pill-on">escritura</span>
                <?php endif; ?>
                · proxy <?= $sellaProxyOn ? '<span class="ok">activo</span> <span class="muted">' . gl_h($sellaProxyUrl) . '</span>' : '<span class="muted">desactivado</span>' ?>
                <?php if (is_array($sellaSession)): ?>
                    · sesión <span class="ok"><?= count($sellaSessionNames) ?> cookies</span>
                    <?php if ($sellaSessionInfo !== null): ?>
                        · exportada <?= gl_h(gl_vet_from_utc($sellaSessionInfo['exported_ts'], false)) ?>
                        · vence
                        <span class="<?= $sellaSessionInfo['remaining_s'] <= 0 ? 'bad' : ($sellaSessionInfo['remaining_s'] < 86400 ? 'warn' : 'ok') ?>"><?= gl_h(gl_vet_from_utc($sellaSessionInfo['expiry_ts'])) ?> VET</span>
                        <span class="muted">(<?= gl_h($sellaSessionInfo['remaining_s'] > 0 ? 'en ' . gl_span($sellaSessionInfo['remaining_s']) : 'vencida hace ' . gl_span(abs($sellaSessionInfo['remaining_s']))) ?>)</span>
                    <?php else: ?>
                        · <span class="warn">sin fecha de exportación</span>
                    <?php endif; ?>
                <?php else: ?>
                    · sesión <span class="warn">sin archivo</span>
                <?php endif; ?>
                · <a class="open" href="/logros/logros_sella_2027.php?diag=1" target="_blank" rel="noopener">diagnóstico</a>
                <?php if ($sellaCfgError !== ''): ?> · <span class="bad"><?= gl_h($sellaCfgError) ?></span><?php endif; ?>
            </td>
        </tr>
    </table>
    </div>

    <span id="facilito"></span>
    <div class="tabs">
        <button type="button" class="tab-btn active" data-tab="corridas">Últimas 100 corridas (<?= count($runs) ?>)</button>
        <button type="button" class="tab-btn" data-tab="inventario">Inventario de generadores (<?= count($items) ?>)</button>
        <button type="button" class="tab-btn" data-tab="ia">IA · equipos<?= $iaAdmin ? ' (' . (int) $iaTotal . ')' : '' ?></button>
        <button type="button" class="tab-btn" data-tab="facilito">Facilito<?= $facilito ? ' (' . number_format((int) ($facilito['overall']['total'] ?? 0)) . ')' : '' ?></button>
    </div>
    <div class="tab-panel" id="tab-corridas">
    <h2>Últimas 100 corridas (agrupadas)</h2>
    <div class="scroll" style="max-height:560px; overflow-y:auto;">
    <table>
        <tr><th>Inicio (VET)</th><th>Fin (VET)</th><th class="num">Duración</th><th class="num">Logros</th><th>Juegos</th><th class="num">Cada</th><th>Quién lo hizo</th></tr>
        <?php if ($runs === []): ?>
            <tr><td colspan="7" class="muted">Sin corridas en el periodo.</td></tr>
        <?php endif; ?>
        <?php foreach ($runs as $r): $actor = gl_actor_run($r); $cada = $cadaByIni[$r['ini']] ?? null; $iniTs = gl_vet_ts((string) $r['ini']); $finTs = gl_vet_ts((string) $r['fin']); $dur = ($iniTs !== null && $finTs !== null) ? max(0, $finTs - $iniTs) : 0; $label = gl_vet_label($iniTs, $todayVet, $yesterdayVet); ?>
            <tr>
                <td><b><?= gl_h($label) ?> <?= gl_h(gl_vet_time($iniTs)) ?></b></td>
                <td class="muted"><?= gl_h(gl_vet_time($finTs)) ?></td>
                <td class="num"><?= (int) $dur ?> s</td>
                <td class="num"><b><?= number_format((int) $r['total']) ?></b></td>
                <td class="muted"><?= (int) $r['min_j'] ?>–<?= (int) $r['max_j'] ?></td>
                <td class="num"><?= $cada === null ? '—' : number_format($cada / 60, 1) . ' min' ?></td>
                <td class="<?= gl_h($actor['cls']) ?>"><?= gl_h($actor['txt']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="note">
        Cada fila es una <b>corrida</b>: segundos consecutivos con actualizaciones (gap ≤ 30 s).
        <b>Horas en VET</b> (la BD está en HST; VET = HST + 6 h).
        <b>Logros</b> = actualizaciones registradas en <code>p7histolg</code> durante esa corrida; un mismo logro puede aparecer más de una vez si cambió varias veces.
        <b>Quién lo hizo</b> se deduce por el patrón de horario del cron/alerta (la BD no guarda el origen por fila).
    </div>
    </div><!-- /tab-corridas -->

    <div class="tab-panel" id="tab-inventario" hidden>
    <h2>Inventario de generadores (<?= count($items) ?>)</h2>
        <div class="tools">
            <input type="search" id="q" placeholder="Buscar por nombre o fuente…" autocomplete="off">
            <button type="button" class="chip-btn active" data-fuente="">Todas</button>
            <?php
            $fuentes = [];
            foreach ($items as $it) {
                $fuentes[$it['fuente']] = ($fuentes[$it['fuente']] ?? 0) + 1;
            }
            ksort($fuentes);
            foreach ($fuentes as $f => $n): ?>
                <button type="button" class="chip-btn" data-fuente="<?= gl_h($f) ?>"><?= gl_h($f) ?> (<?= (int) $n ?>)</button>
            <?php endforeach; ?>
            <span class="count" id="count"><?= count($items) ?> generadores</span>
        </div>
        <div class="tools">
            <button type="button" class="chip-btn active" data-modo="">Todos los modos</button>
            <button type="button" class="chip-btn" data-modo="Producción">Producción (<?= (int) $modoProd ?>)</button>
            <button type="button" class="chip-btn" data-modo="Auditoría">Auditoría (<?= (int) $modoAud ?>)</button>
            <button type="button" class="chip-btn" data-modo="Solo auditoría">Solo auditoría (<?= (int) $modoSolo ?>)</button>
        </div>
        <div class="scroll">
        <table id="tabla">
            <tr><th>Generador</th><th>Fuente</th><th>Modo</th><th>Fuente de datos</th><th>Diagnóstico</th><th>Estado</th><th>Modificado</th><th></th></tr>
            <?php foreach ($items as $it): ?>
                <tr data-fuente="<?= gl_h($it['fuente']) ?>" data-modo="<?= gl_h($it['modo']['txt']) ?>" data-buscar="<?= gl_h(strtolower($it['name'] . ' ' . $it['fuente'] . ' ' . $it['modo']['txt'])) ?>">
                    <td class="fuente"><?= gl_h($it['name']) ?>
                        <?php if ($it['name'] === $generadorOficial): ?> <span class="pill pill-oficial">genera</span><?php endif; ?>
                        <?php if ($it['name'] === $creadorOficial): ?> <span class="pill pill-creador">crea</span><?php endif; ?>
                    </td>
                    <td><?= gl_h($it['fuente']) ?> <span class="muted">· <?= gl_h($it['tipo']) ?></span></td>
                    <td><span class="pill <?= gl_h(gl_modo_pill($it['modo']['txt'])) ?>"><?= gl_h($it['modo']['txt']) ?></span></td>
                    <td class="muted" style="max-width:280px; word-break:break-all" title="<?= gl_h((string) $it['fuente_datos']) ?>">
                        <?= $it['fuente_datos'] !== '' ? gl_h(strlen($it['fuente_datos']) > 80 ? substr($it['fuente_datos'], 0, 80) . '…' : $it['fuente_datos']) : '—' ?>
                    </td>
                    <td class="<?= gl_h($it['diag']['cls']) ?>" style="max-width:260px" title="<?= gl_h($it['diag']['tip']) ?>"><?= gl_h($it['diag']['txt']) ?></td>
                    <td><span class="pill <?= $it['estado'] === 'on' ? 'pill-on' : 'pill-off' ?>"><?= gl_h($it['estado_label']) ?></span></td>
                    <td class="muted"><?= $it['mtime'] > 0 ? date('Y-m-d H:i', $it['mtime']) : '—' ?></td>
                    <td><a class="open" href="<?= gl_h($it['url']) ?>" target="_blank" rel="noopener">Abrir →</a></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </div><!-- /tab-inventario -->

    <div class="tab-panel" id="tab-ia" hidden>
    <h2>IA · equipos</h2>
    <?php if (!$iaAdmin): ?>
        <div class="card" style="max-width:760px">
            Inicia sesión en <a class="open" href="/admin/">Admin</a> para resolver nombres con IA.
            El consumo y el historial están en <a class="open" href="/admin/ia_uso_lista.php">USO IA</a>.
        </div>
    <?php elseif ($iaTotal === 0): ?>
        <div class="card" style="max-width:760px">No hay nombres sin mapear con el snapshot actual.</div>
    <?php else: ?>
        <div class="note" style="margin-top:0">
            La IA solo se ejecuta al pulsar el botón. Máximo <b>10 nombres por lote</b>; los resultados quedan en caché.
            Confianza &lt; 0.95 queda como sugerencia para aprobar o rechazar.
        </div>
        <div class="cards">
            <div class="card"><div class="l">Sin mapear</div><div class="v"><?= (int) $iaTotal ?></div><div class="s">nombres</div></div>
            <div class="card"><div class="l">Con candidatos</div><div class="v"><?= (int) $iaConCands ?></div><div class="s">producción o catálogo</div></div>
            <div class="card"><div class="l">Modelo</div><div class="v" style="font-size:14px">DeepSeek V4.1 Flash</div><div class="s">solo bajo demanda</div></div>
            <div class="card"><div class="l">Consumo / historial</div><div class="v" style="font-size:14px"><a class="open" href="/admin/ia_uso_lista.php">Ver en Admin</a></div><div class="s">quién y cuándo</div></div>
        </div>
        <div class="tools">
            <button type="button" class="chip-btn" id="ia-sel10">Seleccionar 10</button>
            <button type="button" class="chip-btn" id="ia-clear">Limpiar</button>
            <button type="button" class="ia-btn" id="ia-btn">Resolver seleccionados con IA</button>
        </div>
        <div class="scroll" style="max-height:520px; overflow-y:auto;">
        <table>
            <tr><th></th><th>Nombre Sella</th><th>Deporte</th><th class="num">Juegos</th><th>Candidatos</th><th>Caché / estado</th></tr>
            <?php foreach (array_slice($iaFaltan, 0, 120, true) as $i => $f): ?>
                <?php
                    $cands = $iaCands[$i] ?? [];
                    $ce = $iaCache[$f['deporte'] . '|' . $f['norm']] ?? null;
                ?>
                <tr>
                    <td><?php if ($cands !== []): ?><input type="checkbox" name="ia-sel" data-nombre="<?= gl_h($f['nombre']) ?>" data-deporte="<?= gl_h($f['deporte']) ?>" /><?php else: ?><span class="muted">—</span><?php endif; ?></td>
                    <td><b><?= gl_h($f['nombre']) ?></b><div class="muted"><?= gl_h($f['norm']) ?></div></td>
                    <td><?= gl_h($f['deporte_nombre']) ?> <span class="muted">(<?= gl_h($f['deporte']) ?>)</span></td>
                    <td class="num"><?= (int) $f['juegos'] ?></td>
                    <td class="ia-cand">
                        <?php if ($cands === []): ?>
                            <span class="bad">Sin candidatos</span>
                        <?php else: ?>
                            <?php foreach (array_slice($cands, 0, 4) as $c): ?>
                                <div><b>#<?= (int) $c['id'] ?></b> <?= gl_h($c['nombre']) ?> <span class="muted">(<?= gl_h((string) $c['pct']) ?>%)</span></div>
                            <?php endforeach; ?>
                            <?php if (count($cands) > 4): ?><div class="muted">+<?= count($cands) - 4 ?> más…</div><?php endif; ?>
                            <div class="muted">fuente: <?= gl_h($iaFuentes[$i] ?? '') ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!is_array($ce)): ?>
                            <span class="muted">—</span>
                        <?php elseif (in_array(($ce['estado'] ?? ''), ['sin_match', 'rechazado'], true)): ?>
                            <span class="ia-pill ia-bad"><?= gl_h(($ce['estado'] ?? '') === 'sin_match' ? 'sin coincidencia' : 'rechazado') ?></span>
                            <form method="post" action="admin/ia_cache_accion.php" style="display:inline; margin-left:4px">
                                <input type="hidden" name="csrf" value="<?= gl_h($iaCsrf) ?>" />
                                <input type="hidden" name="id" value="<?= (int) $ce['id'] ?>" />
                                <input type="hidden" name="accion" value="borrar" />
                                <button type="submit" class="chip-btn">Reintentar</button>
                            </form>
                        <?php elseif (($ce['estado'] ?? '') === 'sugerido'): ?>
                            <span class="ia-pill ia-warn">sugerido #<?= (int) $ce['id_p1equipo'] ?> · <?= gl_h(number_format((float) $ce['confianza'], 2)) ?></span>
                            <div style="margin-top:4px">
                                <form method="post" action="admin/ia_cache_accion.php" style="display:inline">
                                    <input type="hidden" name="csrf" value="<?= gl_h($iaCsrf) ?>" />
                                    <input type="hidden" name="id" value="<?= (int) $ce['id'] ?>" />
                                    <input type="hidden" name="accion" value="aprobar" />
                                    <button type="submit" class="chip-btn">Aprobar</button>
                                </form>
                                <form method="post" action="admin/ia_cache_accion.php" style="display:inline">
                                    <input type="hidden" name="csrf" value="<?= gl_h($iaCsrf) ?>" />
                                    <input type="hidden" name="id" value="<?= (int) $ce['id'] ?>" />
                                    <input type="hidden" name="accion" value="rechazar" />
                                    <button type="submit" class="chip-btn">Rechazar</button>
                                </form>
                            </div>
                        <?php else: ?>
                            <span class="ia-pill ia-ok"><?= gl_h((string) $ce['estado']) ?> #<?= (int) $ce['id_p1equipo'] ?> · <?= gl_h(number_format((float) $ce['confianza'], 2)) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
        <?php if ($iaTotal > 120): ?><div class="note">Mostrando 120 de <?= (int) $iaTotal ?> nombres.</div><?php endif; ?>
        <div id="ia-resultado" class="ia-result"></div>
    <?php endif; ?>
    </div><!-- /tab-ia -->

    <div class="tab-panel" id="tab-facilito" hidden>
    <h2>FacilitoBet · sportbook</h2>
    <?php if (!$facilito): ?>
        <div class="card" style="max-width:760px">
            Sin datos de Facilito.
            <a class="open" href="https://parseadores2.us.to/logros/facilito_sportbook_solo_visual.php" target="_blank" rel="noopener">Ver panel en parseadores2</a>.
        </div>
    <?php else: ?>
        <?php
            $fOverall = is_array($facilito['overall'] ?? null) ? $facilito['overall'] : [];
            $fSports = is_array($facilito['by_sport'] ?? null) ? $facilito['by_sport'] : [];
            $fByDay = is_array($facilito['by_day'] ?? null) ? $facilito['by_day'] : [];
            usort($fSports, static fn(array $a, array $b): int => (int) ($b['total'] ?? 0) <=> (int) ($a['total'] ?? 0));
            $fUpdated = (string) ($facilito['updated'] ?? '');
            $fUpdatedUtc = (string) ($facilito['updated_utc'] ?? '');
            $fAge = null;
            if ($fUpdatedUtc !== '') {
                $fTs = strtotime($fUpdatedUtc . ' UTC');
                if ($fTs !== false) {
                    $fAge = max(0, time() - $fTs);
                }
            }
            $fPct = (float) ($fOverall['pct'] ?? 0);
        ?>
        <div class="cards">
            <div class="card"><div class="l">Hoy</div><div class="v <?= $facTodayPct >= 50 ? 'ok' : ($facTodayPct >= 20 ? 'warn' : 'bad') ?>"><?= number_format($facTodayPct, 1) ?>%</div><div class="s"><?= number_format($facTodayCovered) ?>/<?= number_format($facTodayTotal) ?> juegos</div></div>
            <div class="card"><div class="l">3 días</div><div class="v <?= $fPct >= 50 ? 'ok' : ($fPct >= 20 ? 'warn' : 'bad') ?>"><?= number_format($fPct, 1) ?>%</div><div class="s"><?= number_format((int) ($fOverall['covered'] ?? 0)) ?>/<?= number_format((int) ($fOverall['total'] ?? 0)) ?> juegos</div></div>
            <div class="card"><div class="l">Parley en ventana</div><div class="v"><?= number_format($facParleyCovered) ?>/<?= number_format($facParleyTotal) ?></div><div class="s"><?= number_format($facParleyPct, 1) ?>% de Parley está en Facilito</div></div>
            <div class="card"><div class="l">Última corrida</div><div class="v"><?= gl_h($fUpdated) ?></div><div class="s"><?= $fAge !== null ? gl_h(gl_age($fAge)['txt']) : '—' ?> · VET</div></div>
            <div class="card"><div class="l">Ligas / páginas</div><div class="v"><?= number_format((int) ($facilito['leagues'] ?? 0)) ?> / <?= number_format((int) ($facilito['pages'] ?? 0)) ?></div><div class="s"><?= number_format((int) ($facilito['errors'] ?? 0)) ?> errores</div></div>
        </div>
        <div class="scroll">
        <table>
            <tr><th>Día</th><th class="num">Juegos</th><th class="num">Cubiertos</th><th class="num">No cubiertos</th><th class="num">%</th></tr>
            <?php foreach ($fByDay as $d): $t = (int) ($d['total'] ?? 0); $c = (int) ($d['covered'] ?? 0); $p = $t > 0 ? $c * 100 / $t : 0.0; ?>
                <tr>
                    <td><?= gl_h((string) ($d['date'] ?? '')) ?></td>
                    <td class="num"><?= number_format($t) ?></td>
                    <td class="num ok"><?= number_format($c) ?></td>
                    <td class="num bad"><?= number_format($t - $c) ?></td>
                    <td class="num"><?= number_format($p, 1) ?>%</td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
        <div class="scroll" style="margin-top:10px">
        <table>
            <tr><th>Deporte</th><th class="num">Juegos</th><th class="num">Cubiertos</th><th class="num">No cubiertos</th><th class="num">%</th></tr>
            <?php foreach ($fSports as $s): $t = (int) ($s['total'] ?? 0); $c = (int) ($s['covered'] ?? 0); $p = $t > 0 ? $c * 100 / $t : 0.0; ?>
                <tr>
                    <td><?= gl_h((string) ($s['name'] ?? '')) ?></td>
                    <td class="num"><?= number_format($t) ?></td>
                    <td class="num ok"><?= number_format($c) ?></td>
                    <td class="num bad"><?= number_format($t - $c) ?></td>
                    <td class="num"><?= number_format($p, 1) ?>%</td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
        <div class="note">
            Hoy: <b><?= number_format($facTodayCovered) ?>/<?= number_format($facTodayTotal) ?></b>;
            3 días: <b><?= number_format((int) ($fOverall['covered'] ?? 0)) ?>/<?= number_format((int) ($fOverall['total'] ?? 0)) ?></b>;
            Parley: <b><?= number_format($facParleyCovered) ?>/<?= number_format($facParleyTotal) ?></b>.
            Los días futuros aparecen en 0 porque Parley todavía no ha creado esos juegos.
            El detalle juego por juego está en
            <a class="open" href="https://parseadores2.us.to/logros/facilito_sportbook_solo_visual.php" target="_blank" rel="noopener">el panel de Facilito en parseadores2</a>.
            Cobertura calculada en solo lectura contra <code>p2juegos</code>.
        </div>
    <?php endif; ?>
    </div><!-- /tab-facilito -->

    <div class="note">
        Panel oficial:
        <a class="open" href="https://ny7.undo.it/parley/adopcionesparley.php" target="_blank" rel="noopener">opciones parley</a> ·
        <a class="open" href="https://ny7.undo.it/parley/adpaprobar.php" target="_blank" rel="noopener">tickets por aprobar</a> ·
        <a class="open" href="https://ny7.undo.it/parley/adpreportejugadas.php" target="_blank" rel="noopener">reporte de jugadas</a>.
    </div>
</div>
<script>
(function () {
    var botones = Array.prototype.slice.call(document.querySelectorAll('.tab-btn'));
    var paneles = Array.prototype.slice.call(document.querySelectorAll('.tab-panel'));

    function activar(id) {
        botones.forEach(function (b) {
            b.classList.toggle('active', b.getAttribute('data-tab') === id);
        });
        paneles.forEach(function (p) {
            p.hidden = p.id !== 'tab-' + id;
        });
    }

    botones.forEach(function (b) {
        b.addEventListener('click', function () {
            var id = b.getAttribute('data-tab');
            activar(id);
            if (history.replaceState) {
                history.replaceState(null, '', '#' + id);
            } else {
                location.hash = id;
            }
        });
    });

    function activarHash() {
        var h = (location.hash || '').replace('#', '');
        activar(h === 'inventario' || h === 'ia' || h === 'facilito' ? h : 'corridas');
    }
    window.addEventListener('hashchange', activarHash);
    activarHash();
})();
</script>
<script>
(function () {
    var q = document.getElementById('q');
    var filas = Array.prototype.slice.call(document.querySelectorAll('#tabla tr[data-buscar]'));
    var botonesFuente = Array.prototype.slice.call(document.querySelectorAll('.chip-btn[data-fuente]'));
    var botonesModo = Array.prototype.slice.call(document.querySelectorAll('.chip-btn[data-modo]'));
    var contador = document.getElementById('count');
    var fuente = '';
    var modo = '';

    function aplicar() {
        var texto = (q.value || '').toLowerCase().trim();
        var visibles = 0;
        filas.forEach(function (fila) {
            var okFuente = fuente === '' || fila.getAttribute('data-fuente') === fuente;
            var okModo = modo === '' || fila.getAttribute('data-modo') === modo;
            var okTexto = texto === '' || (fila.getAttribute('data-buscar') || '').indexOf(texto) !== -1;
            var mostrar = okFuente && okModo && okTexto;
            fila.classList.toggle('hidden', !mostrar);
            if (mostrar) { visibles++; }
        });
        contador.textContent = visibles + ' generadores';
    }

    q.addEventListener('input', aplicar);
    botonesFuente.forEach(function (boton) {
        boton.addEventListener('click', function () {
            botonesFuente.forEach(function (b) { b.classList.remove('active'); });
            boton.classList.add('active');
            fuente = boton.getAttribute('data-fuente') || '';
            aplicar();
        });
    });
    botonesModo.forEach(function (boton) {
        boton.addEventListener('click', function () {
            botonesModo.forEach(function (b) { b.classList.remove('active'); });
            boton.classList.add('active');
            modo = boton.getAttribute('data-modo') || '';
            aplicar();
        });
    });
})();
</script>
<script>
(function () {
    var btn = document.getElementById('ia-btn');
    if (!btn) return;
    var csrf = <?= json_encode($iaCsrf) ?>;
    var result = document.getElementById('ia-resultado');

    function checks() {
        return Array.prototype.slice.call(document.querySelectorAll('input[name="ia-sel"]:checked'));
    }

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
        });
    }

    function render(data) {
        if (!result) return;
        if (!data || data.ok !== true) {
            result.innerHTML = '<div class="card bad" style="max-width:760px">' + esc((data && data.error) || 'Error de IA') + '</div>';
            return;
        }
        var rows = data.resultados || [];
        var html = '<h2>Resultado</h2><div class="scroll"><table>';
        html += '<tr><th>Nombre</th><th>Deporte</th><th class="num">ID</th><th class="num">Confianza</th><th>Estado</th><th>Caché</th></tr>';
        rows.forEach(function (r) {
            html += '<tr><td>' + esc(r.nombre) + '</td><td>' + esc(r.deporte) + '</td><td class="num">' + esc(r.id) + '</td><td class="num">' + esc(r.confianza) + '</td><td>' + esc(r.estado) + '</td><td>' + (r.cache ? 'sí' : 'no') + '</td></tr>';
        });
        html += '</table></div>';
        if (data.usage) {
            html += '<div class="note">Tokens: ' + esc(data.usage.total_tokens) + ' · costo: $' + esc(data.usage.costo_usd) + ' · allowance: $' + esc(data.usage.allowance_usd) + ' · finish: ' + esc(data.usage.finish_reason) + '</div>';
        }
        html += '<p><button type="button" class="chip-btn" onclick="location.reload()">Recargar para ver la caché</button></p>';
        result.innerHTML = html;
    }

    btn.addEventListener('click', function () {
        var sel = checks();
        if (sel.length === 0) { alert('Selecciona al menos un nombre.'); return; }
        if (sel.length > 10) { alert('Máximo 10 nombres por lote.'); return; }
        var equipos = sel.map(function (c) {
            return { nombre: c.getAttribute('data-nombre'), deporte: c.getAttribute('data-deporte') };
        });
        btn.disabled = true;
        btn.textContent = 'Consultando IA...';
        fetch('admin/ia_match_ajax.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ csrf: csrf, equipos: equipos })
        }).then(function (r) { return r.json(); }).then(function (data) {
            render(data);
        }).catch(function (e) {
            render({ ok: false, error: 'No se pudo contactar al gateway: ' + e });
        }).finally(function () {
            btn.disabled = false;
            btn.textContent = 'Resolver seleccionados con IA';
        });
    });

    var sel10 = document.getElementById('ia-sel10');
    if (sel10) {
        sel10.addEventListener('click', function () {
            var all = Array.prototype.slice.call(document.querySelectorAll('input[name="ia-sel"]'));
            all.forEach(function (c) { c.checked = false; });
            all.slice(0, 10).forEach(function (c) { c.checked = true; });
        });
    }
    var clear = document.getElementById('ia-clear');
    if (clear) {
        clear.addEventListener('click', function () {
            Array.prototype.slice.call(document.querySelectorAll('input[name="ia-sel"]')).forEach(function (c) { c.checked = false; });
        });
    }
})();
</script>
<div id="cov-modal" class="modal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="cov-modal-title">
        <div class="modal-head">
            <b id="cov-modal-title"></b>
            <button type="button" class="modal-close" id="cov-modal-close" aria-label="Cerrar">&times;</button>
        </div>
        <div class="modal-body" id="cov-modal-body"></div>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('cov-modal');
    if (!modal) return;
    var title = document.getElementById('cov-modal-title');
    var body = document.getElementById('cov-modal-body');
    var closeBtn = document.getElementById('cov-modal-close');
    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }
    function close() { modal.hidden = true; }
    function open(btn) {
        var raw = btn.getAttribute('data-cov-missing');
        var data = null;
        try { data = raw ? JSON.parse(raw) : null; } catch (e) { data = null; }
        title.textContent = btn.getAttribute('data-cov-title') || 'Juegos que faltan';
        if (data === null) {
            body.innerHTML = '<p class="muted">Sin detalle de esta cobertura.</p>';
        } else if (!data.length) {
            body.innerHTML = '<p class="muted">No falta ninguno.</p>';
        } else {
            var rows = data.map(function (g) {
                return '<tr><td>' + esc(g.time) + '</td><td>' + esc(g.sport) + '</td><td>' + esc(g.league)
                    + '</td><td><b>' + esc(g.t1) + '</b> vs <b>' + esc(g.t2) + '</b></td></tr>';
            }).join('');
            body.innerHTML = '<div class="scroll"><table><thead><tr><th>Hora VET</th><th>Deporte</th><th>Liga</th><th>Partido</th></tr></thead><tbody>'
                + rows + '</tbody></table></div>';
        }
        modal.hidden = false;
    }
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.cov-open') : null;
        if (btn) open(btn);
    });
    if (closeBtn) closeBtn.addEventListener('click', close);
    modal.addEventListener('click', function (e) { if (e.target === modal) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) close(); });
})();
</script>
</body>
</html>
