<?php

declare(strict_types=1);

/**
 * NYRA Bets - carreras americanas, estado y deteccion de cierres.
 *
 * - Web:  https://parseadores1.us.to/includes/nyrabets.php
 * - CLI:  php includes/nyrabets.php --once     (una pasada)
 *         php includes/nyrabets.php --daemon   (bucle cada 7 s, para systemd)
 *         php includes/nyrabets.php --status   (resumen por consola)
 *
 * Fuente: ListRaces.ashx del IAPI de NYRA Bets (sin sesion).
 * Estados (raceStatus):
 *   1 Future, 2 Deferred, 3 Running, 4 Finished, 5 ResultConfirmed,
 *   6 Abandoned, 7 Closed.
 *
 * Un cierre se detecta cuando la carrera pasa de Future/Deferred a
 * Running/Finished/ResultConfirmed/Closed. Con sondeo cada 7 s, la hora
 * de cierre queda con precision de +/-7 s.
 */

const NYRA_API = 'https://brk0201-iapi-webservice.nyrabets.com/ListRaces.ashx';
const NYRA_CLIENT = 'nyra.next.browser.1.4.0';
const NYRA_POLL_SECONDS = 8;
const NYRA_OFFSET = 0;
const NYRA_MAX_CLOSINGS = 1000;
const NYRA_DB_MAX_DAYS = 4;
const NYRA_REGISTRO_DAYS = 90;
const NYRA_DB_TOLERANCE = 30;

const NYRA_STATUS = [
    1 => 'FUTURE',
    2 => 'DEFERRED',
    3 => 'RUNNING',
    4 => 'FINISHED',
    5 => 'RESULT_CONFIRMED',
    6 => 'ABANDONED',
    7 => 'CLOSED',
];

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';

function nyra_data_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'nyrabets';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function nyra_file(string $name): string
{
    return nyra_data_dir() . DIRECTORY_SEPARATOR . $name;
}

function nyra_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function nyra_write_json(string $file, array $data, bool $onlyIfChanged = false): void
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

function nyra_log(string $msg): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    @file_put_contents(nyra_file('watch.log'), $line, FILE_APPEND | LOCK_EX);
    $size = @filesize(nyra_file('watch.log'));
    if ($size !== false && $size > 262144) {
        $lines = @file(nyra_file('watch.log'), FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents(nyra_file('watch.log'), implode("\n", array_slice($lines, -200)) . "\n", LOCK_EX);
        }
    }
}

function nyra_fmt_iso(?string $iso, string $tz): string
{
    if ($iso === null || $iso === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($iso, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone($tz))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return '';
    }
}

function nyra_ts(?string $iso): int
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

function nyra_status_label(int $status): string
{
    return NYRA_STATUS[$status] ?? ('UNKNOWN_' . $status);
}

function nyra_is_open(int $status): bool
{
    return $status === 1 || $status === 2;
}

function nyra_is_closed_state(int $status): bool
{
    return $status === 3 || $status === 4 || $status === 5 || $status === 7;
}

// ---------------------------------------------------------------------------
// Comparacion con la BD del sistema (tabla carrera, horas en HST)
// ---------------------------------------------------------------------------

/**
 * Normaliza el nombre de un hipodromo para comparar NYRA con la BD.
 * NYRA usa "Meadowlands (H)", "Del Mar PK3"; la BD usa "MEADOWLANDS", "DEL MAR".
 */
function nyra_norm_track(string $name): string
{
    $s = strtoupper(trim($name));
    $s = strtr($s, [
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
        'Ñ' => 'N', 'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
    ]);
    $s = preg_replace('/\s*\((?:H|T|S|D|A)\)\s*$/u', '', $s) ?? $s;
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    return trim($s);
}

/**
 * Conexion a la BD del sistema reutilizando Connections/conexionbanca.php.
 * Devuelve null si no hay conexion (el watcher de NYRA sigue funcionando).
 */
