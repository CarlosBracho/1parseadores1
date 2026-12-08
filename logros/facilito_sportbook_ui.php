<?php

declare(strict_types=1);

require_once __DIR__ . '/facilito_sportbook_lib.php';

/**
 * Panel read-only de la auditoria FacilitoBet sportbook.
 * No escribe en la base de datos. Solo lee p1equipos/p2juegos para cobertura.
 */

function fs_db(): ?mysqli
{
    static $db = null;
    if ($db instanceof mysqli) {
        return $db;
    }
    global $conexionbanca;
    if (!($conexionbanca instanceof mysqli)) {
        require_once __DIR__ . '/../Connections/conexionbanca.php';
    }
    $db = isset($conexionbanca) && $conexionbanca instanceof mysqli ? $conexionbanca : null;
    return $db;
}

/** @return array<string,mixed> */
function fs_ui_snapshot(): array
{
    $path = __DIR__ . '/facilito_sportbook_games.json';
    if (!is_file($path)) {
        return [];
    }
    $tmp = json_decode((string) @file_get_contents($path), true);
    return is_array($tmp) ? $tmp : [];
}

function fs_ui_age(string $updatedUtc): string
{
    $ts = strtotime($updatedUtc . ' UTC');
    if ($ts === false) {
        return '—';
    }
    $s = max(0, time() - $ts);
    if ($s < 60) {
        return 'hace ' . $s . ' s';
    }
    if ($s < 3600) {
        return 'hace ' . (int) round($s / 60) . ' min';
    }
    if ($s < 86400) {
        return 'hace ' . (int) round($s / 3600) . ' h';
    }
    return 'hace ' . (int) round($s / 86400) . ' d';
}

/**
 * @param array<string,mixed> $snapshot
 * @return array<string,mixed>
 */
