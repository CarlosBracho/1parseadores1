<?php
declare(strict_types=1);

$logFile = $argv[1] ?? 'C:/Users/CarlosB/AppData/Local/Temp/opencode/watchandwager.log';
$outDir  = $argv[2] ?? 'E:/laragon/www/1parseadores1/reports';

if (!is_file($logFile)) {
    fwrite(STDERR, "No existe el log: $logFile\n");
    exit(1);
}
if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}

$fh = fopen($logFile, 'rb');
if (!$fh) {
    fwrite(STDERR, "No se pudo abrir el log\n");
    exit(1);
}

$events = [];
$byDay = [];
$byHour = [];
$byCaller = [];
$byUrl = [];
$totalLines = 0;
$skipped = 0;
$errors = 0;
$avisos = 0;
$downloads = 0;
$other = 0;
$minDate = null;
$maxDate = null;

function field(string $text, string $key): string
{
    if (preg_match('/' . preg_quote($key, '/') . '=([^ ]+)/', $text, $m)) {
        return $m[1];
    }
    return '';
}

function reasonField(string $text): string
{
    if (preg_match('/reason=(.+?)(?:\s+\|\s+|$)/', $text, $m)) {
        return trim($m[1]);
    }
    return '';
}

function errorField(string $text): string
{
    if (preg_match('/error=(.+)$/', $text, $m)) {
        return trim($m[1]);
    }
    return '';
}

while (($line = fgets($fh)) !== false) {
    $totalLines++;
    $line = rtrim($line, "\r\n");

    if (!preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s+\[([A-Z]+)\]\s+(.*)$/', $line, $m)) {
        $other++;
        continue;
    }

    $date = $m[1];
    $level = $m[2];
    $rest = $m[3];

    $parts = explode(' | ', $rest, 2);
    $event = trim($parts[0]);
    $context = $parts[1] ?? '';

    $caller = field($context, 'caller');
    $via = field($context, 'via');
    $url = field($context, 'url');
    $bytes = (int)field($context, 'bytes');
    $wire = (int)field($context, 'wire');
    $secs = field($context, 'secs');
    $reason = reasonField($context);
    $error = errorField($context);

    $isDownload = ($event === 'Descarga OK');
    $isSkip = (strpos($event, 'Productor omitido') !== false);
    $isAviso = (strpos($event, 'cards_file:') === 0);
    $isError = (!$isAviso && ($level === 'ERROR' || strpos($event, 'Falló') !== false || strpos($event, 'No se pudo') !== false));

    if ($isDownload) {
        $downloads++;
    } elseif ($isSkip) {
        $skipped++;
    } elseif ($isAviso) {
        $avisos++;
    } elseif ($isError) {
        $errors++;
    } else {
        $other++;
    }

    if ($minDate === null || $date < $minDate) { $minDate = $date; }
    if ($maxDate === null || $date > $maxDate) { $maxDate = $date; }

    $day = substr($date, 0, 10);
    $hour = substr($date, 0, 13);

    if (!isset($byDay[$day])) {
        $byDay[$day] = ['downloads' => 0, 'skips' => 0, 'errors' => 0, 'avisos' => 0, 'raw' => 0, 'wire' => 0];
    }
    if (!isset($byHour[$hour])) {
        $byHour[$hour] = ['downloads' => 0, 'raw' => 0, 'wire' => 0];
    }

    if ($isDownload) {
        $byDay[$day]['downloads']++;
        $byDay[$day]['raw'] += $bytes;
        $byDay[$day]['wire'] += $wire;
        $byHour[$hour]['downloads']++;
        $byHour[$hour]['raw'] += $bytes;
        $byHour[$hour]['wire'] += $wire;

        $ck = $caller !== '' ? $caller : '(sin caller)';
        if (!isset($byCaller[$ck])) {
            $byCaller[$ck] = ['downloads' => 0, 'raw' => 0, 'wire' => 0];
        }
        $byCaller[$ck]['downloads']++;
        $byCaller[$ck]['raw'] += $bytes;
        $byCaller[$ck]['wire'] += $wire;

        $uk = $url !== '' ? $url : '(sin url)';
        if (!isset($byUrl[$uk])) {
            $byUrl[$uk] = ['downloads' => 0, 'raw' => 0, 'wire' => 0];
        }
        $byUrl[$uk]['downloads']++;
        $byUrl[$uk]['raw'] += $bytes;
        $byUrl[$uk]['wire'] += $wire;
    } elseif ($isSkip) {
        $byDay[$day]['skips']++;
    } elseif ($isAviso) {
        $byDay[$day]['avisos']++;
    } elseif ($isError) {
        $byDay[$day]['errors']++;
    }

    $events[] = [
        'fecha' => $date, 'nivel' => $level, 'evento' => $event,
        'caller' => $caller, 'via' => $via, 'url' => $url,
        'bytes' => $bytes, 'wire' => $wire, 'secs' => $secs,
        'reason' => $reason, 'error' => $error,
        'download' => $isDownload ? 1 : 0,
        'skip' => $isSkip ? 1 : 0,
        'aviso' => $isAviso ? 1 : 0,
        'err' => $isError ? 1 : 0,
    ];
}
fclose($fh);

