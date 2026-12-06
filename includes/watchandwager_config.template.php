<?php

declare(strict_types=1);

/**
 * Plantilla de configuración local. Copiar como watchandwager_config.local.php
 * y completar con las credenciales reales.
 */

return [
    'proxy' => [
        'enabled'  => true,
        'scheme'   => 'http',
        'host'     => 'isp.decodo.com',
        'port'     => 10001,
        'username' => 'user-XXXXXXXX-country-us',
        'password' => 'XXXXXXXX',
    ],

    'fetcher' => [
        // Dejar vacío para autodetectar .venv del proyecto.
        // AlmaLinux/CWP: 'python' => '/home/parsea1/wwvenv/bin/python',
    ],

    'refresh_token' => 'cambia-este-token',
];
