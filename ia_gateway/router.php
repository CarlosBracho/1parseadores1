<?php

declare(strict_types=1);

/**
 * Gateway local de IA para parseadores1.
 *
 * - Escucha solo en 127.0.0.1:19110.
 * - La clave de OpenCode vive en /root/.local/share/opencode/auth.json (root).
 * - El web solo conoce el token de /home/parsea1/.config/parseadores/ia_gateway.php.
 * - Registra cada uso en ia_uso_log y cachea resultados en ia_equipos_cache.
 */

const IA_MODEL = 'deepseek-v4.1-flash';
const IA_PROVIDER = 'opencode-go';
const IA_URL = 'https://opencode.ai/inference/go/openai/v1/chat/completions';
const IA_USAGE_URL = 'https://opencode.ai/inference/go/v1/usage';
const IA_MAX_NOMBRES = 10;
const IA_MAX_CANDIDATOS = 10;
const IA_DIARIO_GLOBAL = 50;
const IA_DIARIO_USUARIO = 20;
const IA_COOLDOWN_S = 20;

$tokenFile = '/home/parsea1/.config/parseadores/ia_gateway.php';
$tokenCfg = is_file($tokenFile) ? require $tokenFile : [];
$gatewayToken = is_array($tokenCfg) && is_string($tokenCfg['token'] ?? null) ? $tokenCfg['token'] : '';

require_once '/home/parsea1/public_html/Connections/conexionbanca.php';

/** @param array<string,mixed> $data */
function ia_json(int $code, array $data): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ia_key(): string
{
    $file = '/root/.local/share/opencode/auth.json';
    $raw = @file_get_contents($file);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    $key = is_array($j) ? ($j['opencode']['key'] ?? '') : '';
    return is_string($key) ? $key : '';
}

function ia_norm(?string $s): string
{
    $s = strtolower(trim((string) $s));
    if ($s === '') {
        return '';
    }
    $s = strtr($s, [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c',
    ]);
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
    if (is_string($t)) {
        $s = $t;
    }
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s) ?? $s;
    $s = preg_replace('/\s+/', ' ', $s) ?? $s;
    return trim($s);
}

/** @return array<string,mixed>|null */
function ia_row(mysqli $db, string $sql): ?array
{
    $res = @mysqli_query($db, $sql);
    if (!$res) {
        return null;
    }
    $row = mysqli_fetch_assoc($res);
    return is_array($row) ? $row : null;
}

function ia_esc(mysqli $db, string $s): string
{
    return mysqli_real_escape_string($db, $s);
}

/**
 * @param list<array{nombre:string,deporte:string,candidatos:list<array{id:int,nombre:string}>}> $equipos
 * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>} [cacheados, pendientes]
 */
function ia_separar_cache(mysqli $db, array $equipos): array
{
    $cacheados = [];
    $pendientes = [];
    foreach ($equipos as $eq) {
        $norm = ia_norm($eq['nombre']);
        $sport = (string) $eq['deporte'];
        $row = ia_row($db, "SELECT id_p1equipo, confianza, estado, modelo FROM ia_equipos_cache WHERE nombre_norm='" . ia_esc($db, $norm) . "' AND deporte='" . ia_esc($db, $sport) . "' LIMIT 1");
        if (is_array($row)) {
            $cacheados[] = [
                'nombre' => $eq['nombre'],
                'deporte' => $sport,
                'id' => (int) $row['id_p1equipo'],
                'confianza' => (float) $row['confianza'],
                'estado' => (string) $row['estado'],
                'cache' => true,
            ];
        } else {
            $pendientes[] = $eq;
        }
    }
    return [$cacheados, $pendientes];
}

/**
 * @param list<array<string,mixed>> $equipos
 * @return array<string,int> norm => id
 */
function ia_ids_candidatos(array $equipos): array
{
    $map = [];
    foreach ($equipos as $eq) {
        $norm = ia_norm($eq['nombre']);
        $ids = [];
        foreach ($eq['candidatos'] as $cand) {
            $ids[(int) $cand['id']] = true;
        }
        $map[$norm] = $ids;
    }
    return $map;
}

function ia_log(mysqli $db, array $data): void
{
    $cols = ['usuario', 'usuario_id', 'ip', 'origen', 'contexto', 'modelo', 'nombres', 'resueltos', 'ok', 'http_code', 'tokens_in', 'tokens_out', 'costo_usd', 'allowance_usd', 'duracion_ms', 'detalle', 'error'];
    $vals = [];
    foreach ($cols as $col) {
        $v = $data[$col] ?? '';
        if (in_array($col, ['usuario_id', 'nombres', 'resueltos', 'ok', 'http_code', 'tokens_in', 'tokens_out', 'duracion_ms'], true)) {
            $vals[] = (string) (int) $v;
        } elseif (in_array($col, ['costo_usd', 'allowance_usd'], true)) {
            $vals[] = (string) (float) $v;
        } else {
            $vals[] = "'" . ia_esc($db, (string) $v) . "'";
        }
    }
    $sql = 'INSERT INTO ia_uso_log (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')';
    @mysqli_query($db, $sql);
}

$remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
    ia_json(403, ['ok' => false, 'error' => 'solo localhost']);
}

if (!($conexionbanca instanceof mysqli)) {
    ia_json(500, ['ok' => false, 'error' => 'sin conexion a la base de datos']);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

if ($path === '/health' && $method === 'GET') {
    ia_json(200, ['ok' => true, 'ts' => date('c'), 'model' => IA_MODEL, 'provider' => IA_PROVIDER]);
}

if ($path === '/usage' && $method === 'GET') {
    $provided = (string) ($_SERVER['HTTP_X_IA_TOKEN'] ?? '');
    if ($gatewayToken === '' || !hash_equals($gatewayToken, $provided)) {
        ia_json(401, ['ok' => false, 'error' => 'token']);
    }
    $key = ia_key();
    if ($key === '') {
        ia_json(500, ['ok' => false, 'error' => 'sin clave OpenCode']);
    }
    $ch = curl_init(IA_USAGE_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json', 'User-Agent: parseadores-ia/1.0'],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $code !== 200) {
        ia_json(502, ['ok' => false, 'error' => $err !== '' ? $err : 'HTTP ' . $code]);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo $body;
    exit;
}

if ($path !== '/match' || $method !== 'POST') {
    ia_json(404, ['ok' => false, 'error' => 'ruta']);
}

$provided = (string) ($_SERVER['HTTP_X_IA_TOKEN'] ?? '');
if ($gatewayToken === '' || !hash_equals($gatewayToken, $provided)) {
    ia_json(401, ['ok' => false, 'error' => 'token']);
}

$raw = file_get_contents('php://input');
$in = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($in)) {
    ia_json(400, ['ok' => false, 'error' => 'json']);
}

$usuario = substr(trim((string) ($in['usuario'] ?? '')), 0, 80);
$usuarioId = (int) ($in['usuario_id'] ?? 0);
$ip = filter_var((string) ($in['ip'] ?? ''), FILTER_VALIDATE_IP) ?: $remote;
$origen = in_array((string) ($in['origen'] ?? ''), ['panel', 'cron', 'manual'], true) ? (string) $in['origen'] : 'panel';
$contexto = substr((string) ($in['contexto'] ?? 'sella_cobertura'), 0, 60);
$equiposIn = $in['equipos'] ?? null;

if ($usuario === '') {
    $usuario = 'sistema';
}
if (!is_array($equiposIn) || $equiposIn === [] || count($equiposIn) > IA_MAX_NOMBRES) {
    ia_json(400, ['ok' => false, 'error' => 'equipos (1..' . IA_MAX_NOMBRES . ')']);
}

$equipos = [];
foreach ($equiposIn as $eq) {
    if (!is_array($eq)) {
        ia_json(400, ['ok' => false, 'error' => 'equipo invalido']);
    }
    $nombre = trim((string) ($eq['nombre'] ?? ''));
    $deporte = trim((string) ($eq['deporte'] ?? ''));
    $candsIn = $eq['candidatos'] ?? null;
    if ($nombre === '' || strlen($nombre) > 191 || $deporte === '' || strlen($deporte) > 10 || !is_array($candsIn) || $candsIn === [] || count($candsIn) > IA_MAX_CANDIDATOS) {
        ia_json(400, ['ok' => false, 'error' => 'equipo/candidatos invalidos']);
    }
    $cands = [];
    foreach ($candsIn as $c) {
        $cid = (int) ($c['id'] ?? 0);
        $cnom = trim((string) ($c['nombre'] ?? ''));
        if ($cid <= 0 || $cnom === '') {
            continue;
        }
        $cands[] = ['id' => $cid, 'nombre' => substr($cnom, 0, 191)];
    }
    if ($cands === []) {
        ia_json(400, ['ok' => false, 'error' => 'sin candidatos validos']);
    }
    $equipos[] = ['nombre' => substr($nombre, 0, 191), 'deporte' => $deporte, 'candidatos' => $cands];
}

[$cacheados, $pendientes] = ia_separar_cache($conexionbanca, $equipos);
if ($pendientes === []) {
    ia_json(200, ['ok' => true, 'cache' => true, 'resultados' => $cacheados, 'usage' => null]);
}

$nuevos = count($pendientes);
$hoy = "DATE(DATE_ADD(creado, INTERVAL 6 HOUR)) = DATE(DATE_ADD(NOW(), INTERVAL 6 HOUR))";
$g = ia_row($conexionbanca, "SELECT COALESCE(SUM(nombres),0) AS n FROM ia_uso_log WHERE $hoy");
$u = ia_row($conexionbanca, "SELECT COALESCE(SUM(nombres),0) AS n FROM ia_uso_log WHERE $hoy AND usuario='" . ia_esc($conexionbanca, $usuario) . "'");
$usadosGlobal = (int) ($g['n'] ?? 0);
$usadosUsuario = (int) ($u['n'] ?? 0);
if ($usadosGlobal + $nuevos > IA_DIARIO_GLOBAL) {
    ia_json(429, ['ok' => false, 'error' => 'limite diario global alcanzado', 'usados' => $usadosGlobal, 'limite' => IA_DIARIO_GLOBAL]);
}
if ($usadosUsuario + $nuevos > IA_DIARIO_USUARIO) {
    ia_json(429, ['ok' => false, 'error' => 'limite diario del usuario alcanzado', 'usados' => $usadosUsuario, 'limite' => IA_DIARIO_USUARIO]);
}

$last = ia_row($conexionbanca, "SELECT TIMESTAMPDIFF(SECOND, MAX(creado), NOW()) AS s FROM ia_uso_log WHERE usuario='" . ia_esc($conexionbanca, $usuario) . "'");
if (is_array($last) && $last['s'] !== null && (int) $last['s'] < IA_COOLDOWN_S) {
    ia_json(429, ['ok' => false, 'error' => 'espera ' . IA_COOLDOWN_S . ' s entre llamadas', 'faltan' => IA_COOLDOWN_S - (int) $last['s']]);
}

$key = ia_key();
if ($key === '') {
    ia_json(500, ['ok' => false, 'error' => 'sin clave OpenCode']);
}

$system = 'Eres un asistente de normalizacion de nombres de equipos deportivos. '
    . 'Para cada nombre de la fuente, elige el equipo equivalente de la lista de candidatos. '
    . 'Devuelve SOLO un objeto JSON con la forma {"resultados":[{"nombre":"...","id":0,"confianza":0.0}]}. '
    . 'Usa id 0 si ningun candidato es equivalente. No inventes IDs. La confianza va de 0 a 1. Se breve. '
    . 'No basta compartir una ciudad o una palabra generica; el equipo debe ser el mismo.';

$payload = [
    'model' => IA_MODEL,
    'messages' => [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => json_encode(['equipos' => $pendientes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
    ],
    'temperature' => 0,
    'max_tokens' => 2000,
    'reasoning_effort' => 'low',
    'response_format' => ['type' => 'json_object'],
    'stream' => false,
];

$start = microtime(true);
$ch = curl_init(IA_URL);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: parseadores-ia/1.0',
        'x-opencode-session: ' . hash('sha256', $usuario . '|' . $contexto . '|' . date('Y-m-d')),
    ],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    CURLOPT_TIMEOUT => 120,
    CURLOPT_CONNECTTIMEOUT => 10,
]);
$body = curl_exec($ch);
$http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$curlErr = curl_error($ch);
curl_close($ch);
$dur = (int) round((microtime(true) - $start) * 1000);

