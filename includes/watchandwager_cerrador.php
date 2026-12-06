<?php

declare(strict_types=1);

/**
 * WatchandWager - AUDITORIA del cerrador (Fase 1).
 *
 * Este watcher NO cierra: envuelve al cerrador real
 * (admin_mtp_watchandwager_cierre2_proxy.php, que sigue corriendo por cron) y
 * publica en ww_data/watchandwager/ lo necesario para el panel:
 *
 *   snapshot.json  carreras W&W del dia (origen) + estado en la BD (destino)
 *   cierres.json   cierres reales de W&W hoy, con Δ vs post
 *   estado_watcher.json  pausa por la puerta del sistema
 *
 * Reglas que respeta:
 *   - alerta 123 (activo/pausa/horario) como interruptor del cerrador
 *   - carreras con hipodromo.mtp_WatchandWager=1, simulcast=0, eje_primero=0,
 *     est_carrera=1, est_cierre 1/2 y mtp_control 0..5/8
 *   - puerta ws_gate: solo trabaja si el sistema cierra en <= 10 min
 *   - intervalo 8 s, lock global, stats via ws_record
 *
 * CLI: php includes/watchandwager_cerrador.php --once|--daemon|--status
 */

const WWC_POLL_SECONDS = 8;
const WWC_OFFSET = 2;
const WWC_MAX_CLOSINGS = 1000;
const WWC_ALERT_ID = 123;
const WWC_TAG = 'WATCHANDWAGER';
const WWC_CARDS_MAX_AGE = 30;
const WWC_DB_TOLERANCE = 30;

require_once __DIR__ . '/watch_stats.php';
require_once __DIR__ . '/cerradores_audit.php';
require_once __DIR__ . '/watchandwager_cards_file.php';

// ---------------------------------------------------------------------------
// Datos
// ---------------------------------------------------------------------------

function wwc_dir(): string
{
    $dir = ww_data_dir(ww_config()) . DIRECTORY_SEPARATOR . 'watchandwager';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function wwc_file(string $name): string
{
    return wwc_dir() . DIRECTORY_SEPARATOR . $name;
}

/**
 * @return array<string, mixed>
 */
function wwc_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    $d = $raw !== false ? json_decode($raw, true) : null;
    return is_array($d) ? $d : [];
}

/**
 * @param array<string, mixed> $data
 */
function wwc_write_json(string $file, array $data): void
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

function wwc_log(string $msg): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    $file = wwc_file('watch.log');
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    $size = @filesize($file);
    if (is_int($size) && $size > 262144) {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents($file, implode("\n", array_slice($lines, -300)) . "\n", LOCK_EX);
        }
    }
}

function wwc_db(): ?mysqli
{
    static $db = null;
    static $lastTry = 0;

    if ($db instanceof mysqli) {
        try {
            if (@$db->ping()) {
                return $db;
            }
        } catch (Throwable $e) {
            // reintentar
        }
        $db = null;
    }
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
 * @return array<string, mixed>
 */
function wwc_alert(): array
{
    $db = wwc_db();
    if (!$db instanceof mysqli) {
        return [];
    }
    $res = $db->query('SELECT * FROM alertas WHERE Idalertas = ' . WWC_ALERT_ID . ' LIMIT 1');
    if ($res === false) {
        return [];
    }
    $row = $res->fetch_assoc();
    return is_array($row) ? $row : [];
}

/**
 * @param array<string, mixed> $a
 */
function wwc_alert_allows(array $a): bool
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
 * Ejecuta el cerrador real (la pagina de siempre) por HTTP local.
 *
 * @return array{ok: bool, http: int, ms: int, error: string}
 */
function wwc_call_closer(): array
{
    $url = 'http://parseadores1.us.to/includes/admin_mtp_watchandwager_cierre2_proxy.php';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_WRITEFUNCTION => static function ($ch, string $data): int {
            return strlen($data);
        },
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_USERAGENT => 'wwc-daemon/1.0',
    ]);
    $t0 = microtime(true);
    $res = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    return [
        'ok' => $res !== false && $http === 200,
        'http' => $http,
        'ms' => (int) round((microtime(true) - $t0) * 1000),
        'error' => $err,
    ];
}

/**
 * Ejecuta el productor de tarjetas (solo cuando el sistema tiene carreras).
 *
 * @return array{ok: bool, http: int, ms: int, error: string}
 */
function wwc_call_producer(): array
{
    $url = 'http://parseadores1.us.to/watchandwager_creador_json.php';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_WRITEFUNCTION => static function ($ch, string $data): int {
            return strlen($data);
        },
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'wwc-daemon/1.0',
    ]);
    $t0 = microtime(true);
    $res = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    return [
        'ok' => $res !== false && $http === 200,
        'http' => $http,
        'ms' => (int) round((microtime(true) - $t0) * 1000),
        'error' => $err,
    ];
}

/**
 * Cards del productor (copia no consumible).
 *
 * @return array{ok: bool, data: array<string, mixed>, age: int, error: string}
 */
function wwc_cards(): array
{
    $file = wwc_file('cards.json');
    if (!is_file($file)) {
        return ['ok' => false, 'data' => [], 'age' => 0, 'error' => 'sin cards.json'];
    }
    $age = max(0, time() - (int) @filemtime($file));
    if ($age > WWC_CARDS_MAX_AGE) {
        @unlink($file);
        @unlink($file . '.tmp');
        return ['ok' => false, 'data' => [], 'age' => $age, 'error' => 'cards viejas (>' . WWC_CARDS_MAX_AGE . ' s), borradas'];
    }
    $d = wwc_read_json($file);
    if ($d === []) {
        return ['ok' => false, 'data' => [], 'age' => $age, 'error' => 'cards vacias'];
    }
    return ['ok' => true, 'data' => $d, 'age' => $age, 'error' => ''];
}

/**
 * Carreras abiertas de W&W en la BD (mismas reglas que el cerrador).
 *
 * @return array<int, array<string, mixed>>
 */
function wwc_open(): array
{
    $db = wwc_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $fecha = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('Y-m-d');
    $sql = "SELECT ca.cod_carrera, ca.nom_hipodromo, hi.nom_hipodromo_hpi,
                   ca.num_carrera, ca.hor_carrera, ca.hor_mtp,
                   ca.est_carrera, ca.est_cierre, ca.supercontrol, ca.mtp_control
            FROM carrera ca
            JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
            WHERE ca.fec_carrera = ?
              AND ca.est_carrera = 1
              AND ca.est_cierre IN (1,2)
              AND ca.simulcast = 0
              AND ca.eje_primero = 0
              AND hi.mtp_WatchandWager = 1
              AND ca.mtp_control IN (0,1,2,3,4,5,8)
            ORDER BY ca.hor_mtp, ca.num_carrera";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('prepare open: ' . $db->error);
    }
    $st->bind_param('s', $fecha);
    $st->execute();
    $res = $st->get_result();
    $out = [];
    while ($x = $res->fetch_assoc()) {
        $out[] = $x;
    }
    $st->close();
    return $out;
}

