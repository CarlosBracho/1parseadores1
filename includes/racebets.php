<?php

declare(strict_types=1);

/**
 * RaceBets - auditoria de cierres de carreras contra la BD del sistema.
 *
 * - Web:  https://parseadores1.us.to/includes/racebets.php
 * - CLI:  php includes/racebets.php --once | --daemon | --status
 *
 * Fuente: pagina del calendario de RaceBets, que trae en
 * window.__INITIAL_SSR_STATE__ -> calendar.events[] con:
 *   title (hipodromo), country, races[] { id, number, post_time (unix), status }
 *
 * OJO con la fecha: la URL /calendar/AAAA-MM-DD/ usa la fecha del sitio
 * (UTC/Dublin). Las carreras de la tarde en EE.UU. caen en el dia UTC
 * siguiente, por eso se piden dos dias y se filtra por post_time. La
 * comparacion con la BD usa la fecha HST del post_time.
 *
 * Estados vistos: OPN (open), STR (starting), FNL (final), CNC (cancelled),
 * RVW (review). Se registra el cierre al pasar de OPN a STR/FNL/CNC.
 *
 * Acceso: RaceBets bloquea IPs de EE.UU. Transporte principal: la VPN del
 * servidor (Proton, SOCKS5 local 127.0.0.1:25344). Respaldo opcional: las
 * PCs registradas en el panel de proxies (tuneles 3proxy en 127.0.0.1:900X).
 */

const RB_HOME = 'https://www.racebets.com/en/horse-racing/calendar/';
const RB_POLL_SECONDS = 8;
const RB_OFFSET = 5;
const RB_MAX_CLOSINGS = 1000;
const RB_DB_TOLERANCE = 30;
const RB_DB_MAX_DAYS = 4;
const RB_REGISTRO_DAYS = 90;

const RB_STATUS = [
    'OPN' => 'OPEN',
    'STR' => 'STARTING',
    'FNL' => 'FINAL',
    'CNC' => 'CANCELLED',
    'RVW' => 'REVIEW',
];

const RB_ALIAS = [
    'HARRAHS PHILLY HARNESS' => 'HARRAHS PHILADELPHIA',
    'HARRAHS PHILLY' => 'HARRAHS PHILADELPHIA',
    'SARATOGA HARNESS' => 'SARATOGA CARRETAS',
    'EVANGELINE PM' => 'EVANGELINE DOWNS',
];

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';

function rb_data_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'racebets';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function rb_file(string $name): string
{
    return rb_data_dir() . DIRECTORY_SEPARATOR . $name;
}

function rb_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function rb_write_json(string $file, array $data, bool $onlyIfChanged = false): void
{
    static $cache = [];

    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('JSON invalido para ' . basename($file));
    }
    if ($onlyIfChanged) {
        if (!is_file($file)) {
            $cache[$file] = null;
        }
        $hash = md5($json);
        if (($cache[$file] ?? null) === $hash) {
            return;
        }
        $cache[$file] = $hash;
    }

    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, $json) === false) {
        unset($cache[$file]);
        throw new RuntimeException('No se pudo escribir ' . basename($file));
    }
    @chmod($tmp, 0664);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('No se pudo mover ' . basename($file));
    }
    @chmod($file, 0664);
}

function rb_log(string $msg): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    @file_put_contents(rb_file('watch.log'), $line, FILE_APPEND | LOCK_EX);
    $size = @filesize(rb_file('watch.log'));
    if ($size !== false && $size > 262144) {
        $lines = @file(rb_file('watch.log'), FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents(rb_file('watch.log'), implode("\n", array_slice($lines, -200)) . "\n", LOCK_EX);
        }
    }
}

function rb_fmt_iso(?string $iso, string $tz): string
{
    if ($iso === null || $iso === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($iso, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($tz))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return '';
    }
}