if (!is_string($body) || $http !== 200) {
    $err = $curlErr !== '' ? $curlErr : ('HTTP ' . $http);
    ia_log($conexionbanca, [
        'usuario' => $usuario, 'usuario_id' => $usuarioId, 'ip' => $ip, 'origen' => $origen,
        'contexto' => $contexto, 'modelo' => IA_MODEL, 'nombres' => $nuevos, 'resueltos' => 0,
        'ok' => 0, 'http_code' => $http, 'duracion_ms' => $dur, 'error' => substr($err, 0, 255),
        'detalle' => json_encode(['equipos' => $pendientes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    ia_json(502, ['ok' => false, 'error' => $err]);
}

$j = json_decode($body, true);
$content = is_array($j) ? (string) ($j['choices'][0]['message']['content'] ?? '') : '';
$parsed = json_decode($content, true);
$resultadosRaw = is_array($parsed) && is_array($parsed['resultados'] ?? null) ? $parsed['resultados'] : [];
$usage = is_array($j) && is_array($j['usage'] ?? null) ? $j['usage'] : [];
$op = is_array($usage['opencode'] ?? null) ? $usage['opencode'] : [];
$tokensIn = (int) ($usage['prompt_tokens'] ?? 0);
$tokensOut = (int) ($usage['completion_tokens'] ?? 0);
$costo = (float) ($op['list_cost'] ?? 0);
$allowance = (float) ($op['allowance'] ?? 0);
$finish = is_array($j) ? (string) ($j['choices'][0]['finish_reason'] ?? '') : '';
$responseId = is_array($j) ? (string) ($j['id'] ?? '') : '';
$idsPorNorm = ia_ids_candidatos($pendientes);

if ($resultadosRaw === []) {
    ia_log($conexionbanca, [
        'usuario' => $usuario, 'usuario_id' => $usuarioId, 'ip' => $ip, 'origen' => $origen,
        'contexto' => $contexto, 'modelo' => IA_MODEL, 'nombres' => $nuevos, 'resueltos' => 0,
        'ok' => 0, 'http_code' => $http, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
        'costo_usd' => $costo, 'allowance_usd' => $allowance, 'duracion_ms' => $dur,
        'detalle' => json_encode(['equipos' => $pendientes, 'finish_reason' => $finish, 'response_id' => $responseId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'error' => 'respuesta IA vacia o invalida',
    ]);
    ia_json(502, ['ok' => false, 'error' => 'respuesta IA vacia o invalida']);
}

$porNorm = [];
foreach ($resultadosRaw as $r) {
    if (!is_array($r)) {
        continue;
    }
    $norm = ia_norm((string) ($r['nombre'] ?? ''));
    if ($norm === '') {
        continue;
    }
    $rid = (int) ($r['id'] ?? 0);
    $conf = (float) ($r['confianza'] ?? 0);
    if ($conf < 0) {
        $conf = 0.0;
    }
    if ($conf > 1) {
        $conf = 1.0;
    }
    if ($rid > 0 && !isset($idsPorNorm[$norm][$rid])) {
        $rid = 0;
        $conf = 0.0;
    }
    $porNorm[$norm] = ['id' => $rid, 'confianza' => $conf];
}

$resultados = $cacheados;
$resueltos = 0;
foreach ($pendientes as $eq) {
    $norm = ia_norm($eq['nombre']);
    if (!isset($porNorm[$norm]) && $finish !== 'stop') {
        $resultados[] = [
            'nombre' => $eq['nombre'],
            'deporte' => $eq['deporte'],
            'id' => 0,
            'confianza' => 0.0,
            'estado' => 'sugerido',
            'cache' => false,
        ];
        continue;
    }
    $r = $porNorm[$norm] ?? ['id' => 0, 'confianza' => 0.0];
    $rid = (int) $r['id'];
    $conf = (float) $r['confianza'];
    if ($rid > 0 && $conf >= 0.60) {
        $estado = $conf >= 0.95 ? 'auto' : 'sugerido';
        $resueltos++;
    } elseif ($rid > 0) {
        $estado = 'sugerido';
        $resueltos++;
    } else {
        $estado = 'sin_match';
        $rid = 0;
        $conf = 0.0;
    }
    $sql = "INSERT INTO ia_equipos_cache (nombre_norm, deporte, nombre_original, id_p1equipo, confianza, modelo, estado, usuario)
            VALUES ('" . ia_esc($conexionbanca, $norm) . "','" . ia_esc($conexionbanca, $eq['deporte']) . "','" . ia_esc($conexionbanca, $eq['nombre']) . "'," . $rid . "," . $conf . ",'" . ia_esc($conexionbanca, IA_MODEL) . "','" . ia_esc($conexionbanca, $estado) . "','" . ia_esc($conexionbanca, $usuario) . "')
            ON DUPLICATE KEY UPDATE id_p1equipo=VALUES(id_p1equipo), confianza=VALUES(confianza), modelo=VALUES(modelo), estado=VALUES(estado), usuario=VALUES(usuario), actualizado=NOW()";
    @mysqli_query($conexionbanca, $sql);
    $resultados[] = [
        'nombre' => $eq['nombre'],
        'deporte' => $eq['deporte'],
        'id' => $rid,
        'confianza' => $conf,
        'estado' => $estado,
        'cache' => false,
    ];
}

ia_log($conexionbanca, [
    'usuario' => $usuario, 'usuario_id' => $usuarioId, 'ip' => $ip, 'origen' => $origen,
    'contexto' => $contexto, 'modelo' => IA_MODEL, 'nombres' => $nuevos, 'resueltos' => $resueltos,
    'ok' => 1, 'http_code' => $http, 'tokens_in' => $tokensIn, 'tokens_out' => $tokensOut,
    'costo_usd' => $costo, 'allowance_usd' => $allowance, 'duracion_ms' => $dur,
    'detalle' => json_encode([
        'equipos' => $pendientes,
        'resultados' => array_slice($resultados, count($cacheados)),
        'finish_reason' => $finish,
        'response_id' => $responseId,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    'error' => '',
]);

ia_json(200, [
    'ok' => true,
    'cache' => false,
    'resultados' => $resultados,
    'usage' => [
        'prompt_tokens' => $tokensIn,
        'completion_tokens' => $tokensOut,
        'total_tokens' => (int) ($usage['total_tokens'] ?? ($tokensIn + $tokensOut)),
        'costo_usd' => $costo,
        'allowance_usd' => $allowance,
        'finish_reason' => $finish,
    ],
]);
