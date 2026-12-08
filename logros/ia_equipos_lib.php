<?php

declare(strict_types=1);

/**
 * Utilidades compartidas para el cruce de equipos Sella/Parley y la caché de IA.
 *
 * El panel de revisión y la herramienta de IA del admin usan estas funciones.
 * Ninguna de estas funciones llama a la IA: solo leen el snapshot, la caché y p2juegos.
 */

/** Normaliza un nombre de equipo para compararlo entre fuentes. */
function gl_norm_equipo(?string $s): string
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

/**
 * Índice de equipos por deporte: alias normalizado => Id_p1equiposp1.
 * Incluye los nombres resueltos por IA (auto/aprobado) para que el panel los use.
 *
 * @return array<string, array<string, int>>
 */
function gl_equipos_alias(callable $qa): array
{
    $teams = ['all' => [], 'ia' => [], 'ids' => ['all' => []]];
    $rows = $qa("/* Origen: ia_equipos_lib.php / alias de equipos */ SELECT Id_p1equiposp1, nomequipop1, deportep1, array_sella, nomsella FROM p1equipos");
    foreach ($rows as $row) {
        $id = (int) ($row['Id_p1equiposp1'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $sport = (string) ($row['deportep1'] ?? '');
        $aliases = [];
        foreach ([$row['nomequipop1'] ?? '', $row['nomsella'] ?? ''] as $value) {
            foreach (preg_split('/[,;]+/', (string) $value) ?: [] as $alias) {
                $n = gl_norm_equipo($alias);
                if ($n !== '') {
                    $aliases[$n] = $id;
                }
            }
        }
        foreach (explode(',,', (string) ($row['array_sella'] ?? '')) as $alias) {
            $n = gl_norm_equipo($alias);
            if ($n !== '') {
                $aliases[$n] = $id;
            }
        }
        foreach ($aliases as $n => $tid) {
            $teams[$sport][$n] = $tid;
            $teams['all'][$n] = $tid;
            $teams['ids'][$sport][$n][] = $tid;
            $teams['ids']['all'][$n][] = $tid;
        }
    }

    $cache = $qa("/* Origen: ia_equipos_lib.php / cache IA */ SELECT nombre_norm, deporte, id_p1equipo FROM ia_equipos_cache WHERE id_p1equipo > 0 AND confianza >= 0.8000 AND estado IN ('auto','aprobado')");
    foreach ($cache as $row) {
        $n = (string) ($row['nombre_norm'] ?? '');
        $sport = (string) ($row['deporte'] ?? '');
        $id = (int) ($row['id_p1equipo'] ?? 0);
        if ($n !== '' && $id > 0) {
            $teams['ia'][$sport][$n] = $id;
            $teams['ids'][$sport][$n][] = $id;
            $teams['ids']['all'][$n][] = $id;
        }
    }

    return $teams;
}

/**
 * Busca un equipo por nombre dentro de su deporte.
 *
 * @param array<string, array<string, int>> $teams
 * @return array{0:int, 1:string}
 */
function gl_buscar_equipo(string $name, string $sport, array $teams): array
{
    $n = gl_norm_equipo($name);
    if ($n === '') {
        return [0, 'sin nombre'];
    }
    if (isset($teams[$sport][$n])) {
        return [(int) $teams[$sport][$n], 'exacto'];
    }
    if (isset($teams['ia'][$sport][$n])) {
        return [(int) $teams['ia'][$sport][$n], 'ia'];
    }
    $best = 0.0;
    $bestId = 0;
    foreach ($teams[$sport] ?? [] as $alias => $id) {
        similar_text($n, (string) $alias, $pct);
        if ($pct > $best) {
            $best = $pct;
            $bestId = (int) $id;
        }
    }
    if ($best >= 82.0) {
        return [$bestId, 'fuzzy ' . number_format($best, 1)];
    }
    if (isset($teams['all'][$n])) {
        return [(int) $teams['all'][$n], 'exacto-global'];
    }
    return [0, 'sin mapeo'];
}

/**
 * IDs candidatos para un nombre: incluye duplicados y variantes difusas.
 * Sirve para no perder juegos cuando p1equipos tiene dos IDs para el mismo equipo.
 *
 * @param array<string, array<string, mixed>> $teams
 * @return list<int>
 */
function gl_buscar_equipo_candidatos(string $name, string $sport, array $teams, float $minPct = 60.0, int $limit = 8): array
{
    $n = gl_norm_equipo($name);
    if ($n === '') {
        return [];
    }
    $ids = [];
    foreach ([$sport, 'all'] as $sp) {
        foreach (($teams['ids'][$sp][$n] ?? []) as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = 100.0;
            }
        }
    }
    if (isset($teams['ia'][$sport][$n])) {
        $id = (int) $teams['ia'][$sport][$n];
        if ($id > 0) {
            $ids[$id] = 100.0;
        }
    }
    foreach (($teams['ids'][$sport] ?? []) as $alias => $list) {
        similar_text($n, (string) $alias, $pct);
        if ($pct < $minPct) {
            continue;
        }
        foreach ($list as $id) {
            $id = (int) $id;
            if ($id > 0 && (!isset($ids[$id]) || $pct > $ids[$id])) {
                $ids[$id] = $pct;
            }
        }
    }
    arsort($ids);
    return array_slice(array_keys($ids), 0, $limit);
}

/**
 * Elige el snapshot más fresco que tenga juegos: remoto (parseadores2) o local.
 *
 * @return array{snap:?array, source:string, age_s:?int}
 */
function gl_snapshot_best(string $localSnap, string $remoteUrl): array
{
    $candidates = [];
    $ctx = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
    $raw = @file_get_contents($remoteUrl, false, $ctx);
    if (is_string($raw) && $raw !== '') {
        $tmp = json_decode($raw, true);
        if (is_array($tmp) && is_array($tmp['games'] ?? null) && $tmp['games'] !== []) {
            $updated = strtotime((string) ($tmp['updated'] ?? '') . ' UTC');
            $candidates[] = [
                'snap' => $tmp,
                'source' => 'parseadores2',
                'age_s' => $updated !== false ? max(0, time() - ($updated - 6 * 3600)) : null,
            ];
        }
    }
    if (is_file($localSnap)) {
        $tmp = json_decode((string) @file_get_contents($localSnap), true);
        if (is_array($tmp) && is_array($tmp['games'] ?? null) && $tmp['games'] !== []) {
            $candidates[] = [
                'snap' => $tmp,
                'source' => 'local',
                'age_s' => max(0, time() - (int) @filemtime($localSnap)),
            ];
        }
    }
    if ($candidates === []) {
        return ['snap' => null, 'source' => 'sin datos', 'age_s' => null];
    }
    usort($candidates, static fn(array $a, array $b): int => ($a['age_s'] ?? PHP_INT_MAX) <=> ($b['age_s'] ?? PHP_INT_MAX));
    return $candidates[0];
}

/**
 * Cobertura de los juegos de Sella que ya existen en p2juegos.
 *
 * @return array{ok:int, total:int, pct:float, bySport:array<string, array{ok:int, total:int}>, sinEquipo:int, ia:int, parley_total:int, parley_covered:int, source:string, age_s:?int, matched_ids:list<int>}
 */
function gl_cobertura_sella(callable $qa, string $localSnap, string $remoteUrl): array
{
    $best = gl_snapshot_best($localSnap, $remoteUrl);
    if (!is_array($best['snap'])) {
        return gl_cobertura_sella_snap($qa, [], 'sin datos', null);
    }
    return gl_cobertura_sella_snap(
        $qa,
        $best['snap'],
        (string) $best['source'],
        $best['age_s'] !== null ? (int) $best['age_s'] : null
    );
}

/**
 * Cobertura de un snapshot de Sella ya cargado (sirve para el snapshot de hoy y el archivo de ayer).
 *
 * @param array<string,mixed> $snap
 * @return array{ok:int, total:int, pct:float, bySport:array<string, array{ok:int, total:int}>, sinEquipo:int, ia:int, parley_total:int, parley_covered:int, source:string, age_s:?int, matched_ids:list<int>}
 */
function gl_cobertura_sella_snap(callable $qa, array $snap, string $source, ?int $age): array
{
    $empty = [
        'ok' => 0,
        'total' => 0,
        'pct' => 0.0,
        'bySport' => [],
        'sinEquipo' => 0,
        'ia' => 0,
        'parley_total' => 0,
        'parley_covered' => 0,
        'source' => 'sin datos',
        'age_s' => null,
        'matched_ids' => [],
    ];

    $games = array_values(array_filter($snap['games'] ?? [], 'is_array'));
    if ($games === []) {
        return $empty;
    }

    $teams = gl_equipos_alias($qa);
    $times = [];
    foreach ($games as $game) {
        $ts = strtotime((string) ($game['time'] ?? '') . ' UTC');
        if ($ts !== false) {
            $times[] = $ts - 6 * 3600; // VET -> HST
        }
    }
    if ($times === []) {
        return $empty;
    }
    $from = gmdate('Y-m-d H:i:s', min($times) - 3 * 3600);
    $to = gmdate('Y-m-d H:i:s', max($times) + 3 * 3600);
    $juegos = $qa("/* Origen: ia_equipos_lib.php / p2juegos para cobertura */ SELECT Id_p2juegosp2, idequipo1p2, idequipo2p2, iniciodtp2 FROM p2juegos WHERE iniciodtp2 BETWEEN '$from' AND '$to'");

    $byPair = [];
    $p2Total = 0;
    $p2Matched = [];
    foreach ($juegos as $juego) {
        $p2Total++;
        $p2Id = (int) ($juego['Id_p2juegosp2'] ?? 0);
        $a = (int) ($juego['idequipo1p2'] ?? 0);
        $b = (int) ($juego['idequipo2p2'] ?? 0);
        $t = strtotime((string) ($juego['iniciodtp2'] ?? '') . ' UTC');
        if ($a > 0 && $b > 0 && $t !== false) {
            $byPair[$a . '|' . $b][] = ['t' => $t, 'id' => $p2Id];
            $byPair[$b . '|' . $a][] = ['t' => $t, 'id' => $p2Id];
        }
    }

    $ok = 0;
    $sinEquipo = 0;
    $ia = 0;
    $bySport = [];
    foreach ($games as $game) {
        $sport = (string) ($game['deporte'] ?? '');
        $label = (string) ($game['deporte_nombre'] ?? 'Otros');
        if ($label === '') {
            $label = 'Otros';
        }
        if (!isset($bySport[$label])) {
            $bySport[$label] = ['ok' => 0, 'total' => 0];
        }
        $bySport[$label]['total']++;
        [$id1, $m1] = gl_buscar_equipo((string) ($game['equipo1'] ?? ''), $sport, $teams);
        [$id2, $m2] = gl_buscar_equipo((string) ($game['equipo2'] ?? ''), $sport, $teams);
        if ($m1 === 'ia' || $m2 === 'ia') {
            $ia++;
        }
        $ts = strtotime((string) ($game['time'] ?? '') . ' UTC');
        $matched = false;
        $c1 = [];
        $c2 = [];
        if ($ts !== false) {
            $ts -= 6 * 3600; // VET -> HST
            if ($id1 > 0 && $id2 > 0) {
                foreach ($byPair[$id1 . '|' . $id2] ?? [] as $row) {
                    if (abs($row['t'] - $ts) <= 3 * 3600) {
                        $matched = true;
                        if ((int) $row['id'] > 0) {
                            $p2Matched[(int) $row['id']] = true;
                        }
                        break;
                    }
                }
            }
            if (!$matched) {
                // Segunda pasada: p1equipos puede tener dos IDs para el mismo equipo.
                $c1 = gl_buscar_equipo_candidatos((string) ($game['equipo1'] ?? ''), $sport, $teams, 60.0);
                $c2 = gl_buscar_equipo_candidatos((string) ($game['equipo2'] ?? ''), $sport, $teams, 60.0);
                if ($c1 === [] && $id1 > 0) {
                    $c1 = [$id1];
                }
                if ($c2 === [] && $id2 > 0) {
                    $c2 = [$id2];
                }
                foreach ($c1 as $a) {
                    foreach ($c2 as $b) {
                        foreach ($byPair[$a . '|' . $b] ?? [] as $row) {
                            if (abs($row['t'] - $ts) <= 3 * 3600) {
                                $matched = true;
                                if ((int) $row['id'] > 0) {
                                    $p2Matched[(int) $row['id']] = true;
                                }
                                break 3;
                            }
                        }
                    }
                }
            }
        }
        if (($id1 <= 0 && $c1 === []) || ($id2 <= 0 && $c2 === [])) {
            $sinEquipo++;
        }
        if ($matched) {
            $ok++;
            $bySport[$label]['ok']++;
        }
    }

    $total = count($games);
    return [
        'ok' => $ok,
        'total' => $total,
        'pct' => $total > 0 ? $ok * 100 / $total : 0.0,
        'bySport' => $bySport,
        'sinEquipo' => $sinEquipo,
        'ia' => $ia,
        'parley_total' => $p2Total,
        'parley_covered' => count($p2Matched),
        'source' => $source,
        'age_s' => $age,
        'matched_ids' => array_values(array_map('intval', array_keys($p2Matched))),
    ];
}

/**
 * Equipos que producción ha usado en p2juegos en los últimos N días.
 *
 * @return array<string, array<int, string>> deporte => [id => nombre]
 */
function gl_p2_equipos(callable $qa, int $days = 7): array
{
    $days = max(1, min(30, $days));
    $rows = $qa("/* Origen: ia_equipos_lib.php / equipos de p2juegos */ SELECT DISTINCT e.Id_p1equiposp1, e.nomequipop1, e.deportep1
        FROM p2juegos j
        JOIN p1equipos e ON e.Id_p1equiposp1 IN (j.idequipo1p2, j.idequipo2p2)
        WHERE j.iniciodtp2 >= CURDATE() - INTERVAL $days DAY");
    $out = [];
    foreach ($rows as $row) {
        $id = (int) ($row['Id_p1equiposp1'] ?? 0);
        $sport = (string) ($row['deportep1'] ?? '');
        $name = (string) ($row['nomequipop1'] ?? '');
        if ($id > 0 && $name !== '') {
            $out[$sport][$id] = $name;
        }
    }
    return $out;
}

/**
 * Tokens distintivos de un nombre de equipo (sin sufijos, colores ni mascotas genéricas).
 *
 * @return list<string>
 */
function gl_tokens_equipo(string $s): array
{
    static $stop = null;
    if ($stop === null) {
        $stop = [
            'bk', 'kk', 'bc', 'cb', 'fc', 'sc', 'ac', 'as', 'ss', 'us', 'cd', 'ca', 'cf',
            'club', 'the', 'team', 'basket', 'basketball', 'baloncesto', 'de', 'del', 'las',
            'los', 'la', 'el', 'bulls', 'warriors', 'kings', 'lakers', 'heat', 'magic',
            'thunder', 'wolves', 'tigers', 'lions', 'eagles', 'sharks', 'whales', 'golden',
            'state', 'blue', 'red', 'white', 'black', 'royal', 'united', 'city', 'sport',
            'sports', 'athletic', 'athletics', 'baskets',
            'pioneers', 'knights', 'rangers', 'hawks', 'falcons', 'panthers', 'bears',
            'broncos', 'chargers', 'raiders', 'cowboys', 'steelers', 'packers', 'saints',
            'vikings', 'dolphins', 'bills', 'patriots', 'jets', 'giants', 'commanders',
            'titans', 'colts', 'jaguars', 'texans', 'browns', 'bengals', 'ravens', 'chiefs',
            'seahawks', 'rams', 'cardinals', 'buccaneers', 'pirates', 'padres', 'dodgers',
            'yankees', 'mets', 'cubs', 'sox', 'astros', 'mariners', 'angels', 'brewers',
            'reds', 'rockies', 'marlins', 'nationals', 'phillies', 'braves', 'orioles',
            'jays', 'rays', 'royals', 'twins', 'guardians', 'universidad', 'university',
            'universitate', 'flying', 'sacred', 'ducks', 'leopards', 'islanders', 'basquete',
        ];
    }
    $out = [];
    foreach (explode(' ', gl_norm_equipo($s)) as $t) {
        if (strlen($t) >= 4 && !in_array($t, $stop, true)) {
            $out[$t] = true;
        }
    }
    return array_keys($out);
}

/**
 * Top de candidatos para un nombre no mapeado.
 *
 * @param array<int, string> $p2teams
 * @return list<array{id:int, nombre:string, pct:float}>
 */
function gl_candidatos_para(string $name, string $sport, array $p2teams, int $limit = 8): array
{
    $n = gl_norm_equipo($name);
    if ($n === '' || $p2teams === []) {
        return [];
    }
    $srcTokens = gl_tokens_equipo($name);
    $out = [];
    foreach ($p2teams as $id => $nombre) {
        $candTokens = gl_tokens_equipo((string) $nombre);
        $common = count(array_intersect($srcTokens, $candTokens));
        similar_text($n, gl_norm_equipo((string) $nombre), $pct);
        if ($common >= 2) {
            $score = max(88.0, (float) $pct);
        } elseif ($common === 1) {
            $score = max(75.0, (float) $pct);
        } else {
            $score = (float) $pct;
        }
        if ($score < 65.0) {
            continue;
        }
        $out[] = ['id' => (int) $id, 'nombre' => (string) $nombre, 'pct' => round(min(99.0, $score), 1)];
    }
    usort($out, static fn(array $a, array $b): int => $b['pct'] <=> $a['pct']);
    return array_slice($out, 0, max(1, min(12, $limit)));
}

/**
 * Catálogo completo de equipos por deporte, con su nombre normalizado.
 *
 * @return array<string, array<int, array{nombre:string, norm:string}>>
 */
function gl_catalogo_equipos(callable $qa): array
{
    $rows = $qa("/* Origen: ia_equipos_lib.php / catalogo completo */ SELECT Id_p1equiposp1, nomequipop1, deportep1 FROM p1equipos");
    $out = [];
    foreach ($rows as $r) {
        $id = (int) ($r['Id_p1equiposp1'] ?? 0);
        $sport = (string) ($r['deportep1'] ?? '');
        $name = (string) ($r['nomequipop1'] ?? '');
        if ($id > 0 && $name !== '') {
            $out[$sport][$id] = ['nombre' => $name, 'norm' => gl_norm_equipo($name)];
        }
    }
    return $out;
}

/**
 * Candidatos del catálogo completo, prefiltrando por los tokens más distintivos.
 * Sirve cuando producción todavía no tiene ese equipo en p2juegos.
 *
 * @param array<string, array<int, array{nombre:string, norm:string}>>|null $catalogo
 * @return list<array{id:int, nombre:string, pct:float}>
 */
function gl_candidatos_catalogo(callable $qa, string $name, string $sport, int $limit = 8, ?array $catalogo = null): array
{
    if (!preg_match('/^[0-9]{1,2}$/', $sport)) {
        return [];
    }
    $tokens = gl_tokens_equipo($name);
    if ($tokens === []) {
        return [];
    }
    if ($catalogo === null) {
        $catalogo = gl_catalogo_equipos($qa);
    }
    $teams = $catalogo[$sport] ?? [];
    if ($teams === []) {
        return [];
    }
    $subset = [];
    foreach ($teams as $id => $row) {
        foreach ($tokens as $t) {
            if (str_contains((string) $row['norm'], (string) $t)) {
                $subset[$id] = (string) $row['nombre'];
                break;
            }
        }
    }
    if ($subset === []) {
        return [];
    }
    return gl_candidatos_para($name, $sport, $subset, $limit);
}

/**
 * Nombres de equipos del snapshot que no se resuelven con alias/fuzzy/caché IA.
 *
 * @return list<array{nombre:string, deporte:string, deporte_nombre:string, norm:string, juegos:int}>
 */
function gl_nombres_sin_mapear(callable $qa, string $localSnap, string $remoteUrl): array
{
    $best = gl_snapshot_best($localSnap, $remoteUrl);
    $snap = $best['snap'];
    if (!is_array($snap)) {
        return [];
    }
    $games = array_values(array_filter($snap['games'], 'is_array'));
    $teams = gl_equipos_alias($qa);
    $out = [];
    foreach ($games as $game) {
        $sport = (string) ($game['deporte'] ?? '');
        $label = (string) ($game['deporte_nombre'] ?? 'Otros');
        foreach ([1, 2] as $slot) {
            $name = (string) ($game['equipo' . $slot] ?? '');
            if ($name === '') {
                continue;
            }
            [$id] = gl_buscar_equipo($name, $sport, $teams);
            if ($id > 0) {
                continue;
            }
            $norm = gl_norm_equipo($name);
            if ($norm === '') {
                continue;
            }
            $key = $sport . '|' . $norm;
            if (!isset($out[$key])) {
                $out[$key] = [
                    'nombre' => $name,
                    'deporte' => $sport,
                    'deporte_nombre' => $label,
                    'norm' => $norm,
                    'juegos' => 0,
                ];
            }
            $out[$key]['juegos']++;
        }
    }
    return array_values($out);
}
