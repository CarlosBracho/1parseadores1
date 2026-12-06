<?php

declare(strict_types=1);

/**
 * Descarga /data/cards de WatchAndWager y la guarda en watchandwager_cards.json.
 *
 * Cloudflare bloquea la huella TLS de PHP/cURL, por lo que la descarga se hace
 * con bin/watchandwager_fetch.py (curl_cffi, huella de Chrome) a través del
 * proxy configurado. Si la descarga falla, se sirve la última copia buena.
 *
 * Regla de ejecución: solo descarga si hay carreras W&W abiertas (est_carrera=1,
 * est_cierre 1/2) con hor_carrera entre 10 minutos antes y 10 minutos después
 * de la hora actual. Las canceladas con horas viejas quedan fuera.
 *
 * Uso:
 *   Web:  /watchandwager_creador_json.php
 *   CLI:  php watchandwager_creador_json.php
 *   Forzar refresco: /watchandwager_creador_json.php?force=1&token=...
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'watchandwager_cards_file.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'Connections' . DIRECTORY_SEPARATOR . 'conexionbanca.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

if (PHP_SAPI === 'cli') {
    set_time_limit(0);
}

$config = ww_config();
$targetUrl = 'https://www.watchandwager.com/data/cards';
$outputFile = __DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_cards.json';

$force = isset($_GET['force']) && (string)$_GET['force'] === '1';

if ($force) {
    $expectedToken = (string)($config['refresh_token'] ?? '');
    $givenToken = isset($_GET['token']) ? (string)$_GET['token'] : '';

    if ($expectedToken === '' || !hash_equals($expectedToken, $givenToken)) {
        http_response_code(403);
        echo "[ERROR] Refresco forzado no autorizado. Configure refresh_token y envíe ?force=1&token=...\n";
        exit(1);
    }
}

/**
 * Decide si el productor debe descargar.
 *
 * Regla: solo si hay carreras W&W abiertas (est_carrera=1, est_cierre 1/2)
 * y su hor_carrera cae dentro de los próximos N minutos (por defecto 10).
 * Sin tolerancia hacia atrás: una vez pasada la hora, no se descarga nada.
 * Las carreras est_cierre=3 (programadas, con hor_carrera=01:00:00) no
 * disparan al productor: las abre otro servicio y la hora2 reutiliza el
 * snapshot que deja el cierre.
 *
 * @return array{fetch:bool,fast:?int,reason:string,hora?:string,limite?:string}
 */
