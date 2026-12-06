<?php

declare(strict_types=1);

/**
 * TVG - auditoria de cierres de carreras contra la BD del sistema.
 *
 * - Web:  https://parseadores1.us.to/includes/tvg.php
 * - CLI:  php includes/tvg.php --once     (una pasada)
 *         php includes/tvg.php --daemon   (bucle cada 7 s, para systemd)
 *         php includes/tvg.php --status   (resumen por consola)
 *
 * Fuente: GraphQL de TVG (service.tvg.com/graph/v2/query, query getLhnInfo).
 * Devuelve por carrera: id, mtp, number, postTime, track{code,name}, status{code}.
 *
 * Estados (confirmados contra el esquema):
 *   MO Morning · O Open · IC Up Next · SK Race Off · RO Race Official.
 * Se registra un cierre cuando la carrera pasa de MO/O/IC a SK (o RO si se
 * perdio el SK). Igual que NYRA, SK ocurre en la salida real, que suele ir
 * 30-100 s despues del post programado; por eso se guarda tambien el post.
 */

const TVG_API = 'https://service.tvg.com/graph/v2/query';
const TVG_POLL_SECONDS = 8;
const TVG_OFFSET = 2;
const TVG_MAX_CLOSINGS = 1000;
const TVG_DB_TOLERANCE = 30;
const TVG_DB_MAX_DAYS = 4;
const TVG_REGISTRO_DAYS = 90;
const TVG_RESULTS_PER_TRACK = 6;

const TVG_STATUS = [
    'MO' => 'MORNING',
    'O' => 'OPEN',
    'IC' => 'UP_NEXT',
    'SK' => 'RACE_OFF',
    'RO' => 'RACE_OFFICIAL',
];

require_once __DIR__ . '/watch_stats.php';

function tvg_data_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'tvg';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function tvg_file(string $name): string
{
    return tvg_data_dir() . DIRECTORY_SEPARATOR . $name;
}

function tvg_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function tvg_write_json(string $file, array $data, bool $onlyIfChanged = false): void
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

function tvg_log(string $msg): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    @file_put_contents(tvg_file('watch.log'), $line, FILE_APPEND | LOCK_EX);
    $size = @filesize(tvg_file('watch.log'));
    if ($size !== false && $size > 262144) {
        $lines = @file(tvg_file('watch.log'), FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents(tvg_file('watch.log'), implode("\n", array_slice($lines, -200)) . "\n", LOCK_EX);
        }
    }
}

function tvg_fmt_iso(?string $iso, string $tz): string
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

function tvg_ts(?string $iso): int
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

function tvg_hst_ts(string $hst): int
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

function tvg_db_ts(string $fecha, string $hora): int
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

function tvg_status_label(string $code): string
{
    return TVG_STATUS[$code] ?? ('UNKNOWN_' . $code);
}

function tvg_is_open(string $code): bool
{
    return $code === 'MO' || $code === 'O' || $code === 'IC';
}

function tvg_is_closed(string $code): bool
{
    return $code === 'SK' || $code === 'RO';
}

/**
 * Consulta el GraphQL de TVG y devuelve las carreras aplanadas.
 *
 * @return array<int, array<string, mixed>>
 */