/**
 * Cierres de hoy en pistas W&W, los haya cerrado W&W u otro cerrador.
 *
 * Antes se filtraba por CERRADOX = W&W, asi que la pagina solo veia los
 * cierres propios y no podia auditar a los demas ni calcular Δ BD−W&W.
 *
 * @return array<int, array<string, mixed>>
 */
function wwc_closed_today(): array
{
    $db = wwc_db();
    if (!$db instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    $fecha = (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('Y-m-d');
    $sql = "SELECT ca.cod_carrera, ca.nom_hipodromo, hi.nom_hipodromo_hpi,
                   ca.num_carrera, ca.hor_carrera, ca.hor_mtp,
                   ca.est_carrera, ca.est_cierre, ca.contador_cierres,
                   COALESCE(ca.CERRADOX, '') AS CERRADOX,
                   COALESCE(ca.ABIERTOX, '') AS ABIERTOX
            FROM carrera ca
            JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo
            WHERE ca.fec_carrera = ?
              AND ca.est_carrera = 0
              AND hi.mtp_WatchandWager = 1
            ORDER BY ca.hor_carrera DESC
            LIMIT 1500";
    $st = $db->prepare($sql);
    if ($st === false) {
        throw new RuntimeException('prepare closed: ' . $db->error);
    }
    $st->bind_param('s', $fecha);
    $st->execute();
    $res = $st->get_result();
    $out = [];
    while ($x = $res->fetch_assoc()) {
        $out[] = $x;
    }
    $st->close();
    return $out;
}

/**
 * Mapa de tarjetas abiertas (status O): "NOMBRE|num" => mtp+1.
 *
 * @param array<string, mixed> $data
 * @return array<string, array<string, mixed>>
 */
function wwc_card_map(array $data): array
{
    $out = [];
    $cards = is_array($data['card_list'] ?? null) ? $data['card_list'] : [];
    foreach ($cards as $card) {
        if (!is_array($card)) {
            continue;
        }
        $name = strtoupper(trim((string) ($card['name'] ?? '')));
        if ($name === '') {
            continue;
        }
        $mtp = (int) ($card['mtp'] ?? 0) + 1;
        $races = is_array($card['races'] ?? null) ? $card['races'] : [];
        foreach ($races as $race) {
            if (!is_array($race)) {
                continue;
            }
            if ((string) ($race['status'] ?? '') !== 'O') {
                continue;
            }
            $num = (int) ($race['number'] ?? 0);
            if ($num <= 0) {
                continue;
            }
            $out[$name . '|' . $num] = [
                'track' => $name,
                'number' => $num,
                'mtp' => $mtp,
            ];
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Sondeo
// ---------------------------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function wwc_poll(): array
{
    $t0 = microtime(true);
    $tzHst = new DateTimeZone('Pacific/Honolulu');
    $tzVet = new DateTimeZone('America/Caracas');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $detHst = $now->setTimezone($tzHst)->format('Y-m-d H:i:s');
    $detVet = $now->setTimezone($tzVet)->format('Y-m-d H:i:s');
    $detUtc = $now->format('Y-m-d H:i:s');
    $hoy = substr($detHst, 0, 10);
    $nowTs = $now->getTimestamp();

    $alert = wwc_alert();
    $allows = wwc_alert_allows($alert);
    $cards = wwc_cards();
    $cardMap = $cards['ok'] ? wwc_card_map($cards['data']) : [];

    $prev = wwc_read_json(wwc_file('snapshot.json'));
    $prevOpen = is_array($prev['open'] ?? null) ? $prev['open'] : [];
    $prevSnap = $prev !== [];

    // La BD puede fallar: no se debe borrar la auditoria ya guardada.
    $dbOk = true;
    $dbError = '';
    try {
        $open = wwc_open();
        $closed = wwc_closed_today();
    } catch (Throwable $e) {
        $dbOk = false;
        $dbError = $e->getMessage();
        $open = [];
        $closed = [];
    }

    // Indice de abiertas por nombre-hpi + numero (como el cerrador).
    $openByKey = [];
    foreach ($open as $r) {
        $key = strtoupper(trim((string) $r['nom_hipodromo_hpi'])) . '|' . (int) $r['num_carrera'];
        $openByKey[$key] = $r;
    }

    // Snapshot: origen = tarjetas W&W. hor_mtp es HST, no UTC.
    $racesOut = [];
    foreach ($cardMap as $key => $c) {
        $db = $openByKey[$key] ?? null;
        $hm = $db !== null ? (string) ($db['hor_mtp'] ?? '') : '';
        if ($hm !== '' && $hm !== '00:00:00') {
            $postTs = (new DateTimeImmutable($hoy . ' ' . $hm, $tzHst))->getTimestamp();
        } else {
            $postTs = $nowTs + max(0, (int) $c['mtp']) * 60;
        }
        $racesOut[] = [
            'track' => (string) $c['track'],
            'raceNumber' => (int) $c['number'],
            'postTimeHst' => (new DateTimeImmutable('@' . $postTs))->setTimezone($tzHst)->format('Y-m-d H:i:s'),
            'postTimeVet' => (new DateTimeImmutable('@' . $postTs))->setTimezone($tzVet)->format('Y-m-d H:i:s'),
            'status' => 'O',
            'mtp' => (int) $c['mtp'],
            'in_db' => $db !== null,
            'db_cod' => $db['cod_carrera'] ?? null,
            'db_track' => $db['nom_hipodromo'] ?? '',
            'db_estado' => $db === null ? '' : ((int) $db['est_carrera'] === 0 ? 'CERRADA' : (((int) $db['est_cierre'] === 2) ? 'PRE-CERRADA' : 'ABIERTA')),
            'db_hora' => $db['hor_carrera'] ?? '',
        ];
    }
    usort($racesOut, static fn(array $a, array $b): int => strcmp((string) $a['postTimeHst'], (string) $b['postTimeHst']));

    // Snapshot: mapa de abiertas para calcular el post antes del cierre.
    $openMap = [];
    foreach ($open as $r) {
        $key = strtoupper(trim((string) $r['nom_hipodromo_hpi'])) . '|' . (int) $r['num_carrera'];
        $c = $cardMap[$key] ?? null;
        $openMap[(string) $r['cod_carrera']] = [
            'track' => (string) $r['nom_hipodromo'],
            'number' => (int) $r['num_carrera'],
            'post' => (string) ($r['hor_mtp'] ?? ''),
            'hora' => (string) ($r['hor_carrera'] ?? ''),
            'estado' => (int) $r['est_cierre'] === 2 ? 'PRE-CERRADA' : 'ABIERTA',
            'match' => $c !== null,
            'restante' => $c['mtp'] ?? null,
        ];
    }

    // Cierres acumulados de hoy (se conservan entre reinicios).
    $byCod = [];
    foreach (wwc_read_json(wwc_file('cierres.json')) as $c) {
        if (!is_array($c)) {
            continue;
        }
        $cod = (string) ($c['cod_carrera'] ?? '');
        if ($cod === '' || $cod === '0') {
            continue;
        }
        $dh = (string) ($c['detectedHst'] ?? '');
        if ($dh !== '' && substr($dh, 0, 10) !== $hoy) {
            continue;
        }
        $byCod[$cod] = $c;
    }

    // Normaliza entradas antiguas (antes de este formato).
    foreach ($byCod as $cod => $c) {
        $c['own'] = (bool) ($c['own'] ?? (strtoupper(trim((string) ($c['db_cerrador'] ?? ''))) === WWC_TAG));
        $c['detectedAprox'] = (bool) ($c['detectedAprox'] ?? !isset($c['detectedVet']));
        $dts = (int) ($c['detectedTs'] ?? 0);
        if ($dts <= 0 && (string) ($c['detectedHst'] ?? '') !== '') {
            $dts = (new DateTimeImmutable((string) $c['detectedHst'], $tzHst))->getTimestamp();
        }
        $c['detectedTs'] = $dts;
        if ($dts > 0) {
            if ((string) ($c['detectedHst'] ?? '') === '') {
                $c['detectedHst'] = (new DateTimeImmutable('@' . $dts))->setTimezone($tzHst)->format('Y-m-d H:i:s');
            }
            if ((string) ($c['detectedVet'] ?? '') === '') {
                $c['detectedVet'] = (new DateTimeImmutable('@' . $dts))->setTimezone($tzVet)->format('Y-m-d H:i:s');
            }
        }
        $c['postKnown'] = (bool) ($c['postKnown'] ?? false);
        $c['prevStatusLabel'] = (string) ($c['prevStatusLabel'] ?? '—');
        $c['newStatusLabel'] = (string) ($c['newStatusLabel'] ?? 'CERRADA');
        $c['cuando'] = $c['cuando'] ?? null;
        $byCod[$cod] = $c;
    }

    // Tarjetas que desaparecen y la BD sigue abierta: quedan pendientes.
    if ($cards['ok'] && (bool) ($prev['cards_ok'] ?? false)) {
        $prevCards = [];
        foreach ((array) ($prev['races'] ?? []) as $pr) {
            if (!is_array($pr)) {
                continue;
            }
            $k = strtoupper(trim((string) ($pr['track'] ?? ''))) . '|' . (int) ($pr['raceNumber'] ?? 0);
            $prevCards[$k] = $pr;
        }
        $curCards = [];
        foreach ($racesOut as $r) {
            $curCards[strtoupper(trim((string) ($r['track'] ?? ''))) . '|' . (int) ($r['raceNumber'] ?? 0)] = true;
        }
        foreach ($prevCards as $k => $pr) {
            if (isset($curCards[$k])) {
                continue;
            }
            $dbRow = $openByKey[$k] ?? null;
            if (!is_array($dbRow)) {
                continue;
            }
            $cod = (string) $dbRow['cod_carrera'];
            if (isset($byCod[$cod])) {
                continue;
            }
            $prevPost = (string) ($pr['postTimeHst'] ?? '');
            $prevMtp = $pr['mtp'] ?? null;
            $byCod[$cod] = [
                'cod_carrera' => (int) $cod,
                'track' => (string) $dbRow['nom_hipodromo'],
                'raceNumber' => (int) $dbRow['num_carrera'],
                'detectedTs' => $nowTs,
                'detectedHst' => $detHst,
                'detectedVet' => $detVet,
                'detectedAprox' => false,
                'postTimeHst' => $prevPost,
                'postKnown' => $prevPost !== '',
                'mtpLast' => is_numeric($prevMtp) ? (int) $prevMtp : null,
                'prevStatusLabel' => 'TARJETA · MTP ' . (is_numeric($prevMtp) ? (int) $prevMtp : '?'),
                'newStatusLabel' => 'CERRADA',
                'deltaSeconds' => null,
                'db_found' => true,
                'db_hora' => (string) ($dbRow['hor_carrera'] ?? ''),
                'db_estado' => 'ABIERTA',
                'db_cerrador' => '',
                'db_closed' => false,
                'db_delta' => null,
                'db_coincide' => null,
                'cuando' => 'pendiente',
                'close_action' => 'sin-cerrar',
                'close_detail' => 'la tarjeta desapareció y la BD sigue abierta',
                'own' => false,
                'contador' => (int) ($dbRow['contador_cierres'] ?? 0),
                'source' => 'watchandwager',
            ];
        }
    }

    $nuevos = 0;
    $cierresOut = $byCod;

    foreach ($closed as $r) {
        $cod = (string) $r['cod_carrera'];
        $close = (string) ($r['hor_carrera'] ?? '');
        $closeTs = $close !== '' ? (new DateTimeImmutable($hoy . ' ' . $close, $tzHst))->getTimestamp() : 0;
        $ex = is_array($byCod[$cod] ?? null) ? $byCod[$cod] : null;

        $detTs = 0;
        $detAprox = false;
        $post = '';
        $postKnown = false;
        $mtpLast = null;
        $prevLabel = '';

        if ($ex !== null) {
            $detTs = (int) ($ex['detectedTs'] ?? 0);
            $detAprox = (bool) ($ex['detectedAprox'] ?? !isset($ex['detectedVet']));
            $post = (string) ($ex['postTimeHst'] ?? '');
            $postKnown = (bool) ($ex['postKnown'] ?? false);
            $mtpLast = $ex['mtpLast'] ?? null;
            $prevLabel = (string) ($ex['prevStatusLabel'] ?? '');
            if ($detTs <= 0 && $closeTs > 0) {
                $detTs = $closeTs;
                $detAprox = true;
            }
        } else {
            $po = $prevOpen[$cod] ?? null;
            if ($prevSnap && is_array($po)) {
                // Transicion observada: estaba abierta en el sondeo anterior.
                $detTs = $nowTs;
                $detAprox = false;
                $poPost = (string) ($po['post'] ?? '');
                if ($poPost !== '' && $poPost !== '00:00:00') {
                    $post = $hoy . ' ' . $poPost;
                    $postKnown = true;
                }
                $mtpLast = $po['restante'] ?? null;
                $prevLabel = (string) ($po['estado'] ?? 'ABIERTA')
                    . (is_numeric($mtpLast) ? ' · MTP ' . (int) $mtpLast : '');
            } else {
                // Nunca se vio abierta: solo se conserva si es cierre propio
                // (continuidad tras un reinicio), marcado como aproximado.
                $tagOwn = strtoupper(trim((string) ($r['CERRADOX'] ?? ''))) === WWC_TAG;
                if (!$tagOwn || $closeTs <= 0) {
                    continue;
                }
                $detTs = $closeTs;
                $detAprox = true;
                $prevLabel = '—';
            }
            $nuevos++;
        }

        $cerrador = trim((string) ($r['CERRADOX'] ?? ''));
        $own = strtoupper($cerrador) === WWC_TAG;

        $delta = null;
        if ($postKnown && $post !== '' && $closeTs > 0) {
            $pTs = (new DateTimeImmutable($post, $tzHst))->getTimestamp();
            $delta = $closeTs - $pTs;
            if ($delta < -43200) {
                $delta += 86400;
            }
        }

        $dbDelta = null;
        $coincide = null;
        $cuando = null;
        if (!$detAprox && $detTs > 0 && $closeTs > 0) {
            $dbDelta = $closeTs - $detTs;
            $coincide = abs($dbDelta) <= WWC_DB_TOLERANCE;
            $cuando = $dbDelta > 0 ? 'antes' : ($dbDelta < 0 ? 'después' : 'igual');
        }

        $action = 'sistema';
        if ($own) {
            $action = 'cerrada';
            if (!$detAprox && $dbDelta !== null && $dbDelta < -60) {
                $action = 'tarde';
            }
        } elseif ($cerrador !== '') {
            $action = 'otro';
        }

        $cierresOut[(int) $cod] = [
            'cod_carrera' => (int) $cod,
            'track' => (string) $r['nom_hipodromo'],
            'raceNumber' => (int) $r['num_carrera'],
            'detectedTs' => $detTs,
            'detectedHst' => $detTs > 0 ? (new DateTimeImmutable('@' . $detTs))->setTimezone($tzHst)->format('Y-m-d H:i:s') : '',
            'detectedVet' => $detTs > 0 ? (new DateTimeImmutable('@' . $detTs))->setTimezone($tzVet)->format('Y-m-d H:i:s') : '',
            'detectedAprox' => $detAprox,
            'postTimeHst' => $postKnown ? $post : '',
            'postKnown' => $postKnown,
            'mtpLast' => is_numeric($mtpLast) ? (int) $mtpLast : null,
            'prevStatusLabel' => $prevLabel,
            'newStatusLabel' => 'CERRADA',
            'deltaSeconds' => $delta,
            'db_found' => true,
            'db_hora' => $close,
            'db_estado' => 'CERRADA',
            'db_cerrador' => $cerrador,
            'db_closed' => true,
            'db_delta' => $dbDelta,
            'db_coincide' => $coincide,
            'cuando' => $cuando,
            'close_action' => $action,
            'close_detail' => $cerrador !== '' ? 'CERRADOX=' . $cerrador : 'sin CERRADOX',
            'own' => $own,
            'contador' => (int) ($r['contador_cierres'] ?? 0),
            'source' => 'watchandwager',
        ];
    }

    $cierres = array_values($cierresOut);
    foreach ($cierres as &$c) {
        ca_apply($c, WWC_TAG, $nowTs);
    }
    unset($c);
    usort($cierres, static fn(array $a, array $b): int => ((int) ($b['detectedTs'] ?? 0)) <=> ((int) ($a['detectedTs'] ?? 0)));
    $cierres = array_slice($cierres, 0, WWC_MAX_CLOSINGS);

    $ownCount = 0;
    $dbCompared = 0;
    $dbMatches = 0;
    foreach ($cierres as $c) {
        if (($c['own'] ?? false) === true) {
            $ownCount++;
        }
        if (($c['db_delta'] ?? null) !== null) {
            $dbCompared++;
            if (($c['db_coincide'] ?? false) === true) {
                $dbMatches++;
            }
        }
    }

    $tracks = [];
    foreach ($racesOut as $r) {
        $t = (string) ($r['track'] ?? '');
        if ($t !== '') {
            $tracks[$t] = true;
        }
    }

    $snapshot = [
        'updated_utc' => $detUtc,
        'updated_hst' => $detHst,
        'updated_vet' => $detVet,
        'api_ms' => (int) round((microtime(true) - $t0) * 1000),
        'alert' => $alert === [] ? 'SIN ALERTA' : ((string) $alert['nombrealerta'] . ($allows ? ' ACTIVA' : ' BLOQUEADA')),
        'alert_allows' => $allows,
        'cards_ok' => $cards['ok'],
        'cards_age' => $cards['age'],
        'cards_error' => $cards['error'],
        'total_races' => count($racesOut),
        'total_tracks' => count($tracks),
        'races' => $racesOut,
        'open' => $openMap,
        'closed_ids' => array_keys(array_fill_keys(array_map(static fn(array $x): string => (string) $x['cod_carrera'], $closed), true)),
        'new_closings' => $nuevos,
        'closed_total' => count($cierres),
        'closed_own' => $ownCount,
        'db_matches' => $dbMatches,
        'db_compared' => $dbCompared,
        'db_ok' => $dbOk,
        'db_error' => $dbError,
    ];

    wwc_write_json(wwc_file('snapshot.json'), $snapshot);
    wwc_write_json(wwc_file('cierres.json'), $cierres);

    return [
        'updated_hst' => $detHst,
        'alert' => $snapshot['alert'],
        'cards_ok' => $cards['ok'],
        'open' => count($open),
        'races' => count($racesOut),
        'tracks' => count($tracks),
        'closed' => $ownCount,
        'closed_total' => count($cierres),
        'new_closings' => $nuevos,
        'matches' => $dbMatches,
        'compared' => $dbCompared,
        'db_ok' => $dbOk,
        'api_ms' => $snapshot['api_ms'],
    ];
}

/**
 * Estado del watcher para la vista.
 */
function wwc_watcher_state(bool $pausado, int $espera, string $motivo = ''): void
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu'));
    wwc_write_json(wwc_file('estado_watcher.json'), [
        'paused' => $pausado,
        'resume_ts' => $pausado ? time() + max(1, $espera) : 0,
        'resume_hst' => $pausado ? $now->modify('+' . max(1, $espera) . ' seconds')->format('Y-m-d H:i:s') : '',
        'updated_hst' => $now->format('Y-m-d H:i:s'),
        'motivo' => $motivo !== '' ? $motivo : ($pausado ? 'sin carreras del sistema a <10 min' : 'activo'),
    ]);
}

// ---------------------------------------------------------------------------
// CLI
// ---------------------------------------------------------------------------

if (PHP_SAPI === 'cli') {
    set_time_limit(0);
    $mode = $argv[1] ?? '--status';

    if ($mode === '--daemon' || $mode === '--once' || $mode === '--dry') {
        $lock = @fopen(wwc_file('watch.lock'), 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "[WW] Ya hay un watcher activo.\n");
            exit(1);
        }

        $cerrar = $mode !== '--dry';

        if ($mode === '--once' || $mode === '--dry') {
            try {
                $prod = null;
                $call = null;
                $a = wwc_alert();
                $allows = wwc_alert_allows($a);
                if ($cerrar) {
                    $prod = wwc_call_producer();
                }
                if ($cerrar && $allows) {
                    $call = wwc_call_closer();
                }
                $s = wwc_poll();
                echo '[WW] ' . $s['updated_hst'] . ' HST | alerta=' . $s['alert']
                    . ' | cards=' . ($s['cards_ok'] ? 'ok' : 'NO')
                    . ' | abiertas=' . $s['open'] . ' origen=' . $s['races'] . '/' . $s['tracks']
                    . ' | cierres=' . $s['closed'] . ' nuevos=' . $s['new_closings']
                    . ' | api=' . $s['api_ms'] . 'ms'
                    . ' | productor=' . ($cerrar ? ($prod !== null && $prod['ok'] ? 'HTTP ' . $prod['http'] . ' ' . $prod['ms'] . 'ms' : 'FALLO') : 'dry-run')
                    . ' | cierre=' . ($cerrar ? ($allows ? ($call !== null && $call['ok'] ? 'HTTP ' . $call['http'] . ' ' . $call['ms'] . 'ms' : 'FALLO') : 'alerta bloqueada') : 'dry-run')
                    . "\n";
            } catch (Throwable $e) {
                wwc_log('ERROR ' . $e->getMessage());
                fwrite(STDERR, '[WW] ERROR: ' . $e->getMessage() . "\n");
                exit(1);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
            exit(0);
        }

        wwc_log('Cerrador+auditor iniciado (cada ' . WWC_POLL_SECONDS . ' s, offset ' . WWC_OFFSET . ' s)');
        $ultimoLatido = 0;
        $ultimoProductor = 0;
        $gateActiva = true;
        usleep((int) (WWC_OFFSET * 1000000));

        while (true) {
            $t = microtime(true);

            // Puerta: solo si el sistema tiene carreras W&W a < 10 min.
            $gate = ws_gate(600, 120, false, true);
            if (!$gate['active']) {
                $gateActiva = false;
                $dormir = (float) max(30, min(300, (int) $gate['sleep']));
                if ($t - $ultimoLatido >= 60) {
                    echo '[WW] pausado | sin carreras W&W del sistema a <10 min'
                        . (is_array($gate['next']) ? ' | proxima ' . $gate['next']['hora'] . ' ' . $gate['next']['nom_hipodromo'] : '') . "\n";
                    $ultimoLatido = $t;
                }
                wwc_watcher_state(true, (int) $dormir);
                usleep((int) ($dormir * 1000000));
                continue;
            }
            $prime = !$gateActiva;
            $gateActiva = true;
            if ($prime) {
                wwc_watcher_state(false, 0, 'activo');
            }

            // Productor de tarjetas: solo con la puerta abierta (carreras <10 min).
            $prodTxt = 'productor=espera';
            if ($ultimoProductor === 0 || $t - $ultimoProductor >= 20) {
                $prod = wwc_call_producer();
                $ultimoProductor = time();
                $prodTxt = 'productor=HTTP ' . $prod['http'] . ' ' . $prod['ms'] . 'ms';
                if (!$prod['ok']) {
                    wwc_log('Productor HTTP error: ' . $prod['http'] . ' ' . $prod['error']);
                }
            }

            // Cierre real: solo con alerta 123 activa. La pagina hace el UPDATE.
            $callTxt = 'alerta bloqueada';
            $alert = wwc_alert();
            if (wwc_alert_allows($alert)) {
                $call = wwc_call_closer();
                $callTxt = 'cierre=HTTP ' . $call['http'] . ' ' . $call['ms'] . 'ms';
                if (!$call['ok']) {
                    wwc_log('Cierre HTTP error: ' . $call['http'] . ' ' . $call['error']);
                }
            }

            $resumen = '';
            $ok = false;
            $lock = ws_lock(6000);
            if ($lock === null) {
                $resumen = 'otra pasada en curso';
            } else {
                try {
                    $s = wwc_poll();
                    $ok = true;
                    if ($s['new_closings'] > 0) {
                        wwc_log('Nuevos cierres W&W: ' . $s['new_closings']);
                    }
                    $resumen = 'cards=' . ($s['cards_ok'] ? 'ok' : 'NO') . ' abiertas=' . $s['open']
                        . ' origen=' . $s['races'] . ' cierres=' . $s['closed'] . ' nuevos=' . $s['new_closings']
                        . ' api=' . $s['api_ms'] . 'ms ' . $prodTxt . ' ' . $callTxt;
                } catch (Throwable $e) {
                    wwc_log('ERROR ' . $e->getMessage());
                    $resumen = 'ERROR ' . $e->getMessage();
                }
                ws_unlock($lock);
                ws_record('watchandwager', (int) round((microtime(true) - $t) * 1000), $ok);
            }

            $ahora = microtime(true);
            $dormir = ws_sleep_to_slot($ahora, (float) WWC_OFFSET, (float) WWC_POLL_SECONDS);

            if ($ahora - $ultimoLatido >= 60) {
                $st = ws_read('watchandwager');
                echo '[WW] activo | ' . $resumen
                    . ' | run=' . (int) ($st['last_ms'] ?? 0) . 'ms avg50=' . (float) ($st['avg50_ms'] ?? 0) . "ms\n";
                $ultimoLatido = $ahora;
            }

            usleep((int) ($dormir * 1000000));
        }
    }

    // --status
    $snap = wwc_read_json(wwc_file('snapshot.json'));
    $cierres = wwc_read_json(wwc_file('cierres.json'));
    if ($snap === []) {
        echo "[WW] Sin datos. Ejecuta --once.\n";
        exit(0);
    }
    echo '[WW] ' . ($snap['updated_hst'] ?? '') . ' HST | alerta=' . ($snap['alert'] ?? '')
        . ' | cards=' . (($snap['cards_ok'] ?? false) ? 'ok' : 'NO')
        . ' | abiertas=' . count((array) ($snap['open'] ?? []))
        . ' origen=' . ($snap['total_races'] ?? 0) . '/' . ($snap['total_tracks'] ?? 0)
        . ' | cierres=' . count($cierres) . "\n";
    foreach (array_slice($cierres, 0, 10) as $c) {
        printf("  %s %-24s #%-2d post=%s Δ=%ss\n",
            $c['detectedHst'] ?? '', substr((string) ($c['track'] ?? ''), 0, 24), (int) ($c['raceNumber'] ?? 0),
            $c['postTimeHst'] ?? '', var_export($c['deltaSeconds'] ?? null, true));
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Web (solo lectura)
// ---------------------------------------------------------------------------

$snap = wwc_read_json(wwc_file('snapshot.json'));
$cierres = wwc_read_json(wwc_file('cierres.json'));
$estado = wwc_read_json(wwc_file('estado_watcher.json'));

function wwc_h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

/**
 * Carreras abiertas del sistema que NO estan en las tarjetas W&W.
 *
 * @param array<string, mixed> $open
 * @return array<int, array<string, mixed>>
 */
function wwc_faltantes(array $open): array
{
    $out = [];
    foreach ($open as $r) {
        if (!is_array($r) || ($r['match'] ?? false) === true) {
            continue;
        }
        $out[] = $r;
    }
    usort($out, static fn(array $a, array $b): int =>
        strcmp((string) ($a['hora'] ?? ''), (string) ($b['hora'] ?? ''))
        ?: ((int) ($a['number'] ?? 0) <=> (int) ($b['number'] ?? 0)));
    return $out;
}

function wwc_ui_proximas(array $races): string
{
    ob_start();
    ?>
<h2>Próximas en WatchandWager (origen)</h2>
<?php if ($races === []): ?>
    <div class="flash">Sin tarjetas W&W disponibles en este momento (o tienen más de 30 s y se descartaron).</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr><th>Post HST</th><th>Hipódromo</th><th class="num">#</th><th>Estado</th><th>En BD</th></tr>
        <?php foreach ($races as $r): ?>
            <tr>
                <td><?= wwc_h(substr((string) ($r['postTimeHst'] ?? ''), 11, 5)) ?></td>
                <td><?= wwc_h((string) ($r['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['raceNumber'] ?? 0) ?></td>
                <td><?= wwc_h((string) ($r['status'] ?? '')) ?></td>
                <td><?= ($r['in_db'] ?? false) ? '<span class="ok">sí</span> <span class="muted">' . wwc_h((string) ($r['db_estado'] ?? '')) . '</span>' : '<span class="muted">no</span>' ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function wwc_ui_cierres(array $cierres): string
{
    $propios = 0;
    $otros = 0;
    $pendientes = 0;
    $comparados = 0;
    $coinciden = 0;
    foreach ($cierres as $c) {
        $estado = (string) ($c['estado'] ?? '');
        if ($estado === 'pendiente') {
            $pendientes++;
        } elseif (($c['own'] ?? false) === true) {
            $propios++;
        } else {
            $otros++;
        }
        if (($c['db_delta'] ?? null) !== null) {
            $comparados++;
            if (($c['db_coincide'] ?? false) === true) {
                $coinciden++;
            }
        }
    }
    ob_start();
    ?>
<h2>Últimos <?= WWC_MAX_CLOSINGS ?> cierres detectados</h2>
<?php if ($cierres === []): ?>
    <div class="flash">Aún no se detectó ningún cierre. Se registra cuando una carrera de una pista W&W que estaba abierta pasa a cerrada en el sistema (la cierre W&W u otro cerrador).</div>
<?php else: ?>
    <div class="scroll">
    <table>
        <tr>
            <th>Detectado (día / hora VET)</th><th>Hipódromo</th><th class="num">#</th>
            <th>Cambio W&W</th><th class="num">Espera</th>
            <th>Cierre</th>
            <th>Hora BD</th><th>Estado BD</th><th>Cerrador</th><th>Antes / Después</th>
        </tr>
        <?php foreach (array_slice($cierres, 0, WWC_MAX_CLOSINGS) as $c): ?>
            <?php
            $estado = (string) ($c['estado'] ?? '');
            $espera = $c['espera_s'] ?? null;
            $esperaCls = $estado === 'pendiente' ? 'warn' : (($c['db_coincide'] ?? false) === true ? 'same' : ($espera === null ? 'muted' : 'diff'));
            $cierre = ca_cierre_txt($c);
            $cierreCls = $estado === 'pendiente' ? 'warn' : (($c['own'] ?? null) === false ? 'warn' : (($c['close_action'] ?? '') === 'cerrada' ? 'ok' : 'warn'));
            $cuandoTxt = (string) ($c['cuando'] ?? '');
            $aprox = ($c['detectedAprox'] ?? false) === true;
            $dbCerrada = ($c['db_closed'] ?? false) === true;
            ?>
            <tr>
                <td><?= $aprox ? '≈ ' : '' ?><?= wwc_h(ca_dia_hora_ve($c)) ?></td>
                <td><?= wwc_h((string) ($c['track'] ?? '')) ?> <span class="muted"><?= wwc_h((string) ($c['cod_carrera'] ?? '')) ?></span></td>
                <td class="num"><?= (int) ($c['raceNumber'] ?? 0) ?></td>
                <td>
                    <?php if (($c['prevStatusLabel'] ?? '') === '' || ($c['prevStatusLabel'] ?? '') === '—'): ?>
                        <span class="muted">—</span>
                    <?php else: ?>
                        <?= wwc_h((string) $c['prevStatusLabel']) ?> → <?= wwc_h((string) ($c['newStatusLabel'] ?? 'CERRADA')) ?>
                    <?php endif; ?>
                </td>
                <td class="num <?= $esperaCls ?>"><?= wwc_h(ca_espera_txt($c)) ?></td>
                <td class="<?= $cierreCls ?>" title="<?= wwc_h((string) ($c['close_detail'] ?? '')) ?>"><?= wwc_h($cierre) ?></td>
                <td><?= $dbCerrada ? wwc_h((string) ($c['db_hora'] ?? '')) : '<span class="muted">—</span>' ?></td>
                <td class="<?= $dbCerrada ? 'ok' : 'warn' ?>"><?= $dbCerrada ? wwc_h((string) ($c['db_estado'] ?? 'CERRADA')) : 'aún abierta' ?></td>
                <td class="muted"><?= wwc_h((string) ($c['db_cerrador'] ?? '')) ?: '<span class="muted">sin tag</span>' ?></td>
                <td><?= wwc_h(ca_cuando_txt($c)) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <div class="small" style="margin-top:8px">
        <b><?= $propios ?></b> cierres propios de W&W · <b><?= $otros ?></b> cerrados por otro/sistema ·
        <b><?= $pendientes ?></b> pendientes ·
        <b><?= $coinciden ?></b> de <b><?= $comparados ?></b> coinciden ±<?= WWC_DB_TOLERANCE ?> s.
        <br>
        <b>Cierre</b>: <b>Cerrador</b> = lo cerró W&W; <b>no cerró</b> = lo cerró otro o la BD sigue abierta.
        <b>Antes / Después</b> solo cuando W&W no cerró:
        <b>Antes +xx s</b> = detectó antes de lo que se registró en la BD;
        <b>Después -xx s</b> = detectó después de haberse cerrado en la BD;
        <b>Pendiente N s</b> = la BD sigue abierta; <b>—</b> = lo cerró W&W.
        <b>≈</b> = detección aproximada. El post programado no se usa.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

function wwc_ui_faltantes(array $open): string
{
    $faltan = wwc_faltantes($open);
    ob_start();
    ?>
<h2>Sistema sin WatchandWager</h2>
<?php if ($faltan === []): ?>
    <div class="flash">Todas las carreras W&W abiertas del sistema están en las tarjetas.</div>
<?php else: ?>
    <div class="scroll"><table>
        <tr><th>Hora BD</th><th>Hipódromo</th><th class="num">#</th><th>Estado BD</th><th>En tarjetas</th></tr>
        <?php foreach ($faltan as $r): ?>
            <tr>
                <td><?= wwc_h((string) ($r['hora'] ?? '')) ?></td>
                <td><?= wwc_h((string) ($r['track'] ?? '')) ?></td>
                <td class="num"><?= (int) ($r['number'] ?? 0) ?></td>
                <td class="muted"><?= wwc_h((string) ($r['estado'] ?? '')) ?></td>
                <td><span class="bad">no</span></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
    <div class="small" style="margin-top:8px">
        Carreras abiertas del sistema en pistas W&W que <b>no aparecen</b> en las tarjetas actuales.
        El cerrador no las tocará con la tarjeta; revisar si la pista está bien configurada o si la carrera se retiró.
    </div>
<?php endif; ?>
<?php
    return (string) ob_get_clean();
}

$races = is_array($snap['races'] ?? null) ? $snap['races'] : [];
$open = is_array($snap['open'] ?? null) ? $snap['open'] : [];
$faltantes = wwc_faltantes($open);

$updatedTs = 0;
if (($snap['updated_utc'] ?? '') !== '') {
    $t = strtotime((string) $snap['updated_utc'] . ' UTC');
    $updatedTs = $t !== false ? $t : 0;
}
$age = $updatedTs > 0 ? max(0, time() - $updatedTs) : null;
$pausado = (bool) ($estado['paused'] ?? false);
$resumeHst = (string) ($estado['resume_hst'] ?? '');

$wwcOwn = 0;
$wwcCompared = 0;
$wwcMatches = 0;
foreach ($cierres as $c) {
    if (($c['own'] ?? false) === true) {
        $wwcOwn++;
    }
    if (($c['db_delta'] ?? null) !== null) {
        $wwcCompared++;
        if (($c['db_coincide'] ?? false) === true) {
            $wwcMatches++;
        }
    }
}

$solo = isset($_GET['solo']) ? (string) $_GET['solo'] : '';
if ($solo !== '') {
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');

    if ($solo === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'updated_hst' => (string) ($snap['updated_hst'] ?? ''),
            'updated_vet' => (string) ($snap['updated_vet'] ?? ''),
            'alert' => (string) ($snap['alert'] ?? '—'),
            'alert_allows' => (bool) ($snap['alert_allows'] ?? false),
            'cards_ok' => (bool) ($snap['cards_ok'] ?? false),
            'open' => count($open),
            'races' => count($races),
            'tracks' => (int) ($snap['total_tracks'] ?? 0),
            'closed' => $wwcOwn,
            'closed_total' => count($cierres),
            'closed_own' => $wwcOwn,
            'matches' => $wwcMatches,
            'compared' => $wwcCompared,
            'faltantes' => count($faltantes),
            'db_ok' => (bool) ($snap['db_ok'] ?? false),
            'db_error' => (string) ($snap['db_error'] ?? ''),
            'age' => $age === null ? null : (int) $age,
            'paused' => $pausado,
            'resume_hst' => $resumeHst,
            'refresh_ms' => 10000,
            'counts' => [
                'proximas' => count($races),
                'cierres' => count($cierres),
                'faltantes' => count($faltantes),
                'closed' => $wwcOwn,
                'closed_total' => count($cierres),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $version = '';
    if ($solo === 'cierres') {
        $version = (string) @md5_file(wwc_file('cierres.json'));
        $pedida = (string) ($_GET['v'] ?? '');
        if ($pedida !== '' && $pedida === $version) {
            http_response_code(204);
            exit;
        }
    } elseif ($solo === 'proximas' || $solo === 'faltantes') {
        $version = (string) ($snap['updated_utc'] ?? '');
    }

    $html = match ($solo) {
        'proximas' => wwc_ui_proximas($races),
        'cierres' => wwc_ui_cierres($cierres),
        'faltantes' => wwc_ui_faltantes($open),
        default => '',
    };

    header('Content-Type: text/html; charset=utf-8');
    if ($version !== '') {
        header('X-WW-Version: ' . $version);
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
<title>WatchandWager - cerrador y auditoría</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1200px; margin: 0 auto; padding: 24px 18px 48px; }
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
    .warn { color: #fbbf24; }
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
    .tab.active .cnt { color: #e6edf7; }
    .panel { padding-top: 4px; }
    .panel[hidden] { display: none; }
    code { background: #0a1120; border: 1px solid #1c2a42; padding: 1px 5px; border-radius: 5px; font-size: 11px; }
</style>
</head>
<body>
<div class="wrap">
    <h1>WatchandWager · cerrador y auditoría</h1>
    <div class="sub">El cierre lo hace este mismo servicio llamando al cerrador; el cron ya no lo ejecuta. Se actualiza solo cada 10 s.</div>

    <?php if ($snap === []): ?>
        <div class="flash">Sin datos todavía. Ejecuta <code>php includes/watchandwager_cerrador.php --once</code> o el servicio <code>watchandwager-watch</code>.</div>
    <?php else: ?>
        <div id="age-alert" class="flash bad"<?= ($age !== null && $age > 30 && !$pausado) ? '' : ' hidden' ?>>El cerrador no actualiza desde hace <span data-bind="age"><?= (int) ($age ?? 0) ?></span> s. Revisa el servicio <code>watchandwager-watch</code>.</div>
        <div id="db-alert" class="flash bad"<?= (($snap['db_ok'] ?? true) === false) ? '' : ' hidden' ?>>Sin conexión a la BD del sistema: <span data-bind="db_error"><?= wwc_h((string) ($snap['db_error'] ?? '')) ?></span></div>
        <div id="pause-alert" class="flash"<?= $pausado ? '' : ' hidden' ?>>Watcher en pausa hasta las <b data-bind="resume_hst"><?= wwc_h($resumeHst) ?></b> HST (sin carreras W&W a &lt;10 min). Se reactiva solo.</div>

        <div class="cards">
            <div class="card"><div class="l">Última actualización (HST)</div><div class="v" data-bind="updated_hst"><?= wwc_h((string) ($snap['updated_hst'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Última actualización (VET)</div><div class="v" data-bind="updated_vet"><?= wwc_h((string) ($snap['updated_vet'] ?? '')) ?></div></div>
            <div class="card"><div class="l">Alerta 123</div><div class="v <?= ($snap['alert_allows'] ?? false) ? 'ok' : 'bad' ?>" data-bind="alert"><?= wwc_h((string) ($snap['alert'] ?? '—')) ?></div></div>
            <div class="card"><div class="l">Cards</div><div class="v <?= ($snap['cards_ok'] ?? false) ? 'ok' : 'bad' ?>" data-bind="cards_ok" data-bool="1"><?= ($snap['cards_ok'] ?? false) ? 'OK' : 'NO' ?></div></div>
            <div class="card"><div class="l">Abiertas en BD</div><div class="v" data-bind="open"><?= count($open) ?></div></div>
            <div class="card"><div class="l">Origen (pistas/carreras)</div><div class="v"><span data-bind="tracks"><?= (int) ($snap['total_tracks'] ?? 0) ?></span> / <span data-bind="races"><?= count($races) ?></span></div></div>
            <div class="card"><div class="l">Cierres propios hoy</div><div class="v"><span data-bind="closed"><?= $wwcOwn ?></span> <span class="muted" style="font-size:12px">de <span data-bind="closed_total"><?= count($cierres) ?></span></span></div></div>
            <div class="card"><div class="l">Coinciden ±<?= WWC_DB_TOLERANCE ?> s</div><div class="v"><span data-bind="matches"><?= $wwcMatches ?></span> <span class="muted" style="font-size:12px">de <span data-bind="compared"><?= $wwcCompared ?></span> comparados</span></div></div>
            <div class="card"><div class="l">BD del sistema</div><div class="v"><span data-bind="db_ok" class="<?= ($snap['db_ok'] ?? false) ? 'ok' : 'bad' ?>"><?= ($snap['db_ok'] ?? false) ? 'OK' : 'ERROR' ?></span></div></div>
            <div class="card"><div class="l">Sistema sin W&W</div><div class="v"><span data-bind="faltantes"><?= count($faltantes) ?></span></div></div>
            <div class="card"><div class="l">Watcher</div><div class="v <?= $pausado ? 'muted' : 'ok' ?>" data-bind="watcher" data-bool="0"><?= $pausado ? 'EN PAUSA' : 'ACTIVO' ?></div></div>
        </div>

        <div class="tabs" role="tablist">
            <button type="button" class="tab" data-tab="proximas" role="tab">Próximas en WatchandWager <span class="cnt" data-cnt="proximas"><?= count($races) ?></span></button>
            <button type="button" class="tab" data-tab="cierres" role="tab">Últimos <?= WWC_MAX_CLOSINGS ?> cierres <span class="cnt" data-cnt="cierres"><?= count($cierres) ?></span></button>
            <button type="button" class="tab" data-tab="faltantes" role="tab">Sistema sin WatchandWager <span class="cnt" data-cnt="faltantes"><?= count($faltantes) ?></span></button>
        </div>

        <section id="tab-proximas" class="panel"><?= wwc_ui_proximas($races) ?></section>
        <section id="tab-cierres" class="panel" hidden><?= wwc_ui_cierres($cierres) ?></section>
        <section id="tab-faltantes" class="panel" hidden><?= wwc_ui_faltantes($open) ?></section>

        <h2>Cómo se detecta el cierre</h2>
        <div class="small">
            <p>El auditor compara cada 8 s las tarjetas de W&amp;W (carreras abiertas con MTP) contra las carreras
                del sistema en pistas con <code>mtp_WatchandWager=1</code>. Registra un cierre cuando una carrera
                que estaba abierta pasa a <code>est_carrera=0</code> en la BD, la haya cerrado W&amp;W u otro cerrador.</p>
            <p>La columna <b>Cierre</b> indica quién lo hizo: <b>cerrada</b> = W&amp;W, <b>tarde</b> = W&amp;W pero
                el auditor lo vio después de más de 60 s, <b>otro</b> = otro cerrador, <b>sistema</b> = cerrada sin
                etiqueta en <code>CERRADOX</code>.</p>
            <p><b>Δt</b>: <b>Δ vs post</b> usa el post que el auditor guardó antes de que el cerrador sobrescribiera
                <code>hor_mtp</code>; <b>Δ BD−W&amp;W</b> compara la hora de cierre de la BD con el momento de la
                detección. Los datos viven en <code>ww_data/watchandwager/</code>.</p>
        </div>
    <?php endif; ?>
</div>
<script>
(function () {
    var REFRESH_MS = 10000;
    var names = ['proximas', 'cierres', 'faltantes'];
    var versions = { proximas: '', cierres: '', faltantes: '' };
    var active = null;
    var timer = null;

    var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.panel'));

    function programar() {
        if (timer) { clearTimeout(timer); }
        timer = setTimeout(tick, REFRESH_MS);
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
            } else if (el.dataset.bool === '1') {
                el.textContent = data[k] ? 'OK' : 'NO';
                el.className = 'v ' + (data[k] ? 'ok' : 'bad');
            } else if (k === 'watcher') {
                el.textContent = data.paused ? 'EN PAUSA' : 'ACTIVO';
                el.className = 'v ' + (data.paused ? 'muted' : 'ok');
            } else {
                el.textContent = data[k];
            }
        });
        var edad = document.getElementById('age-alert');
        if (edad) { edad.hidden = !!data.paused || !(typeof data.age === 'number' && data.age > 30); }
        var dbEl = document.getElementById('db-alert');
        if (dbEl) { dbEl.hidden = data.db_ok !== false; }
        var pausa = document.getElementById('pause-alert');
        if (pausa) { pausa.hidden = !data.paused; }
        Array.prototype.forEach.call(document.querySelectorAll('[data-cnt]'), function (el) {
            var k = el.dataset.cnt;
            if (data.counts && (k in data.counts)) { el.textContent = data.counts[k]; }
        });
    }

    function cargarPanel(name, forzar) {
        if (!name) { return Promise.resolve(); }
        var v = forzar ? '' : (versions[name] || '');
        var url = '?solo=' + encodeURIComponent(name) + (v ? '&v=' + encodeURIComponent(v) : '');
        return fetch(url, { cache: 'no-store', credentials: 'same-origin' })
            .then(function (res) {
                if (res.status === 204) { return null; }
                if (!res.ok) { throw new Error('http ' + res.status); }
                var nv = res.headers.get('X-WW-Version');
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
                bind(data);
                return cargarPanel(active, false).catch(function () { });
            })
            .catch(function () { })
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
