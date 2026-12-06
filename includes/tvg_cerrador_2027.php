<?php

declare(strict_types=1);

/**
 * TVG - CERRADOR de carreras (2027) + auditoria para el panel.
 *
 * - Web:  https://parseadores1.us.to/includes/tvg_cerrador_2027.php
 * - CLI:  php includes/tvg_cerrador_2027.php --once    (una pasada, cierra)
 *         php includes/tvg_cerrador_2027.php --dry     (una pasada, NO escribe)
 *         php includes/tvg_cerrador_2027.php --daemon  (bucle cada 8 s)
 *         php includes/tvg_cerrador_2027.php --check   (que cerraria ahora)
 *         php includes/tvg_cerrador_2027.php --status  (resumen)
 *
 * Cierra en la tabla carrera cuando TVG marca la carrera como cerrada
 * (SK Race Off, o RO si se perdio el SK), SOLO si:
 *   - la alerta "TVG Cierres 2027" de /admin/alertas_lista.php esta ACTIVA
 *     (activo_archivo=0, pausa=0 y dentro de horainicio..horafin),
 *   - el hipodromo tiene mtp_tvg=1,
 *   - la carrera esta abierta (est_carrera=1, est_cierre 1/2, simulcast=0,
 *     eje_primero=0, mtp_control permitido).
 *
 * Guarda hora de cierre = hora real del servidor (HST) al detectar el SK.
 * Deja el cierre con: est_carrera=0, est_cierre=1, mtp_control=3,
 * CERRADOX='TVG', contador_cierres+1 y quiencierrayabre (que=5).
 *
 * Sigue escribiendo ww_data/tvg/ para que cerradores_en_revision.php muestre
 * el detalle y la comparacion con la BD.
 */

const TVG_API = 'https://service.tvg.com/graph/v2/query';
const TVG_POLL_SECONDS = 8;
const TVG_OFFSET = 1;
const TVG_MAX_CLOSINGS = 1000;
const TVG_DB_TOLERANCE = 30;
const TVG_DB_MAX_DAYS = 4;
const TVG_REGISTRO_DAYS = 90;
// 40 cubre la jornada completa por pista (~10-16 carreras). Con 6 + sort ASC
// el feed se recortaba a las 6 primeras del dia y los cierres posteriores
// (Desert Park #5+, Zia #7+...) nunca llegaban al cerrador.
const TVG_RESULTS_PER_TRACK = 40;

const TVG_CLOSER_ALERT = 'TVG Cierres 2027';
const TVG_CLOSE_ESTADOS = ['SK', 'RO'];
const TVG_CLOSE_MTP_CONTROL = [0, 1, 2, 3, 4, 5, 8];
const TVG_CLOSE_QUE = 5;          // quiencierrayabre.que = 5 (TVG)
const TVG_CLOSE_FRESH_GAP = 120;  // s maximos entre pasadas para fiarse de la hora
const TVG_CLOSE_FRESH_DELTA = 120; // s maximos post -> deteccion si no vimos la salida

const TVG_STATUS = [
    'MO' => 'MORNING',
    'O' => 'OPEN',
    'IC' => 'UP_NEXT',
    'SK' => 'RACE_OFF',
    'RO' => 'RACE_OFFICIAL',
];

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';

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
                   ca.simulcast, ca.eje_primero, ca.mtp_control,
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
            if (($c['detectedAprox'] ?? false) !== true && $detTs > 0) {
                $c['db_delta'] = $dbTs - $detTs;
                $c['db_coincide'] = abs($c['db_delta']) <= TVG_DB_TOLERANCE;
            }
            if (($c['detectedAprox'] ?? false) !== true && $postTs > 0) {
                $c['db_delta_post'] = $dbTs - $postTs;
                $c['db_coincide_post'] = abs($c['db_delta_post']) <= TVG_DB_TOLERANCE;
            }
        }
        if (($c['detectedAprox'] ?? false) === true) {
            // Sin señal de TVG: no hay antes/después medible.
            $c['db_delta'] = null;
            $c['db_coincide'] = null;
            $c['db_delta_post'] = null;
            $c['db_coincide_post'] = null;
        }
        ca_apply($c, 'TVG', time());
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
 * Alerta del cerrador en la tabla alertas (por nombre).
 *
 * @return array<string, mixed>
 */
function tvg_alert(): array
{
    $db = tvg_db();
    if (!$db instanceof mysqli) {
        return [];
    }
    $st = $db->prepare('SELECT * FROM alertas WHERE nombrealerta LIKE ? ORDER BY Idalertas DESC LIMIT 1');
    if ($st === false) {
        return [];
    }
    $like = TVG_CLOSER_ALERT . '%';
    $st->bind_param('s', $like);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return is_array($row) ? $row : [];
}

/**
 * La alerta permite cerrar en este momento?
 *
 * @param array<string, mixed> $a
 */
