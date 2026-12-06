<?php

declare(strict_types=1);

/**
 * Utilidades compartidas por los watchers/cerradores.
 *
 * - ws_lock(): lock global para que no haya dos watchers ejecutandose a la
 *   vez (evita picos de carga). Si no se consigue en el timeout, el ciclo
 *   se salta.
 * - ws_record(): estadisticas de ejecucion (ultimo, promedio, promedio de
 *   las ultimas 50, min, max, ejecuciones) en stats.json. Asi no hace falta
 *   escribir una linea de log por cada pasada.
 */

function ws_base(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data';
}

/**
 * @return resource|null
 */
function ws_lock(int $timeoutMs = 6000)
{
    $file = ws_base() . DIRECTORY_SEPARATOR . 'watchers.lock';
    $fp = @fopen($file, 'c');
    if ($fp === false) {
        return null;
    }
    $deadline = microtime(true) + ($timeoutMs / 1000);
    do {
        if (flock($fp, LOCK_EX | LOCK_NB)) {
            return $fp;
        }
        usleep(40000);
    } while (microtime(true) < $deadline);
    fclose($fp);
    return null;
}

/**
 * @param resource|null $fp
 */
function ws_unlock($fp): void
{
    if (is_resource($fp)) {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function ws_record(string $id, int $ms, bool $ok): void
{
    $dir = ws_base() . DIRECTORY_SEPARATOR . $id;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'stats.json';

    $st = [];
    if (is_file($file)) {
        $d = json_decode((string) @file_get_contents($file), true);
        $st = is_array($d) ? $d : [];
    }

    $runs = (int) ($st['runs'] ?? 0) + 1;
    $sum = (float) ($st['sum'] ?? 0) + $ms;
    $min = (int) ($st['min_ms'] ?? 0);
    $max = (int) ($st['max_ms'] ?? 0);
    $min = $min === 0 ? $ms : min($min, $ms);
    $max = max($max, $ms);

    $recent = is_array($st['recent'] ?? null) ? $st['recent'] : [];
    $recent[] = $ms;
    if (count($recent) > 50) {
        $recent = array_slice($recent, -50);
    }

    // Marcas de tiempo de las ultimas ejecuciones (para medir el tiempo
    // real entre pasadas, no solo lo que tarda cada una).
    $times = is_array($st['times'] ?? null) ? array_values(array_map('intval', $st['times'])) : [];
    $times[] = (int) round(microtime(true) * 1000);
    if (count($times) > 501) {
        $times = array_slice($times, -501);
    }

    $cada = static function (array $t, int $n): float {
        $slice = array_slice($t, -$n);
        $c = count($slice);
        if ($c < 2) {
            return 0.0;
        }
        return (float) (($slice[$c - 1] - $slice[0]) / ($c - 1));
    };

    $out = [
        'id' => $id,
        'runs' => $runs,
        'sum' => $sum,
        'avg_ms' => round($sum / $runs, 1),
        'avg50_ms' => round(array_sum($recent) / count($recent), 1),
        'min_ms' => $min,
        'max_ms' => $max,
        'last_ms' => $ms,
        'last_ok' => $ok,
        'recent' => $recent,
        'times' => $times,
        'samples' => count($times),
        'every100_ms' => (int) round($cada($times, 100)),
        'every500_ms' => (int) round($cada($times, 500)),
        'updated_hst' => (new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu')))->format('Y-m-d H:i:s'),
    ];

    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
        return;
    }
    @chmod($tmp, 0664);
    @rename($tmp, $file);
}

/**
 * @return array<string, mixed>
 */
function ws_read(string $id): array
{
    $file = ws_base() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'stats.json';
    if (!is_file($file)) {
        return [];
    }
    $d = json_decode((string) @file_get_contents($file), true);
    return is_array($d) ? $d : [];
}

/**
 * Calcula cuantos segundos dormir para caer en la rejilla
 * (offset + k*intervalo) y no derivar con el tiempo de ejecucion.
 */
function ws_sleep_to_slot(float $now, float $offset, float $interval): float
{
    $k = floor(($now - $offset) / $interval);
    $next = $offset + ($k + 1) * $interval;
    $sleep = $next - $now;
    return $sleep < 0.2 ? 0.2 : $sleep;
}

// ---------------------------------------------------------------------------
// Puerta de trabajo: solo sondear cuando el SISTEMA tiene carreras cerca
// ---------------------------------------------------------------------------

/**
 * Conexion propia (estatica) para la puerta. No lanza excepciones.
 */
function ws_gate_db(): ?mysqli
{
    static $db = null;
    static $lastTry = 0;

    if ($db instanceof mysqli) {
        try {
            if (@$db->ping()) {
                return $db;
            }
        } catch (Throwable $e) {
            // caida: se reintenta
        }
        $db = null;
    }
    if ($lastTry > 0 && time() - $lastTry < 30) {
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
 * Segundos desde medianoche de un "HH:MM:SS".
 */
function ws_time_sec(string $t): ?int
{
    if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $t, $m) !== 1) {
        return null;
    }
    return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) ($m[3] ?? 0);
}

/**
 * Decide si un watcher debe trabajar AHORA.
 *
 * Trabaja solo si el sistema (tabla carrera) tiene al menos una carrera
 * abierta que cierre en los proximos $windowSec (o que acaba de cerrar en
 * los ultimos $pastSec). Si no, devuelve cuando conviene volver a mirar.
 *
 * Si la BD no esta disponible, devuelve active=true (no bloquea el watcher).
 *
 * @return array{active: bool, count: int, next_in: int, sleep: int, next: array<string, mixed>|null, error: string, now_hst: string}
 */
function ws_gate(int $windowSec = 600, int $pastSec = 120, bool $soloTvg = false, bool $soloWw = false): array
{
    $out = [
        'active' => true,
        'count' => 0,
        'next_in' => -1,
        'sleep' => 120,
        'next' => null,
        'error' => '',
        'now_hst' => '',
    ];

    $db = ws_gate_db();
    if (!$db instanceof mysqli) {
        $out['error'] = 'BD no disponible';
        return $out;
    }

    $hst = new DateTimeImmutable('now', new DateTimeZone('Pacific/Honolulu'));
    $out['now_hst'] = $hst->format('Y-m-d H:i:s');
    $nowSec = (int) $hst->format('H') * 3600 + (int) $hst->format('i') * 60 + (int) $hst->format('s');

    $join = $soloTvg
        ? ' JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo AND hi.mtp_tvg = 1 '
        : ($soloWw
            ? ' JOIN hipodromo hi ON hi.cod_hipodromo = ca.cod_hipodromo AND hi.mtp_WatchandWager = 1 '
            : ' ');
    $hora = "COALESCE(NULLIF(ca.hor_mtp,'00:00:00'), NULLIF(ca.hor_carrera,'00:00:00'))";
    $base = "FROM carrera ca $join
             WHERE ca.fec_carrera = CURDATE()
               AND ca.est_carrera = 1
               AND ca.est_cierre IN (1,2,3)
               AND ca.simulcast = 0
               AND ca.eje_primero = 0
               AND $hora IS NOT NULL";
    $sel = "SELECT ca.cod_carrera, ca.nom_hipodromo, ca.num_carrera, $hora AS hora";

    $windowSec = max(60, $windowSec);
    $pastSec = max(0, $pastSec);

    $hay = false;
    $res = $db->query("$sel $base AND $hora BETWEEN (CURTIME() - INTERVAL $pastSec SECOND) AND (CURTIME() + INTERVAL $windowSec SECOND) ORDER BY hora LIMIT 1");
    if ($res !== false) {
        $x = $res->fetch_assoc();
        if (is_array($x)) {
            $hay = true;
            $out['next'] = $x;
        }
    }
    if ($hay) {
        $out['active'] = true;
        $out['count'] = 1;
        $out['sleep'] = 120;
        return $out;
    }

    // No hay nada en la ventana: buscar la proxima carrera abierta del dia.
    $out['active'] = false;
    $res = $db->query("$sel $base AND $hora > CURTIME() ORDER BY hora LIMIT 1");
    if ($res !== false) {
        $x = $res->fetch_assoc();
        if (is_array($x)) {
            $out['next'] = $x;
            $t = ws_time_sec((string) ($x['hora'] ?? ''));
            if ($t !== null) {
                $nextIn = $t - $nowSec;
                if ($nextIn < 0) {
                    $nextIn += 86400;
                }
                $out['next_in'] = $nextIn;
                $out['sleep'] = max(30, min(300, $nextIn - $windowSec));
            }
        } else {
            $out['next_in'] = -1;
            $out['sleep'] = 300;
        }
    } else {
        $out['next_in'] = -1;
        $out['sleep'] = 300;
    }

    return $out;
}
