<?php

declare(strict_types=1);

/**
 * OffTrack - auditoria de solo lectura.
 *
 * El cerrador real sigue corriendo en parseadores2 (offtrack_cierre.php).
 * Este watcher corre en parseadores1, lee el feed cacheado por offtrack_feed.php
 * y la BD compartida, y publica la auditoria en ww_data/offtrack/.
 *
 * Nunca escribe en la tabla carrera.
 *
 * CLI: php includes/offtrack_auditor.php --once|--daemon|--status
 */

const OTA_POLL = 10;
const OTA_MAX = 1000;
const OTA_TAG = 'OFFTRACK';

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';

function ota_dir(): string
{
    $dir = ws_base() . DIRECTORY_SEPARATOR . 'offtrack';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function ota_file(string $name): string
{
    return ota_dir() . DIRECTORY_SEPARATOR . $name;
}

/** @return array<string, mixed> */
function ota_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    return is_array($d) ? $d : [];
}

/** @param array<string, mixed> $data */
function ota_write_json(string $file, array $data): void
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

function ota_log(string $msg): void
{
    @file_put_contents(ota_file('watch.log'), '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

function ota_db(): ?mysqli
{
    static $db = null;
    static $last = 0;
    if ($db instanceof mysqli) {
        try {
            if (@$db->ping()) {
                return $db;
            }
        } catch (Throwable $e) {
            $db = null;
        }
    }
    if ($last > 0 && time() - $last < 15) {
        return null;
    }
    $last = time();
    try {
        $conexionbanca = null;
        include __DIR__ . '/../Connections/conexionbanca.php';
        $db = $conexionbanca instanceof mysqli ? $conexionbanca : null;
    } catch (Throwable $e) {
        $db = null;
    }
    return $db;
}

/** @return array<string, mixed> */
function ota_alert(): array
{
    $db = ota_db();
    if (!$db instanceof mysqli) {
        return [];
    }
    $res = $db->query('SELECT * FROM alertas WHERE Idalertas = 17 LIMIT 1');
    $row = $res instanceof mysqli_result ? $res->fetch_assoc() : null;
    return is_array($row) ? $row : [];
}

/** @param array<string, mixed> $a */
function ota_alert_allows(array $a): bool
{
    if ($a === []) {
        return false;
    }
    $hora = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('H:i:s');
    return (string) $a['horainicio'] < $hora && (string) $a['horafin'] > $hora && (int) $a['activo_archivo'] === 0;
}

function ota_norm(string $s): string
{
    $s = strtoupper(trim($s));
    $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
    $s = preg_replace('/\s+/', ' ', $s) ?? $s;
    return $s;
}

/**
 * Feed de programas cacheado por offtrack_feed.php.
 *
 * @return array{ok: bool, data: array<int, array<string, mixed>>, error: string, ms: int}
 */
function ota_feed(): array
{
    $url = 'http://parseadores1.us.to/includes/offtrack_feed.php';
    $t0 = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_USERAGENT => 'offtrack-auditor/1.0',
    ]);
    $body = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $ms = (int) round((microtime(true) - $t0) * 1000);

    if ($body === false || $http !== 200) {
        return ['ok' => false, 'data' => [], 'error' => $err !== '' ? $err : ('http ' . $http), 'ms' => $ms];
    }
    $d = json_decode((string) $body, true);
    if (!is_array($d)) {
        return ['ok' => false, 'data' => [], 'error' => 'json invalido', 'ms' => $ms];
    }
    return ['ok' => true, 'data' => array_values(array_filter($d, 'is_array')), 'error' => '', 'ms' => $ms];
}

/**
 * Carreras de pistas offtrack del dia.
 *
 * @return array<int, array<string, mixed>>
 */
function ota_db_rows(string $fecha): array
{
    $db = ota_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $sql = "SELECT ca.cod_carrera, ca.nom_hipodromo, hi.nom_hipodromo, hi.offtrack_cod,
                   ca.num_carrera, ca.hor_carrera, ca.hor_mtp, ca.est_carrera, ca.est_cierre,
                   ca.contador_cierres, COALESCE(ca.CERRADOX, '') AS CERRADOX
            FROM carrera ca
            JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
            WHERE ca.fec_carrera = ?
              AND hi.offtrack_sino = 1
            ORDER BY ca.hor_mtp, ca.num_carrera";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('prepare offtrack: ' . $db->error);
    }
    $st->bind_param('s', $fecha);
    $st->execute();
    $res = $st->get_result();
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $out[] = $r;
    }
    $st->close();
    return $out;
}