function tvg_alert_allows(array $a): bool
{
    if ($a === []) {
        return false;
    }
    $hora = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('H:i:s');
    if (!((string) $a['horainicio'] < $hora && (string) $a['horafin'] > $hora)) {
        return false;
    }
    if ((int) $a['activo_archivo'] !== 0 || (int) $a['pausa'] !== 0) {
        return false;
    }
    $repite = (int) ($a['mini_para_repetir'] ?? 0);
    $ultima = strtotime((string) ($a['ultima_bien'] ?? '')) ?: 0;
    return $repite <= 0 || $ultima <= 0 || (time() - $repite) >= $ultima;
}

/**
 * Marca la alerta como ejecutada (ultima_bien y contador).
 *
 * @param array<string, mixed> $a
 */
function tvg_alert_touch(array $a): void
{
    $db = tvg_db();
    if (!$db instanceof mysqli || empty($a['Idalertas'])) {
        return;
    }
    $st = $db->prepare('UPDATE alertas SET contadoralerta = contadoralerta + 1, contadorfallos = 0, ultima_bien = ? WHERE Idalertas = ?');
    if ($st === false) {
        return;
    }
    $now = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('Y-m-d H:i:s');
    $id = (int) $a['Idalertas'];
    $st->bind_param('si', $now, $id);
    $st->execute();
    $st->close();
}

/**
 * Cierra una carrera en la BD (mismo patron que offtrack/W&W) y deja
 * constancia en quiencierrayabre.
 *
 * @param array<string, mixed> $row
 */
function tvg_close_race(array $row, string $hora): bool
{
    $db = tvg_db();
    if (!$db instanceof mysqli) {
        return false;
    }
    $sql = "UPDATE carrera
               SET hor_carrera = ?, hor_mtp = ?, est_carrera = 0, est_cierre = 1,
                   mtp_control = 3, CERRADOX = 'TVG',
                   contador_cierres = contador_cierres + 1
             WHERE cod_carrera = ? AND est_carrera = 1 AND est_cierre IN (1,2)";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('BD prepare cierre: ' . $db->error);
    }
    $cod = (int) $row['cod_carrera'];
    $st->bind_param('ssi', $hora, $hora, $cod);
    $st->execute();
    $afectadas = $st->affected_rows;
    $st->close();

    if ($afectadas <= 0) {
        return false;
    }

    $ins = $db->prepare('INSERT INTO quiencierrayabre (codcarrera, fechaquien, que) VALUES (?, ?, ?)');
    if ($ins !== false) {
        $fecha = substr($hora, 0, 10);
        $que = TVG_CLOSE_QUE;
        $ins->bind_param('isi', $cod, $fecha, $que);
        $ins->execute();
        $ins->close();
    }

    return true;
}

/**
 * Texto de un cierre que ya hizo otro archivo (hora de BD y desfase).
 *
 * @param array<string, mixed> $row
 */
function tvg_ajeno(array $row, string $detectedHst): string
{
    $horaBd = trim((string) ($row['hor_carrera'] ?? ''));
    $quien = trim((string) ($row['CERRADOX'] ?? ''));
    $dif = null;
    if ($horaBd !== '') {
        $tsBd = strtotime((string) ($row['fec_carrera'] ?? '') . ' ' . $horaBd . ' UTC');
        $tsDet = strtotime($detectedHst . ' UTC');
        if ($tsBd !== false && $tsDet !== false) {
            $dif = $tsBd - $tsDet;
        }
    }
    return 'ya cerrada por ' . ($quien !== '' ? $quien : 'otro')
        . ($horaBd !== '' ? ' a las ' . $horaBd : '')
        . ($dif === null ? '' : ' (Δ ' . ($dif > 0 ? '+' : '') . $dif . ' s)');
}

/**
 * Cierra en la BD las carreras cuyo SK/RO se acaba de detectar.
 *
 * Anota en cada evento: db_found/db_cod_carrera/db_mtp_tvg/db_est_carrera,
 * close_action (cerrada | dry-run | alerta | ya-cerrada | sin-tvg |
 * fuera-de-regla | tarde | sin-bd | error) y close_detail.
 *
 * @param array<int, array<string, mixed>> $events
 * @return array{ok: bool, closed: int, skipped: int, error: string, alert: string, enabled: bool}
 */
