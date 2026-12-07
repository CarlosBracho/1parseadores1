<?php
if (!isset($_SESSION)) {
    session_start();
}
require_once('../Connections/conexionbanca.php');
$MM_authorizedUsers = "A";
$MM_restrictGoTo = "../index.php";
include("../includes/comprobar_acceso.php");
require_once(__DIR__ . '/ia_admin_lib.php');

$h = static fn(?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$hoyVet = gmdate('Y-m-d', time() + 6 * 3600);
$desde = trim((string) ($_GET['desde'] ?? $hoyVet));
$hasta = trim((string) ($_GET['hasta'] ?? $desde));
$okDate = static function (string $d): bool {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt instanceof DateTimeImmutable && $dt->format('Y-m-d') === $d;
};
if (!$okDate($desde)) {
    $desde = $hoyVet;
}
if (!$okDate($hasta)) {
    $hasta = $desde;
}
if ($hasta < $desde) {
    [$desde, $hasta] = [$hasta, $desde];
}
$usuario = trim((string) ($_GET['usuario'] ?? ''));
$origen = (string) ($_GET['origen'] ?? '');
if (!in_array($origen, ['', 'panel', 'cron', 'manual'], true)) {
    $origen = '';
}
$estado = (string) ($_GET['estado'] ?? '');
if (!in_array($estado, ['', 'ok', 'error'], true)) {
    $estado = '';
}

$where = ["DATE(DATE_ADD(creado, INTERVAL 6 HOUR)) BETWEEN '" . mysqli_real_escape_string($conexionbanca, $desde) . "' AND '" . mysqli_real_escape_string($conexionbanca, $hasta) . "'"];
if ($usuario !== '') {
    $where[] = "usuario='" . mysqli_real_escape_string($conexionbanca, $usuario) . "'";
}
if ($origen !== '') {
    $where[] = "origen='" . mysqli_real_escape_string($conexionbanca, $origen) . "'";
}
if ($estado === 'ok') {
    $where[] = 'ok=1';
} elseif ($estado === 'error') {
    $where[] = 'ok=0';
}
$whereSql = implode(' AND ', $where);

$total = (int) (ia_admin_qa($conexionbanca, "SELECT COUNT(*) AS n FROM ia_uso_log WHERE $whereSql")[0]['n'] ?? 0);
$resumen = ia_admin_qa($conexionbanca, "SELECT COUNT(*) AS llamadas, COALESCE(SUM(nombres),0) AS nombres, COALESCE(SUM(resueltos),0) AS resueltos, COALESCE(SUM(tokens_in),0) AS tin, COALESCE(SUM(tokens_out),0) AS tout, COALESCE(SUM(costo_usd),0) AS costo, COALESCE(SUM(allowance_usd),0) AS allowance FROM ia_uso_log WHERE $whereSql")[0] ?? [];
$pagina = max(1, (int) ($_GET['pagina'] ?? 1));
$porPagina = 50;
$paginas = max(1, (int) ceil($total / $porPagina));
if ($pagina > $paginas) {
    $pagina = $paginas;
}
$offset = ($pagina - 1) * $porPagina;
$filas = $total > 0 ? ia_admin_qa($conexionbanca, "SELECT id, creado, usuario, usuario_id, ip, origen, contexto, modelo, nombres, resueltos, ok, http_code, tokens_in, tokens_out, costo_usd, allowance_usd, duracion_ms, detalle, error FROM ia_uso_log WHERE $whereSql ORDER BY id DESC LIMIT $offset,$porPagina") : [];

$baseQs = ['desde' => $desde, 'hasta' => $hasta, 'usuario' => $usuario, 'origen' => $origen, 'estado' => $estado];
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
<title>.:Apuestas Hípicas:.</title>
<style>
body { background-color:#eeeeee; padding:0; margin:0 auto; font-family:"Lucida Grande",Verdana,Arial,"Bitstream Vera Sans",sans-serif; font-size:11px; }
.ia-card { background:#fff; border:1px solid #d7d7d7; border-radius:6px; padding:10px 12px; min-width:130px; }
.ia-cards { display:flex; gap:10px; flex-wrap:wrap; margin:10px 0 16px; }
.ia-card .l { color:#777; font-size:10px; text-transform:uppercase; letter-spacing:.5px; }
.ia-card .v { font-size:20px; font-weight:bold; color:#222; margin-top:2px; }
.ia-card .s { color:#777; font-size:10px; margin-top:2px; }
.ia-table th { background:#5EAEFF; color:#fff; font-size:11px; padding:6px 7px; text-align:left; }
.ia-table td { padding:5px 7px; border-bottom:1px solid #e5e5e5; vertical-align:top; }
.ia-table tr:hover td { background:#FFFFDD; }
.ia-pill { display:inline-block; padding:1px 7px; border-radius:10px; font-size:10px; font-weight:bold; }
.ia-ok { background:#e7f7ec; color:#137a34; }
.ia-bad { background:#fdeaea; color:#a11; }
.ia-muted { color:#888; }
.ia-filters { background:#fff; border:1px solid #d7d7d7; border-radius:6px; padding:10px 12px; margin:10px 0; display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; }
.ia-filters label { display:block; color:#666; font-size:10px; text-transform:uppercase; margin-bottom:2px; }
.ia-filters input, .ia-filters select { border:1px solid #bbb; border-radius:4px; padding:4px 6px; font-size:12px; }
.ia-filters button { background:#23528c; color:#fff; border:0; border-radius:4px; padding:6px 12px; font-size:12px; cursor:pointer; }
.ia-detail pre { max-width:620px; max-height:220px; overflow:auto; background:#f7f7f7; border:1px solid #ddd; padding:6px; font-size:10px; white-space:pre-wrap; word-break:break-word; }
.ia-pager { margin:12px 0; }
.ia-pager a, .ia-pager span { display:inline-block; padding:4px 8px; margin-right:4px; border:1px solid #ccc; border-radius:4px; background:#fff; color:#23528c; text-decoration:none; }
.ia-pager span { background:#eee; color:#777; }
</style>
<link href="../estilo/admin.css" rel="stylesheet" type="text/css" />
<link rel="stylesheet" type="text/css" href="../css/bootstrap.min.css"/>
</head>
<body onload="Javascript:history.go(1);" onunload="Javascript:history.go(1);">
<div class="container">
  <div class="header" style="height:100px; background:#333">
    <?php include("../includes/cabeceraamericana.php"); ?>
    <div id="menu" style="height:50px; padding:0px 0px 0px 50px; margin:-10px 0px 0px 0px">
      <div class="triangulo_sup"></div>
      <div style="background:#F90; margin:0px 0px 0px 0px; padding:0px 20px 5px 20px; word-spacing: normal; position:absolute; border-radius: 0px 0px 5px 5px;">
        <?php include("../includes/cabeceraadmin.php"); ?>
      </div>
    </div>
  </div>
  <div style="background:#333; height:25px; color:#FFFFFF; padding:25px 15px 0px 0px; text-align:right;" id="datosUsuario">
    <div style="background:#333; position:absolute; border-radius:0px 0px 5px 5px; padding:15px; text-align:center; margin:20px 0px 0px 0px; width:240px; font-size:16px">
      Uso de IA<br/>
    </div>
    Usuario: <?php echo "  " . $h($_SESSION['MM_nom_usuario'] ?? '') . " - "; echo vfechaActual(); ?> |
    <span id="reloj"></span>
  </div>
  <div class="contentAdmin">
    <div style="padding:18px 16px 40px; font-size:12px">
      <h2 style="font-size:22px; margin:0 0 4px; color:#222">Historial de uso de IA</h2>
      <p style="color:#666; margin:0 0 10px">
        Quién y cuándo usó la IA del matcher de equipos. Horas en <b>VET</b> (BD en HST + 6 h).
        La clave de OpenCode nunca se guarda aquí.
      </p>

      <form class="ia-filters" method="get" action="ia_uso_lista.php">
        <div><label>Desde</label><input type="date" name="desde" value="<?= $h($desde) ?>" /></div>
        <div><label>Hasta</label><input type="date" name="hasta" value="<?= $h($hasta) ?>" /></div>
        <div><label>Usuario</label><input type="text" name="usuario" value="<?= $h($usuario) ?>" placeholder="todos" /></div>
        <div><label>Origen</label>
          <select name="origen">
            <option value="" <?= $origen === '' ? 'selected' : '' ?>>Todos</option>
            <option value="panel" <?= $origen === 'panel' ? 'selected' : '' ?>>Panel</option>
            <option value="cron" <?= $origen === 'cron' ? 'selected' : '' ?>>Cron</option>
            <option value="manual" <?= $origen === 'manual' ? 'selected' : '' ?>>Manual</option>
          </select>
        </div>
        <div><label>Estado</label>
          <select name="estado">
            <option value="" <?= $estado === '' ? 'selected' : '' ?>>Todos</option>
            <option value="ok" <?= $estado === 'ok' ? 'selected' : '' ?>>OK</option>
            <option value="error" <?= $estado === 'error' ? 'selected' : '' ?>>Error</option>
          </select>
        </div>
        <div><button type="submit">Filtrar</button></div>
        <div><a class="ia-muted" href="ia_uso_lista.php">Hoy</a></div>
      </form>

      <div class="ia-cards">
        <div class="ia-card"><div class="l">Llamadas</div><div class="v"><?= number_format((int) ($resumen['llamadas'] ?? 0)) ?></div><div class="s">en el rango</div></div>
        <div class="ia-card"><div class="l">Nombres</div><div class="v"><?= number_format((int) ($resumen['nombres'] ?? 0)) ?></div><div class="s"><?= number_format((int) ($resumen['resueltos'] ?? 0)) ?> resueltos</div></div>
        <div class="ia-card"><div class="l">Tokens</div><div class="v" style="font-size:16px"><?= number_format((int) ($resumen['tin'] ?? 0)) ?> / <?= number_format((int) ($resumen['tout'] ?? 0)) ?></div><div class="s">entrada / salida</div></div>
        <div class="ia-card"><div class="l">Costo</div><div class="v" style="font-size:16px">$<?= number_format((float) ($resumen['costo'] ?? 0), 6) ?></div><div class="s">allowance $<?= number_format((float) ($resumen['allowance'] ?? 0), 6) ?></div></div>
      </div>

      <div style="overflow-x:auto">
        <table class="ia-table" style="width:100%; border-collapse:collapse; background:#fff">
          <thead>
            <tr>
              <th>Fecha/hora VET</th><th>Usuario</th><th>IP</th><th>Origen</th><th>Contexto</th>
              <th>Modelo</th><th>Nombres</th><th>Resueltos</th><th>HTTP</th><th>Tokens</th>
              <th>Costo</th><th>Duración</th><th>Estado</th><th>Detalle</th>
            </tr>
          </thead>
          <tbody>
          <?php if ($filas === []): ?>
            <tr><td colspan="14" class="ia-muted">Sin usos registrados en el rango.</td></tr>
          <?php else: ?>
            <?php foreach ($filas as $r): ?>
              <tr>
                <td><b><?= $h(ia_vet((string) $r['creado'])) ?></b><div class="ia-muted"><?= $h(ia_vet_age((string) $r['creado'])) ?></div></td>
                <td><b><?= $h((string) $r['usuario']) ?></b><?php if ((int) $r['usuario_id'] > 0): ?><div class="ia-muted">id <?= (int) $r['usuario_id'] ?></div><?php endif; ?></td>
                <td><?= $h((string) $r['ip']) ?></td>
                <td><?= $h((string) $r['origen']) ?></td>
                <td><?= $h((string) $r['contexto']) ?></td>
                <td><?= $h((string) $r['modelo']) ?></td>
                <td><?= (int) $r['nombres'] ?></td>
                <td><?= (int) $r['resueltos'] ?></td>
                <td><?= (int) $r['http_code'] ?></td>
                <td><?= number_format((int) $r['tokens_in']) ?> / <?= number_format((int) $r['tokens_out']) ?></td>
                <td>$<?= number_format((float) $r['costo_usd'], 6) ?></td>
                <td><?= number_format((int) $r['duracion_ms'] / 1000, 2) ?> s</td>
                <td>
                  <?php if ((int) $r['ok'] === 1): ?>
                    <span class="ia-pill ia-ok">OK</span>
                  <?php else: ?>
                    <span class="ia-pill ia-bad">Error</span>
                    <div class="ia-muted"><?= $h((string) $r['error']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="ia-detail">
                  <?php $det = (string) ($r['detalle'] ?? ''); ?>
                  <?php if ($det !== ''): ?>
                    <details><summary>Ver</summary><pre><?= $h(strlen($det) > 6000 ? substr($det, 0, 6000) . '…' : $det) ?></pre></details>
                  <?php else: ?>
                    <span class="ia-muted">—</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
          </tbody>
        </table>
      </div>

      <?php if ($paginas > 1): ?>
        <div class="ia-pager">
          <?php for ($p = 1; $p <= $paginas; $p++): ?>
            <?php if ($p === $pagina): ?>
              <span><?= $p ?></span>
            <?php else: ?>
              <a href="ia_uso_lista.php?<?= $h(http_build_query($baseQs + ['pagina' => $p])) ?>"><?= $p ?></a>
            <?php endif; ?>
          <?php endfor; ?>
        </div>
      <?php endif; ?>

      <p style="margin-top:16px; color:#666">
        <a href="../generador_logros_revision.php#ia">Resolver nombres con IA</a> ·
        <a href="index.php">Inicio del admin</a>
      </p>
    </div>
  </div>
  <div class="footer">Copyright © Apuestas Hípicas</div>
</div>
</body>
</html>