function ww_producer_should_fetch(): array
{
    global $conexionbanca;

    $config = ww_config();

    if (empty($config['producer']['enabled'])) {
        return ['fetch' => true, 'fast' => null, 'reason' => 'producer disabled'];
    }

    if (!($conexionbanca instanceof mysqli)) {
        return ['fetch' => false, 'fast' => 0, 'reason' => 'DB no disponible'];
    }

    $hoy = fechaactualbd();
    $hora = horaactual();

    // Solo para pruebas: simular otra hora (YYYY-MM-DD HH:MM:SS).
    $envNow = getenv('WW_PRODUCER_NOW');
    if (is_string($envNow) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $envNow)) {
        $hoy = substr($envNow, 0, 10);
        $hora = substr($envNow, 11, 8);
    }

    $envWindow = getenv('WW_PRODUCER_WINDOW_MINUTES');
    $window = ($envWindow !== false && $envWindow !== '')
        ? max(1, (int)$envWindow)
        : max(1, (int)($config['producer']['close_window_minutes'] ?? 10));
    $pastGrace = max(0, (int)($config['producer']['past_grace_minutes'] ?? 10));

    $nowSql = GetSQLValueString($hoy . ' ' . $hora, 'date');
    // TIMESTAMPDIFF = ahora - hora de la carrera: negativo = futura, positivo = pasada.
    // Ventana: hasta $window minutos ANTES del cierre y $pastGrace minutos DESPUES.
    $limite = '-' . $window . '..+' . $pastGrace . ' min';
    $diffCond = 'TIMESTAMPDIFF(MINUTE, TIMESTAMP(c.fec_carrera, c.hor_carrera), ' . $nowSql . ')'
        . ' BETWEEN ' . (-$window) . ' AND ' . $pastGrace;

    $sql = "SELECT COUNT(*) AS total
            FROM carrera c
            INNER JOIN hipodromo h ON c.cod_hipodromo = h.cod_hipodromo
            WHERE c.fec_carrera = " . GetSQLValueString($hoy, 'date') . "
              AND h.mtp_WatchandWager = 1
              AND c.simulcast = 0
              AND c.eje_primero = 0
              AND c.est_carrera = 1
              AND c.est_cierre IN (1,2)
              AND c.mtp_control IN (0,1,2,3,4,5,8)
              AND c.hor_carrera > '00:00:00'
              AND " . $diffCond;

    $res = mysqli_query($conexionbanca, $sql);

    if (!$res) {
        return [
            'fetch'  => false,
            'fast'   => 0,
            'reason' => 'SQL: ' . mysqli_error($conexionbanca),
            'hora'   => $hora,
            'limite' => $limite,
        ];
    }

    $row = mysqli_fetch_assoc($res);
    mysqli_free_result($res);
    $fast = (int)($row['total'] ?? 0);

    return [
        'fetch'  => $fast > 0,
        'fast'   => $fast,
        'reason' => $fast > 0 ? 'carreras en ventana' : 'sin carreras en ventana',
        'hora'   => $hora,
        'limite' => $limite,
    ];
}

/**
 * Guarda el último resultado del productor para que el cierre distinga
 * un "skip" intencional (sin carreras) de un fallo real de descarga.
 *
 * @param array<string, mixed> $data
 */