function tvg_close_events(array &$events, bool $cerrar): array
{
    $out = ['ok' => true, 'closed' => 0, 'skipped' => 0, 'error' => '', 'alert' => '', 'enabled' => false];
    if ($events === []) {
        return $out;
    }
    if (!tvg_db() instanceof mysqli) {
        $out['ok'] = false;
        $out['error'] = 'BD no disponible';
        $out['skipped'] = count($events);
        return $out;
    }

    $alerta = tvg_alert();
    $permite = $alerta !== [] && tvg_alert_allows($alerta);
    $out['enabled'] = $permite;
    $out['alert'] = $alerta === []
        ? 'sin alerta (' . TVG_CLOSER_ALERT . ')'
        : ((string) ($alerta['nombrealerta'] ?? '') . ($permite ? ' ACTIVA' : ' bloqueada'));

    $dates = [];
    foreach ($events as $c) {
        foreach (tvg_closing_dates($c) as $d) {
            $dates[$d] = true;
        }
    }
    $inScope = array_keys($dates);
    rsort($inScope);
    $inScope = array_slice($inScope, 0, TVG_DB_MAX_DAYS);

    try {
        $idx = tvg_db_index($inScope);
    } catch (Throwable $e) {
        $out['ok'] = false;
        $out['error'] = $e->getMessage();
        $out['skipped'] = count($events);
        return $out;
    }

    $nowTs = time();
    $cerradas = 0;

    foreach ($events as $i => $c) {
        $postDate = substr((string) ($c['postTimeHst'] ?? ''), 0, 10);
        $detDate = substr((string) ($c['detectedHst'] ?? ''), 0, 10);
        $code = strtoupper(trim((string) ($c['trackCode'] ?? '')));
        $num = (int) ($c['raceNumber'] ?? 0);

        $row = null;
        foreach (array_unique(array_filter([$postDate, $detDate])) as $d) {
            if (!isset($idx[$d][$code][$num])) {
                continue;
            }
            $cands = $idx[$d][$code][$num];
            usort($cands, static fn(array $a, array $b): int =>
                ((int) $b['est_carrera'] <=> (int) $a['est_carrera'])
                ?: ((int) $b['mtp_tvg'] <=> (int) $a['mtp_tvg']));
            $row = $cands[0];
            break;
        }

        $events[$i]['db_found'] = $row !== null;
        $events[$i]['db_cod_carrera'] = $row['cod_carrera'] ?? null;
        $events[$i]['db_mtp_tvg'] = $row === null ? null : (int) $row['mtp_tvg'];

        $motivo = '';
        $detalle = '';
        if ($row === null) {
            $motivo = 'sin-bd';
            $detalle = 'no esta en la BD';
        } elseif ((int) $row['mtp_tvg'] !== 1) {
            $motivo = 'sin-tvg';
            $detalle = 'hipodromo con ACTIVAR tvg = 0';
        } elseif ((int) $row['est_carrera'] !== 1) {
            $motivo = 'ya-cerrada';
            $detalle = tvg_ajeno($row, (string) $c['detectedHst']);
        } elseif (!in_array((int) $row['est_cierre'], [1, 2], true)) {
            $motivo = 'fuera-de-regla';
            $detalle = 'est_cierre=' . (int) $row['est_cierre'];
        } elseif ((int) $row['simulcast'] !== 0) {
            $motivo = 'fuera-de-regla';
            $detalle = 'simulcast=1';
        } elseif ((int) $row['eje_primero'] !== 0) {
            $motivo = 'fuera-de-regla';
            $detalle = 'eje_primero=1';
        } elseif (!in_array((int) $row['mtp_control'], TVG_CLOSE_MTP_CONTROL, true)) {
            $motivo = 'fuera-de-regla';
            $detalle = 'mtp_control=' . (int) $row['mtp_control'];
        }

        // Fiabilidad de la hora: si vimos la salida, basta con que la pasada
        // anterior sea reciente; si la carrera aparecio ya cerrada, solo nos
        // fiamos cuando el post fue hace muy poco.
        if ($motivo === '') {
            $prevTs = strtotime((string) ($c['prevPollUtc'] ?? '') . ' UTC');
            $gap = $prevTs !== false && $prevTs > 0 ? $nowTs - $prevTs : PHP_INT_MAX;
            $delta = $c['deltaSeconds'] !== null ? (int) $c['deltaSeconds'] : null;
            $sinVer = (($c['transition'] ?? 'normal') === 'sin-ver');
            $fiable = $sinVer
                ? ($delta !== null && $delta >= 0 && $delta <= TVG_CLOSE_FRESH_DELTA)
                : ($gap <= TVG_CLOSE_FRESH_GAP
                    || ($delta !== null && $delta >= 0 && $delta <= TVG_CLOSE_FRESH_DELTA));
            if (!$fiable) {
                $motivo = 'tarde';
                $detalle = $sinVer
                    ? 'aparecio ya cerrada (' . ($delta === null ? '?' : $delta) . ' s tras el post)'
                    : 'no se vio la salida (hueco ' . ($gap === PHP_INT_MAX ? '?' : $gap) . ' s)';
            }
        }

        if ($motivo !== '') {
            $events[$i]['close_action'] = $motivo;
            $events[$i]['close_detail'] = $detalle;
            $out['skipped']++;
            continue;
        }

        if (!$cerrar) {
            $events[$i]['close_action'] = 'dry-run';
            $events[$i]['close_detail'] = 'se cerraria a las ' . $c['detectedHst'];
            $out['skipped']++;
            continue;
        }

        if (!$permite) {
            $events[$i]['close_action'] = 'alerta';
            $events[$i]['close_detail'] = $out['alert'];
            $out['skipped']++;
            continue;
        }

        try {
            $hecho = tvg_close_race($row, (string) $c['detectedHst']);
            if ($hecho) {
                $cerradas++;
                $out['closed']++;
                $events[$i]['close_action'] = 'cerrada';
                $events[$i]['close_detail'] = 'cerrada a las ' . $c['detectedHst'];
            } else {
                $events[$i]['close_action'] = 'ya-cerrada';
                $events[$i]['close_detail'] = tvg_ajeno($row, (string) $c['detectedHst']);
                $out['skipped']++;
            }
        } catch (Throwable $e) {
            $events[$i]['close_action'] = 'error';
            $events[$i]['close_detail'] = $e->getMessage();
            $out['ok'] = false;
            $out['error'] = $e->getMessage();
            $out['skipped']++;
        }
    }

    if ($cerradas > 0 && $permite) {
        tvg_alert_touch($alerta);
        tvg_log('Cerrador TVG: ' . $cerradas . ' carrera(s) cerrada(s)');
    }

    return $out;
}