ksort($byDay);
ksort($byHour);

$totalWire = 0;
$totalRaw = 0;
foreach ($byDay as $d) { $totalWire += $d['wire']; $totalRaw += $d['raw']; }

$fmtMb = static fn(int $bytes): string => number_format($bytes / 1024 / 1024, 2, ',', '.') . ' MB';
$fmtKb = static fn(int $bytes): string => number_format($bytes / 1024, 1, ',', '.') . ' KB';

function ww_hms_span(?string $from, ?string $to): string
{
    if ($from === null || $to === null || $from === '' || $to === '' || $from === '00:00:00' || $to === '00:00:00') {
        return '—';
    }
    $a = strtotime($from);
    $b = strtotime($to);
    if ($a === false || $b === false) {
        return '—';
    }
    $d = $b - $a;
    if ($d < 0) { $d += 86400; }
    return sprintf('%02d:%02d:%02d', intdiv($d, 3600), intdiv($d % 3600, 60), $d % 60);
}

function ww_confirm_label(?int $code): string
{
    $map = [0 => 'MANUAL', 1 => 'TRACK', 2 => 'TVG', 3 => 'BUILDA', 4 => 'TWINS', 5 => 'CAPIT', 9 => 'RACE', 10 => 'OTRO'];
    return $map[$code ?? -1] ?? ('#' . (string)$code);
}

function ww_estado_label(array $r): string
{
    if ((int)($r['est_carrera'] ?? 0) === 1) { return 'ABIERTA'; }
    if ((int)($r['est_cierre'] ?? 0) === 3) { return 'PROGRAMADA'; }
    if ((int)($r['est_confirmacion'] ?? 0) === 2) { return 'CERRADA/CONFIRMADA'; }
    return 'CERRADA';
}