function rb_ts(?string $iso): int
{
    if ($iso === null || $iso === '') {
        return 0;
    }
    try {
        return (new DateTimeImmutable($iso, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

function rb_hst_ts(string $hst): int
{
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $hst) !== 1) {
        return 0;
    }
    try {
        return (new DateTimeImmutable($hst, new DateTimeZone('Pacific/Honolulu')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

function rb_db_ts(string $fecha, string $hora): int
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1) {
        return 0;
    }
    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $hora) !== 1) {
        return 0;
    }
    try {
        return (new DateTimeImmutable($fecha . ' ' . $hora, new DateTimeZone('Pacific/Honolulu')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

function rb_status_label(string $code): string
{
    return RB_STATUS[$code] ?? ('UNKNOWN_' . $code);
}

function rb_is_open(string $code): bool
{
    return $code === 'OPN';
}

function rb_is_closed(string $code): bool
{
    return $code === 'STR' || $code === 'FNL' || $code === 'CNC';
}

// ---------------------------------------------------------------------------
// Proxies de las PCs y descarga
// ---------------------------------------------------------------------------

require_once __DIR__ . '/proxy_pool.php';

/**
 * (El acceso a las PCs lo maneja includes/proxy_pool.php: failover, latencia
 * y cooldown. Aqui solo se usa para descargar el calendario.)
 */

/**
 * Extrae window.__INITIAL_SSR_STATE__ de la pagina.
 *
 * @return array<string, mixed>
 */
function rb_ssr(string $html): array
{
    $pos = strpos($html, '__INITIAL_SSR_STATE__');
    if ($pos === false) {
        return [];
    }
    $start = strpos($html, '{', $pos);
    if ($start === false) {
        return [];
    }
    $depth = 0;
    $inStr = false;
    $esc = false;
    $end = null;
    for ($i = $start, $len = strlen($html); $i < $len; $i++) {
        $ch = $html[$i];
        if ($inStr) {
            if ($esc) {
                $esc = false;
            } elseif ($ch === '\\') {
                $esc = true;
            } elseif ($ch === '"') {
                $inStr = false;
            }
            continue;
        }
        if ($ch === '"') {
            $inStr = true;
            continue;
        }
        if ($ch === '{') {
            $depth++;
        } elseif ($ch === '}') {
            $depth--;
            if ($depth === 0) {
                $end = $i;
                break;
            }
        }
    }
    if ($end === null) {
        return [];
    }
    $data = json_decode(substr($html, $start, $end - $start + 1), true);
    return is_array($data) ? $data : [];
}

/**
 * Extrae las carreras del HTML SSR del calendario.
 *
 * @return array<int, array<string, mixed>>
 */
function rb_races_from_html(string $body): array
{
    $sr = rb_ssr($body);
    $events = $sr['calendar']['events'] ?? null;
    if (!is_array($events)) {
        return [];
    }

    $races = [];
    foreach ($events as $ev) {
        $title = (string) ($ev['title'] ?? $ev['title_i18n'] ?? '');
        $country = strtoupper((string) ($ev['country'] ?? ''));
        $eventId = (string) ($ev['id'] ?? '');
        foreach ((array) ($ev['races'] ?? []) as $r) {
            $id = (string) ($r['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $postTs = (int) ($r['post_time'] ?? 0);
            $races[$id] = [
                'id' => $id,
                'eventId' => $eventId,
                'track' => $title,
                'country' => $country,
                'number' => (int) ($r['number'] ?? 0),
                'postTs' => $postTs,
                'postTimeUtc' => $postTs > 0 ? gmdate('Y-m-d\TH:i:s\Z', $postTs) : '',
                'status' => strtoupper((string) ($r['status'] ?? '')),
            ];
        }
    }
    return array_values($races);
}

/**
 * Descarga el calendario por la VPN del servidor (transporte principal).
 * Devuelve null si la VPN no esta disponible o la pagina no es valida
 * (p.ej. si el .conf de Proton cae en una salida de EE.UU.).
 *
 * @param string[] $fechas
 * @param callable(string):bool $validate
 * @return array{proxy: string, proxy_ms: int, races: array<int, array<string, mixed>>}|null
 */
function rb_fetch_vpn(array $fechas, callable $validate): ?array
{
    static $ultimoAviso = 0;

    require_once __DIR__ . '/vpn.php';
    if (vpn_socks_url() === null) {
        return null;
    }

    $races = [];
    $ms = 0;
    foreach ($fechas as $fecha) {
        $ch = curl_init(RB_HOME . $fecha . '/');
        if (!vpn_apply_proxy($ch)) {
            curl_close($ch);
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8', 'Accept-Language: en-US,en;q=0.9'],
        ]);
        $t0 = microtime(true);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ms += (int) round((microtime(true) - $t0) * 1000);

        if (!is_string($body) || $code !== 200 || !$validate($body)) {
            if (time() - $ultimoAviso >= 300) {
                rb_log('VPN no sirve (' . ($err !== '' ? $err : 'http ' . $code) . ', ' . $ms . ' ms): se usan las PCs');
                $ultimoAviso = time();
            }
            return null;
        }
        foreach (rb_races_from_html($body) as $r) {
            $races[$r['id']] = $r;
        }
    }

    if ($races === []) {
        return null;
    }

    return ['proxy' => 'vpn', 'proxy_ms' => $ms, 'races' => array_values($races)];
}

/**
 * Descarga el calendario (hoy y manana UTC).
 *
 * Transporte principal: la VPN del servidor (Proton, SOCKS5 local).
 * Respaldo opcional: el pool de PCs (primero la de menor latencia).
 *
 * @return array{proxy: string, proxy_ms: int, races: array<int, array<string, mixed>>}
 */
function rb_fetch(): array
{
    $fechas = [gmdate('Y-m-d'), gmdate('Y-m-d', time() + 86400)];
    $validate = static function (string $body): bool {
        return strpos($body, '__INITIAL_SSR_STATE__') !== false;
    };

    // 1) VPN del servidor: principal si responde con la pagina valida.
    try {
        $vpn = rb_fetch_vpn($fechas, $validate);
        if ($vpn !== null) {
            return $vpn;
        }
    } catch (Throwable $e) {
        rb_log('VPN error: ' . $e->getMessage());
    }

    // 2) PCs del pool: opcional / respaldo.
    $order = pxp_order('racebets');
    if ($order === []) {
        throw new RuntimeException('sin VPN ni PCs disponibles');
    }

    $ultimo = '';
    foreach ($order as $pc) {
        try {
            $races = [];
            $ms = 0;
            foreach ($fechas as $fecha) {
                $res = pxp_request_on('racebets', $pc, RB_HOME . $fecha . '/', $validate);
                $ms += (int) $res['ms'];
                foreach (rb_races_from_html($res['body']) as $r) {
                    $races[$r['id']] = $r;
                }
            }
            if ($races === []) {
                throw new RuntimeException('sin carreras');
            }
            return ['proxy' => $pc, 'proxy_ms' => $ms, 'races' => array_values($races)];
        } catch (Throwable $e) {
            $ultimo = $pc . ': ' . $e->getMessage();
        }
    }

    throw new RuntimeException('ninguna PC respondio (' . $ultimo . ')');
}

// ---------------------------------------------------------------------------
// Comparacion de nombres y BD
// ---------------------------------------------------------------------------

function rb_norm_track(string $name): string
{
    $s = strtoupper(trim($name));
    $s = strtr($s, [
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
        'Ñ' => 'N', 'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
    ]);
    $s = str_replace("'", '', $s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

function rb_canon(string $norm): string
{
    return RB_ALIAS[$norm] ?? $norm;
}

function rb_track_score(string $dbNorm, string $rbNorm): int
{
    $dbNorm = rb_canon($dbNorm);
    $rbNorm = rb_canon($rbNorm);
    if ($dbNorm === '' || $rbNorm === '') {
        return 0;
    }
    if ($dbNorm === $rbNorm) {
        return 3;
    }
    $short = strlen($dbNorm) <= strlen($rbNorm) ? $dbNorm : $rbNorm;
    $long = $short === $dbNorm ? $rbNorm : $dbNorm;
    if (preg_match('/\b' . preg_quote($short, '/') . '\b/u', $long) !== 1) {
        return 0;
    }
    $extra = trim(str_replace($short, '', $long));
    if ($extra === '') {
        return 2;
    }
    $allowed = ['PARK', 'DOWNS', 'RACEWAY', 'RACETRACK', 'RACE', 'COURSE', 'SPEEDWAY', 'HARNESS', 'AT', 'OF', 'THE'];
    foreach (preg_split('/\s+/u', $extra) ?: [] as $word) {
        if (!in_array($word, $allowed, true)) {
            return 0;
        }
    }
    return 2;
}

function rb_db(): ?mysqli
{
    static $db = null;
    static $tried = false;

    if ($tried && $db instanceof mysqli) {
        try {
            if (@$db->ping()) {
                return $db;
            }
        } catch (Throwable $e) {
            // reconectar
        }
        $db = null;
    }

    $tried = true;
    try {
        $db = (static function (): ?mysqli {
            $conexionbanca = null;
            include __DIR__ . '/../Connections/conexionbanca.php';
            return $conexionbanca instanceof mysqli ? $conexionbanca : null;
        })();
    } catch (Throwable $e) {
        $db = null;
    }
    return $db;
}

/**
 * @param string[] $dates
 * @return array<string, array<int, array<int, array<string, mixed>>>>
 */
function rb_db_index(array $dates): array
{
    $idx = [];
    if ($dates === []) {
        return $idx;
    }
    $db = rb_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $ph = implode(',', array_fill(0, count($dates), '?'));
    $sql = "SELECT ca.cod_carrera, ca.num_carrera, ca.fec_carrera, ca.hor_carrera,
                   ca.est_carrera, ca.est_cierre, ca.ABIERTOX, ca.CERRADOX,
                   ca.nom_hipodromo, hi.pre_hipodromo
            FROM carrera ca
            JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
            WHERE ca.fec_carrera IN ($ph)
            ORDER BY ca.fec_carrera, ca.num_carrera, ca.est_carrera ASC, ca.est_cierre ASC";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('BD prepare: ' . $db->error);
    }
    $st->bind_param(str_repeat('s', count($dates)), ...$dates);
    $st->execute();
    $res = $st->get_result();
    while ($row = $res->fetch_assoc()) {
        $fecha = (string) $row['fec_carrera'];
        $num = (int) $row['num_carrera'];
        $idx[$fecha][$num][] = $row;
    }
    $st->close();
    return $idx;
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>|null
 */
function rb_db_pick(array $rows, string $track): ?array
{
    $n = rb_canon(rb_norm_track($track));
    if ($n === '') {
        return null;
    }
    $scored = [];
    $max = 0;
    foreach ($rows as $row) {
        $t = rb_norm_track((string) ($row['nom_hipodromo'] ?? ''));
        $score = rb_track_score($t, $n);
        if ($score > 0) {
            $scored[] = [$score, $row, $t];
            $max = max($max, $score);
        }
    }
    if ($scored === []) {
        return null;
    }
    $names = [];
    $pick = null;
    foreach ($scored as [$score, $row, $t]) {
        if ($score !== $max) {
            continue;
        }
        $names[$t] = true;
        $pick ??= $row;
    }
    return count($names) > 1 ? null : $pick;
}

function rb_db_estado(int $estCarrera, int $estCierre): string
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

/**
 * @param array<string, mixed> $c
 * @return string[]
 */
function rb_closing_dates(array $c): array
{
    $out = [];
    $post = substr((string) ($c['postTimeHst'] ?? ''), 0, 10);
    $det = substr((string) ($c['detectedHst'] ?? ''), 0, 10);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $post) === 1) {
        $out[] = $post;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $det) === 1) {
        $out[] = $det;
        $ts = strtotime($det . ' 00:00:00 UTC');
        if ($ts !== false) {
            $out[] = gmdate('Y-m-d', $ts - 86400);
        }
    }
    return array_values(array_unique($out));
}

/**
 * @param array<int, array<string, mixed>> $closings
 * @return array{ok: bool, error: string, checked_utc: string}
 */
function rb_db_enrich(array &$closings): array
{
    if ($closings === []) {
        return ['ok' => true, 'error' => '', 'checked_utc' => ''];
    }
    if (!rb_db() instanceof mysqli) {
        return ['ok' => false, 'error' => 'BD no disponible', 'checked_utc' => ''];
    }

    $entryDates = [];
    $dates = [];
    foreach ($closings as $i => $c) {
        $entryDates[$i] = rb_closing_dates($c);
        foreach ($entryDates[$i] as $d) {
            $dates[$d] = true;
        }
    }

    $inScope = array_keys($dates);
    rsort($inScope);
    $inScope = array_slice($inScope, 0, RB_DB_MAX_DAYS);
    $scope = array_flip($inScope);

    try {
        $idx = rb_db_index($inScope);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'checked_utc' => ''];
    }

    $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

    foreach ($closings as $i => &$c) {
        unset($c['db_checked_utc']);

        $track = (string) ($c['track'] ?? '');
        $num = (int) ($c['raceNumber'] ?? 0);

        $inDate = null;
        foreach ($entryDates[$i] as $d) {
            if (isset($scope[$d])) {
                $inDate = $d;
                break;
            }
        }
        if ($inDate === null) {
            continue;
        }

        $row = null;
        foreach ($entryDates[$i] as $d) {
            if (!isset($scope[$d])) {
                continue;
            }
            $row = rb_db_pick($idx[$d][$num] ?? [], $track);
            if ($row !== null) {
                break;
            }
        }

        $c['db_found'] = $row !== null;
        unset($c['db_cod_carrera'], $c['db_track'], $c['db_hora'], $c['db_estado'],
            $c['db_cerrador'], $c['db_closed'], $c['db_delta'], $c['db_coincide'],
            $c['db_delta_post'], $c['db_coincide_post']);

        if ($row === null) {
            continue;
        }

        $ec = (int) $row['est_carrera'];
        $ei = (int) $row['est_cierre'];
        $c['db_cod_carrera'] = (int) $row['cod_carrera'];
        $c['db_track'] = (string) $row['nom_hipodromo'];
        $c['db_hora'] = (string) $row['hor_carrera'];
        $c['db_estado'] = rb_db_estado($ec, $ei);
        $cerrador = trim((string) ($row['CERRADOX'] ?? ''));
        if ($cerrador === '') {
            $cerrador = trim((string) ($row['ABIERTOX'] ?? ''));
        }
        $c['db_cerrador'] = substr($cerrador, 0, 24);
        $c['db_closed'] = $ec === 0;
        $c['db_delta'] = null;
        $c['db_coincide'] = null;
        $c['db_delta_post'] = null;
        $c['db_coincide_post'] = null;

        $dbTs = rb_db_ts((string) $row['fec_carrera'], (string) $row['hor_carrera']);
        $detTs = (int) ($c['detectedTs'] ?? 0);
        if ($detTs <= 0) {
            $detTs = rb_hst_ts((string) ($c['detectedHst'] ?? ''));
        }
        $postTs = (int) ($c['postTs'] ?? 0);

        if ($ec === 0 && $dbTs > 0) {
            if ($detTs > 0) {
                $c['db_delta'] = $dbTs - $detTs;
                $c['db_coincide'] = abs($c['db_delta']) <= RB_DB_TOLERANCE;
            }
            if ($postTs > 0) {
                $c['db_delta_post'] = $dbTs - $postTs;
                $c['db_coincide_post'] = abs($c['db_delta_post']) <= RB_DB_TOLERANCE;
            }
        }
        ca_apply($c, null, time());
    }
    unset($c);

    return ['ok' => true, 'error' => '', 'checked_utc' => $nowUtc];
}

/**
 * @param array<int, array<string, mixed>> $rbRaces
 * @return array<string, mixed>
 */
function rb_db_today_missing(array $rbRaces): array
{
    $empty = [
        'ok' => false, 'error' => 'BD no disponible', 'fecha' => '',
        'total' => 0, 'matched' => 0, 'missing' => 0, 'tracks' => [], 'keys' => [],
    ];
    $db = rb_db();
    if (!$db instanceof mysqli) {
        return $empty;
    }

    $hst = new DateTimeZone('Pacific/Honolulu');
    $now = new DateTimeImmutable('now', $hst);
    $fecha = $now->format('Y-m-d');

    try {
        $st = $db->prepare(
            "SELECT ca.num_carrera, ca.hor_carrera, ca.est_carrera, ca.est_cierre,
                    ca.nom_hipodromo, hi.pre_hipodromo
             FROM carrera ca
             JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
             WHERE ca.fec_carrera = ?
             ORDER BY ca.nom_hipodromo, ca.num_carrera"
        );
        if ($st === false) {
            throw new RuntimeException('BD prepare: ' . $db->error);
        }
        $st->bind_param('s', $fecha);
        $st->execute();
        $res = $st->get_result();
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'fecha' => $fecha,
            'total' => 0, 'matched' => 0, 'missing' => 0, 'tracks' => [], 'keys' => []];
    }

    // Reuniones que RaceBets trae ahora (por nombre y por numero).
    $byName = [];
    $keysRb = [];
    foreach ($rbRaces as $r) {
        $name = rb_norm_track((string) ($r['track'] ?? ''));
        $num = (int) ($r['number'] ?? 0);
        if ($name === '') {
            continue;
        }
        $byName[$name] = true;
        $keysRb[$name . '|' . $num] = true;
    }

    $keys = [];
    $tracks = [];
    $total = 0;
    $matched = 0;
    $ventana = 43200;
    $atras = 3600;

    while ($row = $res->fetch_assoc()) {
        $nombre = trim((string) $row['nom_hipodromo']);
        $norm = rb_norm_track($nombre);
        $num = (int) $row['num_carrera'];
        $keys[$norm . '|' . $num] = true;

        $hora = (string) $row['hor_carrera'];
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $hora) !== 1) {
            continue;
        }
        $ts = rb_db_ts($fecha, $hora);
        if ($ts <= 0 || $ts < $now->getTimestamp() - $atras || $ts > $now->getTimestamp() + $ventana) {
            continue;
        }
        $total++;

        $match = false;
        foreach ($byName as $rbName => $_) {
            if (rb_track_score($norm, (string) $rbName) > 0) {
                $match = true;
                break;
            }
        }
        if ($match) {
            $matched++;
            continue;
        }

        if (!isset($tracks[$norm])) {
            $tracks[$norm] = ['track' => $nombre, 'code' => (string) $row['pre_hipodromo'],
                'total' => 0, 'matched' => 0, 'missing' => 0, 'numbers' => []];
        }
        $tracks[$norm]['total']++;
        $tracks[$norm]['missing']++;
        $tracks[$norm]['numbers'][] = ['num' => $num, 'hora' => $hora,
            'estado' => rb_db_estado((int) $row['est_carrera'], (int) $row['est_cierre'])];
    }
    $st->close();

    $list = array_values($tracks);
    usort($list, static function (array $a, array $b): int {
        return [$b['missing'], $a['track']] <=> [$a['missing'], $b['track']];
    });

    return [
        'ok' => true, 'error' => '', 'fecha' => $fecha,
        'total' => $total, 'matched' => $matched, 'missing' => $total - $matched,
        'tracks' => $list, 'keys' => array_keys($keys),
    ];
}

/**
 * @param array<string, mixed> $dbToday
 * @return array<string, array<string, mixed>>
 */
function rb_registro_update(array $dbToday): array
{
    $file = rb_file('registro_diario.json');
    $reg = rb_read_json($file);

    if (($dbToday['ok'] ?? false) === true && ($dbToday['fecha'] ?? '') !== '') {
        $fecha = (string) $dbToday['fecha'];
        $dia = '';
        try {
            $dt = new DateTimeImmutable($fecha, new DateTimeZone('Pacific/Honolulu'));
            $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
            $dia = $dias[(int) $dt->format('w')];
        } catch (Throwable $e) {
            $dia = '';
        }

        $tracks = [];
        foreach ((array) ($dbToday['tracks'] ?? []) as $t) {
            if ((int) ($t['missing'] ?? 0) === 0) {
                continue;
            }
            $nums = [];
            foreach ((array) ($t['numbers'] ?? []) as $n) {
                $nums[] = (int) ($n['num'] ?? 0);
            }
            sort($nums);
            $tracks[] = [
                'track' => (string) ($t['track'] ?? ''),
                'code' => (string) ($t['code'] ?? ''),
                'total' => (int) ($t['total'] ?? 0),
                'missing' => (int) ($t['missing'] ?? 0),
                'numbers' => $nums,
            ];
        }
        usort($tracks, static function (array $a, array $b): int {
            return [$b['missing'], $a['track']] <=> [$a['missing'], $b['track']];
        });

        $reg[$fecha] = [
            'fecha' => $fecha,
            'dia' => $dia,
            'total' => (int) ($dbToday['total'] ?? 0),
            'matched' => (int) ($dbToday['matched'] ?? 0),
            'missing' => (int) ($dbToday['missing'] ?? 0),
            'tracks' => $tracks,
        ];
    }

    krsort($reg);
    if (count($reg) > RB_REGISTRO_DAYS) {
        $reg = array_slice($reg, 0, RB_REGISTRO_DAYS, true);
    }

    if (($dbToday['ok'] ?? false) === true) {
        rb_write_json($file, $reg, true);
    }

    return $reg;
}

/**
 * @return array<string, mixed>
 */
function rb_poll(bool $prime = false): array
{
    $t0 = microtime(true);
    $fetched = rb_fetch();
    $races = $fetched['races'];
    $proxy = $fetched['proxy'];
    $proxyMs = (int) ($fetched['proxy_ms'] ?? 0);
    $apiMs = (int) round((microtime(true) - $t0) * 1000);

    $prev = rb_read_json(rb_file('snapshot.json'));
    $closings = rb_read_json(rb_file('cierres.json'));
    $prevIds = [];
    foreach ($closings as $c) {
        $prevIds[(string) ($c['raceId'] ?? '')] = true;
    }
    $prevStatuses = is_array($prev['statuses'] ?? null) ? $prev['statuses'] : [];
    $closedIds = [];
    foreach ((array) ($prev['closed_ids'] ?? []) as $cid) {
        $closedIds[(string) $cid] = true;
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowTs = $now->getTimestamp();
    $prevPollUtc = (string) ($prev['updated_utc'] ?? '');

    $out = [];
    $statuses = [];
    $newClosings = 0;
    $proximoAbierto = null;

    foreach ($races as $r) {
        $id = (string) ($r['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $status = (string) ($r['status'] ?? '');
        $postTs = (int) ($r['postTs'] ?? 0);
        $statuses[$id] = $status;

        if (rb_is_open($status) && $postTs > 0 && $postTs >= $nowTs - 3600) {
            $proximoAbierto = $proximoAbierto === null ? $postTs : min($proximoAbierto, $postTs);
        }

        $out[] = [
            'id' => $id,
            'track' => (string) ($r['track'] ?? ''),
            'country' => (string) ($r['country'] ?? ''),
            'raceNumber' => (int) ($r['number'] ?? 0),
            'postTimeUtc' => (string) ($r['postTimeUtc'] ?? ''),
            'postTimeHst' => rb_fmt_iso((string) ($r['postTimeUtc'] ?? ''), 'Pacific/Honolulu'),
            'postTimeVet' => rb_fmt_iso((string) ($r['postTimeUtc'] ?? ''), 'America/Caracas'),
            'postTs' => $postTs,
            'status' => $status,
            'statusLabel' => rb_status_label($status),
        ];

        $prevStatus = isset($prevStatuses[$id]) ? (string) $prevStatuses[$id] : null;
        if (!$prime
            && $prevStatus !== null
            && $prevStatus !== $status
            && rb_is_open($prevStatus)
            && rb_is_closed($status)
            && !isset($closedIds[$id])) {
            $detectedHst = $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s');
            $detectedVet = $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s');
            $event = [
                'raceId' => $id,
                'track' => (string) ($r['track'] ?? ''),
                'country' => (string) ($r['country'] ?? ''),
                'raceNumber' => (int) ($r['number'] ?? 0),
                'postTimeUtc' => (string) ($r['postTimeUtc'] ?? ''),
                'postTimeHst' => rb_fmt_iso((string) ($r['postTimeUtc'] ?? ''), 'Pacific/Honolulu'),
                'postTimeVet' => rb_fmt_iso((string) ($r['postTimeUtc'] ?? ''), 'America/Caracas'),
                'postTs' => $postTs,
                'prevStatus' => $prevStatus,
                'prevStatusLabel' => rb_status_label($prevStatus),
                'newStatus' => $status,
                'newStatusLabel' => rb_status_label($status),
                'prevPollUtc' => $prevPollUtc,
                'detectedUtc' => $now->format('Y-m-d H:i:s'),
                'detectedHst' => $detectedHst,
                'detectedVet' => $detectedVet,
                'detectedTs' => $nowTs,
                'deltaSeconds' => $postTs > 0 ? ($nowTs - $postTs) : null,
            ];
            array_unshift($closings, $event);
            $closedIds[$id] = true;
            $newClosings++;
        }
    }

    // Solo se guardan cierres de carreras que existen en el sistema.
    $dbStatus = rb_db_enrich($closings);
    $closings = array_values(array_filter($closings, static fn(array $c): bool => ($c['db_found'] ?? false) === true));
    $closings = array_slice($closings, 0, RB_MAX_CLOSINGS);
    $newClosings = 0;
    foreach ($closings as $c) {
        if (!isset($prevIds[(string) ($c['raceId'] ?? '')])) {
            $newClosings++;
        }
    }
    $dbToday = rb_db_today_missing($races);
    $registro = rb_registro_update($dbToday);
    $closedList = array_slice(array_keys($closedIds), -2000);

    $snapshot = [
        'updated_utc' => $now->format('Y-m-d H:i:s'),
        'updated_hst' => $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s'),
        'updated_vet' => $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s'),
        'api_ms' => $apiMs,
        'proxy' => $proxy,
        'proxy_ms' => $proxyMs,
        'total_races' => count($races),
        'total_tracks' => count(array_unique(array_column($races, 'track'))),
        'races' => $out,
        'statuses' => $statuses,
        'closed_ids' => $closedList,
        'new_closings' => $newClosings,
        'db_ok' => $dbStatus['ok'],
        'db_error' => $dbStatus['error'],
        'db_enriched_utc' => $dbStatus['checked_utc'] ?? '',
        'db_today' => $dbToday,
    ];

    rb_write_json(rb_file('snapshot.json'), $snapshot);
    rb_write_json(rb_file('cierres.json'), $closings, true);

    return [
        'updated_hst' => $snapshot['updated_hst'],
        'total' => $snapshot['total_races'],
        'tracks' => $snapshot['total_tracks'],
        'api_ms' => $apiMs,
        'proxy' => $proxy,
        'proxy_ms' => $proxyMs,
        'new_closings' => $newClosings,
        'closings' => count($closings),
        'db_ok' => $dbStatus['ok'],
        'missing_today' => (int) ($dbToday['missing'] ?? 0),
        'active' => $proximoAbierto !== null && $proximoAbierto <= $nowTs + 900,
        'next_post_ts' => $proximoAbierto ?? 0,
        'registro_dias' => count($registro),
    ];
}

function rb_watcher_state(bool $pausado, int $espera): void
{
    $hst = new DateTimeZone('Pacific/Honolulu');
    $now = new DateTimeImmutable('now', $hst);

    $data = [
        'paused' => $pausado,
        'resume_ts' => $pausado ? time() + max(1, $espera) : 0,
        'resume_hst' => $pausado ? $now->modify('+' . max(1, $espera) . ' seconds')->format('Y-m-d H:i:s') : '',
        'updated_hst' => $now->format('Y-m-d H:i:s'),
        'motivo' => $pausado ? 'sin carreras abiertas' : 'activo',
    ];

    rb_write_json(rb_file('estado_watcher.json'), $data);
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------
if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--daemon' || $mode === '--once') {
        $lock = @fopen(rb_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[RB] Ya hay un watcher activo.\n");
            exit(1);
        }

        if ($mode === '--once') {
            try {
                $s = rb_poll();
                echo '[RB] ' . $s['updated_hst'] . ' HST | proxy=' . $s['proxy'] . ' (' . $s['proxy_ms'] . 'ms) tracks=' . $s['tracks']
                    . ' races=' . $s['total'] . ' api=' . $s['api_ms'] . 'ms | nuevos_cierres=' . $s['new_closings']
                    . ' | log=' . $s['closings'] . ' | activo=' . ($s['active'] ? '1' : '0') . "\n";
            } catch (Throwable $e) {
                rb_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[RB] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        rb_log('Watcher iniciado (cada ' . RB_POLL_SECONDS . ' s, offset ' . RB_OFFSET . ' s)');
        $estadoPrevio = null;
        $ultimoLatido = 0;
        $gateActiva = true;
        usleep((int) (RB_OFFSET * 1000000));
        while (true) {
            $t = microtime(true);

            // Puerta: solo trabajar si el SISTEMA tiene carreras a < 10 min.
            $gate = ws_gate(600, 120, false);
            if (!$gate['active']) {
                $gateActiva = false;
                $dormir = (float) max(30, min(900, (int) $gate['sleep']));
                if ($estadoPrevio !== true) {
                    $estadoPrevio = true;
                    rb_watcher_state(true, (int) $dormir);
                    rb_log('Sin carreras del sistema a <10 min: pausa de ' . (int) $dormir . ' s'
                        . (is_array($gate['next']) ? ' (proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] . ' #' . $gate['next']['num_carrera'] . ')' : ''));
                } else {
                    rb_watcher_state(true, (int) $dormir);
                }
                if ($t - $ultimoLatido >= 60) {
                    echo '[RB] pausado | sin carreras del sistema a <10 min'
                        . (is_array($gate['next']) ? ' | proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] : '') . "\n";
                    $ultimoLatido = $t;
                }
                usleep((int) ($dormir * 1000000));
                continue;
            }
            $prime = !$gateActiva;
            $gateActiva = true;

            $activa = true;
            $proximo = 0;
            $resumen = '';
            $ok = false;
            $lock = ws_lock(6000);
            if ($lock === null) {
                $resumen = 'otra pasada en curso';
            } else {
                try {
                    $s = rb_poll($prime);
                    $activa = (bool) ($s['active'] ?? true);
                    $proximo = (int) ($s['next_post_ts'] ?? 0);
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        rb_log('Nuevos cierres: ' . $s['new_closings'] . ' (log=' . $s['closings'] . ')');
                    }
                    $resumen = 'proxy=' . $s['proxy'] . ' races=' . $s['total'] . ' api=' . $s['api_ms']
                        . 'ms cierres_nuevos=' . $s['new_closings'];
                } catch (Throwable $e) {
                    rb_log('ERROR ' . $e->getMessage());
                    $resumen = 'ERROR ' . $e->getMessage();
                }
                ws_unlock($lock);
                ws_record('racebets', (int) round((microtime(true) - $t) * 1000), $ok);
            }

            $ahora = microtime(true);

            if (!$activa) {
                $espera = 1800;
                if ($proximo > 0) {
                    $espera = (int) max(60, min(1800, $proximo - time() - 900));
                }
                $dormir = (float) $espera;
            } else {
                $dormir = ws_sleep_to_slot($ahora, (float) RB_OFFSET, (float) RB_POLL_SECONDS);
            }

            $cambio = ($estadoPrevio !== !$activa);
            if ($cambio || !$activa) {
                rb_watcher_state(!$activa, (int) $dormir);
            }
            if ($cambio) {
                $estadoPrevio = !$activa;
                rb_log(!$activa
                    ? 'Sin carreras abiertas: pausa de ' . $dormir . ' s'
                    : 'Actividad detectada: reanudando cada ' . RB_POLL_SECONDS . ' s');
            }

            if ($ahora - $ultimoLatido >= 60) {
                $st = ws_read('racebets');
                echo '[RB] ' . ($activa ? 'activo' : 'pausado') . ' | ' . $resumen
                    . ' | run=' . (int) ($st['last_ms'] ?? 0) . 'ms avg50=' . (float) ($st['avg50_ms'] ?? 0) . "ms\n";
                $ultimoLatido = $ahora;
            }

            usleep((int) ($dormir * 1000000));
        }
    }

    // --status
    $snap = rb_read_json(rb_file('snapshot.json'));
    $closings = rb_read_json(rb_file('cierres.json'));
    if ($snap === []) {
        echo "[RB] Sin datos. Ejecuta --once.\n";
        exit(0);
    }
    echo '[RB] ' . ($snap['updated_hst'] ?? '') . ' HST | proxy=' . ($snap['proxy'] ?? '')
        . ' tracks=' . ($snap['total_tracks'] ?? 0) . ' races=' . ($snap['total_races'] ?? 0)
        . ' api=' . ($snap['api_ms'] ?? 0) . 'ms'
        . ' | BD=' . (($snap['db_ok'] ?? false) ? 'ok' : ('ERROR: ' . (string) ($snap['db_error'] ?? ''))) . "\n";

    $watcher = rb_read_json(rb_file('estado_watcher.json'));
    if (($watcher['paused'] ?? false) === true) {
        echo '[RB] EN PAUSA hasta ' . ($watcher['resume_hst'] ?? '') . ' HST (' . ($watcher['motivo'] ?? '') . ")\n";
    }

    echo '[RB] Cierres guardados: ' . count($closings) . "\n";
    $dt = is_array($snap['db_today'] ?? null) ? $snap['db_today'] : [];
    if (($dt['ok'] ?? false) === true) {
        echo '[RB] Sistema hoy (' . ($dt['fecha'] ?? '') . '): ' . ($dt['total'] ?? 0)
            . ' carreras | en RaceBets: ' . ($dt['matched'] ?? 0)
            . ' | NO estan: ' . ($dt['missing'] ?? 0) . "\n";
        foreach ((array) ($dt['tracks'] ?? []) as $t) {
            if ((int) ($t['missing'] ?? 0) === 0) {
                continue;
            }
            $nums = array_map(static fn(array $n): string => '#' . (int) ($n['num'] ?? 0), (array) ($t['numbers'] ?? []));
            echo '  ' . str_pad((string) $t['track'], 26) . ' faltan ' . $t['missing'] . ' de ' . $t['total']
                . ' -> ' . implode(' ', array_slice($nums, 0, 15)) . (count($nums) > 15 ? ' ...' : '') . "\n";
        }
    }

    foreach (array_slice($closings, 0, 10) as $c) {
        echo '  ' . ($c['detectedHst'] ?? '') . ' HST | ' . ($c['track'] ?? '') . ' #' . ($c['raceNumber'] ?? '')
            . ' | ' . ($c['prevStatusLabel'] ?? '') . ' -> ' . ($c['newStatusLabel'] ?? '')
            . ' | post=' . ($c['postTimeHst'] ?? '') . "\n";
        if (($c['db_found'] ?? false) !== true) {
            echo "     BD: sin coincidencia\n";
            continue;
        }
        $line = '     BD: ' . ($c['db_track'] ?? '') . ' cerró ' . ($c['db_hora'] ?? '')
            . ' (' . ($c['db_estado'] ?? '') . ')';
        if (($c['db_delta'] ?? null) !== null) {
            $d = (int) $c['db_delta'];
            $line .= ' | delta_BD-RB=' . ($d > 0 ? '+' : '') . $d . 's'
                . ' | RB detecto ' . ($d > 0 ? 'antes' : ($d < 0 ? 'despues' : 'igual'));
        }
        echo $line . "\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Web
// ---------------------------------------------------------------------------

function rb_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function rb_status_class(string $label): string
{
    return match ($label) {
        'OPEN' => 'st-open',
        'STARTING' => 'st-starting',
        'FINAL' => 'st-final',
        'CANCELLED' => 'st-cancelled',
        'REVIEW' => 'st-review',
        default => 'st-unknown',
    };
}

function rb_ui_proximas(array $window): string
{
    ob_start();
    ?>
<h2>Próximas carreras en RaceBets (2 h atrás → 12 h adelante)</h2>
<?php if ($window === []): ?>
    <div class="flash">RaceBets no devuelve carreras en la ventana actual.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Post HST</th><th>Post VET</th><th>Hipódromo</th><th class="num">#</th>
            <th>Estado</th><th>País</th>
        </tr>
        <?php foreach ($window as $r): ?>
            <tr>
                <td><?= rb_h(substr((string) ($r['postTimeHst'] ?? ''), 11, 5)) ?></td>
                <td class="muted"><?= rb_h(substr((string) ($r['postTimeVet'] ?? ''), 11, 5)) ?></td>
                <td><?= rb_h((string) ($r['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['raceNumber'] ?? 0) ?></td>
                <td class="<?= rb_status_class((string) ($r['statusLabel'] ?? '')) ?>"><?= rb_h((string) ($r['statusLabel'] ?? '')) ?></td>
                <td class="muted"><?= rb_h((string) ($r['country'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function rb_ui_cierres(array $closings): string
{
    ob_start();
    ?>
<h2>Últimos <?= RB_MAX_CLOSINGS ?> cierres detectados</h2>
<?php if ($closings === []): ?>
    <div class="flash">Aún no se detectó ningún cierre. Se registra cuando una carrera pasa de OPEN a STARTING/FINAL/CANCELLED.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th class="num">#</th>
            <th>Cambio RB</th><th class="num">Espera</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th>
        </tr>
        <?php foreach (array_slice($closings, 0, RB_MAX_CLOSINGS) as $c): ?>
            <?php
            $found = ($c['db_found'] ?? false) === true;
            $dbClosed = ($c['db_closed'] ?? false) === true;
            $estado = (string) ($c['estado'] ?? '');
            $espera = $c['espera_s'] ?? null;
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($c['db_coincide'] ?? false) === true ? 'same' : ($espera === null ? 'muted' : 'diff'));
            $cuando = (string) ($c['cuando'] ?? '');
            ?>
            <tr>
                <td><?= rb_h(ca_dia_hora_ve($c)) ?></td>
                <td><?= rb_h((string) ($c['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($c['raceNumber'] ?? 0) ?></td>
                <td><?= rb_h((string) ($c['prevStatusLabel'] ?? '')) ?> → <?= rb_h((string) ($c['newStatusLabel'] ?? '')) ?></td>
                <td class="num <?= $esperaCls ?>"><?= rb_h(ca_espera_txt($c)) ?></td>
                <?php if (!$found): ?>
                    <td class="muted">—</td>
                    <td class="muted">sin BD</td>
                    <td class="muted">—</td>
                    <td class="muted">—</td>
                <?php else: ?>
                    <td class="<?= $dbClosed ? '' : 'muted' ?>"><?= $dbClosed ? rb_h((string) ($c['db_hora'] ?? '')) : '—' ?></td>
                    <td class="<?= $dbClosed ? 'ok' : 'warn' ?>" title="<?= rb_h((string) ($c['db_estado'] ?? '')) ?>">
                        <?= $dbClosed ? rb_h((string) ($c['db_estado'] ?? '')) : 'aún abierta en BD' ?>
                    </td>
                    <td class="muted"><?= rb_h((string) ($c['db_cerrador'] ?? '')) ?></td>
                    <td><?= rb_h(ca_cuando_txt($c)) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small" style="margin-top:8px">
        <b>Antes / Después</b>:
        <b>Antes +xx s</b> = RaceBets detectó el cierre antes de lo que se registró en la BD;
        <b>Después -xx s</b> = lo detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = sin dato.
        RaceBets solo audita: no cierra en la BD. El post programado no se usa.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function rb_ui_faltantes(array $dbToday, array $registroDias): string
{
    $sysTotal = (int) ($dbToday['total'] ?? 0);
    $sysMatched = (int) ($dbToday['matched'] ?? 0);
    $sysMissing = (int) ($dbToday['missing'] ?? 0);

    ob_start();
    ?>
<h2>Carreras del sistema (hoy) que NO están en RaceBets</h2>
<?php if (($dbToday['ok'] ?? false) !== true): ?>
    <div class="flash bad">Sin datos de la BD para comparar: <?= rb_h((string) ($dbToday['error'] ?? 'sin snapshot')) ?></div>
<?php elseif ($sysTotal === 0): ?>
    <div class="flash">El sistema no tiene carreras próximas para hoy (<?= rb_h((string) ($dbToday['fecha'] ?? '')) ?>).</div>
<?php else: ?>
    <div class="small" style="margin-bottom:8px">
        Fecha del sistema: <b><?= rb_h((string) ($dbToday['fecha'] ?? '')) ?></b> ·
        carreras próximas (última hora → 12 h): <b><?= $sysTotal ?></b> ·
        con su hipódromo en RaceBets: <b class="ok"><?= $sysMatched ?></b> ·
        <b class="bad"><?= $sysMissing ?></b> sin hipódromo en RaceBets.
        Comparación por nombre de hipódromo normalizado (RaceBets no publica código).
    </div>
    <?php if ($sysMissing === 0): ?>
        <div class="flash ok">Todos los hipódromos del sistema con carreras próximas están en RaceBets.</div>
    <?php else: ?>
        <div class="scroll">
        <table>
            <tr>
                <th>Hipódromo (BD)</th><th>Prefijo</th><th class="num">En sistema</th>
                <th class="num">No están</th><th>Números (hora · estado)</th>
            </tr>
            <?php foreach ((array) ($dbToday['tracks'] ?? []) as $t): ?>
                <?php if ((int) ($t['missing'] ?? 0) === 0) { continue; } ?>
                <tr>
                    <td><?= rb_h((string) ($t['track'] ?? '')) ?></td>
                    <td class="muted"><?= rb_h((string) ($t['code'] ?? '')) ?></td>
                    <td class="num"><?= (int) ($t['total'] ?? 0) ?></td>
                    <td class="num bad"><?= (int) ($t['missing'] ?? 0) ?></td>
                    <td>
                        <?php
                        $nums = is_array($t['numbers'] ?? null) ? $t['numbers'] : [];
                        $shown = array_slice($nums, 0, 18);
                        $chips = [];
                        foreach ($shown as $n) {
                            $chips[] = '<span class="chip" title="'
                                . rb_h((string) ($n['hora'] ?? '') . ' · ' . (string) ($n['estado'] ?? ''))
                                . '">#' . (int) ($n['num'] ?? 0) . '</span>';
                        }
                        echo implode(' ', $chips);
                        $rest = count($nums) - count($shown);
                        if ($rest > 0) {
                            echo ' <span class="muted">+' . $rest . ' más</span>';
                        }
                        ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    <?php endif; ?>
<?php endif; ?>

<h2>Registro diario · hipódromos ausentes en RaceBets</h2>
<?php if ($registroDias === []): ?>
    <div class="flash">Todavía no hay registro guardado. Se crea en el primer sondeo con la BD disponible.</div>
<?php else: ?>
    <div class="small" style="margin-bottom:8px">
        Una entrada por fecha (HST) con los hipódromos del sistema que RaceBets no traía ese día.
        Se muestran las últimas <?= count($registroDias) ?> fechas (máx. <?= RB_REGISTRO_DAYS ?>).
    </div>
    <div class="scroll">
    <table>
        <tr>
            <th>Fecha</th><th>Día</th><th class="num">En sistema</th><th class="num">En RaceBets</th>
            <th class="num">No estaban</th><th>Hipódromos que no estaban</th>
        </tr>
        <?php foreach ($registroDias as $d): ?>
            <tr>
                <td><?= rb_h((string) ($d['fecha'] ?? '')) ?></td>
                <td class="muted"><?= rb_h((string) ($d['dia'] ?? '')) ?></td>
                <td class="num"><?= (int) ($d['total'] ?? 0) ?></td>
                <td class="num ok"><?= (int) ($d['matched'] ?? 0) ?></td>
                <td class="num <?= ((int) ($d['missing'] ?? 0)) > 0 ? 'bad' : 'ok' ?>"><?= (int) ($d['missing'] ?? 0) ?></td>
                <td>
                    <?php
                    $parts = [];
                    foreach ((array) ($d['tracks'] ?? []) as $tr) {
                        $nums = array_map(static fn($n): string => '#' . (int) $n, (array) ($tr['numbers'] ?? []));
                        $parts[] = '<span class="chip" title="' . rb_h(implode(' ', $nums)) . '">'
                            . rb_h((string) ($tr['track'] ?? '')) . ' (' . (int) ($tr['missing'] ?? 0) . ')</span>';
                    }
                    echo $parts === [] ? '<span class="muted">—</span>' : implode(' ', $parts);
                    ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

// ---------------------------------------------------------------------------
// Datos para la vista
// ---------------------------------------------------------------------------
$snapshot = rb_read_json(rb_file('snapshot.json'));
$closings = rb_read_json(rb_file('cierres.json'));
$log = [];
if (is_file(rb_file('watch.log'))) {
    $lines = @file(rb_file('watch.log'), FILE_IGNORE_NEW_LINES);
    if (is_array($lines)) {
        $log = array_slice($lines, -8);
    }
}

$nowTs = time();
$updatedTs = rb_ts((string) ($snapshot['updated_utc'] ?? ''));
$age = $updatedTs > 0 ? max(0, $nowTs - $updatedTs) : null;

$races = is_array($snapshot['races'] ?? null) ? $snapshot['races'] : [];
$window = array_values(array_filter($races, static function (array $r) use ($nowTs): bool {
    if (strtoupper((string) ($r['country'] ?? '')) !== 'US') {
        return false;
    }
    $ts = (int) ($r['postTs'] ?? 0);
    return $ts > 0 && $ts >= $nowTs - 7200 && $ts <= $nowTs + 43200;
}));
usort($window, static function (array $a, array $b): int {
    return ((int) ($a['postTs'] ?? 0)) <=> ((int) ($b['postTs'] ?? 0));
});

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

$dbToday = is_array($snapshot['db_today'] ?? null) ? $snapshot['db_today'] : [];
$dbSysTotal = (int) ($dbToday['total'] ?? 0);
$dbSysMissing = (int) ($dbToday['missing'] ?? 0);

$registro = rb_read_json(rb_file('registro_diario.json'));
krsort($registro);
$registroDias = array_slice(array_values($registro), 0, 30);

$watcher = rb_read_json(rb_file('estado_watcher.json'));
$pausado = (bool) ($watcher['paused'] ?? false);
$resumeHst = (string) ($watcher['resume_hst'] ?? '');

// ---------------------------------------------------------------------------
// Modo AJAX
// ---------------------------------------------------------------------------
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
            'tracks' => (int) ($snapshot['total_tracks'] ?? 0),
            'races' => (int) ($snapshot['total_races'] ?? 0),
            'api_ms' => (int) ($snapshot['api_ms'] ?? 0),
            'closings' => count($closings),
            'matches' => $dbMatches,
            'compared' => $dbCompared,
            'db_ok' => (bool) ($snapshot['db_ok'] ?? false),
            'db_error' => (string) ($snapshot['db_error'] ?? ''),
            'missing' => $dbSysMissing,
            'sys_total' => $dbSysTotal,
            'age' => $age === null ? null : (int) $age,
            'paused' => $pausado,
            'resume_hst' => $resumeHst,
            'refresh_ms' => $pausado ? 60000 : RB_POLL_SECONDS * 1000,
            'counts' => [
                'proximas' => count($window),
                'cierres' => count($closings),
                'faltantes' => $dbSysMissing,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $version = '';
    if ($solo === 'cierres') {
        $version = (string) @md5_file(rb_file('cierres.json'));
        $pedida = (string) ($_GET['v'] ?? '');
        if ($pedida !== '' && $pedida === $version) {
            http_response_code(204);
            exit;
        }
    } elseif ($solo === 'proximas') {
        $version = (string) ($snapshot['updated_utc'] ?? '');
    } elseif ($solo === 'faltantes') {
        $version = (string) @md5_file(rb_file('registro_diario.json'));
    }

    $html = match ($solo) {
        'proximas' => rb_ui_proximas($window),
        'cierres' => rb_ui_cierres($closings),
        'faltantes' => rb_ui_faltantes($dbToday, $registroDias),
        default => '',
    };

    header('Content-Type: text/html; charset=utf-8');
    if ($version !== '') {
        header('X-Rb-Version: ' . $version);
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
<title>RaceBets - auditoría de cierres</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1320px; margin: 0 auto; padding: 24px 18px 48px; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 14px; margin: 22px 0 8px; color: #cfe0f7; }
    .sub { color: #8ba0bd; font-size: 13px; margin-bottom: 14px; }
    .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin: 14px 0; }
    .card { background: #121c2e; border: 1px solid #1f2d45; border-radius: 12px; padding: 12px 14px; }
    .card .l { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .8px; }
    .card .v { font-size: 17px; font-weight: 700; margin-top: 4px; }
    table { width: 100%; border-collapse: collapse; background: #121c2e; border: 1px solid #1f2d45; border-radius: 12px; overflow: hidden; }
    th, td { padding: 7px 9px; text-align: left; font-size: 12px; border-bottom: 1px solid #1b2940; }
    th { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .6px; }
    tr:last-child td { border-bottom: 0; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .ok { color: #4ade80; } .bad { color: #f87171; } .muted { color: #8ba0bd; }
    .st-open { color: #4ade80; font-weight: 700; }
    .st-starting { color: #fbbf24; font-weight: 700; }
    .st-final { color: #60a5fa; font-weight: 700; }
    .st-cancelled { color: #f87171; font-weight: 700; }
    .st-review { color: #a78bfa; font-weight: 700; }
    .st-unknown { color: #f87171; font-weight: 700; }
    .flash { background: #13253f; border: 1px solid #24406b; color: #cfe0f7; padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 13px; }
    .scroll { overflow-x: auto; }
    .same { color: #4ade80; font-weight: 700; }
    .diff { color: #f87171; font-weight: 700; }
    .warn { color: #fbbf24; font-weight: 700; }
    .pill-antes, .pill-despues, .pill-igual { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 10px; font-weight: 700; letter-spacing: .4px; text-transform: uppercase; }
    .pill-antes { background: #0f2a4a; color: #60a5fa; border: 1px solid #1d4b7a; }
    .pill-despues { background: #3a1a2a; color: #f0abfc; border: 1px solid #6b2f4d; }
    .pill-igual { background: #1f2d45; color: #94a3b8; border: 1px solid #324665; }
    .chip { display: inline-block; padding: 0 6px; border-radius: 6px; background: #1b2940; border: 1px solid #2c3f5e; font-size: 11px; margin: 1px 2px; font-variant-numeric: tabular-nums; }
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
    #live-dot.paused { background: #94a3b8; }
    pre { background: #0a1120; border: 1px solid #1c2a42; border-radius: 10px; padding: 10px 12px; font-size: 11px; overflow: auto; color: #c7d6ea; }
    .small { font-size: 12px; color: #8ba0bd; line-height: 1.55; }
    code { background: #0a1120; border: 1px solid #1c2a42; padding: 1px 5px; border-radius: 5px; font-size: 11px; }
</style>
</head>
<body>
<div class="wrap">
    <h1>RaceBets · auditoría de cierres</h1>
    <div class="sub"><span id="live-dot"></span>Se actualiza solo cada <?= RB_POLL_SECONDS ?> s sin recargar · salida por VPN del servidor o PCs (<span data-bind="proxy"><?= rb_h((string) ($snapshot['proxy'] ?? '')) ?></span>) · horas HST y VET</div>

    <?php if ($snapshot === []): ?>
        <div class="flash">Sin datos todavía. El watcher debe correr: <code>php includes/racebets.php --once</code> o el servicio <code>racebets-watch</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 60 && !$pausado) ? '' : ' hidden' ?>>El watcher no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>racebets-watch</code>.</div>
        <div id="db-alert" class="flash bad"<?= (($snapshot['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= rb_h((string) ($snapshot['db_error'] ?? '')) ?></span></div>
        <div id="pause-alert" class="flash"<?= $pausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume_hst"><?= rb_h($resumeHst) ?></b> HST (sin carreras abiertas). Se reactiva solo.</div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización (HST)</div><div class="v" data-bind="updated_hst"><?= rb_h((string) ($snapshot['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Última actualización (VET)</div><div class="v" data-bind="updated_vet"><?= rb_h((string) ($snapshot['updated_vet'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Hipódromos / carreras</div><div class="v"><span data-bind="tracks"><?= (int) ($snapshot['total_tracks'] ?? 0) ?></span> <span class="muted" style="font-size:12px">/ <span data-bind="races"><?= (int) ($snapshot['total_races'] ?? 0) ?></span></span></div></div>
            <div class="card"><div class="l">API</div><div class="v"><span data-bind="api_ms"><?= (int) ($snapshot['api_ms'] ?? 0) ?></span> ms</div></div>
            <div class="card"><div class="l">Cierres guardados</div><div class="v"><span data-bind="closings"><?= count($closings) ?></span> / <?= RB_MAX_CLOSINGS ?></div></div>
            <div class="card"><div class="l">Coinciden ±<?= RB_DB_TOLERANCE ?> s</div><div class="v"><span data-bind="matches"><?= $dbMatches ?></span> <span class="muted" style="font-size:12px">de <span data-bind="compared"><?= $dbCompared ?></span> comparados</span></div></div>
            <div class="card"><div class="l">BD del sistema</div><div class="v"><span data-bind="db_ok" class="<?= ($snapshot['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snapshot['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></span></div></div>
            <div class="card"><div class="l">Sistema hoy sin RaceBets</div><div class="v"><span data-bind="missing"><?= $dbSysMissing ?></span> <span class="muted" style="font-size:12px">de <span data-bind="sys_total"><?= $dbSysTotal ?></span></span></div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="proximas" role="tab">Próximas en RaceBets <span class="cnt" data-cnt="proximas"><?= count($window) ?></span></button>
            <button type="button" class="tab" data-tab="cierres" role="tab">Últimos <?= RB_MAX_CLOSINGS ?> cierres <span class="cnt" data-cnt="cierres"><?= count($closings) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes" role="tab">Sistema sin RaceBets <span class="cnt" data-cnt="faltantes"><?= $dbSysMissing ?></span></button>
        </div>

        <section id="tab-proximas" class="panel"><?= rb_ui_proximas($window) ?></section>
        <section id="tab-cierres" class="panel" hidden><?= rb_ui_cierres($closings) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= rb_ui_faltantes($dbToday, $registroDias) ?></section>

        <h2>Cómo se detecta el cierre</h2>
        <div class="small">
            <p>RaceBets trae por carrera <code>post_time</code> (unix) y <code>status</code>:
                <b>OPN</b> Open, <b>STR</b> Starting, <b>FNL</b> Final, <b>CNC</b> Cancelled, <b>RVW</b> Review.</p>
            <p>Se registra un cierre cuando la carrera pasa de <b>OPN</b> a <b>STR/FNL/CNC</b>. El <b>post_time</b> oficial permite calcular
                <b>Δ vs post</b> (cuánto tardó RaceBets).</p>
            <p><b>Ojo con la fecha:</b> la URL del calendario usa fecha UTC/Dublín, así que las carreras de la tarde en EE.UU. aparecen en el día UTC siguiente.
                Por eso se piden dos días y la comparación con la BD usa la fecha <b>HST</b> del <code>post_time</code>, no la fecha de la URL.</p>
            <p><b>Salida:</b> primero la <b>VPN del servidor</b> (Proton, SOCKS5 local; no bloqueada). Si la VPN no está disponible
                o su página no es válida (por ejemplo, si el <code>.conf</code> cae en una salida de EE.UU.), se usa el
                <b>pool de PCs</b> como respaldo opcional (3proxy en <code>127.0.0.1:900X</code>); si una PC falla, se prueba la siguiente.</p>
        </div>

        <?php if ($log !== []): ?>
            <h2>Últimas líneas del watcher</h2>
            <pre><?= rb_h(implode("\n", $log)) ?></pre>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var REFRESH_MS = <?= RB_POLL_SECONDS * 1000 ?>;
    var names = ['proximas', 'cierres', 'faltantes'];
    var versions = { proximas: '', cierres: '', faltantes: '' };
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
            } else {
                el.textContent = data[k];
            }
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-cnt]'), function (el) {
            var k = el.dataset.cnt;
            if (data.counts && (k in data.counts)) { el.textContent = data.counts[k]; }
        });
        var edad = document.getElementById('age-alert');
        if (edad) { edad.hidden = !!data.paused || !(typeof data.age === 'number' && data.age > 60); }
        var dbe = document.getElementById('db-alert');
        if (dbe) { dbe.hidden = !!data.db_ok; }
        var pausa = document.getElementById('pause-alert');
        if (pausa) { pausa.hidden = !data.paused; }
        if (dot) {
            dot.className = data.paused ? 'paused' : '';
            dot.title = data.paused ? 'en pausa: sin carreras abiertas' : 'actualizado';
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
                var nv = res.headers.get('X-Rb-Version');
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
