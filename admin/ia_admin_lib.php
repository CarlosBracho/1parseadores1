<?php

declare(strict_types=1);

/** Utilidades de las páginas de IA del admin. */

function ia_admin_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $cf = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
        $ip = $cf;
    }
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

/** Convierte una fecha/hora de la BD (HST) a texto VET. */
function ia_vet(?string $db): string
{
    if ($db === null || $db === '' || str_starts_with($db, '0000')) {
        return '—';
    }
    $ts = strtotime($db . ' UTC');
    return $ts !== false ? gmdate('Y-m-d H:i:s', $ts + 6 * 3600) : '—';
}

function ia_vet_age(?string $db): string
{
    if ($db === null || $db === '' || str_starts_with($db, '0000')) {
        return '—';
    }
    $ts = strtotime($db . ' UTC');
    if ($ts === false) {
        return '—';
    }
    $s = max(0, time() - ($ts + 10 * 3600));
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

/** @return array<string,mixed> */
function ia_admin_cfg(): array
{
    $file = '/home/parsea1/.config/parseadores/ia_gateway.php';
    $cfg = is_file($file) ? require $file : [];
    return is_array($cfg) ? $cfg : [];
}

/** @return list<array<string,mixed>> */
function ia_admin_qa(mysqli|false $db, string $sql): array
{
    if (!($db instanceof mysqli)) {
        return [];
    }
    $res = @mysqli_query($db, $sql);
    if (!$res) {
        return [];
    }
    $out = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $out[] = $row;
    }
    return $out;
}

/** @param array<string,mixed> $payload @return array<string,mixed> */
function ia_gateway_post(array $payload): array
{
    $cfg = ia_admin_cfg();
    $url = (string) ($cfg['url'] ?? 'http://127.0.0.1:19110');
    $token = (string) ($cfg['token'] ?? '');
    if ($token === '') {
        return ['ok' => false, 'error' => 'token del gateway no configurado'];
    }
    $ch = curl_init(rtrim($url, '/') . '/match');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-IA-Token: ' . $token],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => 150,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $body === '') {
        return ['ok' => false, 'error' => $err !== '' ? $err : 'gateway sin respuesta', 'http_code' => $code];
    }
    $j = json_decode($body, true);
    if (!is_array($j)) {
        return ['ok' => false, 'error' => 'respuesta no JSON del gateway', 'http_code' => $code];
    }
    return $j;
}
