<?php

declare(strict_types=1);

/**
 * Configuración base de WatchAndWager.
 *
 * Los valores sensibles (proxy) NO se guardan aquí: se cargan desde
 * includes/watchandwager_config.local.php, que está fuera del control de versiones.
 *
 * También admite sobreescritura por variables de entorno:
 *   WW_PROXY, WW_PROXY_USER, WW_PROXY_PASS, WW_PYTHON, WW_IMPERSONATE
 */

$projectRoot = dirname(__DIR__);
$parentDir   = dirname($projectRoot);
$venvPython  = $projectRoot . DIRECTORY_SEPARATOR . '.venv' . DIRECTORY_SEPARATOR
    . (PHP_OS_FAMILY === 'Windows' ? 'Scripts' : 'bin') . DIRECTORY_SEPARATOR
    . (PHP_OS_FAMILY === 'Windows' ? 'python.exe' : 'python');

$config = [
    'proxy' => [
        'enabled'  => false,
        'scheme'   => 'http',
        'host'     => '',
        'port'     => 0,
        'username' => '',
        'password' => '',
    ],

    'fetcher' => [
        // Ruta al helper Python (curl_cffi)
        'script'      => $projectRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'watchandwager_fetch.py',
        // Forzar intérprete. Si existe .venv en el proyecto se autodetecta.
        // Ej. AlmaLinux/CWP: /home/parsea1/wwvenv/bin/python
        'python'      => is_file($venvPython) ? $venvPython : '',
        'impersonate' => 'chrome',
        'timeout'     => 45,
        'retries'     => 2,
        'verify_cmd'  => 'import curl_cffi, sys; sys.stdout.write(getattr(curl_cffi, "__version__", "ok"))',
    ],

    'http' => [
        'user_agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'connect_timeout' => 15,
        'timeout'         => 45,
        'ca_bundle'       => '',
    ],

    'cache' => [
        // Por defecto fuera de public_html: <home>/ww_data o E:\laragon\www\ww_data
        'data_dir'   => $parentDir . DIRECTORY_SEPARATOR . 'ww_data',
        'ttl'        => 15,   // /data/cards: el productor corre cada 20 s
        'ttl_detail' => 300,  // /cards/{id}?results=true (visor u otros)
        // El creador ajusta el detalle según el MTP de la tarjeta:
        'ttl_detail_near' => 120, // a <=25 min del post time
        'ttl_detail_far'  => 900, // lejos del post time
    ],

    'mtp' => [
        // Antigüedad máxima aceptada por cierre2_proxy / hora2_proxy.
        'max_age' => 20,
        // Tiempo sin snapshot público que se tolera antes de contar fallo
        // (el cierre consume el archivo, por eso puede no existir entre ciclos).
        'missing_grace' => 60,
    ],

    'producer' => [
        // El productor solo descarga si hay carreras W&W abiertas y cerca del cierre.
        'enabled'              => true,
        'close_window_minutes' => 10,
        // Sin tolerancia hacia atrás: si no hay carreras con <10 min por
        // cerrar, el productor no descarga nada (no usa el proxy).
        'past_grace_minutes'   => 0,
    ],

    'telegram' => [
        // Avisar al cierre tras N fallas consecutivas.
        'after_failures'   => 5,
        // No repetir el aviso antes de X minutos (archivo ww_data/state/cierre_last_telegram).
        'throttle_minutes' => 1,
    ],

    'log' => [
        'enabled'   => true,
        'file'      => $parentDir . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'watchandwager.log',
        'max_bytes' => 5242880,
    ],

    // Token opcional para forzar refresco desde la web: watchandwager_creador_json.php?force=1&token=...
    'refresh_token' => '',
];

$local = __DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_config.local.php';

if (is_file($local)) {
    $overrides = require $local;
    if (is_array($overrides)) {
        $config = array_replace_recursive($config, $overrides);
    }
}

$envProxy = getenv('WW_PROXY');
if (is_string($envProxy) && $envProxy !== '') {
    $config['proxy']['enabled'] = true;
    $config['proxy']['url'] = $envProxy;
}

$envPython = getenv('WW_PYTHON');
if (is_string($envPython) && $envPython !== '') {
    $config['fetcher']['python'] = $envPython;
}

$envImpersonate = getenv('WW_IMPERSONATE');
if (is_string($envImpersonate) && $envImpersonate !== '') {
    $config['fetcher']['impersonate'] = $envImpersonate;
}

return $config;
