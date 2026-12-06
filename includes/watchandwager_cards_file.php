<?php

declare(strict_types=1);

/**
 * Handoff de snapshots de WatchAndWager para los controles MTP.
 *
 * Flujo:
 *   watchandwager_creador_json.php escribe watchandwager_cards.json (+ meta)
 *   cierre2_proxy.php  -> renombra a watchandwager_cards_usado.json
 *   hora2_proxy.php    -> reclama _usado, lo lee y lo borra
 *
 * Todas las operaciones de rename/lectura se serializan con un flock sobre
 * un archivo de lock independiente (no se bloquea el JSON en sí, para que
 * Windows permita renombrarlo).
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_http.php';

if (!function_exists('ww_cards_paths')) {

    /**
     * @return array{public:string,public_meta:string,used:string,used_meta:string,lock:string}
     */
    function ww_cards_paths(): array
    {
        static $cleaned = false;

        $root = dirname(__DIR__);
        $dataDir = ww_data_dir(ww_config());
        $lockDir = $dataDir . DIRECTORY_SEPARATOR . 'locks';

        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0775, true);
        }

        if (!$cleaned) {
            $cleaned = true;
            $orphans = glob($root . DIRECTORY_SEPARATOR . 'watchandwager_cards_usado.json.proc.*') ?: [];
            foreach ($orphans as $orphan) {
                if (is_file($orphan) && (time() - (int)@filemtime($orphan)) > 600) {
                    @unlink($orphan);
                }
            }
        }

        return [
            'public'      => $root . DIRECTORY_SEPARATOR . 'watchandwager_cards.json',
            'public_meta' => $root . DIRECTORY_SEPARATOR . 'watchandwager_cards.meta.json',
            'used'        => $root . DIRECTORY_SEPARATOR . 'watchandwager_cards_usado.json',
            'used_meta'   => $root . DIRECTORY_SEPARATOR . 'watchandwager_cards_usado.meta.json',
            'lock'        => $lockDir . DIRECTORY_SEPARATOR . 'watchandwager_cards.lock',
        ];
    }

    /**
     * @return resource|null
     */
    function ww_cards_lock(int $timeoutMs = 2000)
    {
        $paths = ww_cards_paths();
        $handle = @fopen($paths['lock'], 'c');

        if (!is_resource($handle)) {
            return null;
        }

        $deadline = microtime(true) + ($timeoutMs / 1000);

        while (true) {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }

            if (microtime(true) >= $deadline) {
                @fclose($handle);

                return null;
            }

            usleep(50000);
        }
    }

    /**
     * @param resource|null $handle
     */
    function ww_cards_unlock($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    function ww_cards_max_age(): int
    {
        $config = ww_config();

        return max(1, (int)($config['mtp']['max_age'] ?? 20));
    }

    /**
     * @return array{ok:bool,data:?array,meta:array<string,mixed>,age:?int,error:string,raw:string}
     */
    function ww_cards_read_payload(string $file, string $metaFile): array
    {
        if (!is_file($file)) {
            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No existe ' . basename($file), 'raw' => ''];
        }

        $raw = @file_get_contents($file);

        if ($raw === false || trim($raw) === '') {
            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'Archivo vacío ' . basename($file), 'raw' => ''];
        }

        $data = json_decode($raw, true);

        if (!is_array($data)) {
            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'JSON inválido en ' . basename($file), 'raw' => $raw];
        }

        $meta = [];

        if (is_file($metaFile)) {
            $decodedMeta = json_decode((string)@file_get_contents($metaFile), true);
            if (is_array($decodedMeta)) {
                $meta = $decodedMeta;
            }
        }

        // Sin meta no se puede saber la antigüedad real; se considera no fresca.
        $fetchedAt = isset($meta['fetched_at']) ? (int)$meta['fetched_at'] : 0;
        $age = $fetchedAt > 0 ? max(0, time() - $fetchedAt) : null;

        return [
            'ok'    => true,
            'data'  => $data,
            'meta'  => $meta,
            'age'   => $age,
            'error' => '',
            'raw'   => $raw,
        ];
    }

    /**
     * Consume el snapshot público y lo deja como _usado.
     * Devuelve los datos ya leídos del archivo renombrado.
     *
     * @return array{ok:bool,data:?array,meta:array<string,mixed>,age:?int,error:string,raw:string}
     */
    function ww_cards_handoff_public_to_used(): array
    {
        $paths = ww_cards_paths();
        $lock = ww_cards_lock();

        if ($lock === null) {
            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No se pudo obtener el lock de cards', 'raw' => ''];
        }

        if (!is_file($paths['public'])) {
            ww_cards_unlock($lock);

            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No existe el snapshot público', 'raw' => ''];
        }

        if (is_file($paths['used'])) {
            @unlink($paths['used']);
        }

        if (is_file($paths['used_meta'])) {
            @unlink($paths['used_meta']);
        }

        $moved = @rename($paths['public'], $paths['used']);

        if (!$moved) {
            // Windows puede fallar si el destino está bloqueado; copia + borrado.
            if (!@copy($paths['public'], $paths['used'])) {
                ww_cards_unlock($lock);

                return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No se pudo renombrar el snapshot público', 'raw' => ''];
            }

            @unlink($paths['public']);
        }

        if (is_file($paths['public_meta'])) {
            @rename($paths['public_meta'], $paths['used_meta']);
        }

        $payload = ww_cards_read_payload($paths['used'], $paths['used_meta']);
        ww_cards_unlock($lock);

        return $payload;
    }

    /**
     * Reclama el snapshot _usado con un nombre único, lo lee y lo elimina.
     *
     * @return array{ok:bool,data:?array,meta:array<string,mixed>,age:?int,error:string,raw:string}
     */
    function ww_cards_claim_used(): array
    {
        $paths = ww_cards_paths();
        $lock = ww_cards_lock();

        if ($lock === null) {
            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No se pudo obtener el lock de cards', 'raw' => ''];
        }

        if (!is_file($paths['used'])) {
            ww_cards_unlock($lock);

            return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No existe el snapshot usado', 'raw' => ''];
        }

        $suffix = '.proc.' . getmypid() . '.' . bin2hex(random_bytes(4));
        $tmp = $paths['used'] . $suffix;
        $tmpMeta = $paths['used_meta'] . $suffix;

        $moved = @rename($paths['used'], $tmp);

        if (!$moved) {
            if (!@copy($paths['used'], $tmp)) {
                ww_cards_unlock($lock);

                return ['ok' => false, 'data' => null, 'meta' => [], 'age' => null, 'error' => 'No se pudo reclamar el snapshot usado', 'raw' => ''];
            }

            @unlink($paths['used']);
        }

        if (is_file($paths['used_meta'])) {
            @rename($paths['used_meta'], $tmpMeta);
        }

        $payload = ww_cards_read_payload($tmp, $tmpMeta);

        // Consumir antes de procesar evita reprocesar el mismo JSON.
        @unlink($tmp);
        @unlink($tmpMeta);

        ww_cards_unlock($lock);

        return $payload;
    }

    /**
     * @param array{ok:bool,age:?int} $payload
     */
    function ww_cards_is_fresh(array $payload): bool
    {
        return !empty($payload['ok'])
            && $payload['age'] !== null
            && (int)$payload['age'] <= ww_cards_max_age();
    }

    /**
     * @param array<string, mixed> $context
     */
    function ww_cards_log(string $level, string $message, array $context = []): void
    {
        ww_log($level, 'cards_file: ' . $message, $context);
    }
}
