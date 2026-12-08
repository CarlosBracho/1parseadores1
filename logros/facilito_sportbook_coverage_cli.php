<?php

declare(strict_types=1);

require_once __DIR__ . '/facilito_sportbook_lib.php';
require_once __DIR__ . '/facilito_sportbook_ui.php';

$snapshot = fs_ui_snapshot();
$path = __DIR__ . '/facilito_sportbook_games.json';
$cov = fs_ui_coverage($snapshot, $path);
$out = [
    'ok' => (($cov['error'] ?? '') === ''),
    'overall' => $cov['overall'] ?? null,
    'parley_total' => (int) ($cov['parley_total'] ?? 0),
    'games_total' => (int) ($cov['games_total'] ?? 0),
    'v' => (int) ($cov['v'] ?? 0),
    'error' => (string) ($cov['error'] ?? ''),
];

// Archivo diario: permite comparar "ayer" en el panel de parseadores1.
$cachePath = __DIR__ . '/facilito_sportbook_coverage.json';
$vetDate = gmdate('Y-m-d', time() - 4 * 3600);
$archive = __DIR__ . '/facilito_sportbook_coverage-' . $vetDate . '.json';
if (is_file($cachePath) && @copy($cachePath, $archive)) {
    @chmod($archive, 0644);
}
$limit = gmdate('Y-m-d', time() - 4 * 3600 - 7 * 86400);
foreach (glob(__DIR__ . '/facilito_sportbook_coverage-*.json') ?: [] as $old) {
    if (preg_match('/facilito_sportbook_coverage-(\d{4}-\d{2}-\d{2})\.json$/', $old, $m) && $m[1] < $limit) {
        @unlink($old);
    }
}

fs_log('coverage', 'fin', $out);
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