function tvg_fetch(): array
{
    $query = 'query getLhnInfo($wagerProfile: String, $trackFilter: TrackListFilter, $raceFilter: RaceListFilter)'
        . '{ lhnTracks: tracks (profile: $wagerProfile, filter: $trackFilter)'
        . '{ id name races (filter: $raceFilter, page: {current: 0, results: ' . TVG_RESULTS_PER_TRACK . '}, sort:{byPostTime: ASC})'
        . '{ id mtp number postTime isGreyhound location { country } track { code name perfAbbr } type { code } status { code } } } }';

    $payload = [
        'operationName' => 'getLhnInfo',
        'query' => $query,
        'variables' => [
            'wagerProfile' => 'PORT-Generic',
            'trackFilter' => ['allTrackClasses' => true],
            'raceFilter' => ['allRaceClasses' => true],
        ],
    ];

    $ch = curl_init(TVG_API);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => (string) json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json;charset=UTF-8',
            'Accept: application/json, text/plain, */*',
            'Origin: https://www.tvg.com',
            'Referer: https://www.tvg.com/',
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
        throw new RuntimeException('TVG HTTP ' . $code . ' ' . $err);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('TVG respuesta no JSON');
    }
    if (!empty($data['errors'])) {
        throw new RuntimeException('TVG GraphQL: ' . substr((string) json_encode($data['errors']), 0, 200));
    }
    $tracks = $data['data']['lhnTracks'] ?? null;
    if (!is_array($tracks)) {
        throw new RuntimeException('TVG sin lhnTracks');
    }

    $out = [];
    foreach ($tracks as $t) {
        $trackName = (string) ($t['name'] ?? '');
        foreach ((array) ($t['races'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (!empty($r['isGreyhound'])) {
                continue;
            }
            $raceId = (string) ($r['id'] ?? '');
            if ($raceId === '') {
                continue;
            }
            $out[] = [
                'id' => $raceId,
                'trackCode' => strtoupper(trim((string) ($r['track']['code'] ?? $t['id'] ?? ''))),
                'track' => (string) ($r['track']['name'] ?? $trackName),
                'perf' => (string) ($r['track']['perfAbbr'] ?? ''),
                'number' => (int) ($r['number'] ?? 0),
                'postTime' => (string) ($r['postTime'] ?? ''),
                'mtp' => (int) ($r['mtp'] ?? 0),
                'status' => strtoupper((string) ($r['status']['code'] ?? '')),
                'type' => (string) ($r['type']['code'] ?? ''),
                'country' => (string) ($r['location']['country'] ?? ''),
            ];
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// BD del sistema (tabla carrera + hipodromo, horas en HST)
// ---------------------------------------------------------------------------

function tvg_db(): ?mysqli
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
 * Indice de carreras del sistema por fecha y codigo de hipodromo.
 *
 * @param string[] $dates
 * @return array<string, array<string, array<int, array<int, array<string, mixed>>>>>
 */
function tvg_db_index(array $dates): array
{
    $idx = [];
    if ($dates === []) {
        return $idx;
    }
    $db = tvg_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $ph = implode(',', array_fill(0, count($dates), '?'));
    $sql = "SELECT ca.cod_carrera, ca.num_carrera, ca.fec_carrera, ca.hor_carrera,
                   ca.est_carrera, ca.est_cierre, ca.ABIERTOX, ca.CERRADOX,
                   hi.pre_hipodromo, hi.nom_hipodromo AS hip_nombre, hi.mtp_tvg
            FROM carrera ca
            JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
            WHERE ca.fec_carrera IN ($ph)
            ORDER BY ca.fec_carrera, hi.pre_hipodromo, ca.num_carrera,
                     hi.mtp_tvg DESC, ca.est_carrera ASC, ca.est_cierre ASC";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('BD prepare: ' . $db->error);
    }
    $st->bind_param(str_repeat('s', count($dates)), ...$dates);
    $st->execute();
    $res = $st->get_result();
    while ($row = $res->fetch_assoc()) {
        $fecha = (string) $row['fec_carrera'];
        $code = strtoupper(trim((string) $row['pre_hipodromo']));
        $num = (int) $row['num_carrera'];
        $idx[$fecha][$code][$num][] = $row;
    }
    $st->close();
    return $idx;
}

/**
 * Elige la fila del sistema para un codigo+numero. Si hay varias (codigo
 * duplicado en la tabla hipodromo, p.ej. FP), toma la primera ya ordenada
 * por mtp_tvg.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<string, mixed>|null
 */
function tvg_db_pick(array $rows): ?array
{
    return $rows === [] ? null : $rows[0];
}

/** Etiqueta de estado de la fila de carrera (igual criterio que admin_apertura_lista.php). */
function tvg_db_estado(int $estCarrera, int $estCierre): string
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
function tvg_closing_dates(array $c): array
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
 * Anota cada cierre con la hora de cierre del sistema.
 * Agrega: db_found, db_cod_carrera, db_track, db_hora, db_estado, db_cerrador,
 * db_closed, db_delta (BD - deteccion), db_coincide, db_delta_post (BD - post
 * programado de TVG) y db_coincide_post.
 *
 * @param array<int, array<string, mixed>> $closings
 * @return array{ok: bool, error: string, checked_utc: string}
 */
function tvg_db_enrich(array &$closings): array
{
    if ($closings === []) {
        return ['ok' => true, 'error' => '', 'checked_utc' => ''];
    }
    if (!tvg_db() instanceof mysqli) {
        return ['ok' => false, 'error' => 'BD no disponible', 'checked_utc' => ''];
    }

    $entryDates = [];
    $dates = [];
    foreach ($closings as $i => $c) {
        $entryDates[$i] = tvg_closing_dates($c);
        foreach ($entryDates[$i] as $d) {
            $dates[$d] = true;
        }
    }

    $inScope = array_keys($dates);
    rsort($inScope);
    $inScope = array_slice($inScope, 0, TVG_DB_MAX_DAYS);
    $scope = array_flip($inScope);

    try {
        $idx = tvg_db_index($inScope);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'checked_utc' => ''];
    }

    $nowUtc = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');

    foreach ($closings as $i => &$c) {
        unset($c['db_checked_utc']);

        $code = strtoupper(trim((string) ($c['trackCode'] ?? '')));
        $num = (int) ($c['raceNumber'] ?? 0);

        $inDate = null;
        foreach ($entryDates[$i] as $d) {
            if (isset($scope[$d])) {
                $inDate = $d;
                break;
            }
        }
        if ($inDate === null) {
            continue; // fuera de alcance: conserva lo guardado
        }

        $row = null;
        foreach ($entryDates[$i] as $d) {
            if (!isset($scope[$d])) {
                continue;
            }
            $row = tvg_db_pick($idx[$d][$code][$num] ?? []);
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
        $c['db_track'] = (string) $row['hip_nombre'];
        $c['db_hora'] = (string) $row['hor_carrera'];
        $c['db_estado'] = tvg_db_estado($ec, $ei);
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

        $dbTs = tvg_db_ts((string) $row['fec_carrera'], (string) $row['hor_carrera']);
        $detTs = (int) ($c['detectedTs'] ?? 0);
        if ($detTs <= 0) {
            $detTs = tvg_hst_ts((string) ($c['detectedHst'] ?? ''));
        }
        $postTs = (int) ($c['postTs'] ?? 0);

        if ($ec === 0 && $dbTs > 0) {
            if ($detTs > 0) {
                $c['db_delta'] = $dbTs - $detTs;
                $c['db_coincide'] = abs($c['db_delta']) <= TVG_DB_TOLERANCE;
            }
            if ($postTs > 0) {
                $c['db_delta_post'] = $dbTs - $postTs;
                $c['db_coincide_post'] = abs($c['db_delta_post']) <= TVG_DB_TOLERANCE;
            }
        }
    }
    unset($c);

    return ['ok' => true, 'error' => '', 'checked_utc' => $nowUtc];
}

/**
 * Carreras del sistema de hoy que no estan en TVG.
 *
 * TVG solo devuelve las proximas carreras por pista, asi que se compara por
 * CODIGO de hipodromo (no por carrera) y solo para carreras que aun estan
 * por salir o acaban de salir (ultima hora). Incluye tambien las claves
 * code|num de hoy para que la vista marque que carreras existen en la BD.
 *
 * @param array<int, array<string, mixed>> $tvgRaces
 * @return array<string, mixed>
 */
function tvg_db_today_missing(array $tvgRaces): array
{
    $empty = [
        'ok' => false, 'error' => 'BD no disponible', 'fecha' => '',
        'total' => 0, 'matched' => 0, 'missing' => 0, 'tracks' => [], 'keys' => [],
    ];
    $db = tvg_db();
    if (!$db instanceof mysqli) {
        return $empty;
    }

    $hst = new DateTimeZone('Pacific/Honolulu');
    $now = new DateTimeImmutable('now', $hst);
    $fecha = $now->format('Y-m-d');

    try {
        $st = $db->prepare(
            "SELECT ca.num_carrera, ca.hor_carrera, ca.est_carrera, ca.est_cierre,
                    hi.pre_hipodromo, hi.nom_hipodromo
             FROM carrera ca
             JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
             WHERE ca.fec_carrera = ?
             ORDER BY hi.pre_hipodromo, ca.num_carrera"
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

    // Codigos que TVG trae ahora mismo.
    $tvgCodes = [];
    foreach ($tvgRaces as $r) {
        $c = strtoupper(trim((string) ($r['trackCode'] ?? '')));
        if ($c !== '') {
            $tvgCodes[$c] = true;
        }
    }

    $keys = [];
    $tracks = [];
    $total = 0;
    $matched = 0;
    $ventana = 43200; // 12 h adelante
    $atras = 3600;    // 1 h atras

    while ($row = $res->fetch_assoc()) {
        $code = strtoupper(trim((string) $row['pre_hipodromo']));
        $num = (int) $row['num_carrera'];
        $nombre = trim((string) $row['nom_hipodromo']);
        $keys[$code . '|' . $num] = true;

        // Solo interesan carreras por salir o que acaban de salir.
        $hora = (string) $row['hor_carrera'];
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $hora) !== 1) {
            continue;
        }
        $ts = tvg_db_ts($fecha, $hora);
        if ($ts <= 0 || $ts < $now->getTimestamp() - $atras || $ts > $now->getTimestamp() + $ventana) {
            continue;
        }
        $total++;

        if (isset($tvgCodes[$code])) {
            $matched++;
            continue;
        }

        if (!isset($tracks[$code])) {
            $tracks[$code] = ['track' => $nombre, 'code' => $code, 'total' => 0,
                'matched' => 0, 'missing' => 0, 'numbers' => []];
        }
        $tracks[$code]['total']++;
        $tracks[$code]['missing']++;
        $tracks[$code]['numbers'][] = ['num' => $num, 'hora' => $hora,
            'estado' => tvg_db_estado((int) $row['est_carrera'], (int) $row['est_cierre'])];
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
 * Registro diario de hipodromos del sistema ausentes en TVG.
 *
 * @param array<string, mixed> $dbToday
 * @return array<string, array<string, mixed>>
 */
function tvg_registro_update(array $dbToday): array
{
    $file = tvg_file('registro_diario.json');
    $reg = tvg_read_json($file);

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
    if (count($reg) > TVG_REGISTRO_DAYS) {
        $reg = array_slice($reg, 0, TVG_REGISTRO_DAYS, true);
    }

    if (($dbToday['ok'] ?? false) === true) {
        tvg_write_json($file, $reg, true);
    }

    return $reg;
}

/**
 * @return array<string, mixed>
 */
function tvg_poll(): array
{
    $t0 = microtime(true);
    $races = tvg_fetch();
    $apiMs = (int) round((microtime(true) - $t0) * 1000);

    $prev = tvg_read_json(tvg_file('snapshot.json'));
    $closings = tvg_read_json(tvg_file('cierres.json'));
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
        $code = (string) ($r['trackCode'] ?? '');
        $num = (int) ($r['number'] ?? 0);
        $status = (string) ($r['status'] ?? '');
        $postTs = tvg_ts((string) ($r['postTime'] ?? ''));
        $statuses[$id] = $status;

        if (tvg_is_open($status) && $postTs > 0 && $postTs >= $nowTs - 3600) {
            $proximoAbierto = $proximoAbierto === null ? $postTs : min($proximoAbierto, $postTs);
        }

        $out[] = [
            'id' => $id,
            'trackCode' => $code,
            'track' => (string) ($r['track'] ?? ''),
            'perf' => (string) ($r['perf'] ?? ''),
            'raceNumber' => $num,
            'postTimeUtc' => (string) ($r['postTime'] ?? ''),
            'postTimeHst' => tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'Pacific/Honolulu'),
            'postTimeVet' => tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'America/Caracas'),
            'postTs' => $postTs,
            'mtp' => (int) ($r['mtp'] ?? 0),
            'status' => $status,
            'statusLabel' => tvg_status_label($status),
            'type' => (string) ($r['type'] ?? ''),
            'country' => (string) ($r['country'] ?? ''),
        ];

        $prevStatus = isset($prevStatuses[$id]) ? (string) $prevStatuses[$id] : null;
        if ($prevStatus !== null
            && $prevStatus !== $status
            && tvg_is_open($prevStatus)
            && tvg_is_closed($status)
            && !isset($closedIds[$id])) {
            $detectedHst = $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s');
            $detectedVet = $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s');
            $event = [
                'raceId' => $id,
                'trackCode' => $code,
                'track' => (string) ($r['track'] ?? ''),
                'raceNumber' => $num,
                'postTimeUtc' => (string) ($r['postTime'] ?? ''),
                'postTimeHst' => tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'Pacific/Honolulu'),
                'postTimeVet' => tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'America/Caracas'),
                'postTs' => $postTs,
                'mtp' => (int) ($r['mtp'] ?? 0),
                'prevStatus' => $prevStatus,
                'prevStatusLabel' => tvg_status_label($prevStatus),
                'newStatus' => $status,
                'newStatusLabel' => tvg_status_label($status),
                'type' => (string) ($r['type'] ?? ''),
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

    $closings = array_slice($closings, 0, TVG_MAX_CLOSINGS);
    $dbStatus = tvg_db_enrich($closings);
    $dbToday = tvg_db_today_missing($races);
    $registro = tvg_registro_update($dbToday);
    $closedList = array_slice(array_keys($closedIds), -2000);

    $snapshot = [
        'updated_utc' => $now->format('Y-m-d H:i:s'),
        'updated_hst' => $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s'),
        'updated_vet' => $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s'),
        'api_ms' => $apiMs,
        'total_races' => count($races),
        'total_tracks' => count(array_unique(array_column($races, 'trackCode'))),
        'races' => $out,
        'statuses' => $statuses,
        'closed_ids' => $closedList,
        'new_closings' => $newClosings,
        'db_ok' => $dbStatus['ok'],
        'db_error' => $dbStatus['error'],
        'db_enriched_utc' => $dbStatus['checked_utc'] ?? '',
        'db_today' => $dbToday,
    ];

    tvg_write_json(tvg_file('snapshot.json'), $snapshot);
    tvg_write_json(tvg_file('cierres.json'), $closings, true);

    return [
        'updated_hst' => $snapshot['updated_hst'],
        'total' => $snapshot['total_races'],
        'tracks' => $snapshot['total_tracks'],
        'api_ms' => $apiMs,
        'new_closings' => $newClosings,
        'closings' => count($closings),
        'db_ok' => $dbStatus['ok'],
        'missing_today' => (int) ($dbToday['missing'] ?? 0),
        'active' => $proximoAbierto !== null && $proximoAbierto <= $nowTs + 600,
        'next_post_ts' => $proximoAbierto ?? 0,
        'registro_dias' => count($registro),
    ];
}

/**
 * Estado del watcher para la vista (pausado o activo).
 */
function tvg_watcher_state(bool $pausado, int $espera): void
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

    tvg_write_json(tvg_file('estado_watcher.json'), $data);
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------
if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--daemon' || $mode === '--once') {
        $lock = @fopen(tvg_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[TVG] Ya hay un watcher activo.\n");
            exit(1);
        }

        if ($mode === '--once') {
            try {
                $s = tvg_poll();
                echo '[TVG] ' . $s['updated_hst'] . ' HST | tracks=' . $s['tracks'] . ' races=' . $s['total']
                    . ' api=' . $s['api_ms'] . 'ms | nuevos_cierres=' . $s['new_closings']
                    . ' | log=' . $s['closings']
                    . ' | activo=' . ($s['active'] ? '1' : '0') . "\n";
            } catch (Throwable $e) {
                tvg_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[TVG] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        tvg_log('Watcher iniciado (cada ' . TVG_POLL_SECONDS . ' s, offset ' . TVG_OFFSET . ' s)');
        $estadoPrevio = null;
        $ultimoLatido = 0;
        usleep((int) (TVG_OFFSET * 1000000));
        while (true) {
            $t = microtime(true);
            $activa = true;
            $proximo = 0;
            $resumen = '';
            $ok = false;
            $lock = ws_lock(6000);
            if ($lock === null) {
                $resumen = 'otra pasada en curso';
            } else {
                try {
                    $s = tvg_poll();
                    $activa = (bool) ($s['active'] ?? true);
                    $proximo = (int) ($s['next_post_ts'] ?? 0);
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        tvg_log('Nuevos cierres: ' . $s['new_closings'] . ' (log=' . $s['closings'] . ')');
                    }
                    $resumen = 'tracks=' . $s['tracks'] . ' races=' . $s['total'] . ' api=' . $s['api_ms']
                        . 'ms cierres_nuevos=' . $s['new_closings'];
                } catch (Throwable $e) {
                    tvg_log('ERROR ' . $e->getMessage());
                    $resumen = 'ERROR ' . $e->getMessage();
                }
                ws_unlock($lock);
                ws_record('tvg', (int) round((microtime(true) - $t) * 1000), $ok);
            }

            $ahora = microtime(true);

            if (!$activa) {
                $espera = 1800;
                if ($proximo > 0) {
                    $espera = (int) max(60, min(1800, $proximo - time() - 600));
                }
                $dormir = (float) $espera;
            } else {
                $dormir = ws_sleep_to_slot($ahora, (float) TVG_OFFSET, (float) TVG_POLL_SECONDS);
            }

            $cambio = ($estadoPrevio !== !$activa);
            if ($cambio || !$activa) {
                tvg_watcher_state(!$activa, (int) $dormir);
            }
            if ($cambio) {
                $estadoPrevio = !$activa;
                tvg_log(!$activa
                    ? 'Sin carreras abiertas: pausa de ' . $dormir . ' s'
                    : 'Actividad detectada: reanudando sondeo cada ' . TVG_POLL_SECONDS . ' s');
            }

            if ($ahora - $ultimoLatido >= 60) {
                $st = ws_read('tvg');
                echo '[TVG] ' . ($activa ? 'activo' : 'pausado') . ' | ' . $resumen
                    . ' | run=' . (int) ($st['last_ms'] ?? 0) . 'ms avg50=' . (float) ($st['avg50_ms'] ?? 0) . "ms\n";
                $ultimoLatido = $ahora;
            }

            usleep((int) ($dormir * 1000000));
        }
    }

    // --status
    $snap = tvg_read_json(tvg_file('snapshot.json'));
    $closings = tvg_read_json(tvg_file('cierres.json'));
    if ($snap === []) {
        echo "[TVG] Sin datos. Ejecuta --once.\n";
        exit(0);
    }
    echo '[TVG] ' . ($snap['updated_hst'] ?? '') . ' HST | tracks=' . ($snap['total_tracks'] ?? 0)
        . ' races=' . ($snap['total_races'] ?? 0) . ' api=' . ($snap['api_ms'] ?? 0) . 'ms'
        . ' | BD=' . (($snap['db_ok'] ?? false) ? 'ok' : ('ERROR: ' . (string) ($snap['db_error'] ?? ''))) . "\n";

    $watcher = tvg_read_json(tvg_file('estado_watcher.json'));
    if (($watcher['paused'] ?? false) === true) {
        echo '[TVG] EN PAUSA hasta ' . ($watcher['resume_hst'] ?? '') . ' HST ('
            . ($watcher['motivo'] ?? '') . ")\n";
    }

    echo '[TVG] Cierres guardados: ' . count($closings) . "\n";
    $dt = is_array($snap['db_today'] ?? null) ? $snap['db_today'] : [];
    if (($dt['ok'] ?? false) === true) {
        echo '[TVG] Sistema hoy (' . ($dt['fecha'] ?? '') . '): ' . ($dt['total'] ?? 0)
            . ' carreras | en TVG: ' . ($dt['matched'] ?? 0)
            . ' | NO estan en TVG: ' . ($dt['missing'] ?? 0) . "\n";
        foreach ((array) ($dt['tracks'] ?? []) as $t) {
            if ((int) ($t['missing'] ?? 0) === 0) {
                continue;
            }
            $nums = array_map(static fn(array $n): string => '#' . (int) ($n['num'] ?? 0), (array) ($t['numbers'] ?? []));
            echo '  ' . str_pad((string) $t['track'], 26) . ' [' . $t['code'] . '] faltan ' . $t['missing']
                . ' de ' . $t['total'] . ' -> ' . implode(' ', array_slice($nums, 0, 15))
                . (count($nums) > 15 ? ' ...' : '') . "\n";
        }
    }

    $reg = tvg_read_json(tvg_file('registro_diario.json'));
    krsort($reg);
    if ($reg !== []) {
        echo "[TVG] Registro diario (ultimas fechas):\n";
        foreach (array_slice(array_values($reg), 0, 5) as $d) {
            $names = [];
            foreach ((array) ($d['tracks'] ?? []) as $t) {
                $names[] = $t['track'] . '(' . $t['missing'] . ')';
            }
            echo '  ' . ($d['fecha'] ?? '') . ' ' . ($d['dia'] ?? '') . ' -> '
                . ($d['missing'] ?? 0) . ' sin TVG'
                . ($names === [] ? '' : ': ' . implode(', ', $names)) . "\n";
        }
    }

    foreach (array_slice($closings, 0, 10) as $c) {
        echo '  ' . ($c['detectedHst'] ?? '') . ' HST | ' . ($c['track'] ?? '') . ' #' . ($c['raceNumber'] ?? '')
            . ' | ' . ($c['prevStatusLabel'] ?? '') . ' -> ' . ($c['newStatusLabel'] ?? '')
            . ' | post=' . ($c['postTimeHst'] ?? '') . "\n";
        if (($c['db_found'] ?? false) !== true) {
            echo "     BD: sin coincidencia en la BD\n";
            continue;
        }
        $line = '     BD: ' . ($c['db_track'] ?? '') . ' cerró ' . ($c['db_hora'] ?? '')
            . ' (' . ($c['db_estado'] ?? '') . ')';
        if (($c['db_delta'] ?? null) !== null) {
            $d = (int) $c['db_delta'];
            $line .= ' | delta_BD-TVGCierre=' . ($d > 0 ? '+' : '') . $d . 's'
                . ' | TVG detecto ' . ($d > 0 ? 'antes' : ($d < 0 ? 'despues' : 'igual'))
                . (($c['db_coincide'] ?? false) ? ' (coincide)' : ' (no coincide)');
        }
        echo $line . "\n";
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Web
// ---------------------------------------------------------------------------

function tvg_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function tvg_status_class(string $label): string
{
    return match ($label) {
        'MORNING' => 'st-morning',
        'OPEN' => 'st-open',
        'UP_NEXT' => 'st-upnext',
        'RACE_OFF' => 'st-racedoff',
        'RACE_OFFICIAL' => 'st-official',
        default => 'st-unknown',
    };
}

/** Panel: proximas carreras en TVG. */
function tvg_ui_proximas(array $window, array $dbKeys): string
{
    ob_start();
    ?>
<h2>Próximas carreras en TVG (ventana: 2 h atrás → 18 h adelante)</h2>
<?php if ($window === []): ?>
    <div class="flash">TVG no devuelve carreras en la ventana actual.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Post HST</th><th>Post VET</th><th>Hipódromo</th><th class="num">#</th>
            <th class="num">MTP</th><th>Estado</th><th>Tipo</th><th>En BD</th>
        </tr>
        <?php foreach ($window as $r): ?>
            <?php $clave = (string) ($r['trackCode'] ?? '') . '|' . (int) ($r['raceNumber'] ?? 0); ?>
            <tr>
                <td><?= tvg_h(substr((string) ($r['postTimeHst'] ?? ''), 11, 5)) ?></td>
                <td class="muted"><?= tvg_h(substr((string) ($r['postTimeVet'] ?? ''), 11, 5)) ?></td>
                <td><?= tvg_h((string) ($r['track'] ?? '')) ?> <span class="muted"><?= tvg_h((string) ($r['trackCode'] ?? '')) ?></span></td>
                <td class="num"><?= (int) ($r['raceNumber'] ?? 0) ?></td>
                <td class="num <?= ((int) ($r['mtp'] ?? 0)) <= 1 ? 'bad' : '' ?>"><?= (int) ($r['mtp'] ?? 0) ?></td>
                <td class="<?= tvg_status_class((string) ($r['statusLabel'] ?? '')) ?>"><?= tvg_h((string) ($r['statusLabel'] ?? '')) ?></td>
                <td class="muted"><?= tvg_h((string) ($r['type'] ?? '')) ?></td>
                <td><?= isset($dbKeys[$clave]) ? '<span class="ok">sí</span>' : '<span class="muted">no</span>' ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

/** Panel: ultimos cierres detectados con su comparacion contra la BD. */
function tvg_ui_cierres(array $closings): string
{
    ob_start();
    ?>
<h2>Últimos <?= TVG_MAX_CLOSINGS ?> cierres detectados</h2>
<?php if ($closings === []): ?>
    <div class="flash">Aún no se detectó ningún cierre. Se registra cuando una carrera pasa de MORNING/OPEN/UP_NEXT a RACE_OFF.</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Detectado HST</th><th>Detectado VET</th><th>Hipódromo</th><th class="num">#</th>
            <th>Post HST</th><th>Cambio TVG</th><th class="num">Δ vs post</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Cuándo</th>
            <th class="num">Δ BD−TVG</th>
        </tr>
        <?php foreach (array_slice($closings, 0, TVG_MAX_CLOSINGS) as $c): ?>
            <?php
            $delta = $c['deltaSeconds'] ?? null;
            $deltaTxt = $delta === null ? '—' : (($delta >= 0 ? '+' : '') . (int) $delta . ' s');

            $found = ($c['db_found'] ?? false) === true;
            $dbDelta = $c['db_delta'] ?? null;
            $dbClosed = ($c['db_closed'] ?? false) === true;

            $dbDeltaTxt = $dbDelta === null ? '—' : (($dbDelta > 0 ? '+' : '') . (int) $dbDelta . ' s');
            $dbDeltaClass = 'muted';
            if ($dbDelta !== null) {
                $dbDeltaClass = (($c['db_coincide'] ?? false) === true) ? 'same' : 'diff';
            }

            $cuandoTxt = null;
            if ($dbDelta !== null) {
                $cuandoTxt = $dbDelta > 0 ? 'antes' : ($dbDelta < 0 ? 'después' : 'igual');
            }
            ?>
            <tr>
                <td><?= tvg_h(substr((string) ($c['detectedHst'] ?? ''), 11, 8)) ?></td>
                <td class="muted"><?= tvg_h(substr((string) ($c['detectedVet'] ?? ''), 11, 8)) ?></td>
                <td><?= tvg_h((string) ($c['track'] ?? '')) ?> <span class="muted"><?= tvg_h((string) ($c['trackCode'] ?? '')) ?></span></td>
                <td class="num"><?= (int) ($c['raceNumber'] ?? 0) ?></td>
                <td class="muted"><?= tvg_h(substr((string) ($c['postTimeHst'] ?? ''), 11, 5)) ?></td>
                <td><?= tvg_h((string) ($c['prevStatusLabel'] ?? '')) ?> → <?= tvg_h((string) ($c['newStatusLabel'] ?? '')) ?></td>
                <td class="num"><?= tvg_h($deltaTxt) ?></td>
                <?php if (!$found): ?>
                    <td class="muted">—</td>
                    <td class="muted">sin coincidencia en la BD</td>
                    <td class="muted">—</td>
                    <td class="muted">—</td>
                    <td class="num muted">—</td>
                    <td class="num muted">—</td>
                <?php else: ?>
                    <td class="<?= $dbClosed ? '' : 'muted' ?>" title="<?= $dbClosed ? 'hora de cierre registrada' : 'hora programada (aún sin cerrar)' ?>">
                        <?= $dbClosed ? '' : '~' ?><?= tvg_h((string) ($c['db_hora'] ?? '')) ?>
                    </td>
                    <td class="<?= $dbClosed ? 'ok' : 'warn' ?>" title="<?= tvg_h((string) ($c['db_estado'] ?? '')) ?>">
                        <?= $dbClosed ? tvg_h((string) ($c['db_estado'] ?? '')) : 'aún abierta en BD' ?>
                    </td>
                    <td class="muted"><?= tvg_h((string) ($c['db_cerrador'] ?? '')) ?></td>
                    <td>
                        <?php if ($cuandoTxt === null): ?>
                            <span class="muted">—</span>
                        <?php elseif ($cuandoTxt === 'antes'): ?>
                            <span class="pill-antes">antes</span>
                        <?php elseif ($cuandoTxt === 'después'): ?>
                            <span class="pill-despues">después</span>
                        <?php else: ?>
                            <span class="pill-igual">igual</span>
                        <?php endif; ?>
                    </td>
                    <td class="num <?= $dbDeltaClass ?>"><?= tvg_h($dbDeltaTxt) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small" style="margin-top:8px">
        <b>Δ BD−TVG</b> = hora de cierre en la BD − hora en que TVG marcó RACE_OFF.
        Negativo = el sistema cerró antes; positivo = después.
        La columna <b>Cuándo</b>: <span class="pill-antes">antes</span> = TVG detectó el cierre antes de que quedara registrado en la BD;
        <span class="pill-despues">después</span> = lo detectó después.
        En <span class="same">verde</span> cuando |Δ| ≤ <?= TVG_DB_TOLERANCE ?> s.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

/** Panel: carreras del sistema de hoy ausentes en TVG + registro diario. */
function tvg_ui_faltantes(array $dbToday, array $registroDias): string
{
    $sysTotal = (int) ($dbToday['total'] ?? 0);
    $sysMatched = (int) ($dbToday['matched'] ?? 0);
    $sysMissing = (int) ($dbToday['missing'] ?? 0);

    ob_start();
    ?>
<h2>Carreras del sistema (hoy) que NO están en TVG</h2>
<?php if (($dbToday['ok'] ?? false) !== true): ?>
    <div class="flash bad">Sin datos de la BD para comparar: <?= tvg_h((string) ($dbToday['error'] ?? 'sin snapshot')) ?></div>
<?php elseif ($sysTotal === 0): ?>
    <div class="flash">El sistema no tiene carreras próximas para hoy (<?= tvg_h((string) ($dbToday['fecha'] ?? '')) ?>).</div>
<?php else: ?>
    <div class="small" style="margin-bottom:8px">
        Fecha del sistema: <b><?= tvg_h((string) ($dbToday['fecha'] ?? '')) ?></b> ·
        carreras próximas (última hora → 12 h): <b><?= $sysTotal ?></b> ·
        con su hipódromo en TVG: <b class="ok"><?= $sysMatched ?></b> ·
        <b class="bad"><?= $sysMissing ?></b> sin hipódromo en TVG.
        Se compara por código de hipódromo (<code>pre_hipodromo</code> = <code>track.code</code>) porque TVG solo publica las próximas carreras de cada pista.
    </div>
    <?php if ($sysMissing === 0): ?>
        <div class="flash ok">Todos los hipódromos del sistema con carreras próximas están en TVG.</div>
    <?php else: ?>
        <div class="scroll">
        <table>
            <tr>
                <th>Hipódromo (BD)</th><th>Código</th><th class="num">En sistema</th>
                <th class="num">No están</th><th>Números (hora · estado)</th>
            </tr>
            <?php foreach ((array) ($dbToday['tracks'] ?? []) as $t): ?>
                <?php if ((int) ($t['missing'] ?? 0) === 0) { continue; } ?>
                <tr>
                    <td><?= tvg_h((string) ($t['track'] ?? '')) ?></td>
                    <td class="muted"><?= tvg_h((string) ($t['code'] ?? '')) ?></td>
                    <td class="num"><?= (int) ($t['total'] ?? 0) ?></td>
                    <td class="num bad"><?= (int) ($t['missing'] ?? 0) ?></td>
                    <td>
                        <?php
                        $nums = is_array($t['numbers'] ?? null) ? $t['numbers'] : [];
                        $shown = array_slice($nums, 0, 18);
                        $chips = [];
                        foreach ($shown as $n) {
                            $chips[] = '<span class="chip" title="'
                                . tvg_h((string) ($n['hora'] ?? '') . ' · ' . (string) ($n['estado'] ?? ''))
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

<h2>Registro diario · hipódromos ausentes en TVG</h2>
<?php if ($registroDias === []): ?>
    <div class="flash">Todavía no hay registro guardado. Se crea en el primer sondeo con la BD disponible.</div>
<?php else: ?>
    <div class="small" style="margin-bottom:8px">
        Una entrada por fecha (HST) con los hipódromos del sistema que TVG no traía ese día.
        Se muestran las últimas <?= count($registroDias) ?> fechas (máx. <?= TVG_REGISTRO_DAYS ?>).
    </div>
    <div class="scroll">
    <table>
        <tr>
            <th>Fecha</th><th>Día</th><th class="num">En sistema</th><th class="num">En TVG</th>
            <th class="num">No estaban</th><th>Hipódromos que no estaban</th>
        </tr>
        <?php foreach ($registroDias as $d): ?>
            <tr>
                <td><?= tvg_h((string) ($d['fecha'] ?? '')) ?></td>
                <td class="muted"><?= tvg_h((string) ($d['dia'] ?? '')) ?></td>
                <td class="num"><?= (int) ($d['total'] ?? 0) ?></td>
                <td class="num ok"><?= (int) ($d['matched'] ?? 0) ?></td>
                <td class="num <?= ((int) ($d['missing'] ?? 0)) > 0 ? 'bad' : 'ok' ?>"><?= (int) ($d['missing'] ?? 0) ?></td>
                <td>
                    <?php
                    $parts = [];
                    foreach ((array) ($d['tracks'] ?? []) as $tr) {
                        $nums = array_map(static fn($n): string => '#' . (int) $n, (array) ($tr['numbers'] ?? []));
                        $parts[] = '<span class="chip" title="' . tvg_h(implode(' ', $nums)) . '">'
                            . tvg_h((string) ($tr['track'] ?? '')) . ' (' . (int) ($tr['missing'] ?? 0) . ')</span>';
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
$snapshot = tvg_read_json(tvg_file('snapshot.json'));
$closings = tvg_read_json(tvg_file('cierres.json'));
$log = [];
if (is_file(tvg_file('watch.log'))) {
    $lines = @file(tvg_file('watch.log'), FILE_IGNORE_NEW_LINES);
    if (is_array($lines)) {
        $log = array_slice($lines, -8);
    }
}

$nowTs = time();
$updatedTs = tvg_ts((string) ($snapshot['updated_utc'] ?? ''));
$age = $updatedTs > 0 ? max(0, $nowTs - $updatedTs) : null;

$races = is_array($snapshot['races'] ?? null) ? $snapshot['races'] : [];
$window = array_values(array_filter($races, static function (array $r) use ($nowTs): bool {
    $ts = (int) ($r['postTs'] ?? 0);
    return $ts > 0 && $ts >= $nowTs - 7200 && $ts <= $nowTs + 64800;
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

$dbKeys = [];
foreach ((array) ($dbToday['keys'] ?? []) as $k) {
    $dbKeys[(string) $k] = true;
}

$registro = tvg_read_json(tvg_file('registro_diario.json'));
krsort($registro);
$registroDias = array_slice(array_values($registro), 0, 30);

$watcher = tvg_read_json(tvg_file('estado_watcher.json'));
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
            'refresh_ms' => $pausado ? 30000 : TVG_POLL_SECONDS * 1000,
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
        $version = (string) @md5_file(tvg_file('cierres.json'));
        $pedida = (string) ($_GET['v'] ?? '');
        if ($pedida !== '' && $pedida === $version) {
            http_response_code(204);
            exit;
        }
    } elseif ($solo === 'proximas') {
        $version = (string) ($snapshot['updated_utc'] ?? '');
    } elseif ($solo === 'faltantes') {
        $version = (string) @md5_file(tvg_file('registro_diario.json'));
    }

    $html = match ($solo) {
        'proximas' => tvg_ui_proximas($window, $dbKeys),
        'cierres' => tvg_ui_cierres($closings),
        'faltantes' => tvg_ui_faltantes($dbToday, $registroDias),
        default => '',
    };

    header('Content-Type: text/html; charset=utf-8');
    if ($version !== '') {
        header('X-Tvg-Version: ' . $version);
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
<title>TVG - auditoría de cierres</title>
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
    .st-morning { color: #94a3b8; font-weight: 700; }
    .st-open { color: #4ade80; font-weight: 700; }
    .st-upnext { color: #fbbf24; font-weight: 700; }
    .st-racedoff { color: #60a5fa; font-weight: 700; }
    .st-official { color: #a78bfa; font-weight: 700; }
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
    <h1>TVG · auditoría de cierres</h1>
    <div class="sub"><span id="live-dot"></span>Se actualiza solo cada <?= TVG_POLL_SECONDS ?> s sin recargar · horas HST y VET · fuente: GraphQL <code>service.tvg.com/graph/v2/query</code></div>

    <?php if ($snapshot === []): ?>
        <div class="flash">Sin datos todavía. El watcher debe correr: <code>php includes/tvg.php --once</code> o el servicio <code>tvg-watch</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 30 && !$pausado) ? '' : ' hidden' ?>>El watcher no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>tvg-watch</code>.</div>
        <div id="db-alert" class="flash bad"<?= (($snapshot['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= tvg_h((string) ($snapshot['db_error'] ?? '')) ?></span></div>
        <div id="pause-alert" class="flash"<?= $pausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume_hst"><?= tvg_h($resumeHst) ?></b> HST (sin carreras abiertas). Se reactiva solo.</div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización (HST)</div><div class="v" data-bind="updated_hst"><?= tvg_h((string) ($snapshot['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Última actualización (VET)</div><div class="v" data-bind="updated_vet"><?= tvg_h((string) ($snapshot['updated_vet'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Hipódromos / carreras</div><div class="v"><span data-bind="tracks"><?= (int) ($snapshot['total_tracks'] ?? 0) ?></span> <span class="muted" style="font-size:12px">/ <span data-bind="races"><?= (int) ($snapshot['total_races'] ?? 0) ?></span></span></div></div>
            <div class="card"><div class="l">API</div><div class="v"><span data-bind="api_ms"><?= (int) ($snapshot['api_ms'] ?? 0) ?></span> ms</div></div>
            <div class="card"><div class="l">Cierres guardados</div><div class="v"><span data-bind="closings"><?= count($closings) ?></span> / <?= TVG_MAX_CLOSINGS ?></div></div>
            <div class="card"><div class="l">Coinciden ±<?= TVG_DB_TOLERANCE ?> s</div><div class="v"><span data-bind="matches"><?= $dbMatches ?></span> <span class="muted" style="font-size:12px">de <span data-bind="compared"><?= $dbCompared ?></span> comparados</span></div></div>
            <div class="card"><div class="l">BD del sistema</div><div class="v"><span data-bind="db_ok" class="<?= ($snapshot['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snapshot['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></span></div></div>
            <div class="card"><div class="l">Sistema hoy sin TVG</div><div class="v"><span data-bind="missing"><?= $dbSysMissing ?></span> <span class="muted" style="font-size:12px">de <span data-bind="sys_total"><?= $dbSysTotal ?></span></span></div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="proximas" role="tab">Próximas en TVG <span class="cnt" data-cnt="proximas"><?= count($window) ?></span></button>
            <button type="button" class="tab" data-tab="cierres" role="tab">Últimos <?= TVG_MAX_CLOSINGS ?> cierres <span class="cnt" data-cnt="cierres"><?= count($closings) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes" role="tab">Sistema sin TVG <span class="cnt" data-cnt="faltantes"><?= $dbSysMissing ?></span></button>
        </div>

        <section id="tab-proximas" class="panel"><?= tvg_ui_proximas($window, $dbKeys) ?></section>
        <section id="tab-cierres" class="panel" hidden><?= tvg_ui_cierres($closings) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= tvg_ui_faltantes($dbToday, $registroDias) ?></section>

        <h2>Cómo se detecta el cierre</h2>
        <div class="small">
            <p>TVG trae por carrera <code>mtp</code> (minutos para el post) y <code>status.code</code>:
                <b>MO</b> Morning, <b>O</b> Open, <b>IC</b> Up Next, <b>SK</b> Race Off, <b>RO</b> Race Official.</p>
            <p>Se registra un cierre cuando la carrera pasa de <b>MO/O/IC</b> a <b>SK</b> (o <b>RO</b> si el sondeo se perdió el SK). El <code>mtp</code> se guarda tal como estaba en ese momento y el <b>postTime</b> oficial permite calcular dos desfases:
                <b>Δ vs post</b> (cuánto tardó TVG en marcar el cierre).</p>
            <p>La comparación con el sistema se hace por <b>fecha (HST) + código de hipódromo (<code>pre_hipodromo</code> = <code>track.code</code>) + número</b>, mucho más estable que comparar nombres.</p>
            <p>Datos en <code>ww_data/tvg/cierres.json</code> (máx. <?= TVG_MAX_CLOSINGS ?>), snapshot en <code>ww_data/tvg/snapshot.json</code> y registro en <code>ww_data/tvg/registro_diario.json</code>.</p>
        </div>

        <?php if ($log !== []): ?>
            <h2>Últimas líneas del watcher</h2>
            <pre><?= tvg_h(implode("\n", $log)) ?></pre>
        <?php endif; ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var REFRESH_MS = <?= TVG_POLL_SECONDS * 1000 ?>;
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
                var nv = res.headers.get('X-Tvg-Version');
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