function fs_ui_coverage(array $snapshot, string $snapPath): array
{
    $games = is_array($snapshot['games'] ?? null) ? $snapshot['games'] : [];
    $empty = [
        'built_at' => time(),
        'hash' => '',
        'overall' => ['total' => count($games), 'covered' => 0, 'pct' => 0.0],
        'today' => ['total' => 0, 'covered' => 0, 'pct' => 0.0],
        'by_day' => [],
        'parley_total' => 0,
        'parley_covered' => 0,
        'parley_pct' => 0.0,
        'parley_matched' => [],
        'by_sport' => [],
        'games' => [],
        'error' => '',
        'updated' => (string) ($snapshot['updated'] ?? ''),
        'updated_utc' => (string) ($snapshot['updated_utc'] ?? ''),
        'leagues' => (int) ($snapshot['leagues'] ?? 0),
        'pages' => (int) ($snapshot['pages'] ?? 0),
        'errors' => (int) ($snapshot['errors'] ?? 0),
        'games_total' => (int) ($snapshot['games_total'] ?? count($games)),
        'v' => 4,
    ];
    if ($games === []) {
        return $empty;
    }
    $hash = md5((string) ($snapshot['updated'] ?? '') . '|' . (string) @filemtime($snapPath));
    $cachePath = __DIR__ . '/facilito_sportbook_coverage.json';
    if (is_file($cachePath)) {
        $cached = json_decode((string) @file_get_contents($cachePath), true);
        if (is_array($cached) && (int) ($cached['v'] ?? 0) === 4 && ($cached['hash'] ?? '') === $hash && (int) ($cached['built_at'] ?? 0) >= time() - 300) {
            return $cached;
        }
    }

    $db = fs_db();
    if (!($db instanceof mysqli)) {
        $empty['error'] = 'sin conexión a la base de datos';
        return $empty;
    }

    $alias = ['all' => []];
    $aliasAll = ['all' => []];
    $tokenIndex = [];
    $ia = [];
    $sql = "/* Origen: facilito_sportbook_ui.php / equipos */ SELECT Id_p1equiposp1, deportep1, nomequipop1, nom_parley, nomwinningbet, nomsella, array_mara, array_sella, array_wining FROM p1equipos";
    $res = @mysqli_query($db, $sql);
    if (!$res) {
        $res = @mysqli_query($db, "/* Origen: facilito_sportbook_ui.php / equipos fallback */ SELECT Id_p1equiposp1, deportep1, nomequipop1 FROM p1equipos");
    }
    if ($res) {
        $fields = ['nomequipop1', 'nom_parley', 'nomwinningbet', 'nomsella', 'array_mara', 'array_sella', 'array_wining'];
        while ($row = mysqli_fetch_assoc($res)) {
            $id = (int) ($row['Id_p1equiposp1'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $sport = (string) ($row['deportep1'] ?? '');
            $aliases = [];
            foreach ($fields as $field) {
                $value = (string) ($row[$field] ?? '');
                foreach (preg_split('/[,;]+/', $value) ?: [] as $part) {
                    $n = fs_norm($part);
                    if ($n !== '') {
                        $aliases[$n] = $id;
                    }
                }
                foreach (explode(',,', $value) as $part) {
                    $n = fs_norm($part);
                    if ($n !== '') {
                        $aliases[$n] = $id;
                    }
                }
            }
            foreach ($aliases as $n => $tid) {
                $alias[$sport][$n] = $tid;
                $alias['all'][$n] = $tid;
                $aliasAll[$sport][$n][] = $tid;
                $aliasAll['all'][$n][] = $tid;
                foreach (fs_tokens((string) $n) as $t) {
                    $tokenIndex[$sport][$t][$n] = $tid;
                }
            }
        }
    }

    // Alias manuales para variantes que no están en p1equipos.
    $manualAlias = [
        '1' => [
            'sodertelje kings' => 7885,
        ],
    ];
    foreach ($manualAlias as $sport => $items) {
        foreach ($items as $n => $id) {
            $alias[$sport][$n] = $id;
            $alias['all'][$n] = $id;
            $aliasAll[$sport][$n][] = $id;
            $aliasAll['all'][$n][] = $id;
            foreach (fs_tokens((string) $n) as $t) {
                $tokenIndex[$sport][$t][$n] = $id;
            }
        }
    }

    $resIa = @mysqli_query($db, "/* Origen: facilito_sportbook_ui.php / cache IA */ SELECT nombre_norm, deporte, id_p1equipo FROM ia_equipos_cache WHERE id_p1equipo > 0 AND confianza >= 0.8000 AND estado IN ('auto','aprobado')");
    if ($resIa) {
        while ($row = mysqli_fetch_assoc($resIa)) {
            $n = (string) ($row['nombre_norm'] ?? '');
            $sport = (string) ($row['deporte'] ?? '');
            $id = (int) ($row['id_p1equipo'] ?? 0);
            if ($n !== '' && $id > 0) {
                $ia[$sport][$n] = $id;
            }
        }
    }

    $times = [];
    foreach ($games as $g) {
        $ts = strtotime((string) ($g['start_hst'] ?? '') . ' UTC');
        if ($ts !== false) {
            $times[] = $ts;
        }
    }
    if ($times === []) {
        $empty['error'] = 'snapshot sin horas válidas';
        return $empty;
    }
    $from = gmdate('Y-m-d H:i:s', min($times) - 3 * 3600);
    $to = gmdate('Y-m-d H:i:s', max($times) + 3 * 3600);
    $pairs = [];
    $p2Total = 0;
    $p2Matched = [];
    $resJ = @mysqli_query($db, "/* Origen: facilito_sportbook_ui.php / p2juegos */ SELECT Id_p2juegosp2, idequipo1p2, idequipo2p2, iniciodtp2, competicionp2 FROM p2juegos WHERE iniciodtp2 BETWEEN '$from' AND '$to'");
    if ($resJ) {
        while ($row = mysqli_fetch_assoc($resJ)) {
            $p2Total++;
            $p2Id = (int) ($row['Id_p2juegosp2'] ?? 0);
            $liga = (string) ($row['competicionp2'] ?? '');
            $a = (int) ($row['idequipo1p2'] ?? 0);
            $b = (int) ($row['idequipo2p2'] ?? 0);
            $t = strtotime((string) ($row['iniciodtp2'] ?? '') . ' UTC');
            if ($a > 0 && $b > 0 && $t !== false) {
                $pairs[$a . '|' . $b][] = ['t' => $t, 'id' => $p2Id, 'liga' => $liga];
                $pairs[$b . '|' . $a][] = ['t' => $t, 'id' => $p2Id, 'liga' => $liga];
            }
        }
    }

    $match = static function (string $name, string $sport) use ($alias, $tokenIndex, $ia): int {
        $n = fs_norm($name);
        if ($n === '') {
            return 0;
        }
        if (isset($alias[$sport][$n])) {
            return (int) $alias[$sport][$n];
        }
        if (isset($ia[$sport][$n])) {
            return (int) $ia[$sport][$n];
        }
        if (isset($alias['all'][$n])) {
            return (int) $alias['all'][$n];
        }
        $tokens = fs_tokens($name);
        if ($tokens === []) {
            return 0;
        }
        $cands = [];
        foreach ($tokens as $t) {
            foreach (($tokenIndex[$sport][$t] ?? []) as $an => $id) {
                $cands[$an] = (int) $id;
            }
        }
        $best = 0.0;
        $bestId = 0;
        foreach ($cands as $an => $id) {
            similar_text($n, (string) $an, $pct);
            if ($pct > $best) {
                $best = $pct;
                $bestId = $id;
            }
        }
        return $best >= 82.0 ? $bestId : 0;
    };

    $leagueAlias = [
        'sbl' => 'suecia basketligan',
        'liga de campeones' => 'champions league',
        'eurocopa' => 'euro copa',
    ];
    $leagueOk = static function (string $a, string $b) use ($leagueAlias): bool {
        $a = fs_norm($a);
        $b = fs_norm($b);
        if ($a === '' || $b === '') {
            return true;
        }
        $a = $leagueAlias[$a] ?? $a;
        $b = $leagueAlias[$b] ?? $b;
        similar_text($a, $b, $pct);
        return $pct >= 50.0;
    };

    /** @return list<int> */
    $matchCandidates = static function (string $name, string $sport, float $minPct = 60.0, int $limit = 6) use ($aliasAll, $tokenIndex, $ia): array {
        $n = fs_norm($name);
        if ($n === '') {
            return [];
        }
        $ids = [];
        if (isset($aliasAll[$sport][$n])) {
            foreach ($aliasAll[$sport][$n] as $id) {
                $ids[(int) $id] = true;
            }
        }
        if (isset($ia[$sport][$n])) {
            $ids[(int) $ia[$sport][$n]] = true;
        }
        if (isset($aliasAll['all'][$n])) {
            foreach ($aliasAll['all'][$n] as $id) {
                $ids[(int) $id] = true;
            }
        }
        if ($ids !== []) {
            // Los IDs exactos se conservan; abajo se agregan candidatos fuzzy
            // para cubrir duplicados como Virtus/Reims.
        }
        $tokens = fs_tokens($name);
        if ($tokens !== []) {
            $cands = [];
            foreach ($tokens as $t) {
                foreach (($tokenIndex[$sport][$t] ?? []) as $an => $id) {
                    similar_text($n, (string) $an, $pct);
                    if ($pct >= $minPct) {
                        $id = (int) $id;
                        if (!isset($cands[$id]) || $pct > $cands[$id]) {
                            $cands[$id] = $pct;
                        }
                    }
                }
            }
            arsort($cands);
            foreach (array_keys($cands) as $id) {
                $ids[(int) $id] = true;
            }
        }
        return array_slice(array_keys($ids), 0, $limit);
    };

    $gameCov = [];
    $bySport = [];
    $byDay = [];
    $coveredTotal = 0;
    $todayVet = gmdate('Y-m-d', time() - 4 * 3600);
    $today = ['total' => 0, 'covered' => 0, 'pct' => 0.0];
    foreach ($games as $g) {
        $sid = (int) ($g['sport_id'] ?? 0);
        $sport = (string) ($g['p1_sport'] ?? '');
        $id1 = $match((string) ($g['team1'] ?? ''), $sport);
        $id2 = $match((string) ($g['team2'] ?? ''), $sport);
        $covered = false;
        $ts = strtotime((string) ($g['start_hst'] ?? '') . ' UTC');
        if ($id1 > 0 && $id2 > 0 && $ts !== false) {
            foreach (($pairs[$id1 . '|' . $id2] ?? []) as $row) {
                if (abs($row['t'] - $ts) <= 3 * 3600) {
                    $covered = true;
                    if ((int) $row['id'] > 0) {
                        $p2Matched[(int) $row['id']] = true;
                    }
                    break;
                }
            }
        }
        if (!$covered && $ts !== false && ($id1 > 0 || $id2 > 0)) {
            $c1 = $matchCandidates((string) ($g['team1'] ?? ''), $sport, 60.0, 6);
            $c2 = $matchCandidates((string) ($g['team2'] ?? ''), $sport, 60.0, 6);
            if ($c1 === [] && $id1 > 0) {
                $c1 = [$id1];
            }
            if ($c2 === [] && $id2 > 0) {
                $c2 = [$id2];
            }
            foreach ($c1 as $a) {
                foreach ($c2 as $b) {
                    foreach (($pairs[$a . '|' . $b] ?? []) as $row) {
                        if (abs($row['t'] - $ts) <= 3 * 3600 && $leagueOk((string) ($g['league'] ?? ''), (string) $row['liga'])) {
                            $covered = true;
                            $id1 = (int) $a;
                            $id2 = (int) $b;
                            if ((int) $row['id'] > 0) {
                                $p2Matched[(int) $row['id']] = true;
                            }
                            break 3;
                        }
                    }
                }
            }
        }
        $eid = (int) ($g['event_id'] ?? 0);
        if ($eid > 0) {
            $gameCov[$eid] = ['covered' => $covered, 'id1' => $id1, 'id2' => $id2];
        }
        if (!isset($bySport[$sid])) {
            $bySport[$sid] = ['id' => $sid, 'name' => (string) ($g['sport_name'] ?? ''), 'total' => 0, 'covered' => 0];
        }
        $bySport[$sid]['total']++;
        $day = substr((string) ($g['start_vet'] ?? ''), 0, 10);
        if ($day !== '') {
            if (!isset($byDay[$day])) {
                $byDay[$day] = ['date' => $day, 'total' => 0, 'covered' => 0];
            }
            $byDay[$day]['total']++;
            if ($day === $todayVet) {
                $today['total']++;
            }
        }
        if ($covered) {
            $bySport[$sid]['covered']++;
            $coveredTotal++;
            if ($day !== '') {
                $byDay[$day]['covered']++;
                if ($day === $todayVet) {
                    $today['covered']++;
                }
            }
        }
    }
    $total = count($games);
    $today['pct'] = $today['total'] > 0 ? $today['covered'] * 100 / $today['total'] : 0.0;
    $parleyCovered = count($p2Matched);
    $parleyPct = $p2Total > 0 ? $parleyCovered * 100 / $p2Total : 0.0;
    ksort($byDay);
    $out = [
        'built_at' => time(),
        'hash' => $hash,
        'overall' => ['total' => $total, 'covered' => $coveredTotal, 'pct' => $total > 0 ? $coveredTotal * 100 / $total : 0.0],
        'today' => $today,
        'by_day' => array_values($byDay),
        'parley_total' => $p2Total,
        'parley_covered' => $parleyCovered,
        'parley_pct' => $parleyPct,
        'parley_matched' => array_values(array_map('intval', array_keys($p2Matched))),
        'by_sport' => array_values($bySport),
        'games' => $gameCov,
        'error' => '',
        'updated' => (string) ($snapshot['updated'] ?? ''),
        'updated_utc' => (string) ($snapshot['updated_utc'] ?? ''),
        'leagues' => (int) ($snapshot['leagues'] ?? 0),
        'pages' => (int) ($snapshot['pages'] ?? 0),
        'errors' => (int) ($snapshot['errors'] ?? 0),
        'games_total' => (int) ($snapshot['games_total'] ?? $total),
        'v' => 4,
    ];
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($json)) {
        $tmp = $cachePath . '.tmp';
        if (@file_put_contents($tmp, $json) !== false && @rename($tmp, $cachePath)) {
            @chmod($cachePath, 0644);
        } else {
            @unlink($tmp);
        }
    }
    return $out;
}

function fs_panel(): void
{
    $snapshot = fs_ui_snapshot();
    $snapPath = __DIR__ . '/facilito_sportbook_games.json';
    $games = is_array($snapshot['games'] ?? null) ? $snapshot['games'] : [];
    $cov = fs_ui_coverage($snapshot, $snapPath);
    $bySport = [];
    foreach ($games as $g) {
        $sid = (int) ($g['sport_id'] ?? 0);
        if (!isset($bySport[$sid])) {
            $bySport[$sid] = ['id' => $sid, 'name' => (string) ($g['sport_name'] ?? ''), 'total' => 0];
        }
        $bySport[$sid]['total']++;
    }
    $sportCov = [];
    foreach (($cov['by_sport'] ?? []) as $row) {
        $sportCov[(int) $row['id']] = $row;
    }
    $updated = (string) ($snapshot['updated'] ?? '');
    $updatedUtc = (string) ($snapshot['updated_utc'] ?? '');
    $age = $updatedUtc !== '' ? fs_ui_age($updatedUtc) : '—';
    $overall = $cov['overall'] ?? ['total' => count($games), 'covered' => 0, 'pct' => 0.0];
    $parleyTotal = (int) ($cov['parley_total'] ?? 0);
    $covError = (string) ($cov['error'] ?? '');
    ?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>FacilitoBet · auditoría sportbook</title>
<style>
    :root { color-scheme: dark; }
    body { margin:0; font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif; background:#0b1220; color:#e6edf7; }
    .wrap { max-width:1220px; margin:0 auto; padding:22px 16px 40px; }
    h1 { font-size:20px; margin:0 0 3px; }
    .sub { color:#8ba0bd; font-size:12px; margin-bottom:14px; }
    .cards { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:9px; margin:12px 0 16px; }
    .card { background:#121c2e; border:1px solid #1f2d45; border-radius:11px; padding:10px 12px; }
    .card .l { color:#8ba0bd; font-size:10px; text-transform:uppercase; letter-spacing:.7px; }
    .card .v { font-size:18px; font-weight:700; margin-top:3px; }
    .card .s { color:#8ba0bd; font-size:11px; margin-top:3px; }
    .ok { color:#4ade80; } .warn { color:#fbbf24; } .bad { color:#f87171; } .muted { color:#8ba0bd; }
    .tools { display:flex; flex-wrap:wrap; gap:7px; align-items:center; margin:10px 0; }
    input[type="search"], select { background:#101a2b; border:1px solid #1f2d45; color:#e6edf7; border-radius:8px; padding:7px 10px; font-size:12px; }
    input[type="search"] { flex:1 1 260px; min-width:200px; }
    .count { color:#8ba0bd; font-size:11px; margin-left:auto; }
    .scroll { max-height:640px; overflow:auto; border:1px solid #1f2d45; border-radius:11px; }
    table { width:100%; border-collapse:collapse; background:#121c2e; }
    th, td { padding:6px 8px; text-align:left; font-size:11px; border-bottom:1px solid #1b2940; vertical-align:top; }
    th { position:sticky; top:0; background:#16233a; color:#8ba0bd; font-size:10px; text-transform:uppercase; letter-spacing:.5px; z-index:1; }
    tr:last-child td { border-bottom:0; }
    tr[hidden] { display:none; }
    .pill { display:inline-block; padding:1px 7px; border-radius:999px; font-size:10px; font-weight:700; border:1px solid; }
    .pill-on { background:#0f2a1a; color:#4ade80; border-color:#1d4b31; }
    .pill-off { background:#3a1a1a; color:#f87171; border-color:#6b2f2f; }
    .pill-mid { background:#2a2410; color:#fbbf24; border-color:#6b5a1d; }
    a { color:#60a5fa; text-decoration:none; } a:hover { text-decoration:underline; }
    .note { color:#8ba0bd; font-size:11px; line-height:1.55; margin-top:10px; }
    .note b { color:#cfe0f7; }
    code { background:#0a1120; border:1px solid #1c2a42; padding:1px 5px; border-radius:5px; font-size:10px; }
</style>
</head>
<body>
<div class="wrap">
    <h1>FacilitoBet · auditoría sportbook</h1>
    <div class="sub">Fuente pública Altenar · solo lectura · no escribe en la base de datos</div>

    <?php if ($games === []): ?>
        <div class="card" style="max-width:820px">
            Sin snapshot disponible. Ejecuta <a href="facilito_sportbook.php?run=1">la corrida manual</a> o espera el timer de systemd.
        </div>
    <?php else: ?>
        <div class="cards">
            <div class="card"><div class="l">Última corrida</div><div class="v"><?= fs_h($updated) ?></div><div class="s"><?= fs_h($age) ?> · VET</div></div>
            <div class="card"><div class="l">Juegos</div><div class="v"><?= number_format(count($games)) ?></div><div class="s"><?= (int) ($snapshot['leagues'] ?? 0) ?> ligas · <?= (int) ($snapshot['pages'] ?? 0) ?> páginas</div></div>
            <div class="card"><div class="l">Ya en Parley</div><div class="v <?= ((float) ($overall['pct'] ?? 0)) >= 50 ? 'ok' : (((float) ($overall['pct'] ?? 0)) >= 20 ? 'warn' : 'bad') ?>"><?= number_format((float) ($overall['pct'] ?? 0), 1) ?>%</div><div class="s"><?= (int) ($overall['covered'] ?? 0) ?>/<?= (int) ($overall['total'] ?? 0) ?></div></div>
            <div class="card"><div class="l">Parley en ventana</div><div class="v"><?= number_format($parleyTotal) ?></div><div class="s">juegos en p2juegos</div></div>
            <div class="card"><div class="l">Ventana</div><div class="v"><?= (int) ($snapshot['window_days'] ?? 0) ?> días</div><div class="s"><?= (int) ($snapshot['api_events'] ?? 0) ?> eventos API</div></div>
            <div class="card"><div class="l">Errores</div><div class="v <?= ((int) ($snapshot['errors'] ?? 0)) > 0 ? 'bad' : 'ok' ?>"><?= (int) ($snapshot['errors'] ?? 0) ?></div><div class="s"><?= fs_h((string) ($snapshot['source'] ?? '')) ?></div></div>
        </div>

        <?php if ($covError !== ''): ?>
            <div class="card bad" style="margin-bottom:12px">Cobertura no calculada: <?= fs_h($covError) ?></div>
        <?php endif; ?>

        <div class="tools">
            <select id="fs-sport">
                <option value="">Todos los deportes</option>
                <?php foreach ($bySport as $sid => $s): $c = $sportCov[$sid] ?? null; ?>
                    <option value="<?= (int) $sid ?>"><?= fs_h($s['name']) ?> (<?= (int) ($c['covered'] ?? 0) ?>/<?= (int) ($c['total'] ?? $s['total']) ?>)</option>
                <?php endforeach; ?>
            </select>
            <select id="fs-cov">
                <option value="">Todos</option>
                <option value="1">Cubiertos</option>
                <option value="0">No cubiertos</option>
            </select>
            <input type="search" id="fs-q" placeholder="Buscar equipo, liga o país…" autocomplete="off">
            <span class="count" id="fs-count"><?= number_format(count($games)) ?> juegos</span>
        </div>

        <div class="scroll">
        <table>
            <thead>
                <tr>
                    <th>Hora VET</th>
                    <th>Deporte</th>
                    <th>Liga</th>
                    <th>País</th>
                    <th>Equipo 1</th>
                    <th>Equipo 2</th>
                    <th>Cobertura</th>
                    <th>Evento</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($games as $g): ?>
                <?php
                    $eid = (int) ($g['event_id'] ?? 0);
                    $gc = $cov['games'][$eid] ?? null;
                    $covered = is_array($gc) ? (bool) ($gc['covered'] ?? false) : false;
                    $mapped = is_array($gc) && ((int) ($gc['id1'] ?? 0) > 0) && ((int) ($gc['id2'] ?? 0) > 0);
                    $search = strtolower(implode(' ', [
                        (string) ($g['team1'] ?? ''),
                        (string) ($g['team2'] ?? ''),
                        (string) ($g['league'] ?? ''),
                        (string) ($g['country'] ?? ''),
                        (string) ($g['sport_name'] ?? ''),
                    ]));
                ?>
                <tr data-sport="<?= (int) ($g['sport_id'] ?? 0) ?>" data-covered="<?= $covered ? '1' : '0' ?>" data-q="<?= fs_h($search) ?>">
                    <td><b><?= fs_h((string) ($g['start_vet'] ?? '')) ?></b></td>
                    <td><?= fs_h((string) ($g['sport_name'] ?? '')) ?></td>
                    <td><?= fs_h((string) ($g['league'] ?? '')) ?></td>
                    <td><?= fs_h((string) ($g['country'] ?? '')) ?></td>
                    <td><?= fs_h((string) ($g['team1'] ?? '')) ?></td>
                    <td><?= fs_h((string) ($g['team2'] ?? '')) ?></td>
                    <td>
                        <?php if ($covered): ?>
                            <span class="pill pill-on">Sí</span>
                        <?php elseif ($mapped): ?>
                            <span class="pill pill-off">No</span>
                        <?php else: ?>
                            <span class="pill pill-mid">Sin mapeo</span>
                        <?php endif; ?>
                    </td>
                    <td class="muted">#<?= (int) $eid ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <div class="note">
            <b>Cobertura</b>: busca el par de equipos en <code>p2juegos</code> con tolerancia de ±3 h.
            “Sin mapeo” significa que el nombre de Altenar no se pudo asociar a <code>p1equipos</code>.
            La IA no se ejecuta desde este panel.
            <br>Facilito: <b><?= number_format(count($games)) ?></b> juegos · Parley: <b><?= number_format($parleyTotal) ?></b> · coinciden: <b><?= (int) ($overall['covered'] ?? 0) ?></b>.
            <br>Snapshot: <a href="facilito_sportbook_games.json" target="_blank" rel="noopener">JSON</a> ·
            <a href="facilito_sportbook.php?run=1">Ejecutar corrida manual</a>
        </div>
    <?php endif; ?>
</div>
<script>
(function () {
    var sport = document.getElementById('fs-sport');
    var cov = document.getElementById('fs-cov');
    var q = document.getElementById('fs-q');
    var count = document.getElementById('fs-count');
    var rows = Array.prototype.slice.call(document.querySelectorAll('tbody tr[data-sport]'));
    if (!sport || !cov || !q) return;
    function aplicar() {
        var s = sport.value;
        var c = cov.value;
        var t = (q.value || '').toLowerCase().trim();
        var n = 0;
        rows.forEach(function (r) {
            var ok = (s === '' || r.getAttribute('data-sport') === s)
                && (c === '' || r.getAttribute('data-covered') === c)
                && (t === '' || (r.getAttribute('data-q') || '').indexOf(t) !== -1);
            r.hidden = !ok;
            if (ok) n++;
        });
        if (count) count.textContent = n + ' juegos';
    }
    sport.addEventListener('change', aplicar);
    cov.addEventListener('change', aplicar);
    q.addEventListener('input', aplicar);
})();
</script>
</body>
</html>
    <?php
}