function ww_producer_write_state(string $mode, array $data = []): void
{
    $dir = ww_data_dir(ww_config()) . DIRECTORY_SEPARATOR . 'state';

    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $payload = array_merge(['ts' => time(), 'mode' => $mode], $data);
    @file_put_contents(
        $dir . DIRECTORY_SEPARATOR . 'producer_last_run.json',
        (string)json_encode($payload, JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

$dryRun = PHP_SAPI === 'cli' && getenv('WW_PRODUCER_DRY_RUN') === '1';

$decision = $force
    ? ['fetch' => true, 'fast' => null, 'reason' => 'force', 'hora' => horaactual(), 'limite' => '']
    : ww_producer_should_fetch();

if ($dryRun) {
    echo '[DRY] fetch=' . ($decision['fetch'] ? '1' : '0')
        . ' fast=' . ($decision['fast'] === null ? 'n/a' : (string)$decision['fast'])
        . ' hora=' . (string)($decision['hora'] ?? horaactual())
        . ' limite=' . (string)($decision['limite'] ?? '')
        . ' reason=' . (string)($decision['reason'] ?? '') . "\n";
    exit(0);
}

if (!$decision['fetch']) {
    $wwNoRaces = ($decision['reason'] ?? '') === 'sin carreras en ventana';

    if ($wwNoRaces) {
        ww_producer_write_state('skip', [
            'fast'   => $decision['fast'] ?? 0,
            'reason' => $decision['reason'] ?? '',
        ]);

        ww_log('info', 'Productor omitido', [
            'fast'   => $decision['fast'] ?? 0,
            'hora'   => $decision['hora'] ?? horaactual(),
            'limite' => $decision['limite'] ?? '',
            'reason' => $decision['reason'] ?? '',
        ]);

        echo '[SKIP] ' . ($decision['reason'] ?? 'sin carreras')
            . ' | fast=' . (string)($decision['fast'] ?? 0)
            . ' | ahora=' . (string)($decision['hora'] ?? horaactual())
            . ' | limite=' . (string)($decision['limite'] ?? '') . "\n";
        exit(0);
    }

    // Error de BD u otro problema: no es un skip normal.
    ww_producer_write_state('error', [
        'error' => $decision['reason'] ?? 'No se pudo consultar la BD',
    ]);
    http_response_code(503);
    echo '[ERROR] ' . ($decision['reason'] ?? 'No se pudo consultar la BD') . "\n";
    exit(1);
}

$decisionLabel = $force
    ? 'force'
    : ($decision['fast'] === null ? 'enabled-off' : 'fast=' . (string)$decision['fast']);

$result = ww_get_json($targetUrl, [
    'fresh'        => $force,
    'expected_key' => 'card_list',
    'caller'       => 'watchandwager_creador_json.php (' . $decisionLabel . ')',
    'reason'       => (string)($decision['reason'] ?? ''),
]);

if (!$result['ok']) {
    ww_producer_write_state('error', [
        'fast'  => $decision['fast'] ?? null,
        'error' => $result['error'],
    ]);
    http_response_code(503);
    echo '[ERROR] ' . $result['error'] . "\n";
    exit(1);
}

ww_producer_write_state('success', [
    'fast'   => $decision['fast'] ?? null,
    'source' => $result['source'],
    'bytes'  => $result['bytes'],
]);

// Productor y consumidores comparten el lock para que el handoff sea atómico.
$wwCardsLock = ww_cards_lock();

$written = ww_write_public_json($outputFile, $result['raw']);
$metaFile = __DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_cards.meta.json';
$metaWritten = false;

// Solo actualizar la antigüedad si el JSON se escribió correctamente.
if ($written) {
    $metaWritten = ww_write_public_json($metaFile, (string)json_encode([
        'fetched_at' => time() - (int)$result['age'],
        'written_at' => time(),
        'source'     => $result['source'],
        'age'        => (int)$result['age'],
        'bytes'      => (int)$result['bytes'],
        'cards'      => (int)$result['cards'],
    ], JSON_UNESCAPED_SLASHES));

    // Copia para el panel (no se consume): ww_data/watchandwager/cards.json
    $panelDir = ww_data_dir(ww_config()) . DIRECTORY_SEPARATOR . 'watchandwager';
    if (!is_dir($panelDir)) {
        @mkdir($panelDir, 0775, true);
    }
    $panelFile = $panelDir . DIRECTORY_SEPARATOR . 'cards.json';
    $panelTmp = $panelFile . '.tmp';
    if (@file_put_contents($panelTmp, (string)$result['raw']) !== false) {
        @chmod($panelTmp, 0664);
        @rename($panelTmp, $panelFile);
    }
}

ww_cards_unlock($wwCardsLock);

if ($wwCardsLock === null) {
    echo "[WARN] No se pudo obtener el lock de cards; escritura sin serializar.\n";
}

$status = $result['stale'] ? 'CACHE' : 'OK';

if ($result['transfer'] > 0) {
    $wire = ww_format_bytes($result['transfer']) . ' transferidos' . ($result['encoding'] !== '' ? ', ' . $result['encoding'] : '');
} elseif ($result['encoding'] !== '' && $result['encoding'] !== 'identity') {
    $wire = 'comprimido ' . $result['encoding'];
} else {
    $wire = 'sin transferencia';
}

http_response_code(200);
echo sprintf(
    "[%s] %s HTTP %d | %d bytes JSON | %s | cards=%d | age=%ss | %s\n",
    $status,
    $result['source'],
    $result['http'],
    $result['bytes'],
    $wire,
    $result['cards'],
    (string)$result['age'],
    $written ? $outputFile : 'NO-ESCRITO'
);

if ($result['warning'] !== '') {
    echo '[WARN] ' . $result['warning'] . "\n";
}

if (!$metaWritten) {
    echo "[WARN] No se pudo escribir watchandwager_cards.meta.json; los controles MTP rechazarán el snapshot.\n";
}
