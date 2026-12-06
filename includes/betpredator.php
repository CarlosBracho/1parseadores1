<?php

declare(strict_types=1);

/**
 * BetPredator - carreras abiertas y registro de cierres por desaparicion.
 *
 * BetPredator muestra en /caballos las proximas carreras (MTP, hipodromo y
 * numero). No marca el cierre: cuando una carrera pasa su hora, desaparece
 * de la lista. Este watcher guarda lo que esta abierto y, al actualizar, si
 * algo que estaba abierto ya no aparece, lo declara cerrado.
 *
 * - Web:  https://parseadores1.us.to/includes/betpredator.php
 * - CLI:  php includes/betpredator.php --once | --daemon | --status
 *
 * Fuente: HTML server-rendered de https://betpredator.com/caballos
 * (sin API, sin proxy).
 */

const BP_URL = 'https://betpredator.com/caballos';
const BP_POLL_SECONDS = 8;
const BP_OFFSET = 4;
const BP_IDLE_SECONDS = 300;
const BP_MAX_CLOSINGS = 1000;
const BP_DB_TOLERANCE = 30;
const BP_DB_MAX_DAYS = 4;

const BP_ALIAS = [
    'BELMONT AT THE BIG A' => 'BELMONT PARK',
    'SARATOGA HARNESS' => 'SARATOGA CARRETAS',
    'EVANGELINE PM' => 'EVANGELINE DOWNS',
    'HARRAHS PHILLY HARNESS' => 'HARRAHS PHILADELPHIA',
    'HARRAHS PHILLY' => 'HARRAHS PHILADELPHIA',
];

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';

function bp_data_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'betpredator';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function bp_file(string $name): string
{
    return bp_data_dir() . DIRECTORY_SEPARATOR . $name;
}

function bp_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function bp_write_json(string $file, array $data, bool $onlyIfChanged = false): void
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

function bp_log(string $msg): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    @file_put_contents(bp_file('watch.log'), $line, FILE_APPEND | LOCK_EX);
    $size = @filesize(bp_file('watch.log'));
    if ($size !== false && $size > 262144) {
        $lines = @file(bp_file('watch.log'), FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents(bp_file('watch.log'), implode("\n", array_slice($lines, -200)) . "\n", LOCK_EX);
        }
    }
}

function bp_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function bp_fmt(int $ts, string $tz): string
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($tz))->format('H:i');
}

function bp_fmt_full(int $ts, string $tz): string
{
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($tz))->format('Y-m-d H:i:s');
}

/**
 * Descarga y parsea la lista de proximas carreras.
 *
 * @return array{server_ts:int, races:array<int, array<string, mixed>>, ms:int}
 */
function bp_fetch(): array
{
    $t0 = microtime(true);
    $ch = curl_init(BP_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => ['Accept: text/html,*/*;q=0.8', 'Accept-Language: es-VE,es;q=0.9'],
    ]);
    $html = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if (!is_string($html) || $code !== 200) {
        throw new RuntimeException('HTTP ' . $code . ' ' . $err);
    }

    $ms = (int) round((microtime(true) - $t0) * 1000);
    $parsed = bp_parse($html);
    $parsed['ms'] = $ms;
    return $parsed;
}

/**
 * @return array{server_ts:int, races:array<int, array<string, mixed>>}
 */
function bp_parse(string $html): array
{
    $serverTs = time();
    if (preg_match('~serverNow[^0-9]{0,8}(\d{13})~', $html, $m) === 1) {
        $serverTs = intdiv((int) $m[1], 1000);
    }

    $races = [];
    if (preg_match_all('~<li class="shrink-0 xl:shrink">(.*?)</li>~s', $html, $mm) !== false) {
        foreach ($mm[1] as $li) {
            if (preg_match('~href="(/caballos/carrera/([a-z0-9-]+)/(\d{4}-\d{2}-\d{2})#(\d+))"~', $li, $href) !== 1) {
                continue;
            }
            if (preg_match('~>(\d{1,4})m</span>~', $li, $mtp) !== 1) {
                continue;
            }
            if (preg_match('~text-zinc-300[^>]*>([^<]+)</span>~', $li, $tr) !== 1) {
                continue;
            }
            $slug = $href[2];
            $fecha = $href[3];
            $num = (int) $href[4];
            $mtpMin = (int) $mtp[1];
            $races[] = [
                'key' => $fecha . '|' . $slug . '|' . $num,
                'track' => trim(html_entity_decode($tr[1], ENT_QUOTES, 'UTF-8')),
                'slug' => $slug,
                'date' => $fecha,
                'number' => $num,
                'mtp' => $mtpMin,
                'post_ts' => $serverTs + $mtpMin * 60,
                'url' => 'https://betpredator.com' . $href[1],
            ];
        }
    }

    usort($races, static function (array $a, array $b): int {
        return [$a['mtp'], $a['track'], $a['number']] <=> [$b['mtp'], $b['track'], $b['number']];
    });

    return ['server_ts' => $serverTs, 'races' => $races];
}