function nyra_db(): ?mysqli
{
    static $db = null;
    static $tried = false;

    if ($tried && $db instanceof mysqli) {
        try {
            if (@$db->ping()) {
                return $db;
            }
        } catch (Throwable $e) {
            // conexion caida: se reintenta abajo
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
 * Indice de carreras por fecha y numero: [fecha][num_carrera] => filas.
 *
 * @param string[] $dates
 * @return array<string, array<int, array<int, array<string, mixed>>>>
 */
function nyra_db_index(array $dates): array
{
    $idx = [];
    if ($dates === []) {
        return $idx;
    }
    $db = nyra_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $ph = implode(',', array_fill(0, count($dates), '?'));
    $sql = "SELECT cod_carrera, nom_hipodromo, fec_carrera, num_carrera, hor_carrera,
                   est_carrera, est_cierre, ABIERTOX, CERRADOX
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
 * Alias de nombres entre la BD del sistema y el feed de NYRA.
 * Verificados comparando hora de salida carrera por carrera:
 *   SARATOGA CARRETAS <-> Saratoga Harness   (14/14, dif max 24 s)
 *   WOODBINE HARNESS  <-> Woodbine Mohawk    (12/12, 5/5 con hora)
 *   WOODBINE          <-> Woodbine TBred     (11/11, dif max 24 s)
 */
function nyra_track_canon(string $norm): string
{
    static $map = [
        'SARATOGA CARRETAS' => 'SARATOGA HARNESS',
        'WOODBINE HARNESS' => 'WOODBINE MOHAWK',
        'WOODBINE' => 'WOODBINE TBRED',
    ];
    return $map[$norm] ?? $norm;
}

/**
 * Puntua la coincidencia entre el nombre normalizado de la BD y el de NYRA.
 * 3 = identico; 2 = mismo nombre base con sufijo inocuo (PARK, DOWNS...);
 * 0 = no coincide (evita cruzar "Del Mar PK3" con "DEL MAR").
 */
function nyra_track_score(string $dbNorm, string $nyraNorm): int
{
    $dbNorm = nyra_track_canon($dbNorm);
    $nyraNorm = nyra_track_canon($nyraNorm);
    if ($dbNorm === '' || $nyraNorm === '') {
        return 0;
    }
    if ($dbNorm === $nyraNorm) {
        return 3;
    }
    $short = strlen($dbNorm) <= strlen($nyraNorm) ? $dbNorm : $nyraNorm;
    $long = $short === $dbNorm ? $nyraNorm : $dbNorm;
    if (preg_match('/\b' . preg_quote($short, '/') . '\b/u', $long) !== 1) {
        return 0;
    }
    $extra = trim(str_replace($short, '', $long));
    if ($extra === '') {
        return 2;
    }
    $allowed = ['PARK', 'DOWNS', 'RACEWAY', 'RACETRACK', 'RACE', 'COURSE', 'SPEEDWAY', 'AT', 'OF', 'THE'];
    foreach (preg_split('/\s+/u', $extra) ?: [] as $word) {
        if (!in_array($word, $allowed, true)) {
            return 0;
        }
    }
    return 2;
}

/**
 * Elige la fila de la BD que corresponde al hipodromo de NYRA.
 * Devuelve null si no hay coincidencia o si hay nombres distintos empatados.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>|null
 */
function nyra_db_pick(array $rows, string $track): ?array
{
    $n = nyra_norm_track($track);
    if ($n === '') {
        return null;
    }
    $scored = [];
    $max = 0;
    foreach ($rows as $row) {
        $t = nyra_norm_track((string) ($row['nom_hipodromo'] ?? ''));
        $score = nyra_track_score($t, $n);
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

/**
 * Fechas candidatas de la tabla carrera para un cierre (HST).
 *
 * @param array<string, mixed> $c
 * @return string[]
 */
function nyra_closing_dates(array $c): array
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

/** Convierte una hora HST "Y-m-d H:i:s" a timestamp Unix. */
function nyra_hst_ts(string $hst): int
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

/** Combina fec_carrera + hor_carrera (ambos HST) en timestamp Unix. */
function nyra_db_ts(string $fecha, string $hora): int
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

/** Etiqueta de estado de la fila de carrera (igual criterio que admin_apertura_lista.php). */
function nyra_db_estado(int $estCarrera, int $estCierre): string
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
 * Anota cada cierre con la hora de cierre que tiene el sistema en la BD.
 *
 * Se agrega: db_found, db_track, db_cod_carrera, db_hora, db_estado,
 * db_cerrador, db_closed, db_delta (hora BD - hora NYRA) y db_coincide.
 *
 * @param array<int, array<string, mixed>> $closings
 * @return array{ok: bool, error: string}
 */
function nyra_db_enrich(array &$closings): array
{
    if ($closings === []) {
        return ['ok' => true, 'error' => '', 'checked_utc' => ''];
    }
    if (!nyra_db() instanceof mysqli) {
        return ['ok' => false, 'error' => 'BD no disponible', 'checked_utc' => ''];
    }

    $entryDates = [];
    $dates = [];
    foreach ($closings as $i => $c) {
        $entryDates[$i] = nyra_closing_dates($c);
        foreach ($entryDates[$i] as $d) {
            $dates[$d] = true;
        }
    }

    // Con 1000 cierres el log abarca varios dias. Solo se reconsultan las
    // fechas mas recientes; los registros viejos conservan lo ya guardado
    // para no golpear la BD cada 7 s por datos historicos.
    $inScope = array_keys($dates);
    rsort($inScope);
    $inScope = array_slice($inScope, 0, NYRA_DB_MAX_DAYS);
    $scope = array_flip($inScope);

    try {
        $idx = nyra_db_index($inScope);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'checked_utc' => ''];
    }

    $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

    foreach ($closings as $i => &$c) {
        // Campo antiguo por entrada; ahora la marca va en el snapshot y asi
        // el JSON se mantiene estable entre sondeos.
        unset($c['db_checked_utc']);

        $num = (int) ($c['raceNumber'] ?? 0);
        $track = (string) ($c['track'] ?? '');

        $inDate = null;
        foreach ($entryDates[$i] as $d) {
            if (isset($scope[$d])) {
                $inDate = $d;
                break;
            }
        }
        if ($inDate === null) {
            continue; // registro fuera del alcance: conserva lo guardado
        }

        $row = null;
        foreach ($entryDates[$i] as $d) {
            if (!isset($scope[$d]) || !isset($idx[$d][$num])) {
                continue;
            }
            $row = nyra_db_pick($idx[$d][$num], $track);
            if ($row !== null) {
                break;
            }
        }

        $c['db_found'] = $row !== null;
        unset($c['db_track'], $c['db_cod_carrera'], $c['db_hora'], $c['db_estado'],
            $c['db_cerrador'], $c['db_closed'], $c['db_delta'], $c['db_coincide']);

        if ($row === null) {
            continue;
        }

        $ec = (int) $row['est_carrera'];
        $ei = (int) $row['est_cierre'];
        $c['db_track'] = (string) $row['nom_hipodromo'];
        $c['db_cod_carrera'] = (int) $row['cod_carrera'];
        $c['db_hora'] = (string) $row['hor_carrera'];
        $c['db_estado'] = nyra_db_estado($ec, $ei);
        $cerrador = trim((string) ($row['CERRADOX'] ?? ''));
        if ($cerrador === '') {
            $cerrador = trim((string) ($row['ABIERTOX'] ?? ''));
        }
        $c['db_cerrador'] = substr($cerrador, 0, 24);
        $c['db_closed'] = $ec === 0;
        $c['db_delta'] = null;
        $c['db_coincide'] = null;

        // Solo se compara contra un cierre real (est_carrera=0). Si sigue
        // abierta, hor_carrera es la hora programada y no un cierre.
        if ($ec === 0) {
            $dbTs = nyra_db_ts((string) $row['fec_carrera'], (string) $row['hor_carrera']);
            $nyTs = (int) ($c['detectedTs'] ?? 0);
            if ($nyTs <= 0) {
                $nyTs = nyra_hst_ts((string) ($c['detectedHst'] ?? ''));
            }
            if ($dbTs > 0 && $nyTs > 0) {
                $c['db_delta'] = $dbTs - $nyTs;
                $c['db_coincide'] = abs($c['db_delta']) <= NYRA_DB_TOLERANCE;
            }
        }
        ca_apply($c, null, time());
    }
    unset($c);

    return ['ok' => true, 'error' => '', 'checked_utc' => $nowUtc];
}

/**
 * @return array<int, array<string, mixed>>
 */
function nyra_fetch_races(): array
{
    $payload = [
        'header' => [
            'fragmentLanguage' => 'Javascript',
            'clientIdentifier' => NYRA_CLIENT,
            'version' => 2,
            'fragmentVersion' => '',
        ],
        'cohort' => 'A--',
        'wageringCohort' => 'NBI',
    ];
    $body = 'request=' . rawurlencode((string) json_encode($payload));

    $ch = curl_init(NYRA_API);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: text/plain',
            'Origin: https://bet.nyrabets.com',
            'Referer: https://bet.nyrabets.com/',
        ],
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        CURLOPT_ENCODING => '',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($raw) || $code !== 200) {
        throw new RuntimeException('API HTTP ' . $code . ' ' . $err);
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['races']) || !is_array($data['races'])) {
        throw new RuntimeException('API sin races');
    }
    if ((int) ($data['returnCode'] ?? 0) !== 0) {
        throw new RuntimeException('API returnCode ' . (string) $data['returnCode']);
    }
    return $data['races'];
}

/**
 * Sondea el API, compara con el snapshot anterior y guarda snapshot/cierres.
 *
 * @return array<string, mixed>
 */
function nyra_poll(bool $prime = false): array
{
    $t0 = microtime(true);
    $races = nyra_fetch_races();
    $apiMs = (int) round((microtime(true) - $t0) * 1000);

    $prev = nyra_read_json(nyra_file('snapshot.json'));
    $closings = nyra_read_json(nyra_file('cierres.json'));
    if ($closings === []) {
        $closings = [];
    }
    $prevIds = [];
    foreach ($closings as $c) {
        $prevIds[(string) ($c['raceId'] ?? '')] = true;
    }
    $prevStatuses = is_array($prev['statuses'] ?? null) ? $prev['statuses'] : [];
    $closedIds = [];
    foreach ((array) ($prev['closed_ids'] ?? []) as $cid) {
        $closedIds[(int) $cid] = true;
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowTs = $now->getTimestamp();
    $prevPollUtc = (string) ($prev['updated_utc'] ?? '');

    $us = [];
    $statuses = [];
    $newClosings = 0;
    $proximoAbierto = null;

    foreach ($races as $r) {
        if (!is_array($r)) {
            continue;
        }
        if (strtoupper((string) ($r['countryCode'] ?? '')) !== 'US') {
            continue;
        }
        $id = (int) ($r['raceId'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $status = (int) ($r['raceStatus'] ?? 0);
        $post = (string) ($r['postTime'] ?? '');
        $track = trim((string) ($r['raceMeetingName'] ?? ''));
        $num = (int) ($r['raceNumber'] ?? 0);
        $statuses[$id] = $status;

        $postTs = nyra_ts($post);

        // Carrera abierta (FUTURE/DEFERRED) que aun puede cerrar: la proxima
        // define si hay actividad. Se miran hasta 60 min atras para no perder
        // una carrera retrasada que sigue aceptando apuestas.
        if (nyra_is_open($status) && $postTs > 0 && $postTs >= $nowTs - 3600) {
            $proximoAbierto = $proximoAbierto === null ? $postTs : min($proximoAbierto, $postTs);
        }

        $us[] = [
            'raceId' => $id,
            'track' => $track,
            'raceNumber' => $num,
            'postTimeUtc' => $post,
            'postTimeHst' => nyra_fmt_iso($post, 'Pacific/Honolulu'),
            'postTimeVet' => nyra_fmt_iso($post, 'America/Caracas'),
            'postTs' => $postTs,
            'status' => $status,
            'statusLabel' => nyra_status_label($status),
            'runners' => (int) ($r['numberOfRunners'] ?? 0),
            'distance' => (string) ($r['distance'] ?? ''),
            'surface' => (string) ($r['surface'] ?? ''),
            'raceType' => (string) ($r['raceType'] ?? ''),
            'meetingDate' => (string) ($r['raceMeetingDate'] ?? ''),
        ];

        $prevStatus = isset($prevStatuses[$id]) ? (int) $prevStatuses[$id] : null;
        if (!$prime
            && $prevStatus !== null
            && $prevStatus !== $status
            && nyra_is_open($prevStatus)
            && nyra_is_closed_state($status)
            && !isset($closedIds[$id])) {
            $detectedHst = $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s');
            $detectedVet = $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s');
            $event = [
                'raceId' => $id,
                'track' => $track,
                'raceNumber' => $num,
                'postTimeUtc' => $post,
                'postTimeHst' => nyra_fmt_iso($post, 'Pacific/Honolulu'),
                'postTimeVet' => nyra_fmt_iso($post, 'America/Caracas'),
                'prevStatus' => $prevStatus,
                'prevStatusLabel' => nyra_status_label($prevStatus),
                'newStatus' => $status,
                'newStatusLabel' => nyra_status_label($status),
                'prevPollUtc' => $prevPollUtc,
                'detectedUtc' => $now->format('Y-m-d H:i:s'),
                'detectedHst' => $detectedHst,
                'detectedVet' => $detectedVet,
                'detectedTs' => $nowTs,
                'deltaSeconds' => $postTs > 0 ? ($nowTs - $postTs) : null,
                'runners' => (int) ($r['numberOfRunners'] ?? 0),
            ];
            array_unshift($closings, $event);
            $closedIds[$id] = true;
            $newClosings++;
        }
    }

    // Solo se guardan cierres de carreras que existen en el sistema.
    $dbStatus = nyra_db_enrich($closings);
    $closings = array_values(array_filter($closings, static fn(array $c): bool => ($c['db_found'] ?? false) === true));
    $closings = array_slice($closings, 0, NYRA_MAX_CLOSINGS);
    $newClosings = 0;
    foreach ($closings as $c) {
        if (!isset($prevIds[(string) ($c['raceId'] ?? '')])) {
            $newClosings++;
        }
    }
    $dbToday = nyra_db_today_missing($races);
    $registro = nyra_registro_update($dbToday);
    $closedList = array_slice(array_keys($closedIds), -2000);

    $snapshot = [
        'updated_utc' => $now->format('Y-m-d H:i:s'),
        'updated_hst' => $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s'),
        'updated_vet' => $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s'),
        'api_ms' => $apiMs,
        'total_races' => count($races),
        'us_races' => count($us),
        'races' => $us,
        'statuses' => $statuses,
        'closed_ids' => $closedList,
        'new_closings' => $newClosings,
        'db_ok' => $dbStatus['ok'],
        'db_error' => $dbStatus['error'],
        'db_enriched_utc' => $dbStatus['checked_utc'] ?? '',
        'db_today' => $dbToday,
    ];

    nyra_write_json(nyra_file('snapshot.json'), $snapshot);
    // Solo se reescribe si cambio: con 1000 cierres evita ~1 MB cada 7 s.
    nyra_write_json(nyra_file('cierres.json'), $closings, true);

    return [
        'updated_hst' => $snapshot['updated_hst'],
        'total' => $snapshot['total_races'],
        'us' => $snapshot['us_races'],
        'api_ms' => $apiMs,
        'new_closings' => $newClosings,
        'closings' => count($closings),
        'db_ok' => $dbStatus['ok'],
        'missing_today' => (int) ($dbToday['missing'] ?? 0),
        // Hay actividad si alguna carrera abierta postea en los proximos 10 min
        // o si una ya posteada (hasta 60 min atras) sigue abierta.
        'active' => $proximoAbierto !== null && $proximoAbierto <= $nowTs + 600,
        'next_post_ts' => $proximoAbierto ?? 0,
    ];
}

/**
 * Carreras del sistema para hoy (HST) que NO aparecen en el feed de NYRA.
 *
 * Compara por numero de carrera + hipodromo normalizado contra TODAS las
 * carreras del ultimo sondeo (todos los paises: US, CA, AU...). Si se
 * comparara solo contra las US, Woodbine o Australia saldrian como faltantes
 * aunque NYRA si las publique.
 *
 * @param array<int, array<string, mixed>> $nyraRaces
 * @return array<string, mixed>
 */
function nyra_db_today_missing(array $nyraRaces): array
{
    $empty = [
        'ok' => false, 'error' => 'BD no disponible', 'fecha' => '',
        'total' => 0, 'matched' => 0, 'missing' => 0, 'tracks' => [],
    ];
    $db = nyra_db();
    if (!$db instanceof mysqli) {
        return $empty;
    }

    $fecha = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('Y-m-d');

    try {
        $st = $db->prepare(
            'SELECT nom_hipodromo, num_carrera, hor_carrera, est_carrera, est_cierre, ABIERTOX, CERRADOX
             FROM carrera WHERE fec_carrera = ? ORDER BY nom_hipodromo, num_carrera'
        );
        if ($st === false) {
            throw new RuntimeException('BD prepare: ' . $db->error);
        }
        $st->bind_param('s', $fecha);
        $st->execute();
        $res = $st->get_result();
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'fecha' => $fecha,
            'total' => 0, 'matched' => 0, 'missing' => 0, 'tracks' => []];
    }

    // Indice de NYRA por numero de carrera.
    $byNum = [];
    foreach ($nyraRaces as $r) {
        $num = (int) ($r['raceNumber'] ?? 0);
        $t = nyra_norm_track((string) ($r['track'] ?? $r['raceMeetingName'] ?? ''));
        if ($num > 0 && $t !== '') {
            $byNum[$num][] = $t;
        }
    }

    $tracks = [];
    $total = 0;
    $matched = 0;

    while ($row = $res->fetch_assoc()) {
        $sysTrack = trim((string) $row['nom_hipodromo']);
        $norm = nyra_norm_track($sysTrack);
        $num = (int) $row['num_carrera'];
        $total++;

        $found = false;
        foreach ($byNum[$num] ?? [] as $nyraName) {
            if (nyra_track_score($norm, $nyraName) > 0) {
                $found = true;
                break;
            }
        }

        if (!isset($tracks[$sysTrack])) {
            $tracks[$sysTrack] = ['track' => $sysTrack, 'total' => 0, 'matched' => 0,
                'missing' => 0, 'numbers' => []];
        }
        $tracks[$sysTrack]['total']++;
        if ($found) {
            $matched++;
            $tracks[$sysTrack]['matched']++;
            continue;
        }

        $ec = (int) $row['est_carrera'];
        $ei = (int) $row['est_cierre'];
        $tracks[$sysTrack]['missing']++;
        $tracks[$sysTrack]['numbers'][] = ['num' => $num, 'hora' => substr((string) $row['hor_carrera'], 0, 8),
            'estado' => nyra_db_estado($ec, $ei)];
    }
    $st->close();

    $list = array_values($tracks);
    usort($list, static function (array $a, array $b): int {
        return [$b['missing'], $b['total'], $a['track']] <=> [$a['missing'], $a['total'], $b['track']];
    });

    return [
        'ok' => true, 'error' => '', 'fecha' => $fecha,
        'total' => $total, 'matched' => $matched, 'missing' => $total - $matched,
        'tracks' => $list,
    ];
}

/**
 * Registro diario: guarda, por fecha (HST), que hipodromos del sistema no
 * estaban esa fecha en NYRA. Se actualiza mientras el dia esta en curso y
 * queda como historico los dias siguientes.
 *
 * @param array<string, mixed> $dbToday
 * @return array<string, array<string, mixed>>
 */
function nyra_registro_update(array $dbToday): array
{
    $file = nyra_file('registro_diario.json');
    $reg = nyra_read_json($file);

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
    if (count($reg) > NYRA_REGISTRO_DAYS) {
        $reg = array_slice($reg, 0, NYRA_REGISTRO_DAYS, true);
    }

    if (($dbToday['ok'] ?? false) === true) {
        nyra_write_json($file, $reg, true);
    }

    return $reg;
}

/**
 * Estado del watcher para la vista: pausado o activo, y cuando reanuda.
 * Se escribe solo cuando cambia, no en cada sondeo.
 */
function nyra_watcher_state(bool $pausado, int $espera): void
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

    nyra_write_json(nyra_file('estado_watcher.json'), $data);
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------
if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--daemon' || $mode === '--once') {
        $lock = @fopen(nyra_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[NYRA] Ya hay un watcher activo.\n");
            exit(1);
        }

        if ($mode === '--once') {
            try {
                $s = nyra_poll();
                echo '[NYRA] ' . $s['updated_hst'] . ' HST | total=' . $s['total'] . ' US=' . $s['us']
                    . ' api=' . $s['api_ms'] . 'ms | nuevos_cierres=' . $s['new_closings']
                    . ' | log=' . $s['closings']
                    . ' | activo=' . (($s['active'] ?? true) ? '1' : '0') . "\n";
            } catch (Throwable $e) {
                nyra_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[NYRA] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        nyra_log('Watcher iniciado (cada ' . NYRA_POLL_SECONDS . ' s, offset ' . NYRA_OFFSET . ' s)');
        $estadoPrevio = null;
        $ultimoLatido = 0;
        $gateActiva = true;
        usleep((int) (NYRA_OFFSET * 1000000));
        while (true) {
            $t = microtime(true);

            // Puerta: solo trabajar si el SISTEMA tiene carreras a < 10 min.
            $gate = ws_gate(600, 120, false);
            if (!$gate['active']) {
                $gateActiva = false;
                $dormir = (float) max(30, min(900, (int) $gate['sleep']));
                if ($estadoPrevio !== true) {
                    $estadoPrevio = true;
                    nyra_watcher_state(true, (int) $dormir);
                    nyra_log('Sin carreras del sistema a <10 min: pausa de ' . (int) $dormir . ' s'
                        . (is_array($gate['next']) ? ' (proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] . ' #' . $gate['next']['num_carrera'] . ')' : ''));
                } else {
                    nyra_watcher_state(true, (int) $dormir);
                }
                if ($t - $ultimoLatido >= 60) {
                    echo '[NYRA] pausado | sin carreras del sistema a <10 min'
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
                    $s = nyra_poll($prime);
                    $activa = (bool) ($s['active'] ?? true);
                    $proximo = (int) ($s['next_post_ts'] ?? 0);
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        nyra_log('Nuevos cierres: ' . $s['new_closings'] . ' (log=' . $s['closings'] . ')');
                    }
                    $resumen = 'total=' . $s['total'] . ' US=' . $s['us'] . ' api=' . $s['api_ms']
                        . 'ms cierres_nuevos=' . $s['new_closings'];
                } catch (Throwable $e) {
                    nyra_log('ERROR ' . $e->getMessage());
                    $resumen = 'ERROR ' . $e->getMessage();
                }
                ws_unlock($lock);
                ws_record('nyrabets', (int) round((microtime(true) - $t) * 1000), $ok);
            }

            $ahora = microtime(true);

            // Sin carreras abiertas: no tiene sentido sondear cada 8 s. Se
            // duerme hasta 10 min antes del proximo post (max 30 min) para
            // no martillar la API ni arriesgar bloqueo por abuso.
            if (!$activa) {
                $espera = 1800;
                if ($proximo > 0) {
                    $espera = (int) max(60, min(1800, $proximo - time() - 600));
                }
                $dormir = (float) $espera;
            } else {
                $dormir = ws_sleep_to_slot($ahora, (float) NYRA_OFFSET, (float) NYRA_POLL_SECONDS);
            }

            $cambio = ($estadoPrevio !== !$activa);
            if ($cambio || !$activa) {
                nyra_watcher_state(!$activa, (int) $dormir);
            }
            if ($cambio) {
                $estadoPrevio = !$activa;
                nyra_log(!$activa
                    ? 'Sin carreras abiertas: pausa de ' . $dormir . ' s'
                    : 'Actividad detectada: reanudando sondeo cada ' . NYRA_POLL_SECONDS . ' s');
            }

            if ($ahora - $ultimoLatido >= 60) {
                $st = ws_read('nyrabets');
                echo '[NYRA] ' . ($activa ? 'activo' : 'pausado') . ' | ' . $resumen
                    . ' | run=' . (int) ($st['last_ms'] ?? 0) . 'ms avg50=' . (float) ($st['avg50_ms'] ?? 0) . "ms\n";
                $ultimoLatido = $ahora;
            }

            usleep((int) ($dormir * 1000000));
        }
    }

    // --status
    $snap = nyra_read_json(nyra_file('snapshot.json'));
    $closings = nyra_read_json(nyra_file('cierres.json'));
    if ($snap === []) {
        echo "[NYRA] Sin datos. Ejecuta --once.\n";
        exit(0);
    }
    echo '[NYRA] ' . ($snap['updated_hst'] ?? '') . ' HST | total=' . ($snap['total_races'] ?? 0)
        . ' US=' . ($snap['us_races'] ?? 0) . ' api=' . ($snap['api_ms'] ?? 0) . 'ms'
        . ' | BD=' . (($snap['db_ok'] ?? false) ? 'ok' : ('ERROR: ' . (string) ($snap['db_error'] ?? ''))) . "\n";
    $watcher = nyra_read_json(nyra_file('estado_watcher.json'));
    if (($watcher['paused'] ?? false) === true) {
        echo '[NYRA] EN PAUSA hasta ' . ($watcher['resume_hst'] ?? '') . ' HST ('
            . ($watcher['motivo'] ?? '') . ')' . "\n";
    }
    echo '[NYRA] Cierres guardados: ' . count($closings) . "\n";
    $dt = is_array($snap['db_today'] ?? null) ? $snap['db_today'] : [];
    if (($dt['ok'] ?? false) === true) {
        echo '[NYRA] Sistema hoy (' . ($dt['fecha'] ?? '') . '): ' . ($dt['total'] ?? 0)
            . ' carreras | en NYRA: ' . ($dt['matched'] ?? 0)
            . ' | NO estan en NYRA: ' . ($dt['missing'] ?? 0) . "\n";
        foreach ((array) ($dt['tracks'] ?? []) as $t) {
            if ((int) ($t['missing'] ?? 0) === 0) {
                continue;
            }
            $nums = array_map(static fn(array $n): string => '#' . (int) ($n['num'] ?? 0), (array) ($t['numbers'] ?? []));
            echo '  ' . str_pad((string) $t['track'], 26) . ' faltan ' . $t['missing'] . ' de ' . $t['total']
                . ' -> ' . implode(' ', array_slice($nums, 0, 15))
                . (count($nums) > 15 ? ' ...' : '') . "\n";
        }
    }
    $reg = nyra_read_json(nyra_file('registro_diario.json'));
    krsort($reg);
    if ($reg !== []) {
        echo "[NYRA] Registro diario (ultimas fechas):\n";
        foreach (array_slice(array_values($reg), 0, 5) as $d) {
            $names = [];
            foreach ((array) ($d['tracks'] ?? []) as $t) {
                $names[] = $t['track'] . '(' . $t['missing'] . ')';
            }
            echo '  ' . ($d['fecha'] ?? '') . ' ' . ($d['dia'] ?? '') . ' -> '
                . ($d['missing'] ?? 0) . ' sin NYRA'
                . ($names === [] ? '' : ': ' . implode(', ', $names)) . "\n";
        }
    }

    foreach (array_slice($closings, 0, 10) as $c) {
        echo '  ' . ($c['detectedHst'] ?? '') . ' HST | ' . ($c['track'] ?? '') . ' #' . ($c['raceNumber'] ?? '')
            . ' | ' . ($c['prevStatusLabel'] ?? '') . ' -> ' . ($c['newStatusLabel'] ?? '')
            . ' | post=' . ($c['postTimeHst'] ?? '') . "\n";
        if (($c['db_found'] ?? false) !== true) {
            echo "     BD: no se consiguió hipódromo en la bd\n";
            continue;
        }
        $line = '     BD: ' . ($c['db_track'] ?? '') . ' cerró ' . ($c['db_hora'] ?? '')
            . ' (' . ($c['db_estado'] ?? '') . ')';
        if (($c['db_delta'] ?? null) !== null) {
            $d = (int) $c['db_delta'];
            $line .= ' | delta_BD-NYRA=' . ($d > 0 ? '+' : '') . $d . 's'
                . ' | NYRA detecto ' . ($d > 0 ? 'antes' : ($d < 0 ? 'despues' : 'igual'))
                . (($c['db_coincide'] ?? false) ? ' (coincide)' : ' (no coincide)');
        }
        echo $line . "\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Web
// ---------------------------------------------------------------------------

function nyra_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function nyra_status_class(string $label): string
{
    return match ($label) {
        'FUTURE' => 'st-future',
        'DEFERRED' => 'st-deferred',
        'RUNNING' => 'st-running',
        'FINISHED' => 'st-finished',
        'RESULT_CONFIRMED' => 'st-confirmed',
        'ABANDONED' => 'st-abandoned',
        'CLOSED' => 'st-closed',
        default => 'st-unknown',
    };
}

/** Panel: carreras US dentro de la ventana. */
function nyra_ui_us(array $window): string
{
    ob_start();
    ?>
<h2>Carreras US (ventana: 2 h atrás → 12 h adelante)</h2>
<?php if ($window === []): ?>
    <div class="flash">No hay carreras US en la ventana actual.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr><th>Post HST</th><th>Post VET</th><th>Hipódromo</th><th class="num">#</th><th>Estado</th><th class="num">Caballos</th><th>Distancia</th><th>Superficie</th><th>Tipo</th></tr>
        <?php foreach ($window as $r): ?>
            <tr>
                <td><?= nyra_h(substr((string) ($r['postTimeHst'] ?? ''), 11, 5)) ?></td>
                <td class="muted"><?= nyra_h(substr((string) ($r['postTimeVet'] ?? ''), 11, 5)) ?></td>
                <td><?= nyra_h((string) ($r['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['raceNumber'] ?? 0) ?></td>
                <td class="<?= nyra_status_class((string) ($r['statusLabel'] ?? '')) ?>"><?= nyra_h((string) ($r['statusLabel'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['runners'] ?? 0) ?></td>
                <td class="muted"><?= nyra_h((string) ($r['distance'] ?? '')) ?></td>
                <td class="muted"><?= nyra_h((string) ($r['surface'] ?? '')) ?></td>
                <td class="muted"><?= nyra_h((string) ($r['raceType'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

/** Panel: ultimos cierres detectados con su comparacion contra la BD. */
function nyra_ui_cierres(array $closings): string
{
    ob_start();
    ?>
<h2>Últimos <?= NYRA_MAX_CLOSINGS ?> cierres detectados</h2>
<?php if ($closings === []): ?>
    <div class="flash">Aún no se detectó ningún cierre. Se registra cuando una carrera pasa de FUTURE/DEFERRED a RUNNING/FINISHED/RESULT_CONFIRMED/CLOSED.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th class="num">#</th>
            <th>Cambio NYRA</th><th class="num">Espera</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th><th class="num">Caballos</th>
        </tr>
        <?php foreach (array_slice($closings, 0, NYRA_MAX_CLOSINGS) as $c): ?>
            <?php
            $found = ($c['db_found'] ?? false) === true;
            $dbClosed = ($c['db_closed'] ?? false) === true;
            $estado = (string) ($c['estado'] ?? '');
            $espera = $c['espera_s'] ?? null;
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($c['db_coincide'] ?? false) === true ? 'same' : ($espera === null ? 'muted' : 'diff'));
            $cierre = ca_cierre_txt($c);
            $cuando = (string) ($c['cuando'] ?? '');
            ?>
            <tr>
                <td><?= nyra_h(ca_dia_hora_ve($c)) ?></td>
                <td><?= nyra_h((string) ($c['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($c['raceNumber'] ?? 0) ?></td>
                <td><?= nyra_h((string) ($c['prevStatusLabel'] ?? '')) ?> → <?= nyra_h((string) ($c['newStatusLabel'] ?? '')) ?></td>
                <td class="num <?= $esperaCls ?>"><?= nyra_h(ca_espera_txt($c)) ?></td>
                <?php if (!$found): ?>
                    <td class="muted">—</td>
                    <td class="muted">sin BD</td>
                    <td class="muted">—</td>
                    <td class="muted">—</td>
                <?php else: ?>
                    <td class="<?= $dbClosed ? '' : 'muted' ?>"><?= $dbClosed ? nyra_h((string) ($c['db_hora'] ?? '')) : '—' ?></td>
                    <td class="<?= $dbClosed ? 'ok' : 'warn' ?>" title="<?= nyra_h((string) ($c['db_estado'] ?? '')) ?>">
                        <?= $dbClosed ? nyra_h((string) ($c['db_estado'] ?? '')) : 'aún abierta en BD' ?>
                    </td>
                    <td class="muted"><?= nyra_h((string) ($c['db_cerrador'] ?? '')) ?></td>
                    <td><?= nyra_h(ca_cuando_txt($c)) ?></td>
                <?php endif; ?>
                <td class="num"><?= (int) ($c['runners'] ?? 0) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small" style="margin-top:8px">
        <b>Antes / Después</b>:
        <b>Antes +xx s</b> = NYRA detectó el cierre antes de lo que se registró en la BD;
        <b>Después -xx s</b> = lo detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = sin dato.
        NYRA solo audita: no cierra en la BD. El post programado no se usa.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

/** Panel: carreras del sistema de hoy ausentes en NYRA + registro diario. */
function nyra_ui_faltantes(array $dbToday, array $registroDias): string
{
    $sysTotal = (int) ($dbToday['total'] ?? 0);
    $sysMatched = (int) ($dbToday['matched'] ?? 0);
    $sysMissing = (int) ($dbToday['missing'] ?? 0);

    ob_start();
    ?>
<h2>Carreras del sistema (hoy) que NO están en NYRA</h2>
<?php if (($dbToday['ok'] ?? false) !== true): ?>
    <div class="flash bad">Sin datos de la BD para comparar: <?= nyra_h((string) ($dbToday['error'] ?? 'sin snapshot')) ?></div>
<?php elseif ($sysTotal === 0): ?>
    <div class="flash">El sistema no tiene carreras registradas para hoy (<?= nyra_h((string) ($dbToday['fecha'] ?? '')) ?>).</div>
<?php else: ?>
    <div class="small" style="margin-bottom:8px">
        Fecha del sistema: <b><?= nyra_h((string) ($dbToday['fecha'] ?? '')) ?></b> ·
        en sistema: <b><?= $sysTotal ?></b> ·
        coinciden con NYRA: <b class="ok"><?= $sysMatched ?></b> ·
        <b class="bad"><?= $sysMissing ?></b> no aparecen en NYRA.
        Comparación por número de carrera + hipódromo normalizado. Solo se listan los hipódromos con faltantes; pasa el cursor por un número para ver su hora y estado en el sistema.
    </div>
    <?php if ($sysMissing === 0): ?>
        <div class="flash ok">Todas las carreras del sistema de hoy aparecen en NYRA.</div>
    <?php else: ?>
        <div class="scroll">
        <table>
            <tr>
                <th>Hipódromo (BD)</th><th class="num">En sistema</th><th class="num">En NYRA</th>
                <th class="num">No están</th><th>Números que no están (hora · estado)</th>
            </tr>
            <?php foreach ((array) ($dbToday['tracks'] ?? []) as $t): ?>
                <?php if ((int) ($t['missing'] ?? 0) === 0) { continue; } ?>
                <tr>
                    <td><?= nyra_h((string) ($t['track'] ?? '')) ?></td>
                    <td class="num"><?= (int) ($t['total'] ?? 0) ?></td>
                    <td class="num ok"><?= (int) ($t['matched'] ?? 0) ?></td>
                    <td class="num bad"><?= (int) ($t['missing'] ?? 0) ?></td>
                    <td>
                        <?php
                        $nums = is_array($t['numbers'] ?? null) ? $t['numbers'] : [];
                        $shown = array_slice($nums, 0, 18);
                        $chips = [];
                        foreach ($shown as $n) {
                            $chips[] = '<span class="chip" title="'
                                . nyra_h((string) ($n['hora'] ?? '') . ' · ' . (string) ($n['estado'] ?? ''))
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

<h2>Registro diario · hipódromos ausentes en NYRA</h2>
<?php if ($registroDias === []): ?>
    <div class="flash">Todavía no hay registro guardado. Se crea en el primer sondeo con la BD disponible.</div>
<?php else: ?>
    <div class="small" style="margin-bottom:8px">
        Una entrada por fecha (HST) con los hipódromos del sistema que NYRA no traía ese día.
        Se muestran las últimas <?= count($registroDias) ?> fechas (máx. <?= NYRA_REGISTRO_DAYS ?>).
        Pasa el cursor por un hipódromo para ver los números de carrera.
    </div>
    <div class="scroll">
    <table>
        <tr>
            <th>Fecha</th><th>Día</th><th class="num">En sistema</th><th class="num">En NYRA</th>
            <th class="num">No estaban</th><th>Hipódromos que no estaban</th>
        </tr>
        <?php foreach ($registroDias as $d): ?>
            <tr>
                <td><?= nyra_h((string) ($d['fecha'] ?? '')) ?></td>
                <td class="muted"><?= nyra_h((string) ($d['dia'] ?? '')) ?></td>
                <td class="num"><?= (int) ($d['total'] ?? 0) ?></td>
                <td class="num ok"><?= (int) ($d['matched'] ?? 0) ?></td>
                <td class="num <?= ((int) ($d['missing'] ?? 0)) > 0 ? 'bad' : 'ok' ?>"><?= (int) ($d['missing'] ?? 0) ?></td>
                <td>
                    <?php
                    $parts = [];
                    foreach ((array) ($d['tracks'] ?? []) as $tr) {
                        $nums = array_map(static fn($n): string => '#' . (int) $n, (array) ($tr['numbers'] ?? []));
                        $parts[] = '<span class="chip" title="' . nyra_h(implode(' ', $nums)) . '">'
                            . nyra_h((string) ($tr['track'] ?? '')) . ' (' . (int) ($tr['missing'] ?? 0) . ')</span>';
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
$snapshot = nyra_read_json(nyra_file('snapshot.json'));
$closings = nyra_read_json(nyra_file('cierres.json'));
$log = [];
if (is_file(nyra_file('watch.log'))) {
    $lines = @file(nyra_file('watch.log'), FILE_IGNORE_NEW_LINES);
    if (is_array($lines)) {
        $log = array_slice($lines, -8);
    }
}

$nowTs = time();
$updatedTs = nyra_ts((string) ($snapshot['updated_utc'] ?? ''));
$age = $updatedTs > 0 ? max(0, $nowTs - $updatedTs) : null;

$races = is_array($snapshot['races'] ?? null) ? $snapshot['races'] : [];
$window = array_values(array_filter($races, static function (array $r) use ($nowTs): bool {
    $ts = (int) ($r['postTs'] ?? 0);
    return $ts > 0 && $ts >= $nowTs - 7200 && $ts <= $nowTs + 43200;
}));
usort($window, static function (array $a, array $b): int {
    return ((int) ($a['postTs'] ?? 0)) <=> ((int) ($b['postTs'] ?? 0));
});

// Resumen de la comparacion contra la BD (solo cierres reales en el sistema).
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

$registro = nyra_read_json(nyra_file('registro_diario.json'));
krsort($registro);
$registroDias = array_slice(array_values($registro), 0, 30);

// Estado del watcher: activo o en pausa por falta de carreras abiertas.
$watcher = nyra_read_json(nyra_file('estado_watcher.json'));
$pausado = (bool) ($watcher['paused'] ?? false);
$resumeHst = (string) ($watcher['resume_hst'] ?? '');

// ---------------------------------------------------------------------------
// Modo AJAX: fragmentos de panel y estado de las tarjetas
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
            'us_races' => (int) ($snapshot['us_races'] ?? 0),
            'total_races' => (int) ($snapshot['total_races'] ?? 0),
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
            'refresh_ms' => $pausado ? 30000 : NYRA_POLL_SECONDS * 1000,
            'counts' => [
                'us' => count($window),
                'cierres' => count($closings),
                'faltantes' => $dbSysMissing,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $version = '';
    if ($solo === 'cierres') {
        $version = (string) @md5_file(nyra_file('cierres.json'));
        $pedida = (string) ($_GET['v'] ?? '');
        if ($pedida !== '' && $pedida === $version) {
            http_response_code(204);
            exit;
        }
    } elseif ($solo === 'us') {
        $version = (string) ($snapshot['updated_utc'] ?? '');
    } elseif ($solo === 'faltantes') {
        $version = (string) @md5_file(nyra_file('registro_diario.json'));
    }

    $html = match ($solo) {
        'us' => nyra_ui_us($window),
        'cierres' => nyra_ui_cierres($closings),
        'faltantes' => nyra_ui_faltantes($dbToday, $registroDias),
        default => '',
    };

    header('Content-Type: text/html; charset=utf-8');
    if ($version !== '') {
        header('X-Nyra-Version: ' . $version);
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
<title>NYRA Bets - carreras y cierres</title>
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
    .st-future { color: #4ade80; font-weight: 700; }
    .st-deferred { color: #fbbf24; font-weight: 700; }
    .st-running { color: #60a5fa; font-weight: 700; }
    .st-finished { color: #a78bfa; font-weight: 700; }
    .st-confirmed { color: #94a3b8; font-weight: 700; }
    .st-abandoned { color: #f87171; font-weight: 700; }
    .st-closed { color: #f87171; font-weight: 700; }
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
    <h1>NYRA Bets · carreras americanas y cierres</h1>
    <div class="sub"><span id="live-dot"></span>Se actualiza solo cada <?= NYRA_POLL_SECONDS ?> s sin recargar la página · horas en HST (servidor) y VET (Venezuela) · fuente: IAPI <code>ListRaces.ashx</code></div>

    <?php if ($snapshot === []): ?>
        <div class="flash">Sin datos todavía. El watcher debe correr: <code>php includes/nyrabets.php --once</code> o el servicio <code>nyrabets-watch</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 30 && !$pausado) ? '' : ' hidden' ?>>El watcher no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>nyrabets-watch</code>.</div>
        <div id="db-alert" class="flash bad"<?= (($snapshot['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= nyra_h((string) ($snapshot['db_error'] ?? '')) ?></span></div>
        <div id="pause-alert" class="flash"<?= $pausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume_hst"><?= nyra_h($resumeHst) ?></b> HST (sin carreras abiertas). Se reactiva solo.</div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización (HST)</div><div class="v" data-bind="updated_hst"><?= nyra_h((string) ($snapshot['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Última actualización (VET)</div><div class="v" data-bind="updated_vet"><?= nyra_h((string) ($snapshot['updated_vet'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Carreras US</div><div class="v"><span data-bind="us_races"><?= (int) ($snapshot['us_races'] ?? 0) ?></span> <span class="muted" style="font-size:12px">de <span data-bind="total_races"><?= (int) ($snapshot['total_races'] ?? 0) ?></span></span></div></div>
            <div class="card"><div class="l">API</div><div class="v"><span data-bind="api_ms"><?= (int) ($snapshot['api_ms'] ?? 0) ?></span> ms</div></div>
            <div class="card"><div class="l">Cierres guardados</div><div class="v"><span data-bind="closings"><?= count($closings) ?></span> / <?= NYRA_MAX_CLOSINGS ?></div></div>
            <div class="card"><div class="l">Coinciden ±<?= NYRA_DB_TOLERANCE ?> s</div><div class="v"><span data-bind="matches"><?= $dbMatches ?></span> <span class="muted" style="font-size:12px">de <span data-bind="compared"><?= $dbCompared ?></span> comparados</span></div></div>
            <div class="card"><div class="l">BD del sistema</div><div class="v"><span data-bind="db_ok" class="<?= ($snapshot['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snapshot['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></span></div></div>
            <div class="card"><div class="l">Sistema hoy sin NYRA</div><div class="v"><span data-bind="missing"><?= $dbSysMissing ?></span> <span class="muted" style="font-size:12px">de <span data-bind="sys_total"><?= $dbSysTotal ?></span></span></div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="us" role="tab">Carreras US <span class="cnt" data-cnt="us"><?= count($window) ?></span></button>
            <button type="button" class="tab" data-tab="cierres" role="tab">Últimos <?= NYRA_MAX_CLOSINGS ?> cierres <span class="cnt" data-cnt="cierres"><?= count($closings) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes" role="tab">Sistema sin NYRA <span class="cnt" data-cnt="faltantes"><?= $dbSysMissing ?></span></button>
        </div>

        <section id="tab-us" class="panel"><?= nyra_ui_us($window) ?></section>
        <section id="tab-cierres" class="panel" hidden><?= nyra_ui_cierres($closings) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= nyra_ui_faltantes($dbToday, $registroDias) ?></section>

        <h2>Cómo se sabe cuál cerró</h2>
        <div class="small">
            <p>Cada carrera trae <code>raceStatus</code>: <b>1 FUTURE</b> y <b>2 DEFERRED</b> son apuestas abiertas; <b>3 RUNNING</b>, <b>4 FINISHED</b>, <b>5 RESULT_CONFIRMED</b> y <b>7 CLOSED</b> ya no admiten apuestas.</p>
            <p>El watcher guarda el estado de cada <code>raceId</code> y, cuando detecta el salto de FUTURE/DEFERRED a un estado cerrado, registra el cierre con la hora del sondeo (precisión ±8 s). La columna <b>Espera</b> compara la hora de cierre de la BD con la detección de NYRA; si la BD sigue abierta, queda como <b>pendiente</b> con el tiempo transcurrido. El post programado no se usa.</p>
            <p>Para comparar con los cerradores, cada cierre se busca en la tabla <code>carrera</code> por <b>fecha (HST) + número de carrera + hipódromo</b>. El nombre se normaliza (mayúsculas, sin acentos y sin sufijos como <code>(H)</code> o <code>PK3</code>), porque NYRA usa «Meadowlands (H)» y la BD «MEADOWLANDS». Se muestra la <b>Hora BD</b> de <code>hor_carrera</code>, el <b>Estado BD</b> (<code>est_carrera</code>/<code>est_cierre</code>: CERRADA AUT/MAN, PRE-CERRADA, ABIERTA) y el cerrador (<code>CERRADOX</code>). Si el nombre y el número no existen ese día, se indica <b>no se consiguió hipódromo en la bd</b>.</p>
            <p>El log de cierres está en <code>ww_data/nyrabets/cierres.json</code> (máx. <?= NYRA_MAX_CLOSINGS ?>) y el último snapshot en <code>ww_data/nyrabets/snapshot.json</code>. La comparación con la BD se refresca para los últimos <?= NYRA_DB_MAX_DAYS ?> días; los registros más viejos conservan el valor ya calculado.</p>
        </div>

        <?php if ($log !== []): ?>
            <h2>Últimas líneas del watcher</h2>
            <pre><?= nyra_h(implode("\n", $log)) ?></pre>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var REFRESH_MS = <?= NYRA_POLL_SECONDS * 1000 ?>;
    var names = ['us', 'cierres', 'faltantes'];
    var versions = { us: '', cierres: '', faltantes: '' };
    var active = null;
    var fallos = 0;
    var refreshMs = REFRESH_MS;
    var timer = null;

    function programar(ms) {
        if (timer) { clearTimeout(timer); }
        timer = setTimeout(tick, Math.max(3000, ms || refreshMs));
    }

    var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.panel'));
    var dot = document.getElementById('live-dot');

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
        if (edad) { edad.hidden = !!data.paused || !(typeof data.age === 'number' && data.age > 30); }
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
                var nv = res.headers.get('X-Nyra-Version');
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

    // Primera pasada: fija las versiones sin re-renderizar lo ya visible.
    cargarPanel(active, false).catch(function () { });
    tick();
})();
</script>
</body>
</html>