/**
 * @return array<string, mixed>
 */
function tvg_poll(bool $cerrar = true, bool $persist = true, bool $prime = false): array
{
    $t0 = microtime(true);
    $races = tvg_fetch();
    $apiMs = (int) round((microtime(true) - $t0) * 1000);

    $prev = tvg_read_json(tvg_file('snapshot.json'));
    $closings = tvg_read_json(tvg_file('cierres.json'));
    $prevStatuses = is_array($prev['statuses'] ?? null) ? $prev['statuses'] : [];
    // Solo los IDs cerrados HOY. Los IDs de TVG (WO-8, ZIA-6) se reutilizan
    // cada dia; los de dias anteriores no deben bloquear el cierre de hoy.
    $hoyHst = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('Y-m-d');
    $closedIds = [];
    foreach ($closings as $c) {
        if (!is_array($c) || substr((string) ($c['detectedHst'] ?? ''), 0, 10) !== $hoyHst) {
            continue;
        }
        $id = (string) ($c['raceId'] ?? '');
        if ($id !== '') {
            $closedIds[$id] = true;
        }
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowTs = $now->getTimestamp();
    $prevPollUtc = (string) ($prev['updated_utc'] ?? '');

    $out = [];
    $statuses = [];
    $newClosings = 0;
    $nuevos = [];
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
        $deltaPost = $postTs > 0 ? $nowTs - $postTs : null;
        $transicion = $prevStatus !== null
            && $prevStatus !== $status
            && tvg_is_open($prevStatus)
            && tvg_is_closed($status);
        // Carrera que entra en el feed ya cerrada (no se vio la salida):
        // solo se registra si su post fue reciente (evita ruido historico).
        $sinVer = !$transicion
            && tvg_is_closed($status)
            && ($prevStatus === null || tvg_is_closed($prevStatus))
            && $deltaPost !== null && $deltaPost >= -60 && $deltaPost <= 600;

        if (!$prime && ($transicion || $sinVer) && !isset($closedIds[$id])) {
            $detectedHst = $now->setTimezone(new DateTimeZone('Pacific/Honolulu'))->format('Y-m-d H:i:s');
            $detectedVet = $now->setTimezone(new DateTimeZone('America/Caracas'))->format('Y-m-d H:i:s');
            $event = [
                'raceId' => $id,
                'transition' => $transicion ? 'normal' : 'sin-ver',
                'trackCode' => $code,
                'track' => (string) ($r['track'] ?? ''),
                'raceNumber' => $num,
                'postTimeUtc' => (string) ($r['postTime'] ?? ''),
                'postTimeHst' => tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'Pacific/Honolulu'),
                'postTimeVet' => tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'America/Caracas'),
                'postTs' => $postTs,
                'mtp' => (int) ($r['mtp'] ?? 0),
                'prevStatus' => $prevStatus,
                'prevStatusLabel' => $prevStatus === null ? '(sin ver)' : tvg_status_label($prevStatus),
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
            $nuevos[] = $event;
            $closedIds[$id] = true;
            $newClosings++;
        }
    }

    // Cerrar en la BD las carreras que TVG acaba de marcar SK/RO.
    $closeInfo = tvg_close_events($nuevos, $cerrar && !$prime);
    if ($nuevos === []) {
        // Sin eventos: refresca igual el estado de la alerta para el panel.
        $alertaEstado = tvg_alert();
        $closeInfo['enabled'] = $alertaEstado !== [] && tvg_alert_allows($alertaEstado);
        $closeInfo['alert'] = $alertaEstado === []
            ? 'sin alerta (' . TVG_CLOSER_ALERT . ')'
            : ((string) $alertaEstado['nombrealerta'] . ($closeInfo['enabled'] ? ' ACTIVA' : ' bloqueada'));
    }
    if ($nuevos !== []) {
        // Reemplaza los eventos recien creados por la version anotada.
        $closings = array_merge(array_reverse($nuevos), array_slice($closings, count($nuevos)));
    }

    // Solo se guardan cierres de carreras que existen en el sistema.
    $dbStatus = tvg_db_enrich($closings);
    $closings = array_values(array_filter($closings, static fn(array $c): bool => ($c['db_found'] ?? false) === true));
    $closings = array_slice($closings, 0, TVG_MAX_CLOSINGS);
    $keptNew = [];
    foreach ($closings as $c) {
        if ((int) ($c['detectedTs'] ?? 0) >= $nowTs) {
            $keptNew[(string) ($c['raceId'] ?? '')] = true;
        }
    }
    $nuevos = array_values(array_filter($nuevos, static fn(array $e): bool => isset($keptNew[(string) ($e['raceId'] ?? '')])));
    $newClosings = count($nuevos);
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
        'close_ok' => $closeInfo['ok'],
        'close_error' => $closeInfo['error'],
        'closed' => $closeInfo['closed'],
        'close_enabled' => $closeInfo['enabled'],
        'close_alert' => $closeInfo['alert'],
        'db_ok' => $dbStatus['ok'],
        'db_error' => $dbStatus['error'],
        'db_enriched_utc' => $dbStatus['checked_utc'] ?? '',
        'db_today' => $dbToday,
    ];

    if ($persist) {
        tvg_write_json(tvg_file('snapshot.json'), $snapshot);
        tvg_write_json(tvg_file('cierres.json'), $closings, true);
    }

    return [
        'updated_hst' => $snapshot['updated_hst'],
        'total' => $snapshot['total_races'],
        'tracks' => $snapshot['total_tracks'],
        'api_ms' => $apiMs,
        'new_closings' => $newClosings,
        'closed' => $closeInfo['closed'],
        'close_ok' => $closeInfo['ok'],
        'close_alert' => $closeInfo['alert'],
        'close_enabled' => $closeInfo['enabled'],
        'closings' => count($closings),
        'events' => $nuevos,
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

    if ($mode === '--daemon' || $mode === '--once' || $mode === '--dry') {
        $lock = @fopen(tvg_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[TVG] Ya hay un watcher activo.\n");
            exit(1);
        }

        $cerrar = $mode !== '--dry';

        if ($mode === '--once' || $mode === '--dry') {
            try {
                $a = tvg_alert();
                $alertaTxt = $a === []
                    ? 'SIN ALERTA (' . TVG_CLOSER_ALERT . ')'
                    : ((string) $a['nombrealerta'] . ' ' . (tvg_alert_allows($a) ? 'ACTIVA' : 'BLOQUEADA'));
                $s = tvg_poll($cerrar, $cerrar);
                echo '[TVG] ' . $s['updated_hst'] . ' HST | tracks=' . $s['tracks'] . ' races=' . $s['total']
                    . ' api=' . $s['api_ms'] . 'ms | nuevos_cierres=' . $s['new_closings']
                    . ' | cerradas=' . $s['closed'] . ($cerrar ? '' : ' (dry-run)')
                    . ' | alerta=' . $alertaTxt
                    . ' | log=' . $s['closings']
                    . ' | activo=' . ($s['active'] ? '1' : '0') . "\n";
                foreach ((array) $s['events'] as $e) {
                    echo '  ' . substr((string) $e['detectedHst'], 11, 8) . ' ' . $e['trackCode'] . ' #' . $e['raceNumber']
                        . ' ' . $e['prevStatusLabel'] . '->' . $e['newStatusLabel']
                        . ' | ' . ($e['close_action'] ?? '?') . ' (' . ($e['close_detail'] ?? '') . ")\n";
                }
            } catch (Throwable $e) {
                tvg_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[TVG] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        tvg_log('Cerrador iniciado (cada ' . TVG_POLL_SECONDS . ' s, offset ' . TVG_OFFSET . ' s)');
        $estadoPrevio = null;
        $ultimoLatido = 0;
        $gateActiva = true;
        $primera = true;
        usleep((int) (TVG_OFFSET * 1000000));
        while (true) {
            $t = microtime(true);

            // Puerta: solo CERRAR si el SISTEMA (mtp_tvg=1) tiene carreras a < 10 min.
            // La auditoria del feed sigue aunque la puerta este cerrada.
            $gate = ws_gate(600, 120, true);
            if (!$gate['active']) {
                $gateActiva = false;
                $dormir = (float) max(30, min(900, (int) $gate['sleep']));
                if ($estadoPrevio !== true) {
                    $estadoPrevio = true;
                    tvg_watcher_state(true, (int) $dormir);
                    tvg_log('Sin carreras del sistema a <10 min: pausa de ' . (int) $dormir . ' s'
                        . (is_array($gate['next']) ? ' (proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] . ' #' . $gate['next']['num_carrera'] . ')' : ''));
                } else {
                    tvg_watcher_state(true, (int) $dormir);
                }

                // Auditoria sin cierre: registra los cierres que ocurran en la pausa.
                $resumen = 'pausado';
                $ok = false;
                $lock = ws_lock(6000);
                if ($lock !== null) {
                    try {
                        $s = tvg_poll(false, true, $primera);
                        $primera = false;
                        $ok = true;
                        if ($s['new_closings'] > 0) {
                            tvg_log('Nuevos cierres (auditoria): ' . $s['new_closings'] . ' (log=' . $s['closings'] . ')');
                        }
                        $resumen = 'auditoria tracks=' . $s['tracks'] . ' races=' . $s['total']
                            . ' api=' . $s['api_ms'] . 'ms nuevos=' . $s['new_closings'];
                    } catch (Throwable $e) {
                        tvg_log('ERROR auditoria: ' . $e->getMessage());
                        $resumen = 'ERROR ' . $e->getMessage();
                    }
                    ws_unlock($lock);
                    ws_record('tvg', (int) round((microtime(true) - $t) * 1000), $ok);
                }

                if ($t - $ultimoLatido >= 60) {
                    echo '[TVG] pausado (auditando) | ' . $resumen . "\n";
                    $ultimoLatido = $t;
                }
                usleep(30 * 1000000);
                continue;
            }
            $prime = $primera;
            $primera = false;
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
                    $s = tvg_poll(true, true, $prime);
                    $activa = (bool) ($s['active'] ?? true);
                    $proximo = (int) ($s['next_post_ts'] ?? 0);
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        tvg_log('Nuevos cierres: ' . $s['new_closings'] . ' (log=' . $s['closings']
                            . ', cerradas=' . $s['closed'] . ')');
                    }
                    $resumen = 'tracks=' . $s['tracks'] . ' races=' . $s['total'] . ' api=' . $s['api_ms']
                        . 'ms cierres_nuevos=' . $s['new_closings'] . ' cerradas=' . $s['closed'];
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

    if ($mode === '--check') {
        // Diagnostico: que carreras abiertas en la BD estan en TVG y como.
        $races = tvg_fetch();
        $hst = new DateTimeZone('Pacific/Honolulu');
        $hoy = (new DateTimeImmutable('now', $hst))->format('Y-m-d');
        $idx = tvg_db_index([$hoy]);
        $alerta = tvg_alert();
        $permite = $alerta !== [] && tvg_alert_allows($alerta);

        echo '[TVG] Alerta: ' . ($alerta === []
            ? 'SIN ALERTA (' . TVG_CLOSER_ALERT . ')'
            : ($alerta['nombrealerta'] . ' ' . ($permite ? 'ACTIVA' : 'BLOQUEADA'))) . "\n";
        echo '[TVG] Carreras abiertas en BD con ACTIVAR tvg=1 (hoy ' . $hoy . "):\n";
        printf("%-26s %-5s %-4s %-6s %-8s %-14s %s\n", 'Hipódromo', 'Cod', '#', 'Estado', 'MTP', 'Post HST', 'BD');

        $n = 0;
        foreach ($races as $r) {
            $code = strtoupper(trim((string) ($r['trackCode'] ?? '')));
            $num = (int) ($r['number'] ?? 0);
            $rows = $idx[$hoy][$code][$num] ?? [];
            usort($rows, static fn(array $a, array $b): int =>
                ((int) $b['est_carrera'] <=> (int) $a['est_carrera'])
                ?: ((int) $b['mtp_tvg'] <=> (int) $a['mtp_tvg']));
            $row = $rows[0] ?? null;
            if ($row === null || (int) $row['mtp_tvg'] !== 1 || (int) $row['est_carrera'] !== 1) {
                continue;
            }
            $n++;
            $st = (string) ($r['status'] ?? '');
            $accion = tvg_is_closed($st)
                ? (in_array((int) $row['mtp_control'], TVG_CLOSE_MTP_CONTROL, true) ? 'CERRARIA' : 'mtp_control=' . $row['mtp_control'])
                : 'espera';
            printf("%-26s %-5s %-4d %-6s %-8d %-14s ec=%d ei=%d mc=%d -> %s\n",
                substr((string) $r['track'], 0, 26), $code, $num, $st, (int) ($r['mtp'] ?? 0),
                tvg_fmt_iso((string) ($r['postTime'] ?? ''), 'Pacific/Honolulu'),
                (int) $row['est_carrera'], (int) $row['est_cierre'], (int) $row['mtp_control'], $accion);
        }
        echo '[TVG] Total abiertas con TVG: ' . $n . "\n";
        exit(0);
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

    $alerta = tvg_alert();
    $permite = $alerta !== [] && tvg_alert_allows($alerta);
    echo '[TVG] Cerrador: ' . ($alerta === [] ? 'SIN ALERTA' : ('alerta "' . $alerta['nombrealerta']
        . '" ' . ($permite ? 'ACTIVA' : 'bloqueada') . ' (activo_archivo=' . (int) $alerta['activo_archivo']
        . ', pausa=' . (int) $alerta['pausa'] . ')'))
        . ' | cerradas ultima pasada=' . ($snap['closed'] ?? 0) . "\n";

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
        if (($c['close_action'] ?? '') !== '') {
            $line .= ' | cierre=' . $c['close_action'] . ' (' . ($c['close_detail'] ?? '') . ')';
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
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th class="num">#</th>
            <th>Cambio TVG</th><th class="num">Espera</th>
            <th>Cierre</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th>
        </tr>
        <?php foreach (array_slice($closings, 0, TVG_MAX_CLOSINGS) as $c): ?>
            <?php
            $estado = (string) ($c['estado'] ?? '');
            $espera = $c['espera_s'] ?? null;
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($c['db_coincide'] ?? false) === true ? 'same' : ($espera === null ? 'muted' : 'diff'));
            $cierre = ca_cierre_txt($c);
            $cierreCls = $estado === 'pendiente' ? 'warn' : (($c['own'] ?? null) === false ? 'warn' : (($c['close_action'] ?? '') === 'cerrada' ? 'ok' : (($c['close_action'] ?? '') === 'error' ? 'bad' : 'warn')));
            $cuando = (string) ($c['cuando'] ?? '');
            $found = ($c['db_found'] ?? false) === true;
            $dbClosed = ($c['db_closed'] ?? false) === true;
            ?>
            <tr>
                <td><?= ($c['detectedAprox'] ?? false) === true ? '≈ ' : '' ?><?= tvg_h(ca_dia_hora_ve($c)) ?></td>
                <td><?= tvg_h((string) ($c['track'] ?? '')) ?> <span class="muted"><?= tvg_h((string) ($c['trackCode'] ?? '')) ?></span></td>
                <td class="num"><?= (int) ($c['raceNumber'] ?? 0) ?></td>
                <td><?= tvg_h((string) ($c['prevStatusLabel'] ?? '')) ?> → <?= tvg_h((string) ($c['newStatusLabel'] ?? '')) ?></td>
                <td class="num <?= $esperaCls ?>"><?= tvg_h(ca_espera_txt($c)) ?></td>
                <td class="<?= $cierreCls ?>" title="<?= tvg_h((string) ($c['close_detail'] ?? '')) ?>"><?= tvg_h($cierre) ?></td>
                <?php if (!$found): ?>
                    <td class="muted">—</td>
                    <td class="muted">sin BD</td>
                    <td class="muted">—</td>
                    <td class="muted">—</td>
                <?php else: ?>
                    <td class="<?= $dbClosed ? '' : 'muted' ?>"><?= $dbClosed ? tvg_h((string) ($c['db_hora'] ?? '')) : '—' ?></td>
                    <td class="<?= $dbClosed ? 'ok' : 'warn' ?>" title="<?= tvg_h((string) ($c['db_estado'] ?? '')) ?>">
                        <?= $dbClosed ? tvg_h((string) ($c['db_estado'] ?? '')) : 'aún abierta en BD' ?>
                    </td>
                    <td class="muted"><?= tvg_h((string) ($c['db_cerrador'] ?? '')) ?></td>
                    <td><?= tvg_h(ca_cuando_txt($c)) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small" style="margin-top:8px">
        <b>Cierre</b>: <b>Cerrador</b> = lo cerró TVG; <b>no cerró</b> = lo cerró otro o la BD sigue abierta.
        <b>Antes / Después</b> solo se muestra cuando TVG no cerró:
        <b>Antes +xx s</b> = TVG detectó el cierre antes de lo que se registró en la BD;
        <b>Después -xx s</b> = lo detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = lo cerró el propio TVG.
        El post programado no se usa.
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
            'closed' => (int) ($snapshot['closed'] ?? 0),
            'close_alert' => (string) ($snapshot['close_alert'] ?? ''),
            'close_enabled' => (bool) ($snapshot['close_enabled'] ?? false),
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
    <h1>TVG · cerrador de carreras + auditoría</h1>
    <div class="sub"><span id="live-dot"></span>Se actualiza solo cada <?= TVG_POLL_SECONDS ?> s sin recargar · horas HST y VET · fuente: GraphQL <code>service.tvg.com/graph/v2/query</code></div>

    <?php if ($snapshot === []): ?>
        <div class="flash">Sin datos todavía. El cerrador debe correr: <code>php includes/tvg_cerrador_2027.php --once</code> o el servicio <code>tvg-cerrador</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 30 && !$pausado) ? '' : ' hidden' ?>>El cerrador no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>tvg-cerrador</code>.</div>
        <div id="db-alert" class="flash bad"<?= (($snapshot['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= tvg_h((string) ($snapshot['db_error'] ?? '')) ?></span></div>
        <div id="pause-alert" class="flash"<?= $pausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume_hst"><?= tvg_h($resumeHst) ?></b> HST (sin carreras abiertas). Se reactiva solo.</div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización (HST)</div><div class="v" data-bind="updated_hst"><?= tvg_h((string) ($snapshot['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Última actualización (VET)</div><div class="v" data-bind="updated_vet"><?= tvg_h((string) ($snapshot['updated_vet'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Hipódromos / carreras</div><div class="v"><span data-bind="tracks"><?= (int) ($snapshot['total_tracks'] ?? 0) ?></span> <span class="muted" style="font-size:12px">/ <span data-bind="races"><?= (int) ($snapshot['total_races'] ?? 0) ?></span></span></div></div>
            <div class="card"><div class="l">API</div><div class="v"><span data-bind="api_ms"><?= (int) ($snapshot['api_ms'] ?? 0) ?></span> ms</div></div>
            <div class="card"><div class="l">Cierres guardados</div><div class="v"><span data-bind="closings"><?= count($closings) ?></span> / <?= TVG_MAX_CLOSINGS ?></div></div>
            <div class="card"><div class="l">Cerrador (alerta)</div><div class="v"><span data-bind="close_enabled" class="<?= ($snapshot['close_enabled'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snapshot['close_enabled'] ?? false) ? 'ACTIVO' : 'BLOQUEADO' ?></span> <span class="muted" style="font-size:12px">· <span data-bind="closed"><?= (int) ($snapshot['closed'] ?? 0) ?></span> cerradas</span></div></div>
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

        <h2>Cómo se cierra</h2>
        <div class="small">
            <p>Cuando TVG marca <b>SK</b> (Race Off) o <b>RO</b> (Race Official), el cerrador escribe en la BD del sistema,
                igual que los demás cerradores: <code>hor_carrera</code> y <code>hor_mtp</code> = <b>hora real del servidor</b>
                (HST) al detectarlo, <code>est_carrera=0</code>, <code>est_cierre=1</code>, <code>mtp_control=3</code>,
                <code>CERRADOX='TVG'</code>, <code>contador_cierres+1</code> y deja constancia en <code>quiencierrayabre</code> (que=5).</p>
            <p>Solo cierra si la alerta <b><?= TVG_CLOSER_ALERT ?></b> de <code>/admin/alertas_lista.php</code> está
                <b>ACTIVA</b> (no desactivada, no pausada y dentro de su horario), si el hipódromo tiene
                <b>ACTIVAR tvg = 1</b> (<code>mtp_tvg</code>) y su <b>Prefijo TVG</b> (<code>pre_hipodromo</code>) coincide con el código de TVG,
                y si la carrera sigue abierta (<code>est_carrera=1</code>, <code>est_cierre 1/2</code>, <code>simulcast=0</code>,
                <code>eje_primero=0</code> y <code>mtp_control</code> permitido).</p>
            <p>La columna <b>Cierre</b> indica qué hizo: <b>cerrada</b>, <b>dry-run</b>, <b>alerta</b> (bloqueada),
                <b>ya-cerrada</b>, <b>sin-tvg</b>, <b>fuera-de-regla</b>, <b>tarde</b> (no se vio la salida) o <b>sin-bd</b>.</p>
        </div>

        <h2>Cómo se detecta el cierre</h2>
        <div class="small">
            <p>TVG trae por carrera <code>mtp</code> (minutos para el post) y <code>status.code</code>:
                <b>MO</b> Morning, <b>O</b> Open, <b>IC</b> Up Next, <b>SK</b> Race Off, <b>RO</b> Race Official.</p>
            <p>Se registra un cierre cuando la carrera pasa de <b>MO/O/IC</b> a <b>SK</b> (o <b>RO</b> si el sondeo se perdió el SK). El <code>mtp</code> se guarda tal como estaba en ese momento.
                La <b>Espera</b> compara la hora de cierre de la BD con la hora en que TVG marcó la señal; el post programado no se usa para decidir antes/después.</p>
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
            } else if (k === 'close_enabled') {
                el.textContent = data[k] ? 'ACTIVO' : 'BLOQUEADO';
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
