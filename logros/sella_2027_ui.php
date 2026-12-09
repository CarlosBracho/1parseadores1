<?php

declare(strict_types=1);

/**
 * Interfaz y utilidades de Sella 2027.
 *
 * - Panel web con pestañas por deporte y los juegos de la última corrida.
 * - Log diario con retención de 7 días.
 * - Snapshot JSON de los juegos vistos/guardados.
 *
 * Se carga desde logros_sella_2027.php.
 */

function sella27_h(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function sella27_sport_name(int $code): string
{
    return match ($code) {
        0 => 'Béisbol',
        1 => 'Baloncesto',
        2 => 'Fútbol',
        3 => 'Tenis',
        4 => 'Fútbol Americano',
        5 => 'Hockey',
        default => 'Otros',
    };
}

/** Hora de Venezuela como texto (la BD/servidor está en HST). */
function sella27_vet_now(): string
{
    return gmdate('Y-m-d H:i:s', time() + 6 * 3600);
}

function sella27_log(string $level, string $msg, array $ctx = []): void
{
    $dir = __DIR__;
    $stamp = time() + 6 * 3600;
    $file = $dir . '/sella_2027-' . gmdate('Y-m-d', $stamp) . '.log';
    $line = json_encode([
        'ts' => gmdate('Y-m-d H:i:s', $stamp),
        'level' => $level,
        'msg' => $msg,
        'ctx' => $ctx,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($line)) {
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    // Retención: solo los últimos 7 días.
    static $pruned = false;
    if (!$pruned) {
        $pruned = true;
        $limit = gmdate('Y-m-d', $stamp - 7 * 86400);
        foreach (glob($dir . '/sella_2027-*.log') ?: [] as $old) {
            if (preg_match('/sella_2027-(\d{4}-\d{2}-\d{2})\.log$/', $old, $m) && $m[1] < $limit) {
                @unlink($old);
            }
        }
    }
}

/** @param list<array<string,mixed>> $games */
function sella27_write_snapshot(array $games, int $leagues, int $errors, string $started): void
{
    $cfg = sella27_cfg();
    $path = __DIR__ . '/sella_2027_games.json';
    $data = [
        'updated' => sella27_vet_now(),
        'started' => $started,
        'base' => (string) ($cfg['base'] ?? ''),
        'readonly' => !empty($cfg['readonly']),
        'leagues' => $leagues,
        'errors' => $errors,
        'games' => $games,
    ];
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return;
    }
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $json) !== false) {
        @rename($tmp, $path);
        @chmod($path, 0644);

        // Archivo diario: permite comparar "ayer" en el panel de parseadores1.
        $vetDate = gmdate('Y-m-d', time() - 4 * 3600);
        $archive = __DIR__ . '/sella_2027_games-' . $vetDate . '.json';
        $archiveGames = [];
        if (is_file($archive)) {
            $prev = json_decode((string) @file_get_contents($archive), true);
            if (is_array($prev) && is_array($prev['games'] ?? null)) {
                $archiveGames = $prev['games'];
            }
        }
        // Une las corridas del día: los juegos que ya empezaron no se pierden al final del día.
        $seen = [];
        $merged = [];
        foreach (array_merge($archiveGames, $games) as $g) {
            if (!is_array($g)) {
                continue;
            }
            $key = implode('|', [
                (string) ($g['deporte'] ?? ''),
                (string) ($g['liga'] ?? ''),
                (string) ($g['equipo1'] ?? ''),
                (string) ($g['equipo2'] ?? ''),
                (string) ($g['time'] ?? ''),
            ]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $g;
        }
        $archiveData = $data;
        $archiveData['games'] = $merged;
        $archiveJson = json_encode($archiveData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($archiveJson) && @file_put_contents($archive, $archiveJson) !== false) {
            @chmod($archive, 0644);
        }
        $limit = gmdate('Y-m-d', time() - 4 * 3600 - 14 * 86400);
        foreach (glob(__DIR__ . '/sella_2027_games-*.json') ?: [] as $old) {
            if (preg_match('/sella_2027_games-(\d{4}-\d{2}-\d{2})\.json$/', $old, $m) && $m[1] < $limit) {
                @unlink($old);
            }
        }

        // Historial append-only de cuotas FT/HT: guarda cada cambio sin borrar los anteriores.
        sella27_write_odds_history($games);
    }
}

/** @param list<array<string,mixed>> $games */
function sella27_write_odds_history(array $games): void
{
    $vetDate = gmdate('Y-m-d', time() - 4 * 3600);
    $historyPath = __DIR__ . '/sella_2027_odds-' . $vetDate . '.jsonl';
    $latestPath = __DIR__ . '/sella_2027_odds_latest-' . $vetDate . '.json';
    $latest = [];
    if (is_file($latestPath)) {
        $prev = json_decode((string) @file_get_contents($latestPath), true);
        if (is_array($prev)) {
            $latest = $prev;
        }
    }

    $nowUtc = gmdate('Y-m-d\TH:i:s\Z');
    $nowVet = gmdate('Y-m-d H:i:s', time() - 4 * 3600);
    $lines = [];
    foreach ($games as $g) {
        if (!is_array($g)) {
            continue;
        }
        $gameKey = implode('|', [
            (string) ($g['deporte'] ?? ''),
            (string) ($g['liga'] ?? ''),
            (string) ($g['equipo1'] ?? ''),
            (string) ($g['equipo2'] ?? ''),
            (string) ($g['time'] ?? ''),
        ]);
        $odds = $g['odds_full'] ?? null;
        if (!is_array($odds)) {
            $odds = ['FT' => is_array($g['odds'] ?? null) ? $g['odds'] : []];
        }
        $periods = (isset($odds['FT']) || isset($odds['HT']))
            ? [
                'FT' => is_array($odds['FT'] ?? null) ? $odds['FT'] : [],
                'HT' => is_array($odds['HT'] ?? null) ? $odds['HT'] : [],
            ]
            : ['FT' => $odds];

        foreach ($periods as $period => $markets) {
            if (!is_array($markets)) {
                continue;
            }
            foreach ($markets as $market => $val) {
                if (!is_array($val)) {
                    continue;
                }
                $odd = $val['odd'] ?? '';
                $oddA = $val['odd_a'] ?? '';
                $factor = $val['factor'] ?? '';
                $outcome = $val['outcome_id'] ?? '';
                if ((string) $odd === '' && (string) $oddA === '' && (string) $factor === '') {
                    continue;
                }
                $sig = (string) $odd . '|' . (string) $oddA . '|' . (string) $factor . '|' . (string) $outcome;
                $mapKey = sha1($gameKey) . '|' . $period . '|' . (string) $market;
                if (isset($latest[$mapKey]) && $latest[$mapKey] === $sig) {
                    continue;
                }
                $latest[$mapKey] = $sig;
                $line = json_encode([
                    'ts' => $nowUtc,
                    'ts_vet' => $nowVet,
                    'deporte' => (string) ($g['deporte'] ?? ''),
                    'deporte_nombre' => (string) ($g['deporte_nombre'] ?? ''),
                    'liga' => (string) ($g['liga'] ?? ''),
                    'equipo1' => (string) ($g['equipo1'] ?? ''),
                    'equipo2' => (string) ($g['equipo2'] ?? ''),
                    'time' => (string) ($g['time'] ?? ''),
                    'period' => (string) $period,
                    'market' => (string) $market,
                    'odd' => $odd,
                    'odd_a' => $oddA,
                    'factor' => $factor,
                    'outcome_id' => $outcome,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($line)) {
                    $lines[] = $line;
                }
            }
        }
    }

    if ($lines !== []) {
        $payload = implode("\n", $lines) . "\n";
        if (@file_put_contents($historyPath, $payload, FILE_APPEND | LOCK_EX) !== false) {
            @chmod($historyPath, 0644);
        }
    }

    $latestJson = json_encode($latest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($latestJson)) {
        $tmp = $latestPath . '.tmp';
        if (@file_put_contents($tmp, $latestJson) !== false && @rename($tmp, $latestPath)) {
            @chmod($latestPath, 0644);
        } else {
            @unlink($tmp);
        }
    }

    $limit = gmdate('Y-m-d', time() - 4 * 3600 - 14 * 86400);
    $oldFiles = array_merge(
        glob(__DIR__ . '/sella_2027_odds-*.jsonl') ?: [],
        glob(__DIR__ . '/sella_2027_odds_latest-*.json') ?: []
    );
    foreach ($oldFiles as $old) {
        if (preg_match('/sella_2027_odds(?:_latest)?-(\d{4}-\d{2}-\d{2})\.(?:jsonl|json)$/', $old, $m) && $m[1] < $limit) {
            @unlink($old);
        }
    }
}

function sella27_panel(): void
{
    $cfg = sella27_cfg();
    $sess = sella27_session();

    $snapshotPath = __DIR__ . '/sella_2027_games.json';
    $snapshot = null;
    if (is_file($snapshotPath)) {
        $tmp = json_decode((string) @file_get_contents($snapshotPath), true);
        if (is_array($tmp)) {
            $snapshot = $tmp;
        }
    }
    $games = is_array($snapshot['games'] ?? null) ? $snapshot['games'] : [];

    $bySport = [];
    foreach ($games as $g) {
        if (!is_array($g)) {
            continue;
        }
        $code = (int) ($g['deporte'] ?? -1);
        $name = (string) ($g['deporte_nombre'] ?? sella27_sport_name($code));
        $bySport[$code]['name'] = $name;
        $bySport[$code]['games'][] = $g;
    }
    // Agregar también los deportes configurados aunque no tengan juegos en la última corrida.
    global $conexionbanca;
    if (isset($conexionbanca) && $conexionbanca instanceof mysqli) {
        $res = @mysqli_query($conexionbanca, "/* Origen: sella_2027_ui.php / deportes configurados */ SELECT parseo_sella, parseo_activo FROM opciones_parley WHERE id_opcionp=3 LIMIT 1");
        if ($res) {
            $row = mysqli_fetch_assoc($res);
            if (is_array($row)) {
                $links = (string) ($row['parseo_sella'] ?? '') . ' ' . (string) ($row['parseo_activo'] ?? '');
                if (preg_match_all('/\*(\d+)-/', $links, $m)) {
                    foreach (array_unique($m[1]) as $code) {
                        $code = (int) $code;
                        if (!isset($bySport[$code])) {
                            $bySport[$code] = ['name' => sella27_sport_name($code), 'games' => []];
                        }
                    }
                }
            }
        }
    }
    ksort($bySport);
    foreach ($bySport as &$sp) {
        usort($sp['games'], static function (array $a, array $b): int {
            return [(string) ($a['time'] ?? ''), (string) ($a['equipo1'] ?? '')] <=> [(string) ($b['time'] ?? ''), (string) ($b['equipo1'] ?? '')];
        });
    }
    unset($sp);

    $cookieNames = [];
    foreach (explode(';', $sess['cookie']) as $part) {
        $kv = explode('=', trim($part), 2);
        if ($kv[0] !== '') {
            $cookieNames[] = $kv[0];
        }
    }

    $sessionJson = null;
    $cookieFile = (string) ($cfg['cookie_file'] ?? '');
    if ($cookieFile !== '' && is_file($cookieFile)) {
        $tmp = json_decode((string) @file_get_contents($cookieFile), true);
        if (is_array($tmp)) {
            $sessionJson = $tmp;
        }
    }

    $logFiles = glob(__DIR__ . '/sella_2027-*.log') ?: [];
    rsort($logFiles);
    $logLines = [];
    foreach (array_slice($logFiles, 0, 7) as $file) {
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $j = json_decode($line, true);
            if (is_array($j)) {
                $logLines[] = ($j['ts'] ?? '') . ' [' . ($j['level'] ?? '') . '] '
                    . ($j['msg'] ?? '') . ' '
                    . json_encode($j['ctx'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $logLines[] = $line;
            }
        }
    }
    $logLines = array_slice($logLines, -300);

    // Historial append-only de cuotas FT/HT del día (últimos 500 cambios).
    $oddsHistory = [];
    $oddsHistoryPath = __DIR__ . '/sella_2027_odds-' . gmdate('Y-m-d', time() - 4 * 3600) . '.jsonl';
    if (is_file($oddsHistoryPath)) {
        $histLines = @file($oddsHistoryPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach (array_slice($histLines, -500) as $line) {
            $j = json_decode($line, true);
            if (is_array($j)) {
                $oddsHistory[] = $j;
            }
        }
        $oddsHistory = array_reverse($oddsHistory);
    }

    $totalGames = count($games);
    $sportsCount = count($bySport);
    $firstTab = 'log';
    foreach ($bySport as $code => $sp) {
        if ($sp['games'] !== []) {
            $firstTab = 'sport-' . $code;
            break;
        }
    }
    if ($firstTab === 'log' && $sportsCount > 0) {
        $firstTab = 'sport-' . array_key_first($bySport);
    }
    $updated = (string) ($snapshot['updated'] ?? '');
    $readonly = !empty($cfg['readonly']);
    $errors = (int) ($snapshot['errors'] ?? 0);

    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sella 2027 · juegos guardados</title>
<style>
    :root { color-scheme: dark; }
    body { margin: 0; font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; background: #0b1220; color: #e6edf7; }
    .wrap { max-width: 1180px; margin: 0 auto; padding: 22px 16px 40px; }
    h1 { font-size: 21px; margin: 0 0 3px; }
    .sub { color: #8ba0bd; font-size: 12px; margin-bottom: 12px; }
    .actions { display: flex; flex-wrap: wrap; gap: 7px; margin: 10px 0 14px; }
    .btn { display: inline-block; background: #1d4ed8; color: #fff; text-decoration: none; border-radius: 8px; padding: 8px 12px; font-size: 12px; font-weight: 700; }
    .btn.sec { background: #101a2b; border: 1px solid #1f2d45; color: #cfe0f7; }
    .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 9px; margin: 10px 0 16px; }
    .card { background: #121c2e; border: 1px solid #1f2d45; border-radius: 11px; padding: 10px 12px; }
    .card .l { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .7px; }
    .card .v { font-size: 18px; font-weight: 700; margin-top: 3px; }
    .card .s { color: #8ba0bd; font-size: 10px; margin-top: 3px; }
    .tabs { display: flex; flex-wrap: wrap; gap: 6px; margin: 16px 0 10px; border-bottom: 1px solid #1f2d45; }
    .tab-btn { background: #101a2b; border: 1px solid #1f2d45; border-bottom: 0; color: #8ba0bd; border-radius: 9px 9px 0 0; padding: 8px 12px; font-size: 12px; font-weight: 700; cursor: pointer; }
    .tab-btn:hover { color: #cfe0f7; }
    .tab-btn.active { background: #121c2e; color: #e6edf7; border-color: #2c3f5e; }
    .tab-panel[hidden] { display: none; }
    table { width: 100%; border-collapse: collapse; background: #121c2e; border: 1px solid #1f2d45; border-radius: 11px; overflow: hidden; }
    th, td { padding: 7px 9px; text-align: left; font-size: 12px; border-bottom: 1px solid #1b2940; vertical-align: top; }
    th { color: #8ba0bd; font-size: 10px; text-transform: uppercase; letter-spacing: .5px; }
    tr:last-child td { border-bottom: 0; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .ok { color: #4ade80; } .bad { color: #f87171; } .warn { color: #fbbf24; } .muted { color: #8ba0bd; }
    .scroll { overflow-x: auto; }
    .note { color: #8ba0bd; font-size: 12px; line-height: 1.55; margin: 10px 0; }
    .note a { color: #60a5fa; }
    pre { background: #0a1120; border: 1px solid #1c2a42; border-radius: 10px; padding: 12px; font-size: 11px; line-height: 1.55; white-space: pre-wrap; word-break: break-word; color: #cfe0f7; max-height: 560px; overflow: auto; }
    .pill { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 10px; font-weight: 700; text-transform: uppercase; border: 1px solid; }
    .pill-on { background: #0f2a1a; color: #4ade80; border-color: #1d4b31; }
    .pill-off { background: #3a1a1a; color: #f87171; border-color: #6b2f2f; }
</style>
</head>
<body>
<div class="wrap">
    <h1>Sella 2027 · juegos guardados</h1>
    <div class="sub">
        Última corrida: <b><?= sella27_h($updated !== '' ? $updated : 'sin datos') ?></b> VET ·
        <b><?= (int) ($snapshot['leagues'] ?? 0) ?></b> ligas ·
        <b><?= (int) $totalGames ?></b> juegos ·
        <span class="pill <?= $readonly ? 'pill-on' : 'pill-off' ?>"><?= $readonly ? 'solo lectura' : 'escritura' ?></span> ·
        sesión: <?= $sessionJson ? sella27_h((string) ($sessionJson['exported_at'] ?? 'exportada')) : 'sin sesión' ?>
    </div>

    <div class="actions">
        <a class="btn" href="/logros/logros_sella_2027.php" onclick="return confirm('¿Ejecutar el scraper ahora? Puede tardar ~1 minuto.');">Ejecutar ahora</a>
        <a class="btn sec" href="/logros/logros_sella_2027.php?diag=1">Diagnóstico</a>
        <a class="btn sec" href="/generador_logros_revision.php">Panel general</a>
    </div>

    <div class="cards">
        <div class="card"><div class="l">Juegos</div><div class="v"><?= number_format($totalGames) ?></div></div>
        <div class="card"><div class="l">Deportes</div><div class="v"><?= (int) $sportsCount ?></div></div>
        <div class="card"><div class="l">Ligas</div><div class="v"><?= number_format((int) ($snapshot['leagues'] ?? 0)) ?></div></div>
        <div class="card"><div class="l">Errores</div><div class="v <?= $errors > 0 ? 'bad' : 'ok' ?>"><?= (int) $errors ?></div></div>
        <div class="card"><div class="l">Sesión</div><div class="v" style="font-size:14px"><?= $sessionJson ? count($cookieNames) . ' cookies' : 'sin sesión' ?></div><div class="s"><?= sella27_h((string) ($sessionJson['source'] ?? '')) ?></div></div>
    </div>

    <div class="tabs">
        <?php foreach ($bySport as $code => $sp): ?>
            <button type="button" class="tab-btn <?= 'sport-' . $code === $firstTab ? 'active' : '' ?>" data-tab="sport-<?= (int) $code ?>">
                <?= sella27_h($sp['name']) ?> (<?= count($sp['games']) ?>)
            </button>
        <?php endforeach; ?>
        <button type="button" class="tab-btn <?= $firstTab === 'log' ? 'active' : '' ?>" data-tab="log">Log (7 días) (<?= count($logLines) ?>)</button>
        <button type="button" class="tab-btn <?= $firstTab === 'odds' ? 'active' : '' ?>" data-tab="odds">Cuotas FT/HT (<?= count($oddsHistory) ?>)</button>
    </div>

    <?php if ($bySport === []): ?>
        <div class="note">No hay juegos guardados todavía. Ejecuta <a href="/logros/logros_sella_2027.php">Ejecutar ahora</a> o el runner local de pc01.</div>
    <?php endif; ?>

    <?php foreach ($bySport as $code => $sp): ?>
        <div class="tab-panel" id="tab-sport-<?= (int) $code ?>" <?= 'sport-' . $code === $firstTab ? '' : 'hidden' ?>>
            <div class="scroll">
            <table>
                <tr>
                    <th>Liga</th><th>Local</th><th>Visitante</th><th>Hora (VET)</th>
                    <th class="num">ML 1 / 2</th><th class="num">Alta / Baja</th><th class="num">Empate</th>
                </tr>
                <?php if ($sp['games'] === []): ?>
                    <tr><td colspan="7" class="muted">Sin juegos en la última corrida.</td></tr>
                <?php endif; ?>
                <?php foreach ($sp['games'] as $g): ?>
                    <?php
                    $liga = (string) ($g['liga'] ?? '');
                    $liga = preg_replace('#^/\d+/#', '', $liga) ?? $liga;
                    $liga = str_replace(['%20', '^%^'], ' ', $liga);
                    $liga = trim($liga, " /");
                    $odds = is_array($g['odds'] ?? null) ? $g['odds'] : [];
                    $ml1 = $odds['1']['odd'] ?? '';
                    $ml2 = $odds['2']['odd'] ?? '';
                    $alta = $odds['5']['odd'] ?? '';
                    $baja = $odds['6']['odd'] ?? '';
                    $emp = $odds['7']['odd'] ?? '';
                    ?>
                    <tr>
                        <td class="muted"><?= sella27_h($liga) ?></td>
                        <td><b><?= sella27_h((string) ($g['equipo1'] ?? '')) ?></b></td>
                        <td><b><?= sella27_h((string) ($g['equipo2'] ?? '')) ?></b></td>
                        <td class="muted"><?= sella27_h((string) ($g['time'] ?? '—')) ?></td>
                        <td class="num"><?= $ml1 !== '' ? sella27_h((string) $ml1) . ' / ' . sella27_h((string) $ml2) : '—' ?></td>
                        <td class="num"><?= $alta !== '' || $baja !== '' ? sella27_h((string) $alta) . ' / ' . sella27_h((string) $baja) : '—' ?></td>
                        <td class="num"><?= $emp !== '' ? sella27_h((string) $emp) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="tab-panel" id="tab-log" <?= $firstTab === 'log' ? '' : 'hidden' ?>>
        <div class="note">Se conservan los últimos <b>7 días</b>. Aquí se muestran las últimas 300 líneas.</div>
        <pre><?= sella27_h(implode("\n", $logLines)) ?></pre>
    </div>

    <div class="tab-panel" id="tab-odds" hidden>
        <div class="note">Últimos 500 cambios de cuotas <b>FT/HT</b> del día. Se guarda el valor nuevo sin borrar los anteriores.</div>
        <div class="scroll">
        <table>
            <tr>
                <th>Hora VET</th><th>Periodo</th><th>Mercado</th><th>Juego</th>
                <th>Hora juego</th><th class="num">Cuota</th><th class="num">Decimal</th>
            </tr>
            <?php if ($oddsHistory === []): ?>
                <tr><td colspan="7" class="muted">Sin cambios de cuotas guardados todavía.</td></tr>
            <?php endif; ?>
            <?php foreach ($oddsHistory as $h): ?>
                <tr>
                    <td class="muted"><?= sella27_h((string) ($h['ts_vet'] ?? '')) ?></td>
                    <td><?= sella27_h((string) ($h['period'] ?? '')) ?></td>
                    <td><?= sella27_h((string) ($h['market'] ?? '')) ?></td>
                    <td><b><?= sella27_h((string) ($h['equipo1'] ?? '')) ?></b> vs <b><?= sella27_h((string) ($h['equipo2'] ?? '')) ?></b></td>
                    <td class="muted"><?= sella27_h((string) ($h['time'] ?? '')) ?></td>
                    <td class="num"><?= sella27_h((string) ($h['odd'] ?? '')) ?></td>
                    <td class="num"><?= sella27_h((string) ($h['odd_a'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </div>
</div>
<script>
(function () {
    var botones = Array.prototype.slice.call(document.querySelectorAll('.tab-btn'));
    var paneles = Array.prototype.slice.call(document.querySelectorAll('.tab-panel'));
    function activar(id) {
        botones.forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === id); });
        paneles.forEach(function (p) { p.hidden = p.id !== 'tab-' + id; });
    }
    botones.forEach(function (b) {
        b.addEventListener('click', function () {
            var id = b.getAttribute('data-tab');
            activar(id);
            if (history.replaceState) { history.replaceState(null, '', '#' + id); } else { location.hash = id; }
        });
    });
    var hash = (location.hash || '').replace('#', '');
    if (hash && document.getElementById('tab-' + hash)) {
        activar(hash);
    }
})();
</script>
</body>
</html>
    <?php
}