function ota_ts(string $datetime): int
{
    if (trim($datetime) === '') {
        return 0;
    }
    try {
        return (new DateTimeImmutable($datetime, new DateTimeZone('Pacific/Honolulu')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

/** @return array<string, mixed> */
function ota_poll(): array
{
    $t0 = microtime(true);
    $tzHst = new DateTimeZone('Pacific/Honolulu');
    $tzVet = new DateTimeZone('America/Caracas');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $nowTs = $now->getTimestamp();
    $hst = $now->setTimezone($tzHst)->format('Y-m-d H:i:s');
    $vet = $now->setTimezone($tzVet)->format('Y-m-d H:i:s');
    $utc = $now->format('Y-m-d H:i:s');
    $hoy = substr($hst, 0, 10);

    $alert = ota_alert();
    $allows = ota_alert_allows($alert);
    $feed = ota_feed();

    $dbOk = true;
    $dbError = '';
    $rows = [];
    try {
        $rows = ota_db_rows($hoy);
    } catch (Throwable $e) {
        $dbOk = false;
        $dbError = $e->getMessage();
    }

    // Indice de la BD por codigo|num y por nombre|num.
    $dbByCode = [];
    $dbByName = [];
    $dbByNum = [];
    foreach ($rows as $r) {
        $code = ota_norm((string) ($r['offtrack_cod'] ?? ''));
        $name = ota_norm((string) ($r['nom_hipodromo'] ?? ''));
        $num = (int) $r['num_carrera'];
        if ($code !== '') {
            $dbByCode[$code . '|' . $num] = $r;
        }
        if ($name !== '') {
            $dbByName[$name . '|' . $num] = $r;
        }
        $dbByNum[$num] = true;
    }

    // Estado anterior del feed.
    $prevSnap = ota_read_json(ota_file('snapshot.json'));
    $prevFeed = is_array($prevSnap['feed'] ?? null) ? $prevSnap['feed'] : [];

    $feedMap = [];
    $racesOut = [];
    foreach ($feed['data'] as $p) {
        $code = ota_norm((string) ($p['programName'] ?? ''));
        $num = (int) ($p['currentRace'] ?? 0);
        $status = strtoupper(trim((string) ($p['currentRaceStatus'] ?? '')));
        $postUtc = (string) ($p['postTime'] ?? '');
        $postTs = $postUtc !== '' ? strtotime($postUtc . ' UTC') : 0;
        $postHst = $postTs > 0 ? (new DateTimeImmutable('@' . $postTs))->setTimezone($tzHst)->format('Y-m-d H:i:s') : '';
        $postVet = $postTs > 0 ? (new DateTimeImmutable('@' . $postTs))->setTimezone($tzVet)->format('Y-m-d H:i:s') : '';
        $row = $dbByCode[$code . '|' . $num] ?? null;
        $itp = trim((string) ($p['itpTrackName'] ?? ''));
        $caption = trim((string) ($p['caption'] ?? ''));
        $label = $row !== null
            ? (string) ($row['nom_hipodromo'] ?? $code)
            : ($itp !== '' ? $itp : ($caption !== '' ? $caption : $code));
        $feedMap[$code] = ['race' => $num, 'status' => $status, 'post' => $postHst, 'postTs' => $postTs];
        $racesOut[] = [
            'track' => $label,
            'code' => $code,
            'raceNumber' => $num,
            'status' => $status,
            'postTimeHst' => $postHst,
            'postTimeVet' => $postVet,
            'mtp' => (int) ($p['mtp'] ?? 0),
            'in_db' => $row !== null,
            'db_cod' => $row['cod_carrera'] ?? null,
            'db_estado' => $row === null ? '' : ((int) $row['est_carrera'] === 0 ? 'CERRADA' : (((int) $row['est_cierre'] === 2) ? 'PRE-CERRADA' : 'ABIERTA')),
            'db_hora' => $row['hor_carrera'] ?? '',
        ];
    }
    usort($racesOut, static fn(array $a, array $b): int => strcmp((string) $a['postTimeHst'], (string) $b['postTimeHst']));

    // Cierres acumulados de hoy.
    $byKey = [];
    foreach (ota_read_json(ota_file('cierres.json')) as $c) {
        if (!is_array($c)) {
            continue;
        }
        $k = (string) ($c['k'] ?? '');
        if ($k === '' || substr((string) ($c['detectedHst'] ?? ''), 0, 10) !== $hoy) {
            continue;
        }
        $byKey[$k] = $c;
    }

    $newCount = 0;
    $add = static function (string $k, array $c) use (&$byKey, &$newCount): void {
        if (!isset($byKey[$k])) {
            $newCount++;
        }
        $byKey[$k] = $c;
    };

    // 1) Cierres que el auditor detecta por el avance del feed.
    foreach ($feedMap as $code => $cur) {
        $prev = $prevFeed[$code] ?? null;
        if (!is_array($prev)) {
            continue;
        }
        $prevNum = (int) ($prev['race'] ?? 0);
        $prevStatus = (string) ($prev['status'] ?? '');
        $changed = $prevNum > 0 && (
            (int) ($cur['race'] ?? 0) > $prevNum
            || (int) ($cur['race'] ?? 0) === $prevNum && $prevStatus === 'OPEN' && (string) $cur['status'] !== 'OPEN'
        );
        if (!$changed) {
            continue;
        }
        $key = $code . '|' . $prevNum;
        $row = $dbByCode[$key] ?? null;
        $det = $nowTs;
        $post = (string) ($prev['post'] ?? '');
        $dbClosed = $row !== null && (int) $row['est_carrera'] === 0;
        $dbTs = $dbClosed ? ota_ts($hoy . ' ' . (string) $row['hor_carrera']) : 0;
        $entry = [
            'k' => $key,
            'cod_carrera' => $row['cod_carrera'] ?? null,
            'track' => $row['nom_hipodromo'] ?? $code,
            'raceNumber' => $prevNum,
            'detectedTs' => $det,
            'detectedHst' => $hst,
            'detectedVet' => $vet,
            'detectedAprox' => false,
            'postTimeHst' => $post,
            'prevStatusLabel' => $prevStatus === '' ? 'OPEN' : $prevStatus,
            'newStatusLabel' => 'CERRADA',
            'db_found' => $row !== null,
            'db_hora' => $row['hor_carrera'] ?? '',
            'db_estado' => $row === null ? 'SIN BD' : ((int) $row['est_carrera'] === 0 ? 'CERRADA' : 'ABIERTA'),
            'db_cerrador' => (string) ($row['CERRADOX'] ?? ''),
            'db_closed' => $dbClosed,
            'db_delta' => $dbClosed && $dbTs > 0 ? $dbTs - $det : null,
            'close_action' => $dbClosed ? ((strtoupper((string) ($row['CERRADOX'] ?? '')) === OTA_TAG) ? 'cerrada' : 'otro') : 'sin-cerrar',
            'source' => 'offtrack',
        ];
        ca_apply($entry, OTA_TAG, $nowTs);
        $add($key, $entry);
    }

    // 2) Cierres que ya estan en la BD aunque el auditor no viera la senal.
    foreach ($rows as $r) {
        if ((int) $r['est_carrera'] !== 0) {
            continue;
        }
        $code = ota_norm((string) ($r['offtrack_cod'] ?? ''));
        $key = $code . '|' . (int) $r['num_carrera'];
        $dbTs = ota_ts($hoy . ' ' . (string) $r['hor_carrera']);
        $ex = $byKey[$key] ?? null;
        $det = $ex !== null ? (int) ($ex['detectedTs'] ?? 0) : $dbTs;
        $entry = [
            'k' => $key,
            'cod_carrera' => (int) $r['cod_carrera'],
            'track' => (string) $r['nom_hipodromo'],
            'raceNumber' => (int) $r['num_carrera'],
            'detectedTs' => $det,
            'detectedHst' => $det > 0 ? (new DateTimeImmutable('@' . $det))->setTimezone($tzHst)->format('Y-m-d H:i:s') : $hst,
            'detectedVet' => $det > 0 ? (new DateTimeImmutable('@' . $det))->setTimezone($tzVet)->format('Y-m-d H:i:s') : $vet,
            'detectedAprox' => $ex === null,
            'postTimeHst' => (string) ($ex['postTimeHst'] ?? ''),
            'prevStatusLabel' => (string) ($ex['prevStatusLabel'] ?? '—'),
            'newStatusLabel' => 'CERRADA',
            'db_found' => true,
            'db_hora' => (string) $r['hor_carrera'],
            'db_estado' => 'CERRADA',
            'db_cerrador' => (string) $r['CERRADOX'],
            'db_closed' => true,
            'db_delta' => $det > 0 && $dbTs > 0 ? $dbTs - $det : null,
            'close_action' => strtoupper((string) $r['CERRADOX']) === OTA_TAG ? 'cerrada' : 'otro',
            'source' => 'offtrack',
        ];
        ca_apply($entry, OTA_TAG, $nowTs);
        $add($key, $entry);
    }

    // 3) Pendientes: el feed cerro pero la BD sigue abierta.
    foreach ($byKey as $k => &$c) {
        if (($c['db_closed'] ?? false) === true) {
            continue;
        }
        $code = (string) ($c['k'] ?? '');
        $parts = explode('|', $code);
        $num = (int) ($parts[1] ?? 0);
        $row = $dbByCode[$code] ?? $dbByName[ota_norm((string) ($c['track'] ?? '')) . '|' . $num] ?? null;
        if ($row !== null && (int) $row['est_carrera'] === 0) {
            $c['db_found'] = true;
            $c['db_hora'] = (string) $row['hor_carrera'];
            $c['db_estado'] = 'CERRADA';
            $c['db_cerrador'] = (string) $row['CERRADOX'];
            $c['db_closed'] = true;
            $dbTs = ota_ts($hoy . ' ' . (string) $row['hor_carrera']);
            $c['db_delta'] = $dbTs > 0 && (int) $c['detectedTs'] > 0 ? $dbTs - (int) $c['detectedTs'] : null;
        } elseif ($row !== null) {
            $c['db_found'] = true;
            $c['db_estado'] = 'ABIERTA';
            $c['db_cerrador'] = '';
            $c['db_closed'] = false;
            $c['db_delta'] = null;
        }
        ca_apply($c, OTA_TAG, $nowTs);
    }
    unset($c);

    $cierres = array_values($byKey);
    $cierres = array_values(array_filter($cierres, static fn(array $c): bool => ($c['db_found'] ?? false) === true));
    usort($cierres, static fn(array $a, array $b): int => ((int) ($b['detectedTs'] ?? 0)) <=> ((int) ($a['detectedTs'] ?? 0)));
    $cierres = array_slice($cierres, 0, OTA_MAX);

    $counts = ca_counts($cierres);

    // Abiertas del sistema en pistas offtrack.
    $open = [];
    $sysTracks = [];
    foreach ($rows as $r) {
        $code = ota_norm((string) ($r['offtrack_cod'] ?? ''));
        $name = (string) ($r['nom_hipodromo'] ?? '');
        $key = $code . '|' . (int) $r['num_carrera'];
        $sysTracks[$code] = ['track' => $name, 'races' => 0, 'closed' => 0];
        $sysTracks[$code]['races']++;
        if ((int) $r['est_carrera'] === 0) {
            $sysTracks[$code]['closed']++;
        }
        if ((int) $r['est_carrera'] !== 1) {
            continue;
        }
        $feedCur = $feedMap[$code] ?? null;
        $open[(string) $r['cod_carrera']] = [
            'track' => $name,
            'number' => (int) $r['num_carrera'],
            'post' => (string) ($r['hor_mtp'] ?? ''),
            'hora' => (string) ($r['hor_carrera'] ?? ''),
            'estado' => (int) $r['est_cierre'] === 2 ? 'PRE-CERRADA' : 'ABIERTA',
            'match' => $feedCur !== null && (int) ($feedCur['race'] ?? 0) === (int) $r['num_carrera'],
            'restante' => $feedCur !== null && (int) ($feedCur['race'] ?? 0) === (int) $r['num_carrera'] ? (int) ($feedCur['mtp'] ?? 0) : null,
        ];
    }

    $faltantes = [];
    foreach ($sysTracks as $code => $t) {
        if ($code === '' || $code === '0') {
            continue;
        }
        if (isset($feedMap[$code])) {
            continue;
        }
        $faltantes[] = ['track_code' => $code, 'track' => $t['track'], 'races' => $t['races'], 'closed' => $t['closed']];
    }
    usort($faltantes, static fn(array $a, array $b): int => strcmp((string) $a['track'], (string) $b['track']));

    $snapshot = [
        'updated_utc' => $utc,
        'updated_hst' => $hst,
        'updated_vet' => $vet,
        'server' => 'parseadores2',
        'auditor_server' => 'parseadores1',
        'source_ok' => $feed['ok'],
        'source_error' => $feed['error'],
        'source_ms' => $feed['ms'],
        'alert' => $alert === [] ? 'SIN ALERTA 17' : ((string) $alert['nombrealerta'] . ($allows ? ' ACTIVA' : ' BLOQUEADA')),
        'alert_allows' => $allows,
        'db_ok' => $dbOk,
        'db_error' => $dbError,
        'total_tracks' => count($feedMap),
        'total_races' => count($racesOut),
        'races' => $racesOut,
        'feed' => $feedMap,
        'open' => $open,
        'faltantes' => $faltantes,
        'closed_total' => count($cierres),
        'closed_own' => (int) ($counts['propios'] ?? 0),
        'closed_other' => (int) ($counts['otros'] ?? 0),
        'closed_pending' => (int) ($counts['pendientes'] ?? 0),
        'closed_sin_cerrar' => (int) ($counts['sin_cerrar'] ?? 0),
        'db_matches' => (int) ($counts['coinciden'] ?? 0),
        'db_compared' => (int) ($counts['comparables'] ?? 0),
        'new_closings' => $newCount,
        'api_ms' => (int) round((microtime(true) - $t0) * 1000),
    ];

    ota_write_json(ota_file('snapshot.json'), $snapshot);
    ota_write_json(ota_file('cierres.json'), $cierres);
    ota_write_json(ota_file('estado_watcher.json'), [
        'paused' => false,
        'updated_hst' => $hst,
        'motivo' => 'auditor de OffTrack (cerrador en parseadores2)',
        'server' => 'parseadores2',
        'auditor_server' => 'parseadores1',
    ]);

    return [
        'updated_hst' => $hst,
        'feed' => $feed['ok'],
        'open' => count($open),
        'races' => count($racesOut),
        'closed' => count($cierres),
        'own' => (int) ($counts['propios'] ?? 0),
        'other' => (int) ($counts['otros'] ?? 0),
        'pending' => (int) ($counts['pendientes'] ?? 0),
        'new' => $newCount,
        'ms' => (int) round((microtime(true) - $t0) * 1000),
        'db_ok' => $dbOk,
    ];
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------

if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--once' || $mode === '--daemon') {
        $lock = @fopen(ota_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[OTA] Ya hay un auditor activo.\n");
            exit(1);
        }

        if ($mode === '--once') {
            try {
                $s = ota_poll();
                echo '[OTA] ' . $s['updated_hst'] . ' HST | feed=' . ($s['feed'] ? 'ok' : 'NO')
                    . ' | abiertas=' . $s['open'] . ' origen=' . $s['races']
                    . ' | cierres=' . $s['closed'] . ' propios=' . $s['own'] . ' otros=' . $s['other']
                    . ' pendientes=' . $s['pending'] . ' nuevos=' . $s['new'] . ' | ' . $s['ms'] . "ms\n";
            } catch (Throwable $e) {
                ota_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[OTA] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        ota_log('Auditor OffTrack iniciado (cada ' . OTA_POLL . ' s)');
        while (true) {
            $ok = false;
            $ms = 0;
            try {
                $s = ota_poll();
                $ok = true;
                $ms = (int) $s['ms'];
                echo '[OTA] activo | feed=' . ($s['feed'] ? 'ok' : 'NO') . ' abiertas=' . $s['open']
                    . ' origen=' . $s['races'] . ' cierres=' . $s['closed'] . ' propios=' . $s['own']
                    . ' otros=' . $s['other'] . ' pendientes=' . $s['pending'] . ' nuevos=' . $s['new']
                    . " | {$ms}ms\n";
            } catch (Throwable $e) {
                ota_log('ERROR ' . $e->getMessage());
                echo '[OTA] ERROR ' . $e->getMessage() . "\n";
            }
            ws_record('offtrack', $ms, $ok);
            sleep(OTA_POLL);
        }
    }

    $snap = ota_read_json(ota_file('snapshot.json'));
    if ($snap === []) {
        echo "[OTA] Sin datos. Ejecuta --once.\n";
        exit(0);
    }
    echo '[OTA] ' . ($snap['updated_hst'] ?? '') . ' HST | cerrador en ' . ($snap['server'] ?? 'parseadores2')
        . ' | abiertas=' . count((array) ($snap['open'] ?? []))
        . ' | origen=' . (int) ($snap['total_tracks'] ?? 0) . ' pistas'
        . ' | cierres=' . (int) ($snap['closed_total'] ?? 0)
        . ' propios=' . (int) ($snap['closed_own'] ?? 0)
        . ' otros=' . (int) ($snap['closed_other'] ?? 0)
        . ' pendientes=' . (int) ($snap['closed_pending'] ?? 0) . "\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// Web
// ---------------------------------------------------------------------------

$snap = ota_read_json(ota_file('snapshot.json'));
$cierres = ota_read_json(ota_file('cierres.json'));
$races = is_array($snap['races'] ?? null) ? $snap['races'] : [];
$open = is_array($snap['open'] ?? null) ? $snap['open'] : [];
$faltantes = is_array($snap['faltantes'] ?? null) ? $snap['faltantes'] : [];

function ota_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function ota_ui_proximas(array $races): string
{
    ob_start(); ?>
<h2>Próximas en OffTrack (feed)</h2>
<?php if ($races === []): ?>
    <div class="flash">Sin datos del feed en este momento.</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr><th>Post HST</th><th>Hipódromo</th><th class="num">#</th><th>Estado</th><th class="num">MTP</th><th>En BD</th></tr>
        <?php foreach ($races as $r): ?>
            <tr>
                <td><?= ota_h(substr((string) ($r['postTimeHst'] ?? ''), 11, 5)) ?></td>
                <td><?= ota_h((string) ($r['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['raceNumber'] ?? 0) ?></td>
                <td><?= ota_h((string) ($r['status'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['mtp'] ?? 0) ?></td>
                <td><?= ($r['in_db'] ?? false) ? '<span class="ok">sí</span> <span class="muted">' . ota_h((string) ($r['db_estado'] ?? '')) . '</span>' : '<span class="muted">no</span>' ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
<?php endif;
    return (string) ob_get_clean();
}

function ota_ui_cierres(array $cierres): string
{
    $c = ca_counts($cierres);
    ob_start(); ?>
<h2>Últimos <?= OTA_MAX ?> cierres detectados</h2>
<?php if ($cierres === []): ?>
    <div class="flash">Aún no se detectó ningún cierre. El cerrador real corre en parseadores2.</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr>
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th class="num">#</th>
            <th>Cambio OffTrack</th><th class="num">Espera</th><th>Cierre</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th>
        </tr>
        <?php foreach (array_slice($cierres, 0, OTA_MAX) as $x): ?>
            <?php
            $estado = (string) ($x['estado'] ?? '');
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($x['db_coincide'] ?? false) === true ? 'same' : (($x['espera_s'] ?? null) === null ? 'muted' : 'diff'));
            $cierre = ca_cierre_txt($x);
            $cierreCls = $estado === 'pendiente' ? 'warn' : (($x['own'] ?? null) === false ? 'warn' : 'ok');
            $cuando = (string) ($x['cuando'] ?? '');
            $aprox = ($x['detectedAprox'] ?? false) === true;
            ?>
            <tr>
                <td><?= $aprox ? '≈ ' : '' ?><?= ota_h(ca_dia_hora_ve($x)) ?></td>
                <td><?= ota_h((string) ($x['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($x['raceNumber'] ?? 0) ?></td>
                <td><?= ota_h((string) ($x['prevStatusLabel'] ?? '—')) ?> → CERRADA</td>
                <td class="num <?= $esperaCls ?>"><?= ota_h(ca_espera_txt($x)) ?></td>
                <td class="<?= $cierreCls ?>"><?= ota_h($cierre) ?></td>
                <td><?= ($x['db_closed'] ?? false) ? ota_h((string) ($x['db_hora'] ?? '')) : '—' ?></td>
                <td class="<?= ($x['db_closed'] ?? false) ? 'ok' : 'warn' ?>"><?= ($x['db_closed'] ?? false) ? 'CERRADA' : 'aún abierta' ?></td>
                <td class="muted"><?= ota_h((string) ($x['db_cerrador'] ?? '')) ?></td>
                <td><?= ota_h(ca_cuando_txt($x)) ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <div class="small" style="margin-top:8px">
        <b><?= (int) ($c['propios'] ?? 0) ?></b> propios · <b><?= (int) ($c['otros'] ?? 0) ?></b> de otro/sistema ·
        <b><?= (int) ($c['pendientes'] ?? 0) ?></b> pendientes · <b><?= (int) ($c['coinciden'] ?? 0) ?></b> de
        <b><?= (int) ($c['comparables'] ?? 0) ?></b> coinciden ±30 s.
        <b>Cierre</b>: <b>Cerrador</b> = lo cerró OffTrack; <b>no cerró</b> = lo cerró otro o la BD sigue abierta.
        <b>Antes / Después</b> solo cuando OffTrack no cerró:
        <b>Antes +xx s</b> = detectó antes de lo que se registró en la BD;
        <b>Después -xx s</b> = detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = lo cerró OffTrack.
        El post programado no se usa.
    </div>
<?php endif;
    return (string) ob_get_clean();
}

function ota_ui_faltantes(array $faltantes): string
{
    ob_start(); ?>
<h2>Sistema sin OffTrack (por pista)</h2>
<?php if ($faltantes === []): ?>
    <div class="flash">Todas las pistas OffTrack del sistema aparecen en el feed.</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr><th>Pista (sistema)</th><th>Código</th><th class="num">Carreras</th><th class="num">Cerradas</th></tr>
        <?php foreach ($faltantes as $f): ?>
            <tr>
                <td><?= ota_h((string) ($f['track'] ?? '')) ?></td>
                <td class="muted"><?= ota_h((string) ($f['track_code'] ?? '')) ?></td>
                <td class="num"><?= (int) ($f['races'] ?? 0) ?></td>
                <td class="num"><?= (int) ($f['closed'] ?? 0) ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <div class="small" style="margin-top:8px">
        Pistas con <code>offtrack_sino=1</code> en el sistema que hoy no aparecen en el feed de programas.
    </div>
<?php endif;
    return (string) ob_get_clean();
}

$solo = isset($_GET['solo']) ? (string) $_GET['solo'] : '';
if ($solo !== '') {
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');

    if ($solo === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        $updatedTs = strtotime((string) ($snap['updated_utc'] ?? '') . ' UTC') ?: 0;
        echo json_encode([
            'updated_hst' => (string) ($snap['updated_hst'] ?? ''),
            'updated_vet' => (string) ($snap['updated_vet'] ?? ''),
            'server' => (string) ($snap['server'] ?? 'parseadores2'),
            'auditor_server' => (string) ($snap['auditor_server'] ?? 'parseadores1'),
            'source_ok' => (bool) ($snap['source_ok'] ?? false),
            'alert' => (string) ($snap['alert'] ?? '—'),
            'alert_allows' => (bool) ($snap['alert_allows'] ?? false),
            'db_ok' => (bool) ($snap['db_ok'] ?? false),
            'db_error' => (string) ($snap['db_error'] ?? ''),
            'open' => count($open),
            'races' => count($races),
            'tracks' => (int) ($snap['total_tracks'] ?? 0),
            'closed' => (int) ($snap['closed_own'] ?? 0),
            'closed_total' => (int) ($snap['closed_total'] ?? 0),
            'other' => (int) ($snap['closed_other'] ?? 0),
            'pending' => (int) ($snap['closed_pending'] ?? 0),
            'matches' => (int) ($snap['db_matches'] ?? 0),
            'compared' => (int) ($snap['db_compared'] ?? 0),
            'faltantes' => count($faltantes),
            'age' => $updatedTs > 0 ? max(0, time() - $updatedTs) : null,
            'refresh_ms' => OTA_POLL * 1000,
            'counts' => [
                'proximas' => count($races),
                'cierres' => count($cierres),
                'faltantes' => count($faltantes),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $version = '';
    if ($solo === 'cierres') {
        $version = (string) @md5_file(ota_file('cierres.json'));
        $pedida = (string) ($_GET['v'] ?? '');
        if ($pedida !== '' && $pedida === $version) {
            http_response_code(204);
            exit;
        }
    } elseif ($solo === 'proximas' || $solo === 'faltantes') {
        $version = (string) ($snap['updated_utc'] ?? '');
    }

    $html = match ($solo) {
        'proximas' => ota_ui_proximas($races),
        'cierres' => ota_ui_cierres($cierres),
        'faltantes' => ota_ui_faltantes($faltantes),
        default => '',
    };
    header('Content-Type: text/html; charset=utf-8');
    if ($version !== '') {
        header('X-OTA-Version: ' . $version);
    }
    echo $html;
    exit;
}

$updatedTs = strtotime((string) ($snap['updated_utc'] ?? '') . ' UTC') ?: 0;
$age = $updatedTs > 0 ? max(0, time() - $updatedTs) : null;
$c = ca_counts($cierres);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>OffTrack - auditoría</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1200px; margin: 0 auto; padding: 24px 18px 48px; }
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
    .ok { color: #4ade80; } .bad { color: #f87171; } .muted { color: #8ba0bd; } .warn { color: #fbbf24; }
    .same { color: #4ade80; } .diff { color: #f87171; }
    .pill-antes, .pill-despues, .pill-igual { display: inline-block; padding: 1px 7px; border-radius: 999px; font-size: 10px; font-weight: 700; border: 1px solid #2c3f5e; }
    .pill-antes { color: #fbbf24; background: #2a2110; border-color: #5c4514; }
    .pill-despues { color: #60a5fa; background: #101f33; border-color: #1e4776; }
    .pill-igual { color: #4ade80; background: #0f2a1c; border-color: #1d5c3a; }
    .flash { background: #13253f; border: 1px solid #24406b; color: #cfe0f7; padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 13px; }
    .scroll { overflow-x: auto; }
    .small { font-size: 12px; color: #8ba0bd; line-height: 1.55; }
    .tabs { display: flex; flex-wrap: wrap; gap: 6px; border-bottom: 1px solid #1f2d45; margin: 18px 0 0; }
    .tab { appearance: none; background: #101a2b; color: #8ba0bd; border: 1px solid #1f2d45; border-bottom: 0; border-radius: 10px 10px 0 0; padding: 9px 14px; font-size: 12px; font-weight: 600; cursor: pointer; }
    .tab:hover { color: #cfe0f7; }
    .tab.active { background: #16233a; color: #e6edf7; border-color: #2c3f5e; }
    .tab .cnt { display: inline-block; margin-left: 6px; padding: 0 6px; border-radius: 999px; background: #0b1220; border: 1px solid #2c3f5e; font-size: 10px; color: #8ba0bd; }
    .panel { padding-top: 4px; }
    .panel[hidden] { display: none; }
    code { background: #0a1120; border: 1px solid #1c2a42; padding: 1px 5px; border-radius: 5px; font-size: 11px; }
</style>
</head>
<body>
<div class="wrap">
    <h1>OffTrack · auditoría</h1>
    <div class="sub">El cerrador se ejecuta en <b>parseadores2</b>; la auditoría corre en <b>parseadores1</b>. Solo lectura.</div>

    <?php if ($snap === []): ?>
        <div class="flash">Sin datos todavía. Ejecuta <code>php includes/offtrack_auditor.php --once</code> o el servicio <code>offtrack-auditor</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 60) ? '' : ' hidden' ?>>El auditor no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s.</div>
        <div class="cards">
            <div class="card"><div class="l">Última actualización</div><div class="v" data-bind="updated_hst"><?= ota_h((string) ($snap['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Cerrador</div><div class="v ok">parseadores2</div></div>
            <div class="card"><div class="l">Auditor</div><div class="v">parseadores1</div></div>
            <div class="card"><div class="l">Alerta 17</div><div class="v <?= ($snap['alert_allows'] ?? false) ? 'ok' : 'bad' ?>"><?= ota_h((string) ($snap['alert'] ?? '—')) ?></div></div>
            <div class="card"><div class="l">Feed</div><div class="v <?= ($snap['source_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snap['source_ok'] ?? false) ? 'OK' : 'NO' ?></div></div>
            <div class="card"><div class="l">BD</div><div class="v <?= ($snap['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snap['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></div></div>
            <div class="card"><div class="l">Abiertas en BD</div><div class="v"><?= count($open) ?></div></div>
            <div class="card"><div class="l">Origen</div><div class="v"><?= (int) ($snap['total_tracks'] ?? 0) ?> / <span data-bind="races"><?= count($races) ?></span></div></div>
            <div class="card"><div class="l">Propios / Otros / Pend.</div><div class="v"><?= (int) ($c['propios'] ?? 0) ?> / <?= (int) ($c['otros'] ?? 0) ?> / <?= (int) ($c['pendientes'] ?? 0) ?></div></div>
            <div class="card"><div class="l">Coinciden ±30 s</div><div class="v"><?= (int) ($c['coinciden'] ?? 0) ?> de <?= (int) ($c['comparables'] ?? 0) ?></div></div>
            <div class="card"><div class="l">Sistema sin OffTrack</div><div class="v"><?= count($faltantes) ?></div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="proximas">Próximas en OffTrack <span class="cnt" data-cnt="proximas"><?= count($races) ?></span></button>
            <button type="button" class="tab" data-tab="cierres">Últimos <?= OTA_MAX ?> cierres <span class="cnt" data-cnt="cierres"><?= count($cierres) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes">Sistema sin OffTrack <span class="cnt" data-cnt="faltantes"><?= count($faltantes) ?></span></button>
        </div>

        <section id="tab-proximas" class="panel"><?= ota_ui_proximas($races) ?></section>
        <section id="tab-cierres" class="panel" hidden><?= ota_ui_cierres($cierres) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= ota_ui_faltantes($faltantes) ?></section>
    <?php endif; ?>
</div>
<script>
(function () {
    var names = ['proximas', 'cierres', 'faltantes'];
    var active = null;
    var versions = { proximas: '', cierres: '', faltantes: '' };
    var timer = null;
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.panel'));

    function show(name) {
        if (names.indexOf(name) < 0) { name = names[0]; }
        active = name;
        tabs.forEach(function (t) { t.classList.toggle('active', t.dataset.tab === name); });
        panels.forEach(function (p) { p.hidden = p.id !== 'tab-' + name; });
    }
    function programar() { if (timer) { clearTimeout(timer); } timer = setTimeout(tick, 10000); }
    function bind(data) {
        Array.prototype.forEach.call(document.querySelectorAll('[data-bind]'), function (el) {
            var k = el.dataset.bind;
            if (k in data) { el.textContent = data[k]; }
        });
        Array.prototype.forEach.call(document.querySelectorAll('[data-cnt]'), function (el) {
            var k = el.dataset.cnt;
            if (data.counts && (k in data.counts)) { el.textContent = data.counts[k]; }
        });
        var edad = document.getElementById('age-alert');
        if (edad) { edad.hidden = !(typeof data.age === 'number' && data.age > 60); }
    }
    function cargar(name) {
        if (!name) { return Promise.resolve(); }
        var v = versions[name] || '';
        var url = '?solo=' + encodeURIComponent(name) + (v ? '&v=' + encodeURIComponent(v) : '');
        return fetch(url, { cache: 'no-store', credentials: 'same-origin' }).then(function (res) {
            if (res.status === 204) { return null; }
            if (!res.ok) { throw new Error('http ' + res.status); }
            var nv = res.headers.get('X-OTA-Version');
            return res.text().then(function (html) {
                var p = document.getElementById('tab-' + name);
                if (p) { p.innerHTML = html; }
                if (nv) { versions[name] = nv; }
            });
        });
    }
    function tick() {
        fetch('?solo=json', { cache: 'no-store', credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { bind(d); return cargar(active).catch(function () {}); })
            .catch(function () {})
            .then(function () { programar(); });
    }
    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            show(t.dataset.tab);
            if (window.history && history.replaceState) { history.replaceState(null, '', '#' + t.dataset.tab); }
            cargar(t.dataset.tab).catch(function () {});
        });
    });
    var h = (location.hash || '').replace('#', '');
    show(names.indexOf(h) >= 0 ? h : names[0]);
    cargar(active);
    tick();
})();
</script>
</body>
</html>
