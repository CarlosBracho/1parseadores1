<?php

declare(strict_types=1);

/**
 * MelBet - AUDITORIA de cierres de carreras de caballos (solo lectura).
 *
 * - Web:  https://parseadores1.us.to/includes/melbet.php
 * - CLI:  php includes/melbet.php --once     (una pasada)
 *         php includes/melbet.php --daemon   (bucle cada 8 s, para systemd)
 *         php includes/melbet.php --status   (resumen por consola)
 *
 * Fuente: API JSON de MelBet (accesible solo desde IPs de Venezuela, por eso
 * se usa el pool de PCs de includes/proxy_pool.php, igual que RaceBets).
 *
 *   GET service-api/main-line-feed/v3/games1x2   (carreras por salir)
 *   GET service-api/main-live-feed/v3/games1x2   (carreras en juego)
 *
 * Cierre: la carrera sale de la linea y/o aparece en el feed en vivo
 * (scores.info = "The race has started"). Se guarda el instante de deteccion
 * y se compara con startTs (salida programada) y con la hora de cierre de la
 * BD del sistema.
 *
 * NO cierra carreras: solo registra. Datos en ww_data/melbet/.
 */

const MEL_LINE_URL = 'https://melbet.com.ve/service-api/main-line-feed/v3/games1x2?cfView=3&count=40&fcountry=41&gr=913&grMode=4&lng=es&ref=8&selectedMs=1.44,2.44,10.44';
const MEL_LIVE_URL = 'https://melbet.com.ve/service-api/main-live-feed/v3/games1x2?cfView=3&count=40&fcountry=41&gr=913&grMode=4&lng=es&ref=8&selectedMs=1.44,2.44,10.44';

const MEL_POLL_SECONDS = 8;
const MEL_OFFSET = 3;
const MEL_MAX_CLOSINGS = 1000;
const MEL_DB_TOLERANCE = 30;
const MEL_DB_MAX_DAYS = 4;
const MEL_SPORT = 44;
const MEL_MATCH_WINDOW = 600;   // s de tolerancia pista+hora para emparejar con la BD
const MEL_CLOSE_AFTER = 900;    // s tras la salida en que aun se acepta una desaparicion de la linea
const MEL_CLOSE_BEFORE = 300;   // s antes de la salida en que se acepta la desaparicion
const MEL_OLD_LIMIT = 21600;    // 6 h: no registrar cierres mas viejos que esto

const MEL_ALIASES = [
    'BELMONT' => 'BELMONT PARK',
    'BELMONT AT THE BIG A' => 'BELMONT PARK',
    'LOS ALAMITOS QUARTER HORSE' => 'LOS ALAMITOS',
    'SARATOGA HARNESS' => 'SARATOGA CARRETAS',
    'HARRAHS PHILLY HARNESS' => 'HARRAHS PHILADELPHIA',
    'HARRAHS PHILLY' => 'HARRAHS PHILADELPHIA',
    'MAHONING VALLEY' => 'MAHONING VALLEY RACE',
    'THE MEADOWS' => 'THE MEADOWS',
    'MEADOWLANDS' => 'MEADOWLANDS',
    'EVANGELINE PM' => 'EVANGELINE DOWNS',
    'WOODBINE MOHAWK' => 'WOODBINE HARNESS',
];

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';
require_once __DIR__ . '/proxy_pool.php';

// ---------------------------------------------------------------------------
// Datos
// ---------------------------------------------------------------------------

function mel_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'melbet';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function mel_file(string $name): string
{
    return mel_dir() . DIRECTORY_SEPARATOR . $name;
}

/**
 * @return array<string, mixed>
 */
function mel_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

/**
 * @param array<string, mixed> $data
 */
function mel_write_json(string $file, array $data): void
{
    $tmp = $file . '.tmp';
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return;
    }
    if (@file_put_contents($tmp, $json) === false) {
        return;
    }
    @chmod($tmp, 0664);
    @rename($tmp, $file);
}

function mel_log(string $msg): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    @file_put_contents(mel_file('watch.log'), $line, FILE_APPEND | LOCK_EX);
}

function mel_hst(): DateTimeZone
{
    return new DateTimeZone('Pacific/Honolulu');
}

function mel_vet(): DateTimeZone
{
    return new DateTimeZone('America/Caracas');
}

/**
 * Estado del watcher para la vista (pausado o activo).
 */
function mel_watcher_state(bool $pausado, int $espera): void
{
    $now = new DateTimeImmutable('now', mel_hst());
    mel_write_json(mel_file('estado_watcher.json'), [
        'paused' => $pausado,
        'resume_ts' => $pausado ? time() + max(1, $espera) : 0,
        'resume_hst' => $pausado ? $now->modify('+' . max(1, $espera) . ' seconds')->format('Y-m-d H:i:s') : '',
        'updated_hst' => $now->format('Y-m-d H:i:s'),
        'motivo' => $pausado ? 'sin carreras del sistema a <10 min' : 'activo',
    ]);
}

// ---------------------------------------------------------------------------
// API de MelBet (por el pool de PCs)
// ---------------------------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function mel_game(array $x, bool $live): array
{
    $ts = (int) ($x['startTs'] ?? 0);
    $hst = $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone(mel_hst()) : null;
    $vet = $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone(mel_vet()) : null;

    return [
        'constId' => (int) ($x['constId'] ?? $x['mainConstId'] ?? 0),
        'id' => (int) ($x['id'] ?? 0),
        'track' => trim((string) ($x['opponent1']['fullName'] ?? $x['opponent1']['fullNameEng'] ?? '')),
        'liga' => trim((string) ($x['liga']['name'] ?? '')),
        'country' => trim((string) ($x['liga']['countryName'] ?? '')),
        'startTs' => $ts,
        'startHst' => $hst !== null ? $hst->format('Y-m-d H:i:s') : '',
        'startVet' => $vet !== null ? $vet->format('Y-m-d H:i:s') : '',
        'runners' => (int) ($x['eventsCount'] ?? 0),
        'status' => trim(((string) ($x['scores']['info'] ?? '')) . ' ' . ((string) ($x['scores']['statusLineStr'] ?? ''))),
        'live' => $live,
    ];
}

/**
 * Descarga un feed y devuelve las carreras de caballos indexadas por constId.
 *
 * @return array{0: array<string, array<string, mixed>>, 1: string, 2: int}
 */
