<?php

declare(strict_types=1);

/**
 * Capa de transporte para WatchAndWager.
 *
 * Problema que resuelve:
 *   Cloudflare sirve un challenge JS (HTTP 403 "Just a moment...") a la huella
 *   TLS/HTTP2 de cURL con OpenSSL (la que usa PHP). La descarga se delega a
 *   bin/watchandwager_fetch.py, que usa curl_cffi con huella de Chrome.
 *   Además se mantiene una caché local y un fallback a cURL nativo.
 *
 * API principal:
 *   ww_get_json(string $url, array $options = []): array
 */

if (!function_exists('ww_config')) {

    /**
     * @return array<string, mixed>
     */
    function ww_config(): array
    {
        static $config = null;

        if ($config === null) {
            $config = require __DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_config.php';
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     */
    function ww_data_dir(array $config): string
    {
        static $resolved = null;

        if (is_string($resolved)) {
            return $resolved;
        }

        $candidates = [
            (string)($config['cache']['data_dir'] ?? ''),
            dirname(__DIR__) . DIRECTORY_SEPARATOR . '.ww_data',
            sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ww_data',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }

            if (!is_dir($candidate)) {
                @mkdir($candidate, 0775, true);
            }

            if (is_dir($candidate) && is_writable($candidate)) {
                $resolved = $candidate;
                break;
            }
        }

        if (!is_string($resolved)) {
            $resolved = sys_get_temp_dir();
        }

        foreach (['cache', 'logs', 'tmp'] as $sub) {
            $path = $resolved . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $config
     */
    function ww_log(string $level, string $message, array $context = []): void
    {
        $config = ww_config();

        if (empty($config['log']['enabled'])) {
            return;
        }

        $file = (string)($config['log']['file'] ?? '');
        if ($file === '') {
            return;
        }

        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        if (is_file($file) && (int)filesize($file) > (int)($config['log']['max_bytes'] ?? 5242880)) {
            @rename($file, $file . '.1');
        }

        $parts = [];
        foreach ($context as $key => $value) {
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $parts[] = $key . '=' . str_replace(["\r", "\n"], ' ', (string)$value);
        }

        $line = sprintf(
            "[%s] [%s] %s%s\n",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $message,
            $parts === [] ? '' : ' | ' . implode(' ', $parts)
        );

        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Formatea bytes para mensajes y bitácora.
     */
    function ww_format_bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1, '.', '') . ' KB';
        }

        return number_format($bytes / 1048576, 2, '.', '') . ' MB';
    }

    /**
     * Acorta un texto para la bitácora.
     */
    function ww_short(string $text, int $max = 400): string
    {
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return strlen($text) > $max ? substr($text, 0, $max) . '...' : $text;
    }

    /**
     * Registra cada uso real del proxy en la tabla proxy_use.
     * Nunca interrumpe la descarga si la BD o la tabla fallan.
     *
     * @param array<string, mixed> $data
     */
    function ww_proxy_log(array $data): void
    {
        global $conexionbanca;

        if (!($conexionbanca instanceof mysqli)) {
            return;
        }

        $config = ww_config();

        $enabled = array_key_exists('enabled', $data) ? (bool)$data['enabled'] : !empty($config['proxy']['enabled']);
        if (!$enabled) {
            return;
        }

        $origen = substr((string)($data['origen'] ?? ''), 0, 64);
        $motivo = substr((string)($data['motivo'] ?? ''), 0, 255);
        $url    = substr((string)($data['url'] ?? ''), 0, 512);
        $host   = substr((string)($data['proxy_host'] ?? $config['proxy']['host'] ?? ''), 0, 128);
        $http   = (int)($data['http'] ?? 0);
        $up     = max(0, (int)($data['bytes_up'] ?? 0));
        $down   = max(0, (int)($data['bytes_down'] ?? 0));
        $ms     = max(0, (int)($data['duration_ms'] ?? 0));
        $ok     = !empty($data['ok']) ? 1 : 0;
        $error  = substr((string)($data['error'] ?? ''), 0, 255);

        $sql = sprintf(
            "INSERT INTO proxy_use (origen, motivo, url, proxy_host, http_code, bytes_up, bytes_down, duration_ms, ok, error)
             VALUES ('%s', '%s', '%s', '%s', %d, %d, %d, %d, %d, '%s')",
            mysqli_real_escape_string($conexionbanca, $origen),
            mysqli_real_escape_string($conexionbanca, $motivo),
            mysqli_real_escape_string($conexionbanca, $url),
            mysqli_real_escape_string($conexionbanca, $host),
            $http,
            $up,
            $down,
            $ms,
            $ok,
            mysqli_real_escape_string($conexionbanca, $error)
        );

        @mysqli_query($conexionbanca, $sql);
    }

    /**
     * @param array<string, mixed> $config
     */
    function ww_proxy_url(array $config): string
    {        if (empty($config['proxy']['enabled'])) {
            return '';
        }

        if (!empty($config['proxy']['url'])) {
            return (string)$config['proxy']['url'];
        }

        $host = (string)($config['proxy']['host'] ?? '');
        $port = (int)($config['proxy']['port'] ?? 0);

        if ($host === '' || $port <= 0) {
            return '';
        }

        $scheme = (string)($config['proxy']['scheme'] ?? 'http');

        return $scheme . '://' . $host . ':' . $port;
    }

    /**
     * @param array<int, string> $command
     * @param array<string, mixed> $config
     * @return array{exit:int,stdout:string,stderr:string,timed_out:bool,error:string}
     */
    function ww_run_process(array $command, array $config, int $timeout): array
    {
        if (!function_exists('proc_open')) {
            return ['exit' => -1, 'stdout' => '', 'stderr' => '', 'timed_out' => false, 'error' => 'proc_open deshabilitado'];
        }

        $tmpDir = ww_data_dir($config) . DIRECTORY_SEPARATOR . 'tmp';
        $stdoutFile = @tempnam($tmpDir, 'ww_out_');
        $stderrFile = @tempnam($tmpDir, 'ww_err_');

        if ($stdoutFile === false || $stderrFile === false) {
            return ['exit' => -1, 'stdout' => '', 'stderr' => '', 'timed_out' => false, 'error' => 'No se pudo crear archivo temporal'];
        }

        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];

        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            @unlink($stdoutFile);
            @unlink($stderrFile);

            return ['exit' => -1, 'stdout' => '', 'stderr' => '', 'timed_out' => false, 'error' => 'proc_open falló'];
        }

        $timedOut = false;
        $start = microtime(true);

        while (true) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                break;
            }

            if ((microtime(true) - $start) > $timeout) {
                $timedOut = true;
                @proc_terminate($process, 9);
                break;
            }

            usleep(100000);
        }

        $exitCode = proc_close($process);
        $stdout = (string)@file_get_contents($stdoutFile);
        $stderr = (string)@file_get_contents($stderrFile);

        @unlink($stdoutFile);
        @unlink($stderrFile);

        return [
            'exit'      => (int)$exitCode,
            'stdout'    => $stdout,
            'stderr'    => trim($stderr),
            'timed_out' => $timedOut,
            'error'     => '',
        ];
    }

    /**
     * Devuelve el intérprete de Python que tenga curl_cffi instalado.
     *
     * @param array<string, mixed> $config
     */
    function ww_python_bin(array $config): ?string
    {
        static $resolved = false;

        if ($resolved !== false) {
            return $resolved;
        }

        $candidates = [];

        $configured = trim((string)($config['fetcher']['python'] ?? ''));
        if ($configured !== '') {
            $candidates[] = $configured;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $candidates[] = 'python';
            $candidates[] = 'py';
            $candidates[] = 'python3';
        } else {
            $candidates[] = '/home/parsea1/wwvenv/bin/python';
            $candidates[] = 'python3.12';
            $candidates[] = 'python3.11';
            $candidates[] = 'python3.10';
            $candidates[] = 'python3';
        }

        $verify = (string)($config['fetcher']['verify_cmd'] ?? 'import curl_cffi');

        foreach (array_unique($candidates) as $candidate) {
            $probe = ww_run_process([$candidate, '-c', $verify], $config, 8);

            // En Windows proc_close puede devolver -1 aunque el proceso haya ido bien;
            // la prueba real es que la verificación imprima la versión.
            if (!$probe['timed_out'] && trim($probe['stdout']) !== '') {
                $resolved = $candidate;

                return $resolved;
            }
        }

        $resolved = null;

        return null;
    }

    /**
     * Lee los metadatos que escribe el helper Python.
     *
     * @return array{wire_bytes:int,encoding:string,etag:string}
     */
    function ww_read_meta(string $file): array
    {
        if (!is_file($file)) {
            return ['wire_bytes' => 0, 'encoding' => '', 'etag' => ''];
        }

        $data = json_decode((string)@file_get_contents($file), true);

        if (!is_array($data)) {
            return ['wire_bytes' => 0, 'encoding' => '', 'etag' => ''];
        }

        return [
            'wire_bytes' => (int)($data['wire_bytes'] ?? 0),
            'encoding'   => (string)($data['encoding'] ?? ''),
            'etag'       => (string)($data['etag'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{ok:bool,raw:string,http:int,error:string,bytes:int,transfer:int,encoding:string}
     */
    function ww_fetch_python(string $url, array $config, string $python, string $expectedKey): array
    {
        $script = (string)($config['fetcher']['script'] ?? '');

        if ($script === '' || !is_file($script)) {
            return ['ok' => false, 'raw' => '', 'http' => 0, 'error' => 'Helper Python no encontrado: ' . $script, 'bytes' => 0, 'transfer' => 0, 'encoding' => ''];
        }

        $proxyUrl = ww_proxy_url($config);

        if ($proxyUrl !== '') {
            putenv('WW_PROXY=' . $proxyUrl);
            putenv('WW_PROXY_USER=' . (string)($config['proxy']['username'] ?? ''));
            putenv('WW_PROXY_PASS=' . (string)($config['proxy']['password'] ?? ''));
        } else {
            putenv('WW_PROXY');
            putenv('WW_PROXY_USER');
            putenv('WW_PROXY_PASS');
        }

        $timeout = (int)($config['fetcher']['timeout'] ?? 45);
        $retries = (int)($config['fetcher']['retries'] ?? 2);
        $metaFile = ww_data_dir($config) . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR
            . 'meta_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.json';

        $command = [
            $python,
            $script,
            '--url', $url,
            '--impersonate', (string)($config['fetcher']['impersonate'] ?? 'chrome'),
            '--timeout', (string)$timeout,
            '--retries', (string)$retries,
            '--meta', $metaFile,
        ];

        if ($expectedKey !== '') {
            $command[] = '--expected-key';
            $command[] = $expectedKey;
        }

        $budget = ($timeout + 5) * max(1, $retries) + 15;
        $run = ww_run_process($command, $config, $budget);

        if ($run['timed_out']) {
            @unlink($metaFile);

            return ['ok' => false, 'raw' => '', 'http' => 0, 'error' => 'Timeout del helper Python', 'bytes' => 0, 'transfer' => 0, 'encoding' => ''];
        }

        if ($run['exit'] !== 0) {
            // proc_close puede devolver -1 en Windows aun con salida válida.
            if (is_array(json_decode($run['stdout'], true))) {
                $meta = ww_read_meta($metaFile);
                @unlink($metaFile);

                return [
                    'ok'       => true,
                    'raw'      => $run['stdout'],
                    'http'     => 200,
                    'error'    => '',
                    'bytes'    => strlen($run['stdout']),
                    'transfer' => $meta['wire_bytes'],
                    'encoding' => $meta['encoding'],
                ];
            }

            $detail = $run['stderr'] !== '' ? $run['stderr'] : $run['error'];
            @unlink($metaFile);

            return ['ok' => false, 'raw' => '', 'http' => 0, 'error' => 'Helper Python: ' . $detail, 'bytes' => strlen($run['stdout']), 'transfer' => 0, 'encoding' => ''];
        }

        if (json_decode($run['stdout'], true) === null && trim($run['stdout']) === '') {
            @unlink($metaFile);

            return ['ok' => false, 'raw' => '', 'http' => 0, 'error' => 'Helper Python devolvió salida vacía', 'bytes' => 0, 'transfer' => 0, 'encoding' => ''];
        }

        $meta = ww_read_meta($metaFile);
        @unlink($metaFile);

        return [
            'ok'       => true,
            'raw'      => $run['stdout'],
            'http'     => 200,
            'error'    => '',
            'bytes'    => strlen($run['stdout']),
            'transfer' => $meta['wire_bytes'],
            'encoding' => $meta['encoding'],
        ];
    }

    /**
     * Fallback nativo. Puede recibir el challenge de Cloudflare; se conserva
     * para entornos donde la IP esté autorizada o el challenge no aplique.
     *
     * @param array<string, mixed> $config
     * @return array{ok:bool,raw:string,http:int,error:string,bytes:int,transfer:int,encoding:string}
     */
    function ww_fetch_curl(string $url, array $config): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'raw' => '', 'http' => 0, 'error' => 'cURL no disponible', 'bytes' => 0, 'transfer' => 0, 'encoding' => ''];
        }

        $ch = curl_init();
        $responseHeaders = [];
        $headers = [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: en-US,en;q=0.9',
            'Cache-Control: no-cache',
            'User-Agent: ' . (string)($config['http']['user_agent'] ?? 'Mozilla/5.0'),
        ];

        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_ENCODING       => 'gzip, deflate',
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => (int)($config['http']['connect_timeout'] ?? 15),
            CURLOPT_TIMEOUT        => (int)($config['http']['timeout'] ?? 45),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ];

        $proxyUrl = ww_proxy_url($config);
        if ($proxyUrl !== '') {
            $options[CURLOPT_PROXY] = $proxyUrl;
            $username = (string)($config['proxy']['username'] ?? '');
            if ($username !== '') {
                $options[CURLOPT_PROXYUSERPWD] = $username . ':' . (string)($config['proxy']['password'] ?? '');
            }
        }

        $caBundle = trim((string)($config['http']['ca_bundle'] ?? ''));
        if ($caBundle === '') {
            foreach ([ini_get('curl.cainfo'), ini_get('openssl.cafile'), 'E:\\laragon\\etc\\ssl\\cacert.pem'] as $candidate) {
                if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
                    $caBundle = $candidate;
                    break;
                }
            }
        }

        if ($caBundle !== '') {
            $options[CURLOPT_CAINFO] = $caBundle;
        }

        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Bytes realmente transferidos (comprimidos); strlen($raw) es el tamaño ya descomprimido.
        $transfer = (int)curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        $error = curl_error($ch);
        curl_close($ch);

        $encoding = strtolower((string)($responseHeaders['content-encoding'] ?? 'identity'));

        if ($raw === false || $raw === '') {
            return ['ok' => false, 'raw' => '', 'http' => $httpCode, 'error' => $error !== '' ? $error : 'Respuesta vacía', 'bytes' => 0, 'transfer' => $transfer, 'encoding' => $encoding];
        }

        if ($httpCode !== 200) {
            $isChallenge = str_contains(substr($raw, 0, 8192), 'Just a moment');

            return [
                'ok'       => false,
                'raw'      => $raw,
                'http'     => $httpCode,
                'error'    => 'HTTP ' . $httpCode . ($isChallenge ? ' (challenge Cloudflare)' : ''),
                'bytes'    => strlen($raw),
                'transfer' => $transfer,
                'encoding' => $encoding,
            ];
        }

        return [
            'ok'       => true,
            'raw'      => $raw,
            'http'     => 200,
            'error'    => '',
            'bytes'    => strlen($raw),
            'transfer' => $transfer,
            'encoding' => $encoding,
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    function ww_cache_file(string $url, array $config): string
    {
        return ww_data_dir($config) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . sha1($url) . '.json';
    }

    /**
     * @param array<string, mixed> $config
     */
    function ww_cache_write(string $file, string $raw): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmp = $file . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));

        if (@file_put_contents($tmp, $raw, LOCK_EX) === false) {
            return false;
        }

        @chmod($tmp, 0640);

        if (!@rename($tmp, $file)) {
            @unlink($file);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);

                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $config
     */
    function ww_ttl_for(string $url, array $config): int
    {
        if (str_contains($url, '/data/cards')) {
            return (int)($config['cache']['ttl'] ?? 60);
        }

        return (int)($config['cache']['ttl_detail'] ?? 300);
    }

    /**
     * @return array<string, mixed>
     */
    function ww_build_result(
        bool $ok,
        string $source,
        string $raw,
        string $expectedKey,
        int $http,
        string $error,
        int $age,
        bool $stale,
        string $warning,
        float $started,
        int $transfer = 0,
        string $encoding = ''
    ): array {
        $data = $raw !== '' ? json_decode($raw, true) : null;
        $cards = 0;

        if ($expectedKey === 'card_list' && is_array($data) && isset($data['card_list']) && is_array($data['card_list'])) {
            $cards = count($data['card_list']);
        }

        return [
            'ok'       => $ok,
            'source'   => $source,
            'raw'      => $raw,
            'data'     => is_array($data) ? $data : null,
            'http'     => $http,
            'error'    => $error,
            'age'      => $age,
            'stale'    => $stale,
            'warning'  => $warning,
            'cards'    => $cards,
            'bytes'    => strlen($raw),
            'transfer' => $transfer,
            'encoding' => $encoding,
            'elapsed'  => round(microtime(true) - $started, 3),
        ];
    }

    /**
     * Obtiene JSON con caché, Python/curl_cffi y fallback.
     *
     * Opciones:
     *   expected_key (string)  clave obligatoria del JSON
     *   fresh        (bool)    ignora la caché fresca (la caché vencida sigue sirviendo de respaldo)
     *   ttl          (int)     TTL en segundos
     *   caller       (string)  nombre del script para la bitácora
     *   connection   (string)  'proxy' (por defecto) o 'vpn' (SOCKS local de Proton)
     *   no_cache     (bool)    no leer ni escribir la caché (pruebas)
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    function ww_get_json(string $url, array $options = []): array
    {
        $config = ww_config();
        $started = microtime(true);

        $expectedKey = (string)($options['expected_key'] ?? '');
        $fresh = (bool)($options['fresh'] ?? false);
        $caller = (string)($options['caller'] ?? '');
        $reason = (string)($options['reason'] ?? '');
        $connection = strtolower((string)($options['connection'] ?? 'proxy')) === 'vpn' ? 'vpn' : 'proxy';
        $noCache = (bool)($options['no_cache'] ?? false);
        $ttl = array_key_exists('ttl', $options) ? (int)$options['ttl'] : ww_ttl_for($url, $config);

        $effectiveConfig = $config;
        if ($connection === 'vpn') {
            $effectiveConfig['proxy'] = [
                'enabled'  => true,
                'scheme'   => 'socks5h',
                'host'     => '127.0.0.1',
                'port'     => 25344,
                'url'      => 'socks5h://127.0.0.1:25344',
                'username' => '',
                'password' => '',
            ];
        }
        $effectiveProxyHost = $connection === 'vpn'
            ? 'vpn:127.0.0.1:25344'
            : (string)($config['proxy']['host'] ?? '');

        $cacheFile = ww_cache_file($url, $config);
        $cachedRaw = is_file($cacheFile) ? (string)@file_get_contents($cacheFile) : null;
        $cachedAge = is_file($cacheFile) ? max(0, time() - (int)@filemtime($cacheFile)) : null;

        if ($noCache) {
            $cachedRaw = null;
            $cachedAge = null;
        }

        // Una caché corrupta no debe servir datos inválidos.
        if (!is_string($cachedRaw) || !is_array(json_decode($cachedRaw, true))) {
            $cachedRaw = null;
            $cachedAge = null;
        }

        // Una caché con card_list vacío (p.ej. respuesta no autenticada de curl)
        // no debe servirse ni bloquear la descarga real.
        if ($expectedKey === 'card_list' && is_string($cachedRaw) && $cachedRaw !== '') {
            $cachedData = json_decode($cachedRaw, true);
            if (!is_array($cachedData) || !isset($cachedData['card_list']) || !is_array($cachedData['card_list']) || count($cachedData['card_list']) === 0) {
                $cachedRaw = null;
                $cachedAge = null;
            }
        }

        if (!$fresh && is_string($cachedRaw) && $cachedRaw !== '' && $cachedAge !== null && $cachedAge <= $ttl) {
            return ww_build_result(true, 'cache', $cachedRaw, $expectedKey, 200, '', $cachedAge, false, '', $started);
        }

        $python = ww_python_bin($effectiveConfig);
        $pythonError = 'Python/curl_cffi no disponible';

        if ($python !== null) {
            $result = ww_fetch_python($url, $effectiveConfig, $python, $expectedKey);

            if ($result['ok'] && $expectedKey === 'card_list') {
                $pyData = json_decode($result['raw'], true);
                if (!is_array($pyData) || !isset($pyData['card_list']) || !is_array($pyData['card_list']) || count($pyData['card_list']) === 0) {
                    $result['ok'] = false;
                    $result['error'] = 'card_list vacío o inválido';
                }
            }

            if ($result['ok']) {
                if (!$noCache) {
                    ww_cache_write($cacheFile, $result['raw']);
                }
                ww_proxy_log([
                    'origen'      => $caller,
                    'enabled'     => true,
                    'proxy_host'  => $effectiveProxyHost,
                    'motivo'      => $reason !== '' ? $reason : (str_contains($url, '/data/cards') ? 'cards' : 'detail'),
                    'url'         => $url,
                    'http'        => 200,
                    'bytes_up'    => strlen($url) + 350,
                    'bytes_down'  => (int)($result['transfer'] > 0 ? $result['transfer'] : $result['bytes']),
                    'duration_ms' => (int)round((microtime(true) - $started) * 1000),
                    'ok'          => true,
                ]);
                ww_log('info', 'Descarga OK', [
                    'caller' => $caller,
                    'via'    => 'python',
                    'url'    => strtok($url, '?'),
                    'bytes'  => $result['bytes'],
                    'wire'   => $result['transfer'],
                    'enc'    => $result['encoding'],
                    'secs'   => round(microtime(true) - $started, 3),
                ]);

                return ww_build_result(true, 'python', $result['raw'], $expectedKey, 200, '', 0, false, '', $started, $result['transfer'], $result['encoding']);
            }

            $pythonError = $result['error'];
            ww_proxy_log([
                'origen'      => $caller,
                    'enabled'     => true,
                    'proxy_host'  => $effectiveProxyHost,
                'motivo'      => ($reason !== '' ? $reason : (str_contains($url, '/data/cards') ? 'cards' : 'detail')) . ' [python]',
                'url'         => $url,
                'http'        => (int)($result['http'] ?? 0),
                'bytes_up'    => strlen($url) + 350,
                'bytes_down'  => (int)($result['transfer'] > 0 ? $result['transfer'] : $result['bytes']),
                'duration_ms' => (int)round((microtime(true) - $started) * 1000),
                'ok'          => false,
                'error'       => $pythonError,
            ]);
            ww_log('warning', 'Falló Python/curl_cffi', [
                'caller' => $caller,
                'url'    => strtok($url, '?'),
                'error'  => ww_short($pythonError),
            ]);
        }

        $curl = ww_fetch_curl($url, $effectiveConfig);

        // Un HTTP 200 no garantiza el JSON esperado: Cloudflare puede devolver
        // un challenge de 200 con HTML. Nunca cachear ni servir eso como válido.
        if ($curl['ok'] && $expectedKey !== '') {
            $curlData = json_decode($curl['raw'], true);

            if (!is_array($curlData) || !array_key_exists($expectedKey, $curlData)) {
                $curl['ok'] = false;
                $curl['error'] = 'JSON sin la clave esperada (' . $expectedKey . ')';
            } elseif ($expectedKey === 'card_list' && (!is_array($curlData[$expectedKey]) || count($curlData[$expectedKey]) === 0)) {
                $curl['ok'] = false;
                $curl['error'] = 'card_list vacío o inválido (posible sesión no autenticada)';
            }
        }

        if ($curl['ok']) {
            if (!$noCache) {
                ww_cache_write($cacheFile, $curl['raw']);
            }
            ww_proxy_log([
                'origen'      => $caller,
                    'enabled'     => true,
                    'proxy_host'  => $effectiveProxyHost,
                'motivo'      => ($reason !== '' ? $reason : (str_contains($url, '/data/cards') ? 'cards' : 'detail')) . ' [curl]',
                'url'         => $url,
                'http'        => 200,
                'bytes_up'    => strlen($url) + 350,
                'bytes_down'  => (int)($curl['transfer'] > 0 ? $curl['transfer'] : $curl['bytes']),
                'duration_ms' => (int)round((microtime(true) - $started) * 1000),
                'ok'          => true,
            ]);
            ww_log('info', 'Descarga OK', [
                'caller' => $caller,
                'via'    => 'curl',
                'url'    => strtok($url, '?'),
                'bytes'  => $curl['bytes'],
                'wire'   => $curl['transfer'],
                'enc'    => $curl['encoding'],
            ]);

            return ww_build_result(true, 'curl', $curl['raw'], $expectedKey, 200, '', 0, false, '', $started, $curl['transfer'], $curl['encoding']);
        }

        $curlError = $curl['error'];
        ww_proxy_log([
            'origen'      => $caller,
            'enabled'     => true,
            'proxy_host'  => $effectiveProxyHost,
            'motivo'      => ($reason !== '' ? $reason : (str_contains($url, '/data/cards') ? 'cards' : 'detail')) . ' [curl]',
            'url'         => $url,
            'http'        => (int)($curl['http'] ?? 0),
            'bytes_up'    => strlen($url) + 350,
            'bytes_down'  => (int)($curl['transfer'] > 0 ? $curl['transfer'] : $curl['bytes']),
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
            'ok'          => false,
            'error'       => $curlError,
        ]);

        if (is_string($cachedRaw) && $cachedRaw !== '' && $cachedAge !== null) {
            ww_log('error', 'Sin salida a WatchAndWager; se sirve caché vencida', [
                'caller' => $caller,
                'url'    => strtok($url, '?'),
                'age'    => $cachedAge,
                'python' => ww_short($pythonError),
                'curl'   => ww_short($curlError),
            ]);

            return ww_build_result(
                true,
                'cache_stale',
                $cachedRaw,
                $expectedKey,
                (int)($curl['http'] ?: 200),
                '',
                $cachedAge,
                true,
                'Se sirve caché de ' . $cachedAge . 's por fallo de descarga.',
                $started
            );
        }

        ww_log('error', 'No se pudo obtener WatchAndWager', [
            'caller' => $caller,
            'url'    => strtok($url, '?'),
            'python' => ww_short($pythonError),
            'curl'   => ww_short($curlError),
        ]);

        return ww_build_result(false, 'none', '', $expectedKey, (int)$curl['http'], $pythonError . ' | ' . $curlError, 0, false, '', $started);
    }

    function ww_write_public_json(string $path, string $raw): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmp = $path . '.tmp.' . getmypid();

        if (@file_put_contents($tmp, $raw, LOCK_EX) === false) {
            return false;
        }

        if (!@rename($tmp, $path)) {
            @unlink($path);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);

                return false;
            }
        }

        return true;
    }
}