/**
 * Un sondeo: guarda abiertas y declara cerradas las que desaparecieron.
 *
 * @return array<string, mixed>
 */
function bp_poll(bool $prime = false): array{
    $data = bp_fetch();
    $now = time();
    $prev = bp_read_json(bp_file('snapshot.json'));
    $cierres = bp_read_json(bp_file('cierres.json'));
    $prevKeys = [];
    foreach ($cierres as $c) {
        $prevKeys[(string) ($c['key'] ?? '')] = true;
    }
    $prevRaces = is_array($prev['races'] ?? null) ? $prev['races'] : [];
    $closedIds = [];
    foreach ((array) ($prev['closed_ids'] ?? []) as $k) {
        $closedIds[(string) $k] = true;
    }

    $current = [];
    foreach ($data['races'] as $r) {
        $current[(string) $r['key']] = $r;
    }
    $prevMap = [];
    foreach ($prevRaces as $old) {
        $k = (string) ($old['key'] ?? '');
        if ($k !== '') {
            $prevMap[$k] = $old;
        }
    }

    // Solo se comparan listas validas: si el fetch no trae carreras, no se
    // declara cerrado nada (evita falsos positivos por un fallo puntual).
    $valido = count($current) > 0;
    $nuevos = 0;

    if ($valido && !$prime) {
        foreach ($prevRaces as $old) {
            $key = (string) ($old['key'] ?? '');
            if ($key === '' || isset($current[$key]) || isset($closedIds[$key])) {
                continue;
            }
            $lastSeen = (int) ($old['last_seen_ts'] ?? 0);
            $postTs = (int) ($old['post_ts'] ?? 0);
            $detHst = bp_fmt_full($now, 'Pacific/Honolulu');
            array_unshift($cierres, [
                'key' => $key,
                'track' => (string) ($old['track'] ?? ''),
                'slug' => (string) ($old['slug'] ?? ''),
                'date' => (string) ($old['date'] ?? ''),
                'number' => (int) ($old['number'] ?? 0),
                'url' => (string) ($old['url'] ?? ''),
                'mtp_last' => (int) ($old['mtp'] ?? 0),
                'last_seen_ts' => $lastSeen,
                'last_seen_hst' => $lastSeen > 0 ? bp_fmt_full($lastSeen, 'Pacific/Honolulu') : '',
                'post_ts' => $postTs,
                'post_hst' => $postTs > 0 ? bp_fmt_full($postTs, 'Pacific/Honolulu') : '',
                'post_vet' => $postTs > 0 ? bp_fmt_full($postTs, 'America/Caracas') : '',
                'detected_ts' => $now,
                'detected_hst' => $detHst,
                'detected_vet' => bp_fmt_full($now, 'America/Caracas'),
                'prev_status' => 'ABIERTA',
                'new_status' => 'CERRADA',
                'change_label' => 'ABIERTA (MTP ' . (int) ($old['mtp'] ?? 0) . ') → CERRADA',
                'delta_last' => $lastSeen > 0 ? $now - $lastSeen : null,
            ]);
            $closedIds[$key] = true;
            $nuevos++;
        }
    }

    // Solo se guardan cierres de carreras que existen en el sistema.
    $dbStatus = bp_db_enrich($cierres);
    $cierres = array_values(array_filter($cierres, static fn(array $c): bool => ($c['db_found'] ?? false) === true));
    $cierres = array_slice($cierres, 0, BP_MAX_CLOSINGS);
    $nuevos = 0;
    foreach ($cierres as $c) {
        if (!isset($prevKeys[(string) ($c['key'] ?? '')])) {
            $nuevos++;
        }
    }
    $closedList = array_slice(array_keys($closedIds), -5000);

    $racesOut = [];
    foreach ($current as $r) {
        $racesOut[] = [
            'key' => $r['key'],
            'track' => $r['track'],
            'slug' => $r['slug'],
            'date' => $r['date'],
            'number' => $r['number'],
            'mtp' => $r['mtp'],
            'post_ts' => $r['post_ts'],
            'post_hst' => bp_fmt((int) $r['post_ts'], 'Pacific/Honolulu'),
            'post_vet' => bp_fmt((int) $r['post_ts'], 'America/Caracas'),
            'url' => $r['url'],
            'first_seen_ts' => $prevMap[$r['key']]['first_seen_ts'] ?? $now,
            'last_seen_ts' => $now,
        ];
    }

    $snapshot = [
        'updated_utc' => gmdate('Y-m-d H:i:s', $now),
        'updated_hst' => bp_fmt_full($now, 'Pacific/Honolulu'),
        'server_ts' => (int) $data['server_ts'],
        'api_ms' => (int) $data['ms'],
        'open' => count($racesOut),
        'races' => $racesOut,
        'closed_ids' => $closedList,
        'new_closings' => $nuevos,
        'db_ok' => $dbStatus['ok'],
        'db_error' => $dbStatus['error'],
    ];

    bp_write_json(bp_file('snapshot.json'), $snapshot);
    bp_write_json(bp_file('cierres.json'), $cierres, true);

    return [
        'updated_hst' => $snapshot['updated_hst'],
        'open' => $snapshot['open'],
        'new_closings' => $nuevos,
        'closed' => count($cierres),
        'api_ms' => (int) $data['ms'],
        'db_ok' => $dbStatus['ok'],
    ];
}

