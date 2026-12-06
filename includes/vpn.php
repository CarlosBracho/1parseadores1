<?php

declare(strict_types=1);

/**
 * Uso OPCIONAL de la VPN Proton desde cualquier script PHP.
 *
 * Ejemplo:
 *   require_once __DIR__ . '/vpn.php';
 *   $ch = curl_init('https://sitio-bloqueado.com');
 *   if (!vpn_apply_proxy($ch)) { die('VPN no disponible'); }
 *   curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
 *   $html = curl_exec($ch);
 *
 * Solo las peticiones que llamen a vpn_apply_proxy usan la VPN.
 */

function vpn_socks_url(): ?string
{
    $fp = @fsockopen('127.0.0.1', 25344, $errno, $errstr, 1.0);
    if (!$fp) {
        return null;
    }
    fclose($fp);
    return 'socks5h://127.0.0.1:25344';
}

/**
 * @param resource|\CurlHandle $ch
 */
function vpn_apply_proxy($ch): bool
{
    $url = vpn_socks_url();
    if ($url === null) {
        return false;
    }
    return (bool) curl_setopt($ch, CURLOPT_PROXY, $url);
}