function ww_epoch_utc(string $dt): int
{
    try {
        return (new DateTimeImmutable($dt, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable $e) {
        return 0;
    }
}

function ww_race_table(array $rows, string $empty): string
{
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($rows === []) {
        return '<p class="muted">' . $h($empty) . '</p>';
    }
    $out = '<table><tr><th>Fecha</th><th>Hipódromo</th><th class="num">#</th><th>W&amp;W</th><th>Abierto por</th><th>Cerrado por</th><th>Confirmado por</th><th class="num">Tiempo abierto</th><th>Hora cierre</th><th class="num"># cierres</th><th class="num">Tardó en confirmar</th><th>Estado</th></tr>';
    foreach ($rows as $r) {
        $out .= '<tr>';
        $out .= '<td>' . $h((string)($r['fec_carrera'] ?? '')) . '</td>';
        $out .= '<td>' . $h(trim((string)($r['nom_hipodromo'] ?? ''))) . '</td>';
        $out .= '<td class="num">' . $h((string)($r['num_carrera'] ?? '')) . '</td>';
        $out .= '<td>' . ((int)($r['mtp_WatchandWager'] ?? 0) === 1 ? 'SÍ' : '') . '</td>';
        $out .= '<td>' . $h(substr((string)($r['ABIERTOX'] ?? ''), 0, 18)) . '</td>';
        $out .= '<td>' . $h(substr((string)($r['CERRADOX'] ?? ''), 0, 18)) . '</td>';
        $out .= '<td>' . $h(ww_confirm_label(isset($r['confirmandox']) ? (int)$r['confirmandox'] : null)) . '</td>';
        $out .= '<td class="num">' . $h(ww_hms_span($r['horaapertura'] ?? null, $r['hor_carrera'] ?? null)) . '</td>';
        $out .= '<td>' . $h((string)($r['hor_carrera'] ?? '')) . '</td>';
        $out .= '<td class="num">' . $h((string)($r['contador_cierres'] ?? '0')) . '</td>';
        $out .= '<td class="num">' . $h(ww_hms_span($r['hor_carrera'] ?? null, $r['hconfir'] ?? null)) . '</td>';
        $out .= '<td>' . $h(ww_estado_label($r)) . '</td>';
        $out .= '</tr>';
    }
    return $out . '</table>';
}

// CSV de eventos
$csvEvents = $outDir . '/ww_log_eventos.csv';
$ce = fopen($csvEvents, 'wb');
fwrite($ce, "\xEF\xBB\xBF");
fputcsv($ce, ['fecha', 'nivel', 'evento', 'caller', 'via', 'url', 'bytes_raw', 'bytes_wire', 'secs', 'reason', 'error', 'download', 'skip', 'aviso_flag', 'error_flag'], ';', '"', '\\');
foreach ($events as $e) {
    fputcsv($ce, $e, ';', '"', '\\');
}
fclose($ce);

// CSV resumen
$csvSummary = $outDir . '/ww_log_resumen.csv';
$cs = fopen($csvSummary, 'wb');
fwrite($cs, "\xEF\xBB\xBF");
fputcsv($cs, ['seccion', 'clave', 'descargas', 'skips', 'avisos', 'errores', 'bytes_raw', 'bytes_wire'], ';', '"', '\\');
foreach ($byDay as $k => $v) {
    fputcsv($cs, ['dia', $k, $v['downloads'], $v['skips'], $v['avisos'], $v['errors'], $v['raw'], $v['wire']], ';', '"', '\\');
}
foreach ($byCaller as $k => $v) {
    fputcsv($cs, ['caller', $k, $v['downloads'], '', '', '', $v['raw'], $v['wire']], ';', '"', '\\');
}
foreach ($byUrl as $k => $v) {
    fputcsv($cs, ['url', $k, $v['downloads'], '', '', '', $v['raw'], $v['wire']], ';', '"', '\\');
}
fclose($cs);

// HTML
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$maxDayWire = 1;
foreach ($byDay as $d) { $maxDayWire = max($maxDayWire, $d['wire']); }

$html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Reporte WatchAndWager - proxy</title>';
$html .= '<style>
body{font-family:Segoe UI,Arial,sans-serif;margin:24px;background:#f5f6f8;color:#222;font-size:13px}
h1{font-size:22px;margin:0 0 4px}h2{font-size:16px;margin:26px 0 8px;border-bottom:2px solid #ddd;padding-bottom:4px}
.meta{color:#666;font-size:12px;margin-bottom:18px}
.cards{display:flex;flex-wrap:wrap;gap:12px;margin:14px 0}
.card{background:#fff;border:1px solid #ddd;border-radius:8px;padding:12px 16px;min-width:150px;box-shadow:0 1px 2px rgba(0,0,0,.05)}
.card .v{font-size:20px;font-weight:700;color:#0a5}.card .l{font-size:11px;color:#777;text-transform:uppercase;letter-spacing:.5px}
table{border-collapse:collapse;width:100%;background:#fff;border:1px solid #ddd}
th,td{padding:6px 8px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
th{background:#2f3640;color:#fff;font-size:11px;text-transform:uppercase;letter-spacing:.4px}
tr:nth-child(even){background:#fafbfc}
.num{text-align:right;font-variant-numeric:tabular-nums}
.bar{height:10px;background:#2f8f5b;border-radius:2px;display:inline-block;vertical-align:middle}
.muted{color:#888}.warn{color:#b45309}.err{color:#b91c1c}
code{background:#eef;padding:1px 4px;border-radius:3px;font-size:11px}
.small{font-size:11px;color:#666}
</style></head><body>';

$html .= '<h1>Reporte de uso de WatchAndWager / proxy</h1>';
$html .= '<div class="meta">Log: <code>' . $h($logFile) . '</code><br>Rango: <b>' . $h((string)$minDate) . '</b> a <b>' . $h((string)$maxDate) . '</b> · Generado: ' . $h(date('Y-m-d H:i:s')) . ' · Líneas: ' . number_format($totalLines) . '</div>';

$html .= '<div class="cards">';
$html .= '<div class="card"><div class="l">Descargas OK</div><div class="v">' . number_format($downloads) . '</div></div>';
$html .= '<div class="card"><div class="l">Bytes wire (proxy)</div><div class="v">' . $h($fmtMb($totalWire)) . '</div></div>';
$html .= '<div class="card"><div class="l">Bytes descomprimidos</div><div class="v">' . $h($fmtMb($totalRaw)) . '</div></div>';
$html .= '<div class="card"><div class="l">Saltos (sin ventana)</div><div class="v">' . number_format($skipped) . '</div></div>';
$html .= '<div class="card"><div class="l">Avisos sin snapshot</div><div class="v">' . number_format($avisos) . '</div></div>';
$html .= '<div class="card"><div class="l">Fallos de descarga</div><div class="v">' . number_format($errors) . '</div></div>';
$html .= '<div class="card"><div class="l">Media por descarga</div><div class="v">' . $h($fmtKb($downloads > 0 ? (int)round($totalWire / $downloads) : 0)) . '</div></div>';
$html .= '</div>';

// ===== Carreras activas / del período (datos de historial_lista.php) =====
$connCandidates = [
    __DIR__ . '/../Connections/conexionbanca.php',
    __DIR__ . '/../../public_html/Connections/conexionbanca.php',
];
$wwDbOk = false;
foreach ($connCandidates as $cf) {
    if (is_file($cf)) {
        require_once $cf;
        $wwDbOk = true;
        break;
    }
}

$racesActive = [];
$racesPeriod = [];
$racesAll = [];
$racesError = '';

if (!$wwDbOk) {
    $racesError = 'No se encontró Connections/conexionbanca.php';
} elseif (!isset($conexionbanca) || !($conexionbanca instanceof mysqli)) {
    $racesError = 'Conexión a BD no disponible';
} else {
    $dbMin = substr((string)$minDate, 0, 10);
    $dbMax = substr((string)$maxDate, 0, 10);

    $qActive = "SELECT c.*, h.mtp_WatchandWager
                FROM carrera c
                LEFT JOIN hipodromo h ON h.nom_hipodromo = c.nom_hipodromo
                WHERE c.fec_carrera = CURDATE()
                  AND (c.est_carrera = 1 OR c.est_cierre IN (1,2))
                ORDER BY c.hor_carrera ASC
                LIMIT 200";
    $rActive = @mysqli_query($conexionbanca, $qActive);
    if ($rActive) {
        while ($x = mysqli_fetch_assoc($rActive)) { $racesActive[] = $x; }
    } else {
        $racesError = mysqli_error($conexionbanca);
    }

    $qPeriod = sprintf("SELECT c.*, h.mtp_WatchandWager
                        FROM carrera c
                        LEFT JOIN hipodromo h ON h.nom_hipodromo = c.nom_hipodromo
                        WHERE c.fec_carrera BETWEEN '%s' AND '%s'
                          AND c.eje_primero > 0
                        ORDER BY c.fec_carrera DESC, c.hor_carrera DESC
                        LIMIT 300",
        mysqli_real_escape_string($conexionbanca, $dbMin),
        mysqli_real_escape_string($conexionbanca, $dbMax)
    );
    $rPeriod = @mysqli_query($conexionbanca, $qPeriod);
    if ($rPeriod) {
        while ($x = mysqli_fetch_assoc($rPeriod)) { $racesPeriod[] = $x; }
    } else {
        $racesError = $racesError !== '' ? $racesError : mysqli_error($conexionbanca);
    }

    $qAll = sprintf("SELECT c.cod_carrera, c.nom_hipodromo, c.num_carrera, c.fec_carrera, c.hor_carrera,
                            c.horaapertura, c.est_carrera, c.est_cierre, c.ABIERTOX, h.mtp_WatchandWager
                     FROM carrera c
                     LEFT JOIN hipodromo h ON h.nom_hipodromo = c.nom_hipodromo
                     WHERE c.fec_carrera BETWEEN DATE_SUB('%s', INTERVAL 1 DAY) AND DATE_ADD('%s', INTERVAL 1 DAY)
                       AND c.hor_carrera > '01:00:00'
                     ORDER BY c.fec_carrera ASC, c.hor_carrera ASC",
        mysqli_real_escape_string($conexionbanca, $dbMin),
        mysqli_real_escape_string($conexionbanca, $dbMax)
    );
    $rAll = @mysqli_query($conexionbanca, $qAll);
    if ($rAll) {
        while ($x = mysqli_fetch_assoc($rAll)) { $racesAll[] = $x; }
    }
}

// ===== Sesiones de proxy correlacionadas con carreras (VET) =====
$sessions = [];
$cur = null;
foreach ($events as $e) {
    if (empty($e['download'])) { continue; }
    if (strpos((string)($e['caller'] ?? ''), 'watchandwager_creador_json') === false) { continue; }
    $ts = ww_epoch_utc($e['fecha']) - 4 * 3600; // log UTC -> VET
    if ($cur === null || ($ts - $cur['end']) > 300) {
        if ($cur !== null) { $sessions[] = $cur; }
        $cur = ['start' => $ts, 'end' => $ts, 'count' => 0, 'wire' => 0, 'raw' => 0, 'first' => null, 'last' => null, 'races' => 0];
    }
    $cur['end'] = max($cur['end'], $ts);
    $cur['count']++;
    $cur['wire'] += (int)$e['wire'];
    $cur['raw'] += (int)$e['bytes'];
}
if ($cur !== null) { $sessions[] = $cur; }

$raceWindows = [];
foreach ($racesAll as $r) {
    $date = (string)($r['fec_carrera'] ?? '');
    $time = (string)($r['hor_carrera'] ?? '');
    if ($date === '' || $time === '' || $time <= '01:00:00') { continue; }
    $post = ww_epoch_utc($date . ' ' . $time) + 6 * 3600; // HST -> VET
    $ha = (string)($r['horaapertura'] ?? '');
    $open = ($ha !== '' && $ha !== '00:00:00') ? ww_epoch_utc($date . ' ' . $ha) + 6 * 3600 : null;
    $raceWindows[] = [
        'label' => trim((string)$r['nom_hipodromo']) . ' #' . (string)$r['num_carrera'],
        'ww' => (int)($r['mtp_WatchandWager'] ?? 0),
        'post' => $post,
        'open' => $open,
        'start' => $post - 600,
        'end' => $post + 600,
    ];
}

foreach ($sessions as &$s) {
    $overlap = [];
    foreach ($raceWindows as $w) {
        if ($w['end'] >= $s['start'] - 300 && $w['start'] <= $s['end'] + 300) { $overlap[] = $w; }
    }
    usort($overlap, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
    $s['races'] = count($overlap);
    $first = null;
    foreach ($overlap as $w) {
        if ($w['start'] >= $s['start'] - 180) { $first = $w; break; }
    }
    if ($first === null && $overlap) { $first = $overlap[0]; }
    $last = null;
    for ($i = count($overlap) - 1; $i >= 0; $i--) {
        if ($overlap[$i]['end'] <= $s['end'] + 180) { $last = $overlap[$i]; break; }
    }
    if ($last === null && $overlap) { $last = $overlap[count($overlap) - 1]; }
    $s['first'] = $first;
    $s['last'] = $last;
}
unset($s);

$html .= '<h2>Resumen de sesiones de proxy (VET)</h2>';
$html .= '<p class="small">El log está en UTC; se convierte a VET (UTC-4). Las carreras se guardan en HST y se convierten a VET (+6 h). Sesión = descargas separadas por más de 5 minutos.</p>';
if ($sessions === []) {
    $html .= '<p class="muted">Sin descargas en el log.</p>';
} else {
    $html .= '<table><tr><th>#</th><th>Proxy inicio</th><th>Proxy fin</th><th class="num">Duración</th><th class="num">Descargas</th><th class="num">Wire</th><th>Primera carrera (abierta · post · &lt;10 min)</th><th>Última carrera (post · fin ventana)</th><th class="num"># carreras</th></tr>';
    foreach ($sessions as $i => $s) {
        $dur = max(0, $s['end'] - $s['start']);
        $durTxt = sprintf('%02d:%02d', intdiv($dur, 3600), intdiv($dur % 3600, 60));
        $firstTxt = '—';
        if ($s['first']) {
            $f = $s['first'];
            $firstTxt = $h($f['label']) . ' — abierta ' . ($f['open'] ? gmdate('H:i', $f['open']) : '—') . ' · post ' . gmdate('H:i', $f['post']) . ' · &lt;10 min ' . gmdate('H:i', $f['start']);
        }
        $lastTxt = '—';
        if ($s['last']) {
            $l = $s['last'];
            $lastTxt = $h($l['label']) . ' — post ' . gmdate('H:i', $l['post']) . ' · fin ' . gmdate('H:i', $l['end']);
        }
        $html .= '<tr><td class="num">' . ($i + 1) . '</td><td>' . gmdate('d/m H:i', $s['start']) . '</td><td>' . gmdate('d/m H:i', $s['end']) . '</td><td class="num">' . $durTxt . '</td><td class="num">' . number_format($s['count']) . '</td><td class="num">' . $h($fmtMb($s['wire'])) . '</td><td>' . $firstTxt . '</td><td>' . $lastTxt . '</td><td class="num">' . $s['races'] . '</td></tr>';
    }
    $html .= '</table>';

    $firstOverall = $sessions[0];
    $html .= '<p class="small"><b>Inicio de uso del proxy:</b> ' . gmdate('d/m H:i', $firstOverall['start']) . ' (sesión 1, ' . number_format($firstOverall['count']) . ' descargas, ' . $h($fmtMb($firstOverall['wire'])) . ').</p>';

    $firstS = $sessions[0];
    foreach ($sessions as $s) {
        if ($s['first'] !== null) { $firstS = $s; break; }
    }
    $html .= '<p class="small"><b>Primera sesión con carrera:</b> el proxy empezó ' . gmdate('d/m H:i', $firstS['start']) . ' y terminó ' . gmdate('d/m H:i', $firstS['end']) . ' (' . number_format($firstS['count']) . ' descargas, ' . $h($fmtMb($firstS['wire'])) . ').';
    if ($firstS['first']) {
        $f = $firstS['first'];
        $html .= ' Primera carrera: ' . $h($f['label']) . ', abierta ' . ($f['open'] ? gmdate('H:i', $f['open']) : '—') . ', post ' . gmdate('H:i', $f['post']) . ', entró a &lt;10 min a las ' . gmdate('H:i', $f['start']) . '.';
    }
    if ($firstS['last']) {
        $l = $firstS['last'];
        $html .= ' Última: ' . $h($l['label']) . ', post ' . gmdate('H:i', $l['post']) . ', fin de ventana ' . gmdate('H:i', $l['end']) . '.';
    }
    $html .= '</p>';
}

$html .= '<h2>Carreras activas ahora</h2>';
if ($racesError !== '') {
    $html .= '<p class="err">No se pudo consultar la BD: ' . $h($racesError) . '</p>';
}
$html .= ww_race_table($racesActive, 'No hay carreras abiertas en este momento.');
$html .= '<p class="small">Horas en HST (servidor); sume +6 h para VET. Activa = est_carrera=1 o est_cierre 1/2. Confirmado por: 0 MANUAL, 1 TRACK, 2 TVG, 3 BUILDA, 4 TWINS, 5 CAPIT, 9 RACE.</p>';
$html .= '<h2>Carreras del período del log (con resultados)</h2>';
$html .= ww_race_table($racesPeriod, 'Sin carreras con resultados en el período del log.');

$html .= '<h2>Por día</h2><table><tr><th>Día</th><th class="num">Descargas</th><th class="num">Wire</th><th class="num">Descomprimido</th><th class="num">Saltos</th><th class="num">Avisos</th><th class="num">Fallos</th><th>Wire relativo</th></tr>';
foreach ($byDay as $day => $v) {
    $pct = (int)round($v['wire'] / $maxDayWire * 100);
    $html .= '<tr><td>' . $h($day) . '</td><td class="num">' . number_format($v['downloads']) . '</td><td class="num">' . $h($fmtMb($v['wire'])) . '</td><td class="num">' . $h($fmtMb($v['raw'])) . '</td><td class="num">' . number_format($v['skips']) . '</td><td class="num">' . number_format($v['avisos']) . '</td><td class="num">' . number_format($v['errors']) . '</td><td><span class="bar" style="width:' . $pct . '%"></span> <span class="small">' . $pct . '%</span></td></tr>';
}
$html .= '</table>';

$html .= '<h2>Por caller</h2><table><tr><th>Caller</th><th class="num">Descargas</th><th class="num">Wire</th><th class="num">Descomprimido</th><th class="num">% wire</th></tr>';
foreach ($byCaller as $k => $v) {
    $pct = $totalWire > 0 ? round($v['wire'] / $totalWire * 100, 1) : 0;
    $html .= '<tr><td>' . $h($k) . '</td><td class="num">' . number_format($v['downloads']) . '</td><td class="num">' . $h($fmtMb($v['wire'])) . '</td><td class="num">' . $h($fmtMb($v['raw'])) . '</td><td class="num">' . $pct . ' %</td></tr>';
}
$html .= '</table>';

$html .= '<h2>Por URL</h2><table><tr><th>URL</th><th class="num">Descargas</th><th class="num">Wire</th><th class="num">Descomprimido</th></tr>';
foreach ($byUrl as $k => $v) {
    $html .= '<tr><td><code>' . $h($k) . '</code></td><td class="num">' . number_format($v['downloads']) . '</td><td class="num">' . $h($fmtMb($v['wire'])) . '</td><td class="num">' . $h($fmtMb($v['raw'])) . '</td></tr>';
}
$html .= '</table>';

// Últimas 48 horas por hora
$hours = array_slice($byHour, -48, null, true);
$maxHour = 1;
foreach ($hours as $v) { $maxHour = max($maxHour, $v['downloads']); }
$html .= '<h2>Últimas 48 horas (por hora)</h2><table><tr><th>Hora</th><th class="num">Descargas</th><th class="num">Wire</th><th>Actividad</th></tr>';
foreach ($hours as $k => $v) {
    $pct = (int)round($v['downloads'] / $maxHour * 100);
    $html .= '<tr><td>' . $h($k) . ':00</td><td class="num">' . number_format($v['downloads']) . '</td><td class="num">' . $h($fmtMb($v['wire'])) . '</td><td><span class="bar" style="width:' . $pct . '%"></span></td></tr>';
}
$html .= '</table>';

// Top avisos
$topAvisos = [];
foreach ($events as $e) {
    if ($e['aviso']) {
        $topAvisos[$e['evento']] = ($topAvisos[$e['evento']] ?? 0) + 1;
    }
}
arsort($topAvisos);
$html .= '<h2>Avisos más frecuentes</h2><table><tr><th>Aviso</th><th class="num">Veces</th></tr>';
foreach (array_slice($topAvisos, 0, 12, true) as $k => $n) {
    $html .= '<tr><td>' . $h($k) . '</td><td class="num">' . number_format($n) . '</td></tr>';
}
$html .= '</table>';

// Últimas 40 descargas
$lastDownloads = [];
for ($i = count($events) - 1; $i >= 0 && count($lastDownloads) < 40; $i--) {
    if ($events[$i]['download']) { $lastDownloads[] = $events[$i]; }
}
$html .= '<h2>Últimas 40 descargas</h2><table><tr><th>Fecha</th><th>Caller</th><th>Vía</th><th class="num">Raw</th><th class="num">Wire</th><th class="num">Segs</th></tr>';
foreach ($lastDownloads as $e) {
    $html .= '<tr><td>' . $h($e['fecha']) . '</td><td>' . $h($e['caller']) . '</td><td>' . $h($e['via']) . '</td><td class="num">' . $h($fmtKb($e['bytes'])) . '</td><td class="num">' . $h($fmtKb($e['wire'])) . '</td><td class="num">' . $h($e['secs']) . '</td></tr>';
}
$html .= '</table>';

// Últimos 30 errores
$lastErrors = [];
for ($i = count($events) - 1; $i >= 0 && count($lastErrors) < 30; $i--) {
    if ($events[$i]['err']) { $lastErrors[] = $events[$i]; }
}
$html .= '<h2>Últimos 30 errores / warnings</h2><table><tr><th>Fecha</th><th>Nivel</th><th>Evento</th><th>Caller</th><th>Error</th></tr>';
foreach ($lastErrors as $e) {
    $html .= '<tr><td>' . $h($e['fecha']) . '</td><td class="warn">' . $h($e['nivel']) . '</td><td>' . $h($e['evento']) . '</td><td>' . $h($e['caller']) . '</td><td class="err">' . $h($e['error']) . '</td></tr>';
}
$html .= '</table>';

$html .= '<p class="small">Generado desde el log de WatchAndWager. Los bytes wire son los comprimidos transferidos por el proxy; los descomprimidos son el JSON real. Los saltos son ejecuciones del productor sin carreras en la ventana de 10 min.</p>';
$html .= '</body></html>';

$htmlFile = $outDir . '/ww_log_reporte.html';
file_put_contents($htmlFile, $html);

echo "Eventos: " . count($events) . " | Descargas: $downloads | Wire: " . $fmtMb($totalWire) . " | Saltos: $skipped | Avisos: $avisos | Fallos: $errors\n";
echo "HTML: $htmlFile\n";
echo "CSV eventos: $csvEvents\n";
echo "CSV resumen: $csvSummary\n";