// ---------------------------------------------------------------------------
// Comparacion con la BD del sistema
// ---------------------------------------------------------------------------

function bp_norm_track(string $name): string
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

function bp_canon(string $norm): string
{
    return BP_ALIAS[$norm] ?? $norm;
}

function bp_track_score(string $dbNorm, string $bpNorm): int
{
    $dbNorm = bp_canon($dbNorm);
    $bpNorm = bp_canon($bpNorm);
    if ($dbNorm === '' || $bpNorm === '') {
        return 0;
    }
    if ($dbNorm === $bpNorm) {
        return 3;
    }
    $short = strlen($dbNorm) <= strlen($bpNorm) ? $dbNorm : $bpNorm;
    $long = $short === $dbNorm ? $bpNorm : $dbNorm;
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

function bp_db(): ?mysqli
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
function bp_db_index(array $dates): array
{
    $idx = [];
    if ($dates === []) {
        return $idx;
    }
    $db = bp_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $ph = implode(',', array_fill(0, count($dates), '?'));
    $sql = "SELECT cod_carrera, num_carrera, fec_carrera, hor_carrera,
                   est_carrera, est_cierre, ABIERTOX, CERRADOX, nom_hipodromo
            FROM carrera
            WHERE fec_carrera IN ($ph)
            ORDER BY fec_carrera, num_carrera, est_carrera ASC, est_cierre ASC";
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
function bp_db_pick(array $rows, string $track): ?array
{
    $n = bp_canon(bp_norm_track($track));
    if ($n === '') {
        return null;
    }
    $scored = [];
    $max = 0;
    foreach ($rows as $row) {
        $t = bp_norm_track((string) ($row['nom_hipodromo'] ?? ''));
        $score = bp_track_score($t, $n);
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

function bp_db_estado(int $estCarrera, int $estCierre): string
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

function bp_db_ts(string $fecha, string $hora): int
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

/**
 * Fechas HST candidatas para un cierre.
 *
 * @param array<string, mixed> $c
 * @return string[]
 */
function bp_closing_dates(array $c): array
{
    $out = [];
    $postTs = (int) ($c['post_ts'] ?? 0);
    if ($postTs > 0) {
        $out[] = (new DateTimeImmutable('@' . $postTs))->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d');
    }
    $det = substr((string) ($c['detected_hst'] ?? ''), 0, 10);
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
 * @param array<int, array<string, mixed>> $cierres
 * @return array{ok: bool, error: string}
 */
function bp_db_enrich(array &$cierres): array
{
    if ($cierres === []) {
        return ['ok' => true, 'error' => ''];
    }
    if (!bp_db() instanceof mysqli) {
        return ['ok' => false, 'error' => 'BD no disponible'];
    }

    $entryDates = [];
    $dates = [];
    foreach ($cierres as $i => $c) {
        $entryDates[$i] = bp_closing_dates($c);
        foreach ($entryDates[$i] as $d) {
            $dates[$d] = true;
        }
    }

    $inScope = array_keys($dates);
    rsort($inScope);
    $inScope = array_slice($inScope, 0, BP_DB_MAX_DAYS);
    $scope = array_flip($inScope);

    try {
        $idx = bp_db_index($inScope);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    foreach ($cierres as $i => &$c) {
        $track = (string) ($c['track'] ?? '');
        $num = (int) ($c['number'] ?? 0);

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
            $row = bp_db_pick($idx[$d][$num] ?? [], $track);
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
        $c['db_estado'] = bp_db_estado($ec, $ei);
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

        $dbTs = bp_db_ts((string) $row['fec_carrera'], (string) $row['hor_carrera']);
        $detTs = (int) ($c['detected_ts'] ?? 0);
        $postTs = (int) ($c['post_ts'] ?? 0);

        if ($ec === 0 && $dbTs > 0) {
            if ($detTs > 0) {
                $c['db_delta'] = $dbTs - $detTs;
                $c['db_coincide'] = abs($c['db_delta']) <= BP_DB_TOLERANCE;
            }
            if ($postTs > 0) {
                $c['db_delta_post'] = $dbTs - $postTs;
                $c['db_coincide_post'] = abs($c['db_delta_post']) <= BP_DB_TOLERANCE;
            }
        }
        ca_apply($c, null, time());
    }
    unset($c);

    return ['ok' => true, 'error' => ''];
}

/**
 * Estado del watcher (pausa si no hay carreras abiertas).
 */
function bp_watcher_state(bool $pausado, int $espera): void
{
    $hst = new DateTimeZone('Pacific/Honolulu');
    $now = new DateTimeImmutable('now', $hst);

    bp_write_json(bp_file('estado_watcher.json'), [
        'paused' => $pausado,
        'resume_ts' => $pausado ? time() + max(1, $espera) : 0,
        'resume_hst' => $pausado ? $now->modify('+' . max(1, $espera) . ' seconds')->format('Y-m-d H:i:s') : '',
        'updated_hst' => $now->format('Y-m-d H:i:s'),
        'motivo' => $pausado ? 'sin carreras abiertas' : 'activo',
    ]);
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------
if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--daemon' || $mode === '--once') {
        $lock = @fopen(bp_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[BP] Ya hay un watcher activo.\n");
            exit(1);
        }

        if ($mode === '--once') {
            try {
                $s = bp_poll();
                echo '[BP] ' . $s['updated_hst'] . ' HST | abiertas=' . $s['open']
                    . ' | nuevos_cierres=' . $s['new_closings'] . ' | log=' . $s['closed']
                    . ' | api=' . $s['api_ms'] . "ms\n";
            } catch (Throwable $e) {
                bp_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[BP] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        bp_log('Watcher iniciado (cada ' . BP_POLL_SECONDS . ' s, offset ' . BP_OFFSET . ' s)');
        $estadoPrevio = null;
        $ultimoLatido = 0;
        $vacios = 0;
        $ultimoOpen = null;
        $gateActiva = true;
        usleep((int) (BP_OFFSET * 1000000));
        while (true) {
            $t = microtime(true);

            // Puerta: solo trabajar si el SISTEMA tiene carreras a < 10 min.
            $gate = ws_gate(600, 120, false);
            if (!$gate['active']) {
                $gateActiva = false;
                $dormir = (float) max(30, min(900, (int) $gate['sleep']));
                if ($estadoPrevio !== true) {
                    $estadoPrevio = true;
                    bp_watcher_state(true, (int) $dormir);
                    bp_log('Sin carreras del sistema a <10 min: pausa de ' . (int) $dormir . ' s'
                        . (is_array($gate['next']) ? ' (proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] . ' #' . $gate['next']['num_carrera'] . ')' : ''));
                } else {
                    bp_watcher_state(true, (int) $dormir);
                }
                if ($t - $ultimoLatido >= 60) {
                    echo '[BP] pausado | sin carreras del sistema a <10 min'
                        . (is_array($gate['next']) ? ' | proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] : '') . "\n";
                    $ultimoLatido = $t;
                }
                usleep((int) ($dormir * 1000000));
                continue;
            }
            $prime = !$gateActiva;
            $gateActiva = true;

            $abiertas = $ultimoOpen ?? 1;
            $resumen = '';
            $ok = false;
            $lock = ws_lock(6000);
            if ($lock === null) {
                $resumen = 'otra pasada en curso';
            } else {
                try {
                    $s = bp_poll($prime);
                    $abiertas = (int) $s['open'];
                    $ultimoOpen = $abiertas;
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        bp_log('Nuevos cierres: ' . $s['new_closings'] . ' (log=' . $s['closed'] . ')');
                    }
                    $resumen = 'abiertas=' . $s['open'] . ' cierres_nuevos=' . $s['new_closings']
                        . ' api=' . $s['api_ms'] . 'ms';
                } catch (Throwable $e) {
                    bp_log('ERROR ' . $e->getMessage());
                    $resumen = 'ERROR ' . $e->getMessage();
                }
                ws_unlock($lock);
                ws_record('betpredator', (int) round((microtime(true) - $t) * 1000), $ok);
            }

            $ahora = microtime(true);
            // Pausa solo tras 3 lecturas vacias seguidas (24 s): una pagina
            // vacia puntual no debe detener el watcher 5 minutos.
            $vacios = $abiertas === 0 ? $vacios + 1 : 0;
            $pausado = $vacios >= 3;

            if ($pausado) {
                $dormir = (float) BP_IDLE_SECONDS;
            } else {
                $dormir = ws_sleep_to_slot($ahora, (float) BP_OFFSET, (float) BP_POLL_SECONDS);
            }

            if ($estadoPrevio !== $pausado) {
                $estadoPrevio = $pausado;
                bp_watcher_state($pausado, (int) $dormir);
                bp_log($pausado
                    ? 'Sin carreras abiertas: pausa de ' . $dormir . ' s'
                    : 'Actividad detectada: reanudando cada ' . BP_POLL_SECONDS . ' s');
            } elseif ($pausado) {
                bp_watcher_state(true, (int) $dormir);
            }

            if ($ahora - $ultimoLatido >= 60) {
                $st = ws_read('betpredator');
                echo '[BP] ' . ($pausado ? 'pausado' : 'activo') . ' | ' . $resumen
                    . ' | run=' . (int) ($st['last_ms'] ?? 0) . 'ms avg50=' . (float) ($st['avg50_ms'] ?? 0) . "ms\n";
                $ultimoLatido = $ahora;
            }

            usleep((int) ($dormir * 1000000));
        }
    }

    // --status
    $snap = bp_read_json(bp_file('snapshot.json'));
    $cierres = bp_read_json(bp_file('cierres.json'));
    if ($snap === []) {
        echo "[BP] Sin datos. Ejecuta --once.\n";
        exit(0);
    }
    echo '[BP] ' . ($snap['updated_hst'] ?? '') . ' HST | abiertas=' . ($snap['open'] ?? 0)
        . ' | cerradas=' . count($cierres) . ' | api=' . ($snap['api_ms'] ?? 0) . "ms\n";
    foreach (array_slice($cierres, 0, 10) as $c) {
        echo '  ' . ($c['detected_hst'] ?? '') . ' | ' . ($c['track'] ?? '') . ' C' . ($c['number'] ?? '')
            . ' | ultimo mtp=' . ($c['mtp_last'] ?? '') . ' | post~' . ($c['post_hst'] ?? '')
            . ' | tras ' . (($c['delta_last'] ?? 0) >= 0 ? '+' : '') . (int) ($c['delta_last'] ?? 0) . "s\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Web
// ---------------------------------------------------------------------------

function bp_ui_abiertas(array $races): string
{
    ob_start();
    ?>
<?php if ($races === []): ?>
    <div class="flash">No hay carreras abiertas ahora mismo en BetPredator.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th class="num">MTP</th><th>Post VET</th><th>Post HST</th>
            <th>Hipódromo</th><th class="num">Carrera</th><th></th>
        </tr>
        <?php foreach ($races as $r): ?>
            <tr>
                <td class="num <?= ((int) $r['mtp']) <= 5 ? 'bad' : 'mtp' ?>"><?= (int) $r['mtp'] ?>m</td>
                <td><?= bp_h((string) $r['post_vet']) ?></td>
                <td class="muted"><?= bp_h((string) $r['post_hst']) ?></td>
                <td><?= bp_h((string) $r['track']) ?></td>
                <td class="num">C<?= (int) $r['number'] ?></td>
                <td><a class="open" href="<?= bp_h((string) $r['url']) ?>" target="_blank" rel="noopener">Abrir →</a></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small"><?= count($races) ?> carreras abiertas · horas VET y HST · MTP tal como lo publica BetPredator.</div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function bp_ui_cerradas(array $cierres): string
{
    ob_start();
    ?>
<h2>Últimos <?= BP_MAX_CLOSINGS ?> cierres detectados</h2>
<?php if ($cierres === []): ?>
    <div class="flash">Aún no se registró ningún cierre. Se declara cerrada cuando una carrera que estaba abierta desaparece de la lista.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th class="num">Carrera</th>
            <th class="num">Último MTP</th><th>Cambio BP</th><th class="num">Espera</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th>
            <th></th>
        </tr>
        <?php foreach (array_slice($cierres, 0, BP_MAX_CLOSINGS) as $c): ?>
            <?php
            $found = ($c['db_found'] ?? false) === true;
            $dbClosed = ($c['db_closed'] ?? false) === true;
            $estado = (string) ($c['estado'] ?? '');
            $espera = $c['espera_s'] ?? null;
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($c['db_coincide'] ?? false) === true ? 'same' : ($espera === null ? 'muted' : 'diff'));
            $cuando = (string) ($c['cuando'] ?? '');
            ?>
            <tr>
                <td><?= bp_h(ca_dia_hora_ve($c)) ?></td>
                <td><?= bp_h((string) ($c['track'] ?? '')) ?></td>
                <td class="num">C<?= (int) ($c['number'] ?? 0) ?></td>
                <td class="num"><?= (int) ($c['mtp_last'] ?? 0) ?>m</td>
                <td><?= bp_h((string) ($c['change_label'] ?? 'ABIERTA → CERRADA')) ?></td>
                <td class="num <?= $esperaCls ?>"><?= bp_h(ca_espera_txt($c)) ?></td>
                <?php if (!$found): ?>
                    <td class="muted">—</td>
                    <td class="muted">sin BD</td>
                    <td class="muted">—</td>
                    <td class="muted">—</td>
                <?php else: ?>
                    <td class="<?= $dbClosed ? '' : 'muted' ?>"><?= $dbClosed ? bp_h((string) ($c['db_hora'] ?? '')) : '—' ?></td>
                    <td class="<?= $dbClosed ? 'ok' : 'warn' ?>" title="<?= bp_h((string) ($c['db_estado'] ?? '')) ?>">
                        <?= $dbClosed ? bp_h((string) ($c['db_estado'] ?? '')) : 'aún abierta en BD' ?>
                    </td>
                    <td class="muted"><?= bp_h((string) ($c['db_cerrador'] ?? '')) ?: '<span class="muted">—</span>' ?></td>
                    <td><?= bp_h(ca_cuando_txt($c)) ?></td>
                <?php endif; ?>
                <td><a class="open" href="<?= bp_h((string) ($c['url'] ?? '')) ?>" target="_blank" rel="noopener">Abrir →</a></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small">
        <?= count($cierres) ?> detecciones guardadas (máx. <?= BP_MAX_CLOSINGS ?>) ·
        <b>Antes / Después</b>:
        <b>Antes +xx s</b> = BetPredator detectó antes de lo que se registró en la BD;
        <b>Después -xx s</b> = detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = sin dato.
        BetPredator solo audita: no cierra en la BD. El post no se usa.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

$snapshot = bp_read_json(bp_file('snapshot.json'));
$cierres = bp_read_json(bp_file('cierres.json'));
$watcher = bp_read_json(bp_file('estado_watcher.json'));
$pausado = (bool) ($watcher['paused'] ?? false);
$resumeHst = (string) ($watcher['resume_hst'] ?? '');
$log = [];
if (is_file(bp_file('watch.log'))) {
    $lines = @file(bp_file('watch.log'), FILE_IGNORE_NEW_LINES);
    if (is_array($lines)) {
        $log = array_slice($lines, -8);
    }
}

$races = is_array($snapshot['races'] ?? null) ? $snapshot['races'] : [];

$dbCompared = 0;
$dbMatches = 0;
foreach ($cierres as $c) {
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

$updatedTs = 0;
if (($snapshot['updated_utc'] ?? '') !== '') {
    $t = strtotime((string) $snapshot['updated_utc'] . ' UTC');
    $updatedTs = $t !== false ? $t : 0;
}
$age = $updatedTs > 0 ? max(0, time() - $updatedTs) : null;

/**
 * Pistas del sistema que no estan en el origen de BetPredator (del diario).
 *
 * @return array<int, array<string, mixed>>
 */
function bp_destino_sin_origen(): array
{
    $f = dirname(__DIR__) . '/../ww_data/betpredator/carreras_dia.json';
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

function bp_ui_faltantes(): string
{
    $ds = bp_destino_sin_origen();
    ob_start();
    ?>
<h2>Sistema sin BetPredator</h2>
<?php if ($ds === []): ?>
    <div class="flash">El sistema no tiene pistas fuera del origen de BetPredator (o el diario aún no se generó).</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr><th>Hipódromo</th><th class="num">En sistema</th><th class="num">Cerradas</th><th>TVG</th></tr>
        <?php foreach ($ds as $x): ?>
            <tr>
                <td><?= bp_h((string) ($x['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($x['races'] ?? 0) ?></td>
                <td class="num"><?= (int) ($x['closed'] ?? 0) ?></td>
                <td class="muted"><?= ((int) ($x['tvg'] ?? 0) === 1) ? 'sí' : 'no' ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <div class="small" style="margin-top:8px">
        Pistas del sistema hoy que <b>no aparecen</b> en el origen de BetPredator. Revisar si la pista está
        configurada o si BetPredator no la publica.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

$bpFaltantes = bp_destino_sin_origen();

// AJAX
$solo = isset($_GET['solo']) ? (string) $_GET['solo'] : '';
if ($solo !== '') {
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    if ($solo === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'updated_hst' => (string) ($snapshot['updated_hst'] ?? ''),
            'open' => count($races),
            'closed' => count($cierres),
            'matches' => $dbMatches,
            'compared' => $dbCompared,
            'db_ok' => (bool) ($snapshot['db_ok'] ?? false),
            'db_error' => (string) ($snapshot['db_error'] ?? ''),
            'age' => $age === null ? null : (int) $age,
            'paused' => $pausado,
            'resume_hst' => $resumeHst,
            'faltantes' => count($bpFaltantes),
            'refresh_ms' => $pausado ? 60000 : BP_POLL_SECONDS * 1000,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    if ($solo === 'abiertas') {
        echo bp_ui_abiertas($races);
    } elseif ($solo === 'cerradas') {
        echo bp_ui_cerradas($cierres);
    } elseif ($solo === 'faltantes') {
        echo bp_ui_faltantes();
    }
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>BetPredator - abiertas y cierres</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1100px; margin: 0 auto; padding: 24px 18px 48px; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    h2 { font-size: 14px; margin: 22px 0 8px; color: #cfe0f7; }
    .sub { color: #8ba0bd; font-size: 13px; margin-bottom: 16px; }
    .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px; margin: 14px 0; }
    .card { background: #121c2e; border: 1px solid #1f2d45; border-radius: 12px; padding: 12px 14px; }
    .card .l { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .8px; }
    .card .v { font-size: 17px; font-weight: 700; margin-top: 4px; }
    table { width: 100%; border-collapse: collapse; background: #121c2e; border: 1px solid #1f2d45; border-radius: 12px; overflow: hidden; }
    th, td { padding: 8px 10px; text-align: left; font-size: 13px; border-bottom: 1px solid #1b2940; }
    th { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .6px; }
    tr:last-child td { border-bottom: 0; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .mtp { color: #fbbf24; font-weight: 700; }
    .bad { color: #f87171; font-weight: 700; }
    .muted { color: #8ba0bd; }
    .ok { color: #4ade80; }
    .same { color: #4ade80; font-weight: 700; }
    .diff { color: #f87171; font-weight: 700; }
    .warn { color: #fbbf24; font-weight: 700; }
    .pill-antes, .pill-despues, .pill-igual { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 10px; font-weight: 700; letter-spacing: .4px; text-transform: uppercase; }
    .pill-antes { background: #0f2a4a; color: #60a5fa; border: 1px solid #1d4b7a; }
    .pill-despues { background: #3a1a2a; color: #f0abfc; border: 1px solid #6b2f4d; }
    .pill-igual { background: #1f2d45; color: #94a3b8; border: 1px solid #324665; }
    .scroll { overflow-x: auto; }
    a.open { color: #60a5fa; text-decoration: none; white-space: nowrap; }
    a.open:hover { text-decoration: underline; }
    .flash { background: #13253f; border: 1px solid #24406b; color: #cfe0f7; padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 13px; }
    .tabs { display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #1f2d45; margin: 16px 0 0; }
    .tab { appearance: none; background: #101a2b; color: #8ba0bd; border: 1px solid #1f2d45; border-bottom: 0; border-radius: 10px 10px 0 0; padding: 9px 14px; font-size: 12px; font-weight: 600; cursor: pointer; }
    .tab.active { background: #16233a; color: #e6edf7; border-color: #2c3f5e; }
    .tab .cnt { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 999px; background: #0b1220; border: 1px solid #2c3f5e; font-size: 10px; color: #8ba0bd; }
    .tab.active .cnt { color: #e6edf7; }
    .panel { padding-top: 10px; }
    .panel[hidden] { display: none; }
    #live-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: #4ade80; margin-right: 6px; vertical-align: middle; }
    #live-dot.stale { background: #fbbf24; }
    #live-dot.dead { background: #f87171; }
    #live-dot.paused { background: #94a3b8; }
    pre { background: #0a1120; border: 1px solid #1c2a42; border-radius: 10px; padding: 10px 12px; font-size: 11px; overflow: auto; color: #c7d6ea; }
    .small { font-size: 12px; color: #8ba0bd; margin-top: 10px; line-height: 1.55; }
    code { background: #0a1120; border: 1px solid #1c2a42; padding: 1px 5px; border-radius: 5px; font-size: 11px; }
</style>
</head>
<body>
<div class="wrap">
    <h1>BetPredator · abiertas y cierres</h1>
    <div class="sub"><span id="live-dot"></span>Se actualiza solo cada <?= BP_POLL_SECONDS ?> s · <span data-bind="updated"><?= bp_h((string) ($snapshot['updated_hst'] ?? '—')) ?></span> HST · fuente: <code>betpredator.com/caballos</code></div>

    <?php if ($snapshot === []): ?>
        <div class="flash">Sin datos todavía. El watcher debe correr: <code>php includes/betpredator.php --once</code> o el servicio <code>betpredator-watch</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 90 && !$pausado) ? '' : ' hidden' ?>>El watcher no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>betpredator-watch</code>.</div>
        <div id="pause-alert" class="flash"<?= $pausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume"><?= bp_h($resumeHst) ?></b> HST (sin carreras abiertas).</div>
        <div id="db-alert" class="flash bad"<?= (($snapshot['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= bp_h((string) ($snapshot['db_error'] ?? '')) ?></span></div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización</div><div class="v" data-bind="updated"><?= bp_h((string) ($snapshot['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Abiertas ahora</div><div class="v ok" data-bind="open"><?= count($races) ?></div></div>
            <div class="card"><div class="l">Cierres guardados</div><div class="v" data-bind="closed"><?= count($cierres) ?></div></div>
            <div class="card"><div class="l">Sistema sin BetPredator</div><div class="v" data-bind="faltantes"><?= count($bpFaltantes) ?></div></div>
            <div class="card"><div class="l">Coinciden ±<?= BP_DB_TOLERANCE ?> s</div><div class="v"><span data-bind="matches"><?= $dbMatches ?></span> <span class="muted" style="font-size:12px">de <span data-bind="compared"><?= $dbCompared ?></span></span></div></div>
            <div class="card"><div class="l">BD del sistema</div><div class="v"><span data-bind="db_ok" class="<?= ($snapshot['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snapshot['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></span></div></div>
            <div class="card"><div class="l">API</div><div class="v"><?= (int) ($snapshot['api_ms'] ?? 0) ?> ms</div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="abiertas" role="tab">Abiertas <span class="cnt" data-cnt="open"><?= count($races) ?></span></button>
            <button type="button" class="tab" data-tab="cerradas" role="tab">Últimos <?= BP_MAX_CLOSINGS ?> cierres <span class="cnt" data-cnt="closed"><?= count($cierres) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes" role="tab">Sistema sin BetPredator <span class="cnt" data-cnt="faltantes"><?= count($bpFaltantes) ?></span></button>
        </div>

        <section id="tab-abiertas" class="panel"><?= bp_ui_abiertas($races) ?></section>
        <section id="tab-cerradas" class="panel" hidden><?= bp_ui_cerradas($cierres) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= bp_ui_faltantes() ?></section>

        <div class="small">
            <p>BetPredator no indica el cierre: cuando una carrera pasa su hora desaparece de la lista.
                El watcher guarda lo abierto cada <?= BP_POLL_SECONDS ?> s y, si algo que estaba abierto deja de aparecer,
                lo declara <b>cerrado</b> con la hora en que se notó la desaparición.</p>
            <p>Si el fetch falla o viene vacío, no se declara nada cerrado (evita falsos positivos).</p>
        </div>

        <?php if ($log !== []): ?>
            <h2>Últimas líneas del watcher</h2>
            <pre><?= bp_h(implode("\n", $log)) ?></pre>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var REFRESH = <?= BP_POLL_SECONDS * 1000 ?>;
    var names = ['abiertas', 'cerradas', 'faltantes'];
    var active = null;
    var fallos = 0;
    var refreshMs = REFRESH;
    var timer = null;
    var dot = document.getElementById('live-dot');

    var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.panel'));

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
            if (k === 'updated') { el.textContent = data.updated_hst || '—'; return; }
            if (k === 'age') { el.textContent = data.age; return; }
            if (k === 'resume') { el.textContent = data.resume_hst || ''; return; }
            if (k === 'open') { el.textContent = data.open; return; }
            if (k === 'closed') { el.textContent = data.closed; return; }
            if (k === 'matches') { el.textContent = data.matches; return; }
            if (k === 'compared') { el.textContent = data.compared; return; }
            if (k === 'db_ok') {
                el.textContent = data.db_ok ? 'OK' : 'ERROR';
                el.className = data.db_ok ? 'ok' : 'bad';
                return;
            }
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-cnt]'), function (el) {
            var k = el.dataset.cnt;
            if (k === 'open') { el.textContent = data.open; }
            if (k === 'closed') { el.textContent = data.closed; }
            if (k === 'faltantes') { el.textContent = data.faltantes; }
        });
        var edad = document.getElementById('age-alert');
        if (edad) { edad.hidden = !!data.paused || !(typeof data.age === 'number' && data.age > 90); }
        var pausa = document.getElementById('pause-alert');
        if (pausa) { pausa.hidden = !data.paused; }
        var dbe = document.getElementById('db-alert');
        if (dbe) { dbe.hidden = data.db_ok !== false; }
        if (dot) {
            dot.className = data.paused ? 'paused' : '';
        }
        if (typeof data.refresh_ms === 'number' && data.refresh_ms > 0) {
            refreshMs = data.refresh_ms;
        }
    }

    function cargar(name) {
        if (!name) { return Promise.resolve(); }
        return fetch('?solo=' + encodeURIComponent(name), { cache: 'no-store', credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) { throw new Error('http ' + res.status); }
                return res.text().then(function (html) {
                    var panel = document.getElementById('tab-' + name);
                    if (panel) { panel.innerHTML = html; }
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
                return cargar(active).catch(function () { });
            })
            .catch(function () {
                fallos++;
                if (dot) { dot.className = fallos >= 3 ? 'dead' : 'stale'; }
            })
            .then(function () { programar(); });
    }

    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            show(t.dataset.tab);
            if (window.history && history.replaceState) {
                history.replaceState(null, '', '#' + t.dataset.tab);
            }
            cargar(t.dataset.tab).catch(function () { });
        });
    });

    var h = (location.hash || '').replace('#', '');
    show(names.indexOf(h) >= 0 ? h : names[0]);
    tick();
})();
</script>
</body>
</html>