function mel_games(string $url, bool $live): array
{
    $res = pxp_request('melbet', $url, static function (string $body): bool {
        $body = trim($body);
        return $body !== '' && ($body[0] === '[' || $body[0] === '{');
    }, 45);

    $data = json_decode((string) $res['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('respuesta no JSON');
    }

    $out = [];
    foreach ($data as $x) {
        if (!is_array($x)) {
            continue;
        }
        if ((int) ($x['sport']['id'] ?? 0) !== MEL_SPORT) {
            continue;
        }
        $g = mel_game($x, $live);
        if ($g['constId'] <= 0) {
            continue;
        }
        $out[(string) $g['constId']] = $g;
    }

    return [$out, (string) ($res['pc'] ?? ''), (int) ($res['ms'] ?? 0)];
}

// ---------------------------------------------------------------------------
// BD del sistema
// ---------------------------------------------------------------------------

function mel_db(): ?mysqli
{
    static $db = null;
    static $lastTry = 0;

    if ($db instanceof mysqli) {
        try {
            if (@$db->ping()) {
                return $db;
            }
        } catch (Throwable $e) {
            // conexion caida: se reintenta abajo
        }
        $db = null;
    }

    // Reintentar como maximo cada 15 s para no abrir conexiones en bucle.
    if ($lastTry > 0 && time() - $lastTry < 15) {
        return null;
    }
    $lastTry = time();

    try {
        $conexionbanca = null;
        include __DIR__ . '/../Connections/conexionbanca.php';
        $db = $conexionbanca instanceof mysqli ? $conexionbanca : null;
    } catch (Throwable $e) {
        $db = null;
    }
    return $db;
}

/**
 * Indice de carreras por fecha (HST).
 *
 * @param string[] $dates
 * @return array<string, array<int, array<string, mixed>>>
 */
function mel_db_index(array $dates): array
{
    if ($dates === []) {
        return [];
    }
    $db = mel_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }

    $ph = implode(',', array_fill(0, count($dates), '?'));
    $sql = "SELECT ca.cod_carrera, ca.num_carrera, ca.fec_carrera, ca.hor_carrera, ca.hor_mtp,
                   ca.est_carrera, ca.est_cierre, ca.CERRADOX,
                   hi.pre_hipodromo, hi.nom_hipodromo
            FROM carrera ca
            JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
            WHERE ca.fec_carrera IN ($ph)
            ORDER BY ca.fec_carrera, hi.nom_hipodromo, ca.num_carrera";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('BD prepare: ' . $db->error);
    }
    $st->bind_param(str_repeat('s', count($dates)), ...$dates);
    $st->execute();
    $res = $st->get_result();

    $idx = [];
    while ($row = $res->fetch_assoc()) {
        $idx[(string) $row['fec_carrera']][] = $row;
    }
    $st->close();
    return $idx;
}

function mel_norm(string $s): string
{
    $s = strtoupper(trim($s));
    $s = strtr($s, [
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
    ]);
    $s = str_replace(["'", '’', '.', ',', '-', '_', '/'], ' ', $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

/**
 * Nombre de pista limpio (quita prefijos de pais / "US Racing.").
 */
function mel_track_key(string $s): string
{
    $s = mel_norm($s);
    $s = preg_replace(
        '/^(US RACING|CARRERA DE ESTADOS UNIDOS|CARRERAS DE ESTADOS UNIDOS|CARRERA DE EE UU|CHILE|AUSTRALIA|JAPON|FRANCIA|INGLATERRA|IRLANDA|BRASIL|ARGENTINA|URUGUAY|PERU|MEXICO|CANADA|ALEMANIA|ITALIA|ESPANA|SUECIA|NORUEGA|DINAMARCA|BELGICA|SUDAFRICA|NUEVA ZELANDA|COREA|HONG KONG|SINGAPUR|INDIA|TURQUIA)\s+/',
        '',
        $s
    ) ?? $s;
    $s = trim($s);
    return MEL_ALIASES[$s] ?? $s;
}

function mel_track_score(string $melTrack, string $melLiga, string $dbName): int
{
    $db = mel_norm($dbName);
    if ($db === '') {
        return 0;
    }
    $keys = [];
    foreach ([$melTrack, $melLiga] as $raw) {
        if ($raw === '') {
            continue;
        }
        $k = mel_track_key($raw);
        if ($k !== '') {
            $keys[$k] = true;
        }
    }
    $best = 0;
    foreach (array_keys($keys) as $k) {
        if ($k === $db) {
            return 3;
        }
        if (str_contains(' ' . $db . ' ', ' ' . $k . ' ') || str_contains(' ' . $k . ' ', ' ' . $db . ' ')) {
            $best = max($best, 2);
            continue;
        }
        foreach (explode(' ', $k) as $w) {
            if (strlen($w) >= 4 && str_contains(' ' . $db . ' ', ' ' . $w . ' ')) {
                $best = max($best, 2);
            }
        }
    }
    return $best;
}

function mel_time_sec(string $t): ?int
{
    if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $t, $m) !== 1) {
        return null;
    }
    return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ($m[3] ?? 0);
}

/**
 * Clave estable de una carrera (la misma en linea y en vivo).
 * El constId cambia entre los dos feeds, por eso se usa liga + hora.
 *
 * @param array<string, mixed> $g
 */
function mel_key(array $g): string
{
    $key = mel_track_key((string) ($g['track'] ?? ''));
    if ($key === '') {
        $key = mel_norm((string) ($g['liga'] ?? ''));
    }
    return $key . '|' . (int) ($g['startTs'] ?? 0);
}

/**
 * La carrera ya salio? (el feed en vivo tambien trae carreras por salir)
 *
 * @param array<string, mixed> $g
 */
function mel_is_started(array $g): bool
{
    $s = strtolower(trim((string) ($g['status'] ?? '')));
    if ($s === '') {
        return false;
    }
    foreach (['started', 'en curso', 'en vivo', 'in play', 'en juego', 'comenzo', 'comenzó', 'ha comenzado'] as $marca) {
        if (str_contains($s, $marca)) {
            return true;
        }
    }
    return false;
}

/**
 * Empareja una carrera de MelBet con la BD por pista + hora programada.
 *
 * @param array<string, mixed> $g
 * @param array<string, array<int, array<string, mixed>>> $idx
 * @return array<string, mixed>|null
 */
