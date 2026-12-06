<?php

declare(strict_types=1);

/**
 * Panel de control del bot de respuestas (chat_auto).
 *
 * Acceso: chat_auto_panel.php?token=XXXX
 * Acciones: activar / pausar el envio real.
 *
 * El token se guarda en ww_data/chat_auto/panel_token y no se genera por web.
 */

require_once __DIR__ . '/chat_auto.php';

function ca_panel_token(): string
{
    $file = ca_file('panel_token');
    if (!is_file($file)) {
        http_response_code(503);
        exit('Falta ww_data/chat_auto/panel_token');
    }
    return trim((string) file_get_contents($file));
}

$token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');
if ($token === '' || !hash_equals(ca_panel_token(), $token)) {
    http_response_code(403);
    exit('Acceso denegado');
}

$msg = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    if ($accion === 'activar') {
        @file_put_contents(ca_file('activo'), date('Y-m-d H:i:s') . "\n");
        $msg = 'Envío ACTIVADO';
    } elseif ($accion === 'pausar') {
        @unlink(ca_file('activo'));
        $msg = 'Envío PAUSADO';
    }
    ca_log('panel: ' . $msg);
}

$state = ca_state();
$activo = ca_activo();
$servicio = trim((string) @shell_exec('systemctl is-active chat-auto 2>&1'));
if ($servicio === '') {
    $servicio = 'desconocido';
}

$lineas = [];
$file = ca_file('decisiones.jsonl');
if (is_file($file)) {
    $all = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $lineas = array_slice($all, -5000);
}
$total = 0;
$enviados = 0;
$tipos = [];
$ultimas = [];
foreach ($lineas as $ln) {
    $r = json_decode($ln, true);
    if (!is_array($r)) {
        continue;
    }
    $total++;
    if (!empty($r['enviado'])) {
        $enviados++;
    }
    $t = (string) ($r['tipo'] ?? '?');
    $tipos[$t] = ($tipos[$t] ?? 0) + 1;
}
$ultimas = array_reverse(array_slice($lineas, -40));

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Chat Auto · Control</title>
<style>
  body{font-family:system-ui,Segoe UI,Arial,sans-serif;background:#0f172a;color:#e2e8f0;margin:0;padding:24px}
  h1{font-size:20px;margin:0 0 16px}
  .card{background:#111827;border:1px solid #1f2937;border-radius:10px;padding:16px;margin-bottom:16px}
  .row{display:flex;gap:16px;flex-wrap:wrap}
  .stat{flex:1;min-width:140px}
  .stat b{display:block;font-size:22px;color:#34d399}
  .muted{color:#94a3b8;font-size:12px}
  .ok{color:#34d399}.bad{color:#f87171}.warn{color:#fbbf24}
  button{border:0;border-radius:8px;padding:10px 16px;font-weight:600;cursor:pointer}
  .on{background:#059669;color:#fff}.off{background:#b91c1c;color:#fff}
  table{width:100%;border-collapse:collapse;font-size:12px}
  th,td{text-align:left;padding:6px 8px;border-bottom:1px solid #1f2937;vertical-align:top}
  th{color:#94a3b8;font-weight:600}
  .pill{padding:2px 8px;border-radius:999px;font-size:11px}
  .p-codigo{background:#064e3b;color:#6ee7b7}
  .p-agradecimiento{background:#1e3a8a;color:#93c5fd}
  .p-rechazo{background:#7f1d1d;color:#fca5a5}
  .p-restringido{background:#78350f;color:#fcd34d}
  .p-no_aplica{background:#374151;color:#d1d5db}
</style>
</head>
<body>
<h1>🤖 Chat Auto · respuestas a taquillas</h1>

<?php if ($msg !== ''): ?>
  <div class="card <?= $activo ? 'ok' : 'warn' ?>"><b><?= h($msg) ?></b></div>
<?php endif; ?>

<div class="card row">
  <div class="stat"><span class="muted">Servicio</span><b class="<?= $servicio === 'active' ? 'ok' : 'bad' ?>"><?= h($servicio) ?></b></div>
  <div class="stat"><span class="muted">Envío real</span><b class="<?= $activo ? 'ok' : 'warn' ?>"><?= $activo ? 'ACTIVO' : 'PAUSADO' ?></b></div>
  <div class="stat"><span class="muted">Último id</span><b><?= (int) ($state['last_id'] ?? 0) ?></b></div>
  <div class="stat"><span class="muted">Decisiones</span><b><?= $total ?></b></div>
  <div class="stat"><span class="muted">Enviadas</span><b><?= $enviados ?></b></div>
</div>

<div class="card">
  <form method="post" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="token" value="<?= h($token) ?>">
    <?php if ($activo): ?>
      <button class="off" name="accion" value="pausar">Pausar envío real</button>
      <span class="muted">El bot seguirá leyendo pero no publicará nada.</span>
    <?php else: ?>
      <button class="on" name="accion" value="activar">Activar envío real</button>
      <span class="muted">Solo cuando estés conforme con el dry-run.</span>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <span class="muted">Tipos:</span>
  <?php foreach ($tipos as $t => $c): ?>
    <span class="pill p-<?= h($t) ?>"><?= h($t) ?>: <?= (int) $c ?></span>
  <?php endforeach; ?>
</div>

<div class="card">
  <h2 style="font-size:15px;margin:0 0 10px">Últimas decisiones</h2>
  <table>
    <tr><th>#</th><th>Usuario</th><th>Mensaje</th><th>Tipo</th><th>Respuesta</th><th>Env.</th></tr>
    <?php foreach ($ultimas as $ln): $r = json_decode($ln, true); if (!is_array($r)) continue; ?>
    <tr>
      <td><?= (int) ($r['id_mensaje'] ?? 0) ?></td>
      <td><?= h((string) ($r['usuario'] ?? '')) ?></td>
      <td class="muted"><?= h(mb_substr((string) ($r['mensaje'] ?? ''), 0, 80)) ?></td>
      <td><span class="pill p-<?= h((string) ($r['tipo'] ?? '')) ?>"><?= h((string) ($r['tipo'] ?? '')) ?></span></td>
      <td><?= h((string) ($r['respuesta'] ?? '')) ?></td>
      <td class="<?= !empty($r['enviado']) ? 'ok' : 'muted' ?>"><?= !empty($r['enviado']) ? 'sí' : '—' ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>

<p class="muted">chat_auto.php · dry-run por defecto · token en ww_data/chat_auto/panel_token</p>
</body>
</html>
