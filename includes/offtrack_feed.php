<?php
header('Content-Type: application/json; charset=utf-8');

$type = isset($_GET['type']) ? $_GET['type'] : 'programs';

if ($type === 'race') {
    $date  = isset($_GET['date'])  ? preg_replace('/[^0-9\-]/', '', $_GET['date']) : '';
    $track = isset($_GET['track']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', $_GET['track']) : '';
    $race  = isset($_GET['race'])  ? preg_replace('/[^0-9]/', '', $_GET['race']) : '';

    if ($date === '' || $track === '' || $race === '') {
        http_response_code(400);
        echo json_encode(['error' => 'missing_params']);
        exit;
    }

    $upstreamUrl = "https://otb-gw.prod.rushracing.app/adw/races/v2/{$date}/{$track}/{$race}";
    $key         = md5("{$date}_{$track}_{$race}");
    $cacheFile   = "/tmp/offtrack_race_{$key}.json";
    $lockFile    = "/tmp/offtrack_race_{$key}.lock";
    $errFile     = "/tmp/offtrack_race_{$key}.err";
    $cacheTtl    = 10; // segundos
} else {
    $upstreamUrl = 'https://otb-gw.prod.rushracing.app/adw/programs';
    $cacheFile   = '/tmp/offtrack_programs_cache.json';
    $lockFile    = '/tmp/offtrack_programs_cache.lock';
    $errFile     = '/tmp/offtrack_programs_err.json';
    $cacheTtl    = 5; // segundos
}

// Lectura rápida sin lock si el caché está vigente
if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl && filesize($cacheFile) > 50) {
    header('X-Cache: HIT');
    readfile($cacheFile);
    exit;
}

$fp = fopen($lockFile, 'c');
if ($fp) {
    flock($fp, LOCK_EX);
}

// Re-verificar caché tras adquirir lock (evita ráfagas simultáneas)
clearstatcache(true, $cacheFile);
if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTtl && filesize($cacheFile) > 50) {
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
    header('X-Cache: HIT-LOCK');
    readfile($cacheFile);
    exit;
}

// Cooldown de 5s si hubo fallo reciente
clearstatcache(true, $errFile);
if (file_exists($errFile) && (time() - filemtime($errFile)) < 5) {
    $errBody = @file_get_contents($errFile);
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
    http_response_code(502);
    header('X-Cache: ERR-COOLDOWN');
    echo $errBody ?: json_encode(['error' => 'upstream_cooldown']);
    exit;
}

$ch = curl_init($upstreamUrl);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_ENCODING, '');
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Accept: application/json, text/plain, */*',
    'Accept-Language: en-US,en;q=0.9',
    'Origin: https://www.offtrackbetting.com',
    'Referer: https://www.offtrackbetting.com/'
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$json = json_decode((string)$body, true);
$valid = ($type === 'race')
    ? ($code === 200 && is_array($json) && (isset($json['runners']) || isset($json['raceNumber'])))
    : ($code === 200 && is_array($json) && isset($json[0]));

if ($valid) {
    file_put_contents($cacheFile, $body, LOCK_EX);
    if (file_exists($errFile)) { @unlink($errFile); }
    if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
    header('X-Cache: MISS');
    echo $body;
    exit;
}

$errJson = json_encode(['error' => 'upstream_failed', 'http_code' => $code]);
@file_put_contents($errFile, $errJson, LOCK_EX);
if ($fp) { flock($fp, LOCK_UN); fclose($fp); }
http_response_code(502);
echo $errJson;