function mel_match(array $g, array $idx): ?array
{
    if ((int) ($g['startTs'] ?? 0) <= 0) {
        return null;
    }
    $start = (new DateTimeImmutable('@' . (int) $g['startTs']))->setTimezone(mel_hst());
    $dates = [$start->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d')];
    $sec = (int) $start->format('H') * 3600 + (int) $start->format('i') * 60 + (int) $start->format('s');

    $best = null;
    $bestScore = 0;
    $bestDiff = PHP_INT_MAX;

    foreach ($dates as $d) {
        foreach ($idx[$d] ?? [] as $row) {
            $score = mel_track_score((string) ($g['track'] ?? ''), (string) ($g['liga'] ?? ''), (string) $row['nom_hipodromo']);
            if ($score < 2) {
                continue;
            }
            $t = mel_time_sec((string) ($row['hor_mtp'] ?? ''));
            if ($t === null) {
                $t = mel_time_sec((string) ($row['hor_carrera'] ?? ''));
            }
            if ($t === null) {
                continue;
            }
            $diff = abs($t - $sec);
            if ($diff > 43200) {
                $diff = 86400 - $diff;
            }
            if ($diff > MEL_MATCH_WINDOW) {
                continue;
            }
            if ($score > $bestScore || ($score === $bestScore && $diff < $bestDiff)) {
                $best = $row;
                $bestScore = $score;
                $bestDiff = $diff;
            }
        }
    }

    return $best;
}

/**
 * Anota un evento con la fila de la BD (si se encuentra).
 *
 * @param array<string, mixed> $e
 * @param array<string, array<int, array<string, mixed>>> $idx
 * @return array<string, mixed>
 */
function mel_annotate(array $e, array $idx): array
{
    $row = mel_match($e, $idx);
    $e['db_found'] = $row !== null;
    $e['db_cod_carrera'] = $row['cod_carrera'] ?? null;
    $e['db_track'] = $row['nom_hipodromo'] ?? '';
    $e['db_num'] = $row === null ? null : (int) $row['num_carrera'];
    $e['db_estado'] = $row === null ? '' : mel_db_estado((int) $row['est_carrera'], (int) $row['est_cierre']);
    $e['db_cerrador'] = trim((string) ($row['CERRADOX'] ?? ''));
    $e['db_closed'] = $row !== null && (int) $row['est_carrera'] === 0;
    $e['db_hora'] = $row === null ? '' : (string) ($row['hor_carrera'] ?? '');
    $e['db_hora_post'] = $row === null ? '' : (string) ($row['hor_mtp'] ?? '');

    if ($row !== null && (string) ($e['detectedHst'] ?? '') !== '') {
        $fecha = (string) ($row['fec_carrera'] ?? '');
        $horaBd = (string) ($row['hor_carrera'] ?? '');
        $tsBd = $fecha !== '' && $horaBd !== '' ? strtotime($fecha . ' ' . $horaBd . ' UTC') : false;
        $tsDet = strtotime((string) $e['detectedHst'] . ' UTC');
        $tsPost = (string) ($e['startHst'] ?? '') !== '' ? strtotime((string) $e['startHst'] . ' UTC') : false;
        if ($tsBd !== false && $tsDet !== false) {
            $e['db_delta'] = $tsBd - $tsDet;
            $e['db_coincide'] = abs($e['db_delta']) <= MEL_DB_TOLERANCE;
            if ($tsPost !== false) {
                $e['db_delta_post'] = $tsBd - $tsPost;
            }
        }
    }

    ca_apply($e, null, time());

    return $e;
}

function mel_db_estado(int $estCarrera, int $estCierre): string
{
    if ($estCarrera === 0) {
        return $estCierre === 1 ? 'CERRADA (AUT)' : 'CERRADA (MAN)';
    }
    return match ($estCierre) {
        2 => 'PRE-CERRADA',
        3 => 'ABIERTA',
        default => 'SIN ESTADO',
    };
}

// ---------------------------------------------------------------------------
// Sondeo
// ---------------------------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function mel_poll(bool $prime = false): array
{
    $t0 = microtime(true);

    [$line, $proxy, $lineMs] = mel_games(MEL_LINE_URL, false);
    $live = [];
    $liveMs = 0;
    $liveError = '';
    try {
        [$live, , $liveMs] = mel_games(MEL_LIVE_URL, true);
    } catch (Throwable $e) {
        $liveError = $e->getMessage();
    }
    $apiMs = (int) round((microtime(true) - $t0) * 1000);

    $prev = mel_read_json(mel_file('snapshot.json'));
    $prevLine = is_array($prev['line'] ?? null) ? $prev['line'] : [];
    $closedIds = [];
    foreach ((array) ($prev['closed_ids'] ?? []) as $cid) {
        $closedIds[(string) $cid] = true;
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowTs = $now->getTimestamp();
    $detHst = $now->setTimezone(mel_hst())->format('Y-m-d H:i:s');
    $detVet = $now->setTimezone(mel_vet())->format('Y-m-d H:i:s');
    $detUtc = $now->format('Y-m-d H:i:s');

    $closings = mel_read_json(mel_file('cierres.json'));
    $nuevos = [];

    $liveKeys = [];
    foreach ($live as $g) {
        if (is_array($g)) {
            $liveKeys[mel_key($g)] = true;
        }
    }

    // 1) Carreras que ya estan en vivo (han salido de verdad).
    foreach ($live as $cid => $g) {
        if ($prime || !mel_is_started($g)) {
            continue;
        }
        $key = mel_key($g);
        if (isset($closedIds[$key]) || isset($nuevos[$key])) {
            continue;
        }
        $start = (int) ($g['startTs'] ?? 0);
        if ($start > 0 && $start < $nowTs - MEL_OLD_LIMIT) {
            continue;
        }
        $nuevos[$key] = mel_event($g, 'live', $detHst, $detVet, $detUtc, $nowTs);
    }

    // 2) Carreras que estaban en la linea y ya no estan (salen de la linea).
    foreach ($prevLine as $cid => $g) {
        $cid = (string) $cid;
        if ($prime || !is_array($g)) {
            continue;
        }
        $key = mel_key($g);
        if (isset($line[$cid]) || isset($liveKeys[$key]) || isset($closedIds[$key]) || isset($nuevos[$key])) {
            continue;
        }
        $start = (int) ($g['startTs'] ?? 0);
        if ($start > 0) {
            if ($start < $nowTs - MEL_CLOSE_AFTER || $start > $nowTs + MEL_CLOSE_BEFORE) {
                continue; // desaparecio lejos de su hora: no es un cierre
            }
        }
        $g['live'] = false;
        $nuevos[$key] = mel_event($g, 'linea', $detHst, $detVet, $detUtc, $nowTs);
    }

    // Fechas para la BD: linea + eventos + hoy.
    $dates = [$now->setTimezone(mel_hst())->format('Y-m-d') => true];
    foreach ($line as $g) {
        $d = substr((string) ($g['startHst'] ?? ''), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1) {
            $dates[$d] = true;
        }
    }
    foreach ($nuevos as $e) {
        foreach ([substr((string) ($e['startHst'] ?? ''), 0, 10), substr($detHst, 0, 10)] as $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1) {
                $dates[$d] = true;
            }
        }
    }
    $inScope = array_keys($dates);
    rsort($inScope);
    $inScope = array_slice($inScope, 0, MEL_DB_MAX_DAYS);

    $dbOk = true;
    $dbError = '';
    $idx = [];
    try {
        $idx = mel_db_index($inScope);
    } catch (Throwable $e) {
        $dbOk = false;
        $dbError = $e->getMessage();
    }

    // Anotar la linea (para saber si esta en la BD).
    $races = [];
    foreach ($line as $cid => $g) {
        $g = mel_annotate($g, $idx);
        $races[] = $g;
    }
    usort($races, static fn(array $a, array $b): int => ((int) ($a['startTs'] ?? 0)) <=> ((int) ($b['startTs'] ?? 0)));

    // Anotar y guardar cierres nuevos (solo carreras que existen en el sistema).
    foreach ($nuevos as $cid => $e) {
        $e = mel_annotate($e, $idx);
        $closedIds[$cid] = true;
        if (($e['db_found'] ?? false) !== true) {
            unset($nuevos[$cid]);
            continue;
        }
        $nuevos[$cid] = $e;
    }
    if ($nuevos !== []) {
        $lista = array_values($nuevos);
        usort($lista, static fn(array $a, array $b): int => ((int) ($b['detectedTs'] ?? 0)) <=> ((int) ($a['detectedTs'] ?? 0)));
        $closings = array_merge($lista, is_array($closings) ? $closings : []);
    }
    // Re-anotar todos los cierres: una pendiente puede haberse cerrado en la BD.
    foreach ($closings as &$mc) {
        if (is_array($mc)) {
            $mc = mel_annotate($mc, $idx);
        }
    }
    unset($mc);
    $closings = array_values(array_filter($closings, static fn(array $c): bool => ($c['db_found'] ?? false) === true));
    $closings = array_slice($closings, 0, MEL_MAX_CLOSINGS);

    $tracks = [];
    foreach ($races as $g) {
        $t = (string) ($g['track'] ?? '');
        if ($t !== '') {
            $tracks[$t] = true;
        }
    }

    $snapshot = [
        'updated_utc' => $detUtc,
        'updated_hst' => $detHst,
        'updated_vet' => $detVet,
        'api_ms' => $apiMs,
        'line_ms' => $lineMs,
        'live_ms' => $liveMs,
        'live_error' => $liveError,
        'proxy' => $proxy,
        'proxy_ms' => $lineMs,
        'total_line' => count($line),
        'total_live' => count($live),
        'total_tracks' => count($tracks),
        'races' => $races,
        'line' => $line,
        'live_now' => array_keys($live),
        'closed_ids' => array_slice(array_keys($closedIds), -2000),
        'new_closings' => count($nuevos),
        'db_ok' => $dbOk,
        'db_error' => $dbError,
    ];

    mel_write_json(mel_file('snapshot.json'), $snapshot);
    mel_write_json(mel_file('cierres.json'), $closings);

    return [
        'updated_hst' => $detHst,
        'proxy' => $proxy,
        'line' => count($line),
        'live' => count($live),
        'tracks' => count($tracks),
        'api_ms' => $apiMs,
        'new_closings' => count($nuevos),
        'closings' => count($closings),
        'db_ok' => $dbOk,
        'db_error' => $dbError,
        'events' => array_values($nuevos),
    ];
}

/**
 * @param array<string, mixed> $g
 * @return array<string, mixed>
 */
function mel_event(array $g, string $source, string $detHst, string $detVet, string $detUtc, int $nowTs): array
{
    return [
        'constId' => (int) ($g['constId'] ?? 0),
        'track' => (string) ($g['track'] ?? ''),
        'liga' => (string) ($g['liga'] ?? ''),
        'country' => (string) ($g['country'] ?? ''),
        'startTs' => (int) ($g['startTs'] ?? 0),
        'startHst' => (string) ($g['startHst'] ?? ''),
        'startVet' => (string) ($g['startVet'] ?? ''),
        'runners' => (int) ($g['runners'] ?? 0),
        'detectedUtc' => $detUtc,
        'detectedHst' => $detHst,
        'detectedVet' => $detVet,
        'detectedTs' => $nowTs,
        'deltaSeconds' => (int) ($g['startTs'] ?? 0) > 0 ? $nowTs - (int) $g['startTs'] : null,
        'source' => $source,
    ];
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------

if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--daemon' || $mode === '--once') {
        $lock = @fopen(mel_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[MEL] Ya hay un watcher activo.\n");
            exit(1);
        }

        if ($mode === '--once') {
            try {
                $s = mel_poll();
                echo '[MEL] ' . $s['updated_hst'] . ' HST | proxy=' . $s['proxy'] . ' linea=' . $s['line']
                    . ' live=' . $s['live'] . ' tracks=' . $s['tracks'] . ' api=' . $s['api_ms'] . 'ms'
                    . ' | nuevos_cierres=' . $s['new_closings'] . ' | log=' . $s['closings']
                    . ' | BD=' . ($s['db_ok'] ? 'ok' : ('ERROR: ' . $s['db_error'])) . "\n";
                foreach ((array) $s['events'] as $e) {
                    echo '  ' . substr((string) ($e['detectedHst'] ?? ''), 11, 8) . ' ' . ($e['track'] ?? '')
                        . ' post=' . substr((string) ($e['startHst'] ?? ''), 11, 5)
                        . ' fuente=' . ($e['source'] ?? '') . ' Δpost=' . ($e['deltaSeconds'] ?? '?') . 's';
                    if (($e['db_found'] ?? false) === true) {
                        echo ' | BD ' . ($e['db_hora'] ?? '') . ' (' . ($e['db_estado'] ?? '') . ')'
                            . ' Δ=' . ($e['db_delta'] ?? '?') . 's';
                    } else {
                        echo ' | sin coincidencia en BD';
                    }
                    echo "\n";
                }
            } catch (Throwable $e) {
                mel_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[MEL] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        mel_log('Watcher iniciado (cada ' . MEL_POLL_SECONDS . ' s, offset ' . MEL_OFFSET . ' s)');
        $ultimoLatido = 0;
        $gateActiva = true;
        mel_watcher_state(false, 0);
        usleep((int) (MEL_OFFSET * 1000000));

        while (true) {
            $t = microtime(true);

            // Puerta: solo trabajar si el SISTEMA tiene carreras a < 10 min.
            $gate = ws_gate(600, 120, false);
            if (!$gate['active']) {
                $gateActiva = false;
                $dormir = (float) max(30, min(900, (int) $gate['sleep']));
                if ($t - $ultimoLatido >= 60) {
                    echo '[MEL] pausado | sin carreras del sistema a <10 min'
                        . (is_array($gate['next']) ? ' | proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] : '') . "\n";
                    $ultimoLatido = $t;
                }
                mel_watcher_state(true, (int) $dormir);
                usleep((int) ($dormir * 1000000));
                continue;
            }
            $prime = !$gateActiva;
            $gateActiva = true;
            if ($prime) {
                mel_watcher_state(false, 0);
            }

            $resumen = '';
            $ok = false;
            $lock = ws_lock(6000);
            if ($lock === null) {
                $resumen = 'otra pasada en curso';
            } else {
                try {
                    $s = mel_poll($prime);
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        mel_log('Nuevos cierres: ' . $s['new_closings'] . ' (log=' . $s['closings'] . ')');
                    }
                    $resumen = 'proxy=' . $s['proxy'] . ' linea=' . $s['line'] . ' live=' . $s['live']
                        . ' api=' . $s['api_ms'] . 'ms nuevos=' . $s['new_closings'];
                } catch (Throwable $e) {
                    mel_log('ERROR ' . $e->getMessage());
                    $resumen = 'ERROR ' . $e->getMessage();
                }
                ws_unlock($lock);
                ws_record('melbet', (int) round((microtime(true) - $t) * 1000), $ok);
            }

            $ahora = microtime(true);
            $dormir = ws_sleep_to_slot($ahora, (float) MEL_OFFSET, (float) MEL_POLL_SECONDS);

            if ($ahora - $ultimoLatido >= 60) {
                $st = ws_read('melbet');
                echo '[MEL] activo | ' . $resumen
                    . ' | run=' . (int) ($st['last_ms'] ?? 0) . 'ms avg50=' . (float) ($st['avg50_ms'] ?? 0) . "ms\n";
                $ultimoLatido = $ahora;
            }

            usleep((int) ($dormir * 1000000));
        }
    }

    // --status
    $snap = mel_read_json(mel_file('snapshot.json'));
    $closings = mel_read_json(mel_file('cierres.json'));
    if ($snap === []) {
        echo "[MEL] Sin datos. Ejecuta --once.\n";
        exit(0);
    }

    echo '[MEL] ' . ($snap['updated_hst'] ?? '') . ' HST | proxy=' . ($snap['proxy'] ?? '')
        . ' linea=' . ($snap['total_line'] ?? 0) . ' live=' . ($snap['total_live'] ?? 0)
        . ' tracks=' . ($snap['total_tracks'] ?? 0) . ' api=' . ($snap['api_ms'] ?? 0) . 'ms'
        . ' | BD=' . (($snap['db_ok'] ?? false) ? 'ok' : ('ERROR: ' . (string) ($snap['db_error'] ?? ''))) . "\n";
    echo '[MEL] Cierres guardados: ' . count($closings) . "\n";

    foreach (array_slice($closings, 0, 10) as $c) {
        echo '  ' . ($c['detectedHst'] ?? '') . ' HST | ' . ($c['track'] ?? '') . ' (' . ($c['liga'] ?? '') . ')'
            . ' post=' . substr((string) ($c['startHst'] ?? ''), 11, 5)
            . ' fuente=' . ($c['source'] ?? '') . ' Δpost=' . ($c['deltaSeconds'] ?? '?') . 's';
        if (($c['db_found'] ?? false) === true) {
            echo ' | BD ' . ($c['db_hora'] ?? '') . ' (' . ($c['db_estado'] ?? '') . ')'
                . ' ' . ($c['db_cerrador'] ?? '') . ' Δ=' . ($c['db_delta'] ?? '?') . 's';
        } else {
            echo ' | sin coincidencia en BD';
        }
        echo "\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Web
// ---------------------------------------------------------------------------

function mel_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function mel_ui_proximas(array $races): string
{
    ob_start();
    ?>
<h2>Próximas carreras en MelBet</h2>
<?php if ($races === []): ?>
    <div class="flash">MelBet no devuelve carreras de caballos en este momento.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Post HST</th><th>Post VET</th><th>Hipódromo</th><th>Liga</th>
            <th>País</th><th class="num">Participantes</th><th>En BD</th>
        </tr>
        <?php foreach ($races as $r): ?>
            <tr>
                <td><?= mel_h(substr((string) ($r['startHst'] ?? ''), 11, 5)) ?></td>
                <td class="muted"><?= mel_h(substr((string) ($r['startVet'] ?? ''), 11, 5)) ?></td>
                <td><?= mel_h((string) ($r['track'] ?? '')) ?></td>
                <td class="muted"><?= mel_h((string) ($r['liga'] ?? '')) ?></td>
                <td class="muted"><?= mel_h((string) ($r['country'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['runners'] ?? 0) ?></td>
                <td>
                    <?php if (($r['db_found'] ?? false) === true): ?>
                        <span class="ok">sí</span> <span class="muted">#<?= (int) ($r['db_num'] ?? 0) ?> · <?= mel_h(substr((string) ($r['db_hora_post'] ?? ''), 0, 5)) ?></span>
                    <?php else: ?>
                        <span class="muted">no</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function mel_ui_cierres(array $closings): string
{
    ob_start();
    ?>
<h2>Últimos <?= MEL_MAX_CLOSINGS ?> cierres detectados</h2>
<?php if ($closings === []): ?>
    <div class="flash">Aún no se detectó ningún cierre. Se registra cuando la carrera sale de la línea o aparece en vivo.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th>Liga</th>
            <th>Cambio MelBet</th><th class="num">Espera</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th>
        </tr>
        <?php foreach (array_slice($closings, 0, MEL_MAX_CLOSINGS) as $c): ?>
            <?php
            $found = ($c['db_found'] ?? false) === true;
            $dbClosed = ($c['db_closed'] ?? false) === true;
            $estado = (string) ($c['estado'] ?? '');
            $espera = $c['espera_s'] ?? null;
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($c['db_coincide'] ?? false) === true ? 'same' : ($espera === null ? 'muted' : 'diff'));
            $cuando = (string) ($c['cuando'] ?? '');
            ?>
            <tr>
                <td><?= mel_h(ca_dia_hora_ve($c)) ?></td>
                <td><?= mel_h((string) ($c['track'] ?? '')) ?></td>
                <td class="muted"><?= mel_h((string) ($c['liga'] ?? '')) ?></td>
                <td class="muted">
                    en línea →
                    <?php if (($c['source'] ?? '') === 'live'): ?>
                        <span class="pill-antes">vivo</span>
                    <?php else: ?>
                        <span class="pill-despues">fuera</span>
                    <?php endif; ?>
                </td>
                <td class="num <?= $esperaCls ?>"><?= mel_h(ca_espera_txt($c)) ?></td>
                <?php if (!$found): ?>
                    <td class="muted">—</td>
                    <td class="muted">sin BD</td>
                    <td class="muted">—</td>
                    <td class="muted">—</td>
                <?php else: ?>
                    <td class="<?= $dbClosed ? '' : 'muted' ?>"><?= $dbClosed ? mel_h((string) ($c['db_hora'] ?? '')) : '—' ?></td>
                    <td class="<?= $dbClosed ? 'ok' : 'warn' ?>"><?= $dbClosed ? mel_h((string) ($c['db_estado'] ?? '')) : 'aún abierta en BD' ?></td>
                    <td class="muted"><?= mel_h((string) ($c['db_cerrador'] ?? '')) ?></td>
                    <td><?= mel_h(ca_cuando_txt($c)) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small" style="margin-top:8px">
        <b>Antes / Después</b>:
        <b>Antes +xx s</b> = MelBet detectó antes de lo que se registró en la BD;
        <b>Después -xx s</b> = detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = sin dato.
        <b>Cambio MelBet</b>: <b>vivo</b> = apareció en el feed en vivo; <b>fuera</b> = desapareció de la línea.
        MelBet solo audita: no cierra en la BD. El post no se usa.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function mel_ui_resumen(array $races, array $closings): string
{
    $hoy = (new DateTimeImmutable('now', mel_hst()))->format('Y-m-d');
    $porTrack = [];

    foreach ($races as $r) {
        $t = (string) ($r['track'] ?? '?');
        $porTrack[$t] ??= ['line' => 0, 'db' => 0, 'closed' => 0, 'match' => 0];
        $porTrack[$t]['line']++;
        if (($r['db_found'] ?? false) === true) {
            $porTrack[$t]['db']++;
        }
    }
    foreach ($closings as $c) {
        if (substr((string) ($c['detectedHst'] ?? ''), 0, 10) !== $hoy) {
            continue;
        }
        $t = (string) ($c['track'] ?? '?');
        $porTrack[$t] ??= ['line' => 0, 'db' => 0, 'closed' => 0, 'match' => 0];
        $porTrack[$t]['closed']++;
        if (($c['db_found'] ?? false) === true) {
            $porTrack[$t]['db']++;
        }
        if (($c['db_coincide'] ?? false) === true) {
            $porTrack[$t]['match']++;
        }
    }
    ksort($porTrack);

    ob_start();
    ?>
<h2>Resumen por hipódromo (hoy)</h2>
<?php if ($porTrack === []): ?>
    <div class="flash">Sin datos todavía.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Hipódromo</th><th class="num">En línea</th><th class="num">Con BD</th>
            <th class="num">Cierres hoy</th><th class="num">Coinciden ±<?= MEL_DB_TOLERANCE ?> s</th>
        </tr>
        <?php foreach ($porTrack as $t => $x): ?>
            <tr>
                <td><?= mel_h($t) ?></td>
                <td class="num"><?= (int) $x['line'] ?></td>
                <td class="num"><?= (int) $x['db'] ?></td>
                <td class="num"><?= (int) $x['closed'] ?></td>
                <td class="num <?= $x['match'] > 0 ? 'ok' : 'muted' ?>"><?= (int) $x['match'] ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

/**
 * Pistas del sistema que no estan en el origen de MelBet (del diario).
 *
 * @return array<int, array<string, mixed>>
 */
function mel_destino_sin_origen(): array
{
    $f = dirname(__DIR__) . '/../ww_data/melbet/carreras_dia.json';
    if (!is_file($f)) {
        return [];
    }
    $d = json_decode((string) @file_get_contents($f), true);
    if (!is_array($d) || !is_array($d['destino_sin_origen'] ?? null)) {
        return [];
    }
    $out = [];
    foreach ($d['destino_sin_origen'] as $x) {
        if (is_array($x) && (string) ($x['track'] ?? '') !== '') {
            $out[] = $x;
        }
    }
    usort($out, static fn(array $a, array $b): int => strcmp((string) $a['track'], (string) $b['track']));
    return $out;
}

function mel_ui_faltantes(): string
{
    $ds = mel_destino_sin_origen();
    ob_start();
    ?>
<h2>Sistema sin MelBet</h2>
<?php if ($ds === []): ?>
    <div class="flash">El sistema no tiene pistas fuera del origen de MelBet (o el diario aún no se generó).</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr><th>Hipódromo</th><th class="num">En sistema</th><th class="num">Cerradas</th><th>TVG</th></tr>
        <?php foreach ($ds as $x): ?>
            <tr>
                <td><?= mel_h((string) ($x['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($x['races'] ?? 0) ?></td>
                <td class="num"><?= (int) ($x['closed'] ?? 0) ?></td>
                <td class="muted"><?= ((int) ($x['tvg'] ?? 0) === 1) ? 'sí' : 'no' ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <div class="small" style="margin-top:8px">
        Pistas del sistema hoy que <b>no aparecen</b> en el origen de MelBet. Revisar si la pista está
        configurada o si MelBet no la publica.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

$snapshot = mel_read_json(mel_file('snapshot.json'));
$closings = mel_read_json(mel_file('cierres.json'));
$log = [];
if (is_file(mel_file('watch.log'))) {
    $lines = @file(mel_file('watch.log'), FILE_IGNORE_NEW_LINES);
    if (is_array($lines)) {
        $log = array_slice($lines, -8);
    }
}

$nowTs = time();
$updatedTs = strtotime((string) ($snapshot['updated_utc'] ?? '') . ' UTC') ?: 0;
$age = $updatedTs > 0 ? max(0, $nowTs - $updatedTs) : null;

$races = is_array($snapshot['races'] ?? null) ? $snapshot['races'] : [];
$melEstado = mel_read_json(mel_file('estado_watcher.json'));
$melPausado = (bool) ($melEstado['paused'] ?? false);
$melResume = (string) ($melEstado['resume_hst'] ?? '');

$dbCompared = 0;
$dbMatches = 0;
foreach ($closings as $c) {
    if (($c['db_found'] ?? false) !== true) {
        continue;
    }
    if (($c['db_delta'] ?? null) !== null) {
        $dbCompared++;
        if (($c['db_coincide'] ?? false) === true) {
            $dbMatches++;
        }
    }
}

$melFaltantes = mel_destino_sin_origen();

$solo = isset($_GET['solo']) ? (string) $_GET['solo'] : '';
if ($solo !== '') {
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');

    if ($solo === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'updated_hst' => (string) ($snapshot['updated_hst'] ?? ''),
            'updated_vet' => (string) ($snapshot['updated_vet'] ?? ''),
            'proxy' => (string) ($snapshot['proxy'] ?? ''),
            'proxy_ms' => (int) ($snapshot['proxy_ms'] ?? 0),
            'line' => (int) ($snapshot['total_line'] ?? 0),
            'live' => (int) ($snapshot['total_live'] ?? 0),
            'tracks' => (int) ($snapshot['total_tracks'] ?? 0),
            'api_ms' => (int) ($snapshot['api_ms'] ?? 0),
            'closings' => count($closings),
            'matches' => $dbMatches,
            'compared' => $dbCompared,
            'db_ok' => (bool) ($snapshot['db_ok'] ?? false),
            'db_error' => (string) ($snapshot['db_error'] ?? ''),
            'age' => $age === null ? null : (int) $age,
            'paused' => $melPausado,
            'resume_hst' => $melResume,
            'faltantes' => count($melFaltantes),
            'refresh_ms' => MEL_POLL_SECONDS * 1000,
            'counts' => [
                'proximas' => count($races),
                'cierres' => count($closings),
                'resumen' => count($races),
                'faltantes' => count($melFaltantes),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $version = '';
    if ($solo === 'cierres') {
        $version = (string) @md5_file(mel_file('cierres.json'));
        $pedida = (string) ($_GET['v'] ?? '');
        if ($pedida !== '' && $pedida === $version) {
            http_response_code(204);
            exit;
        }
    } elseif ($solo === 'proximas') {
        $version = (string) ($snapshot['updated_utc'] ?? '');
    } elseif ($solo === 'resumen') {
        $version = (string) ($snapshot['updated_utc'] ?? '');
    } elseif ($solo === 'faltantes') {
        $version = (string) @md5_file(dirname(__DIR__) . '/../ww_data/melbet/carreras_dia.json');
    }

    $html = match ($solo) {
        'proximas' => mel_ui_proximas($races),
        'cierres' => mel_ui_cierres($closings),
        'resumen' => mel_ui_resumen($races, $closings),
        'faltantes' => mel_ui_faltantes(),
        default => '',
    };

    header('Content-Type: text/html; charset=utf-8');
    if ($version !== '') {
        header('X-Mel-Version: ' . $version);
    }
    echo $html;
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MelBet - auditoría de cierres</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1320px; margin: 0 auto; padding: 24px 18px 48px; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 14px; margin: 22px 0 8px; color: #cfe0f7; }
    .sub { color: #8ba0bd; font-size: 13px; margin-bottom: 14px; }
    .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; margin: 14px 0; }
    .card { background: #121c2e; border: 1px solid #1f2d45; border-radius: 12px; padding: 12px 14px; }
    .card .l { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .8px; }
    .card .v { font-size: 17px; font-weight: 700; margin-top: 4px; }
    table { width: 100%; border-collapse: collapse; background: #121c2e; border: 1px solid #1f2d45; border-radius: 12px; overflow: hidden; }
    th, td { padding: 7px 9px; text-align: left; font-size: 12px; border-bottom: 1px solid #1b2940; }
    th { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .6px; }
    tr:last-child td { border-bottom: 0; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .ok { color: #4ade80; } .bad { color: #f87171; } .muted { color: #8ba0bd; }
    .flash { background: #13253f; border: 1px solid #24406b; color: #cfe0f7; padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 13px; }
    .scroll { overflow-x: auto; }
    .same { color: #4ade80; font-weight: 700; }
    .diff { color: #f87171; font-weight: 700; }
    .warn { color: #fbbf24; font-weight: 700; }
    .pill-antes, .pill-despues, .pill-igual { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 10px; font-weight: 700; letter-spacing: .4px; text-transform: uppercase; }
    .pill-antes { background: #0f2a4a; color: #60a5fa; border: 1px solid #1d4b7a; }
    .pill-despues { background: #3a1a2a; color: #f0abfc; border: 1px solid #6b2f4d; }
    .pill-igual { background: #1f2d45; color: #94a3b8; border: 1px solid #324665; }
    .tabs { display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #1f2d45; margin: 18px 0 0; }
    .tab { appearance: none; background: #101a2b; color: #8ba0bd; border: 1px solid #1f2d45; border-bottom: 0; border-radius: 10px 10px 0 0; padding: 9px 14px; font-size: 12px; font-weight: 600; cursor: pointer; }
    .tab:hover { color: #cfe0f7; }
    .tab.active { background: #16233a; color: #e6edf7; border-color: #2c3f5e; }
    .tab .cnt { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 999px; background: #0b1220; border: 1px solid #2c3f5e; font-size: 10px; color: #8ba0bd; }
    .tab.active .cnt { color: #e6edf7; }
    .panel { padding-top: 4px; }
    .panel[hidden] { display: none; }
    #live-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: #4ade80; margin-right: 6px; vertical-align: middle; }
    #live-dot.stale { background: #fbbf24; }
    #live-dot.dead { background: #f87171; }
    pre { background: #0a1120; border: 1px solid #1c2a42; border-radius: 10px; padding: 10px 12px; font-size: 11px; overflow: auto; color: #c7d6ea; }
    .small { font-size: 12px; color: #8ba0bd; line-height: 1.55; }
    code { background: #0a1120; border: 1px solid #1c2a42; padding: 1px 5px; border-radius: 5px; font-size: 11px; }
</style>
</head>
<body>
<div class="wrap">
    <h1>MelBet · auditoría de cierres</h1>
    <div class="sub"><span id="live-dot"></span>Se actualiza solo cada <?= MEL_POLL_SECONDS ?> s sin recargar · horas HST y VET · salida por las PCs (<span data-bind="proxy"><?= mel_h((string) ($snapshot['proxy'] ?? '')) ?></span>) · API <code>service-api/main-line-feed/v3/games1x2</code></div>

    <?php if ($snapshot === []): ?>
        <div class="flash">Sin datos todavía. El watcher debe correr: <code>php includes/melbet.php --once</code> o el servicio <code>melbet-watch</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 30 && !$melPausado) ? '' : ' hidden' ?>>El watcher no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>melbet-watch</code>.</div>
        <div id="db-alert" class="flash bad"<?= (($snapshot['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= mel_h((string) ($snapshot['db_error'] ?? '')) ?></span></div>
        <div id="pause-alert" class="flash"<?= $melPausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume_hst"><?= mel_h($melResume) ?></b> HST (sin carreras del sistema a &lt;10 min). Se reactiva solo.</div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización (HST)</div><div class="v" data-bind="updated_hst"><?= mel_h((string) ($snapshot['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Última actualización (VET)</div><div class="v" data-bind="updated_vet"><?= mel_h((string) ($snapshot['updated_vet'] ?? '')) ?></div></div>
            <div class="card"><div class="l">PC / latencia</div><div class="v"><span data-bind="proxy"><?= mel_h((string) ($snapshot['proxy'] ?? '—')) ?></span> <span class="muted" style="font-size:12px">· <span data-bind="proxy_ms"><?= (int) ($snapshot['proxy_ms'] ?? 0) ?></span> ms</span></div></div>
            <div class="card"><div class="l">En línea / en vivo</div><div class="v"><span data-bind="line"><?= (int) ($snapshot['total_line'] ?? 0) ?></span> <span class="muted" style="font-size:12px">/ <span data-bind="live"><?= (int) ($snapshot['total_live'] ?? 0) ?></span></span></div></div>
            <div class="card"><div class="l">API</div><div class="v"><span data-bind="api_ms"><?= (int) ($snapshot['api_ms'] ?? 0) ?></span> ms</div></div>
            <div class="card"><div class="l">Cierres guardados</div><div class="v"><span data-bind="closings"><?= count($closings) ?></span> / <?= MEL_MAX_CLOSINGS ?></div></div>
            <div class="card"><div class="l">Sistema sin MelBet</div><div class="v" data-bind="faltantes"><?= count($melFaltantes) ?></div></div>
            <div class="card"><div class="l">Coinciden ±<?= MEL_DB_TOLERANCE ?> s</div><div class="v"><span data-bind="matches"><?= $dbMatches ?></span> <span class="muted" style="font-size:12px">de <span data-bind="compared"><?= $dbCompared ?></span> comparados</span></div></div>
            <div class="card"><div class="l">BD del sistema</div><div class="v"><span data-bind="db_ok" class="<?= ($snapshot['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snapshot['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></span></div></div>
            <div class="card"><div class="l">Watcher</div><div class="v <?= $melPausado ? 'muted' : 'ok' ?>" data-bind="watcher" data-bool="0"><?= $melPausado ? 'EN PAUSA' : 'ACTIVO' ?></div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="proximas" role="tab">Próximas en MelBet <span class="cnt" data-cnt="proximas"><?= count($races) ?></span></button>
            <button type="button" class="tab" data-tab="cierres" role="tab">Últimos <?= MEL_MAX_CLOSINGS ?> cierres <span class="cnt" data-cnt="cierres"><?= count($closings) ?></span></button>
            <button type="button" class="tab" data-tab="resumen" role="tab">Resumen por hipódromo <span class="cnt" data-cnt="resumen"><?= count($races) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes" role="tab">Sistema sin MelBet <span class="cnt" data-cnt="faltantes"><?= count($melFaltantes) ?></span></button>
        </div>

        <section id="tab-proximas" class="panel"><?= mel_ui_proximas($races) ?></section>
        <section id="tab-cierres" class="panel" hidden><?= mel_ui_cierres($closings) ?></section>
        <section id="tab-resumen" class="panel" hidden><?= mel_ui_resumen($races, $closings) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= mel_ui_faltantes() ?></section>

        <h2>Cómo se detecta el cierre</h2>
        <div class="small">
            <p>MelBet publica la línea de carreras en <code>service-api/main-line-feed/v3/games1x2</code> y las que ya están en juego
                en <code>main-live-feed/v3/games1x2</code>. La línea solo trae carreras <b>por salir</b>: cuando una sale, desaparece
                de la línea y aparece en vivo (<code>scores.info = "The race has started"</code>).</p>
            <p>Se registra un cierre cuando una carrera de la pasada anterior ya no está en la línea (y su salida era inminente),
                o cuando aparece en vivo. Se guarda el instante de detección, el <b>post programado</b> (<code>startTs</code>) y su
                <b>Δ vs post</b>.</p>
            <p>La comparación con el sistema se hace por <b>pista + hora programada</b> (HST), porque la API no expone el número
                de carrera. Se toleran <?= MEL_MATCH_WINDOW ?> s de diferencia de horario.</p>
            <p>Datos en <code>ww_data/melbet/cierres.json</code> (máx. <?= MEL_MAX_CLOSINGS ?>), snapshot en <code>ww_data/melbet/snapshot.json</code>.
                Este watcher <b>solo audita</b>: no modifica la tabla <code>carrera</code>.</p>
        </div>

        <?php if ($log !== []): ?>
            <h2>Últimas líneas del watcher</h2>
            <pre><?= mel_h(implode("\n", $log)) ?></pre>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var REFRESH_MS = <?= MEL_POLL_SECONDS * 1000 ?>;
    var names = ['proximas', 'cierres', 'resumen', 'faltantes'];
    var versions = { proximas: '', cierres: '', resumen: '', faltantes: '' };
    var active = null;
    var fallos = 0;
    var refreshMs = REFRESH_MS;
    var timer = null;

    var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.panel'));
    var dot = document.getElementById('live-dot');

    function programar(ms) {
        if (timer) { clearTimeout(timer); }
        timer = setTimeout(tick, Math.max(3000, ms || refreshMs));
    }

    function show(name) {
        if (names.indexOf(name) < 0) { name = names[0]; }
        active = name;
        tabs.forEach(function (t) { t.classList.toggle('active', t.dataset.tab === name); });
        panels.forEach(function (p) { p.hidden = p.id !== 'tab-' + name; });
    }

    function bind(data) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-bind]'), function (el) {
            var k = el.dataset.bind;
            if (!(k in data)) { return; }
            if (k === 'db_ok') {
                el.textContent = data[k] ? 'OK' : 'ERROR';
                el.className = data[k] ? 'ok' : 'bad';
            } else if (k === 'watcher') {
                el.textContent = data.paused ? 'EN PAUSA' : 'ACTIVO';
                el.className = 'v ' + (data.paused ? 'muted' : 'ok');
            } else {
                el.textContent = data[k];
            }
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-cnt]'), function (el) {
            var k = el.dataset.cnt;
            if (data.counts && (k in data.counts)) { el.textContent = data.counts[k]; }
        });
        var edad = document.getElementById('age-alert');
        if (edad) { edad.hidden = !!data.paused || !(typeof data.age === 'number' && data.age > 30); }
        var pausa = document.getElementById('pause-alert');
        if (pausa) { pausa.hidden = !data.paused; }
        var dbe = document.getElementById('db-alert');
        if (dbe) { dbe.hidden = !!data.db_ok; }
        if (dot) {
            dot.className = data.age > 30 ? 'stale' : '';
            dot.title = data.age > 30 ? 'sin actualizar' : 'actualizado';
        }
        if (typeof data.refresh_ms === 'number' && data.refresh_ms > 0) {
            refreshMs = data.refresh_ms;
        }
    }

    function cargarPanel(name, forzar) {
        if (!name) { return Promise.resolve(); }
        var v = forzar ? '' : (versions[name] || '');
        var url = '?solo=' + encodeURIComponent(name) + (v ? '&v=' + encodeURIComponent(v) : '');
        return fetch(url, { cache: 'no-store', credentials: 'same-origin' })
            .then(function (res) {
                if (res.status === 204) { return null; }
                if (!res.ok) { throw new Error('http ' + res.status); }
                var nv = res.headers.get('X-Mel-Version');
                return res.text().then(function (html) {
                    var panel = document.getElementById('tab-' + name);
                    if (panel) { panel.innerHTML = html; }
                    if (nv) { versions[name] = nv; }
                });
            });
    }

    function tick() {
        fetch('?solo=json', { cache: 'no-store', credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) { throw new Error('http ' + res.status); }
                return res.json();
            })
            .then(function (data) {
                fallos = 0;
                bind(data);
                return cargarPanel(active, false).catch(function () { });
            })
            .catch(function () {
                fallos++;
                if (dot) {
                    dot.className = fallos >= 3 ? 'dead' : 'stale';
                    dot.title = fallos >= 3 ? 'sin conexión con el servidor' : 'sin respuesta';
                }
            })
            .then(function () { programar(); });
    }

    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            show(t.dataset.tab);
            if (window.history && history.replaceState) {
                history.replaceState(null, '', '#' + t.dataset.tab);
            }
            cargarPanel(t.dataset.tab, false).catch(function () { });
        });
    });

    var h = (location.hash || '').replace('#', '');
    show(names.indexOf(h) >= 0 ? h : names[0]);

    cargarPanel(active, false).catch(function () { });
    tick();
})();
</script>
</body>
</html>
