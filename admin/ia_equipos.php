<?php
if (!isset($_SESSION)) {
    session_start();
}
require_once('../Connections/conexionbanca.php');
$MM_authorizedUsers = "A";
$MM_restrictGoTo = "../index.php";
include("../includes/comprobar_acceso.php");
require_once(__DIR__ . '/ia_admin_lib.php');
require_once(__DIR__ . '/../logros/ia_equipos_lib.php');

$qa = static fn(string $sql): array => ia_admin_qa($conexionbanca, $sql);
$localSnap = dirname(__DIR__) . '/logros/sella_2027_games.json';
$remoteUrl = 'https://parseadores2.us.to/logros/sella_2027_games.json';
$faltan = gl_nombres_sin_mapear($qa, $localSnap, $remoteUrl);
$p2teams = gl_p2_equipos($qa, 7);
$catalogo = gl_catalogo_equipos($qa);
$esc = static fn(string $s): string => mysqli_real_escape_string($conexionbanca, $s);
$h = static fn(?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if (empty($_SESSION['ia_csrf'])) {
    $_SESSION['ia_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['ia_csrf'];

$total = count($faltan);
$conCandidatos = 0;
$candsPorNombre = [];
$fuentesCands = [];
foreach ($faltan as $i => $f) {
    $cands = gl_candidatos_para($f['nombre'], $f['deporte'], $p2teams[$f['deporte']] ?? [], 8);
    $fuente = 'producción';
    if ($cands === []) {
        $cands = gl_candidatos_catalogo($qa, $f['nombre'], $f['deporte'], 8, $catalogo);
        $fuente = 'catálogo';
    }
    $candsPorNombre[$i] = $cands;
    $fuentesCands[$i] = $fuente;
    if ($cands !== []) {
        $conCandidatos++;
    }
}

$cacheEstados = [];
foreach ($faltan as $f) {
    $rows = $qa("SELECT id, id_p1equipo, confianza, estado FROM ia_equipos_cache WHERE nombre_norm='" . $esc($f['norm']) . "' AND deporte='" . $esc($f['deporte']) . "' LIMIT 1");
    $cacheEstados[$f['deporte'] . '|' . $f['norm']] = $rows[0] ?? null;
}

$mostrar = array_slice($faltan, 0, 120, true);
?>
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
<title>.:Apuestas Hípicas:.</title>
<style>
body { background-color:#eeeeee; padding:0; margin:0 auto; font-family:"Lucida Grande",Verdana,Arial,"Bitstream Vera Sans",sans-serif; font-size:11px; }
.ia-card { background:#fff; border:1px solid #d7d7d7; border-radius:6px; padding:12px 14px; min-width:150px; }
.ia-cards { display:flex; gap:12px; flex-wrap:wrap; margin:12px 0 18px; }
.ia-card .l { color:#777; font-size:10px; text-transform:uppercase; letter-spacing:.5px; }
.ia-card .v { font-size:22px; font-weight:bold; color:#222; margin-top:2px; }
.ia-card .s { color:#777; font-size:11px; margin-top:2px; }
.ia-table th { background:#5EAEFF; color:#fff; font-size:11px; padding:6px 7px; }
.ia-table td { padding:5px 7px; border-bottom:1px solid #e5e5e5; vertical-align:top; }
.ia-table tr:hover td { background:#FFFFDD; }
.ia-btn { background:#7c3aed; color:#fff; border:0; border-radius:5px; padding:8px 14px; font-size:12px; font-weight:bold; cursor:pointer; }
.ia-btn:disabled { background:#aaa; cursor:wait; }
.ia-mini { background:#eee; color:#333; border:1px solid #ccc; border-radius:4px; padding:4px 8px; font-size:11px; cursor:pointer; }
.ia-cand { color:#555; font-size:11px; line-height:1.45; }
.ia-cand b { color:#222; }
.ia-pill { display:inline-block; padding:1px 7px; border-radius:10px; font-size:10px; font-weight:bold; }
.ia-ok { background:#e7f7ec; color:#137a34; }
.ia-warn { background:#fff6dd; color:#8a6200; }
.ia-bad { background:#fdeaea; color:#a11; }
.ia-muted { color:#888; }
.ia-result { margin-top:16px; }
.ia-result table { width:100%; border-collapse:collapse; background:#fff; }
.ia-result th { background:#333; color:#fff; text-align:left; padding:6px 7px; font-size:11px; }
.ia-result td { padding:5px 7px; border-bottom:1px solid #e5e5e5; font-size:11px; }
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
      IA · Equipos<br/>
    </div>
    Usuario: <?php echo "  " . $h($_SESSION['MM_nom_usuario'] ?? '') . " - "; echo vfechaActual(); ?> |
    <span id="reloj"></span>
  </div>
  <div class="contentAdmin">
    <div style="padding:18px 16px 40px; font-size:12px">
      <h2 style="font-size:22px; margin:0 0 4px; color:#222">IA · resolución de nombres</h2>
      <p style="color:#666; margin:0 0 10px; font-size:12px">
        La IA solo se ejecuta al pulsar el botón. Máximo <b>10 nombres por lote</b>.
        Los resultados se guardan en caché y quedan disponibles para el panel de cobertura.
      </p>

      <div class="ia-cards">
        <div class="ia-card"><div class="l">Sin mapear</div><div class="v"><?= (int) $total ?></div><div class="s">nombres en el snapshot</div></div>
        <div class="ia-card"><div class="l">Con candidatos</div><div class="v"><?= (int) $conCandidatos ?></div><div class="s">producción o catálogo</div></div>
        <div class="ia-card"><div class="l">Modelo</div><div class="v" style="font-size:15px">DeepSeek V4.1 Flash</div><div class="s">OpenCode Go · solo bajo demanda</div></div>
        <div class="ia-card"><div class="l">Límites</div><div class="v" style="font-size:15px">50 / 20</div><div class="s">nombres/día global / por usuario</div></div>
      </div>

      <?php if ($total === 0): ?>
        <div class="ia-card" style="max-width:720px">No hay nombres sin mapear con el snapshot actual.</div>
      <?php elseif ($conCandidatos === 0): ?>
        <div class="ia-card" style="max-width:760px">
          Hay <b><?= (int) $total ?></b> nombres sin mapear, pero producción no tiene equipos candidatos en <code>p2juegos</code> en los últimos 7 días.
          No se puede resolver con IA todavía; espera a que producción cree juegos o revisa el mapeo manual.
        </div>
      <?php else: ?>
        <div style="margin:10px 0 8px">
          <button type="button" class="ia-mini" id="ia-sel10">Seleccionar 10</button>
          <button type="button" class="ia-mini" id="ia-clear">Limpiar</button>
          <button type="button" class="ia-btn" id="ia-btn">Resolver seleccionados con IA</button>
          <span class="ia-muted" style="margin-left:8px">Los resultados con confianza &lt; 0.95 quedan como sugerencia; apruébalos en la tabla.</span>
        </div>

        <div style="overflow-x:auto">
          <table class="ia-table" style="width:100%; border-collapse:collapse; background:#fff">
            <thead>
              <tr>
                <th style="width:34px">Sel</th>
                <th>Nombre Sella</th>
                <th>Deporte</th>
                <th style="width:60px">Juegos</th>
                <th>Candidatos (producción o catálogo)</th>
                <th style="width:170px">Caché / estado</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($mostrar as $i => $f): ?>
              <?php
                $cands = $candsPorNombre[$i] ?? [];
                $ce = $cacheEstados[$f['deporte'] . '|' . $f['norm']] ?? null;
                $nombreAttr = $h($f['nombre']);
                $deporteAttr = $h($f['deporte']);
              ?>
              <tr>
                <td>
                  <?php if ($cands !== []): ?>
                    <input type="checkbox" name="sel" data-nombre="<?= $nombreAttr ?>" data-deporte="<?= $deporteAttr ?>" />
                  <?php else: ?>
                    <span class="ia-muted">—</span>
                  <?php endif; ?>
                </td>
                <td><b><?= $h($f['nombre']) ?></b><div class="ia-muted"><?= $h($f['norm']) ?></div></td>
                <td><?= $h($f['deporte_nombre']) ?> <span class="ia-muted">(<?= $h($f['deporte']) ?>)</span></td>
                <td><?= (int) $f['juegos'] ?></td>
                <td class="ia-cand">
                  <?php if ($cands === []): ?>
                    <span class="ia-bad">Sin candidatos</span>
                  <?php else: ?>
                    <?php foreach (array_slice($cands, 0, 4) as $c): ?>
                      <div><b>#<?= (int) $c['id'] ?></b> <?= $h($c['nombre']) ?> <span class="ia-muted">(<?= $h((string) $c['pct']) ?>%)</span></div>
                    <?php endforeach; ?>
                    <?php if (count($cands) > 4): ?><div class="ia-muted">+<?= count($cands) - 4 ?> más…</div><?php endif; ?>
                    <div class="ia-muted">fuente: <?= $h($fuentesCands[$i] ?? '') ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (!is_array($ce)): ?>
                    <span class="ia-muted">—</span>
                  <?php elseif (in_array(($ce['estado'] ?? ''), ['sin_match', 'rechazado'], true)): ?>
                    <span class="ia-pill ia-bad"><?= $h(($ce['estado'] ?? '') === 'sin_match' ? 'sin coincidencia' : 'rechazado') ?></span>
                    <div style="margin-top:4px">
                      <form method="post" action="ia_cache_accion.php" style="display:inline">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>" />
                        <input type="hidden" name="id" value="<?= (int) $ce['id'] ?>" />
                        <input type="hidden" name="accion" value="borrar" />
                        <button type="submit" class="ia-mini">Reintentar</button>
                      </form>
                    </div>
                  <?php elseif (($ce['estado'] ?? '') === 'sugerido'): ?>
                    <span class="ia-pill ia-warn">sugerido #<?= (int) $ce['id_p1equipo'] ?> · <?= $h(number_format((float) $ce['confianza'], 2)) ?></span>
                    <div style="margin-top:4px">
                      <form method="post" action="ia_cache_accion.php" style="display:inline">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>" />
                        <input type="hidden" name="id" value="<?= (int) $ce['id'] ?>" />
                        <input type="hidden" name="accion" value="aprobar" />
                        <button type="submit" class="ia-mini">Aprobar</button>
                      </form>
                      <form method="post" action="ia_cache_accion.php" style="display:inline">
                        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>" />
                        <input type="hidden" name="id" value="<?= (int) $ce['id'] ?>" />
                        <input type="hidden" name="accion" value="rechazar" />
                        <button type="submit" class="ia-mini">Rechazar</button>
                      </form>
                    </div>
                  <?php else: ?>
                    <span class="ia-pill ia-ok"><?= $h((string) $ce['estado']) ?> #<?= (int) $ce['id_p1equipo'] ?> · <?= $h(number_format((float) $ce['confianza'], 2)) ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if ($total > count($mostrar)): ?>
          <p class="ia-muted">Mostrando <?= count($mostrar) ?> de <?= (int) $total ?> nombres. Resuelve por lotes y recarga para ver el resto.</p>
        <?php endif; ?>
        <div id="ia-resultado" class="ia-result"></div>
      <?php endif; ?>

      <p style="margin-top:18px; color:#666">
        Ver <a href="ia_uso_lista.php">historial de uso de IA</a> ·
        Volver al <a href="index.php">inicio del admin</a>.
      </p>
    </div>
  </div>
  <div class="footer">Copyright © Apuestas Hípicas</div>
</div>
<script>
(function () {
  var csrf = <?= json_encode($csrf) ?>;
  var btn = document.getElementById('ia-btn');
  var result = document.getElementById('ia-resultado');

  function checks() {
    return Array.prototype.slice.call(document.querySelectorAll('input[name="sel"]:checked'));
  }

  function esc(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
      return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
    });
  }

  function render(data) {
    if (!result) return;
    if (!data || data.ok !== true) {
      result.innerHTML = '<div class="ia-card ia-bad" style="max-width:760px">' + esc((data && data.error) || 'Error de IA') + '</div>';
      return;
    }
    var rows = data.resultados || [];
    var html = '<h3 style="font-size:16px;margin:0 0 8px">Resultado</h3>';
    html += '<table><thead><tr><th>Nombre</th><th>Deporte</th><th>ID</th><th>Confianza</th><th>Estado</th><th>Caché</th></tr></thead><tbody>';
    rows.forEach(function (r) {
      html += '<tr><td>' + esc(r.nombre) + '</td><td>' + esc(r.deporte) + '</td><td>' + esc(r.id) + '</td><td>' + esc(r.confianza) + '</td><td>' + esc(r.estado) + '</td><td>' + (r.cache ? 'sí' : 'no') + '</td></tr>';
    });
    html += '</tbody></table>';
    if (data.usage) {
      html += '<p class="ia-muted">Tokens: ' + esc(data.usage.total_tokens) + ' · costo: $' + esc(data.usage.costo_usd) + ' · allowance: $' + esc(data.usage.allowance_usd) + ' · finish: ' + esc(data.usage.finish_reason) + '</p>';
    }
    html += '<p><button type="button" class="ia-mini" onclick="location.reload()">Recargar para ver la caché</button></p>';
    result.innerHTML = html;
  }

  if (btn) {
    btn.addEventListener('click', function () {
      var sel = checks();
      if (sel.length === 0) { alert('Selecciona al menos un nombre.'); return; }
      if (sel.length > 10) { alert('Máximo 10 nombres por lote.'); return; }
      var equipos = sel.map(function (c) {
        return { nombre: c.getAttribute('data-nombre'), deporte: c.getAttribute('data-deporte') };
      });
      btn.disabled = true;
      btn.textContent = 'Consultando IA...';
      fetch('ia_match_ajax.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ csrf: csrf, equipos: equipos })
      }).then(function (r) { return r.json(); }).then(function (data) {
        render(data);
      }).catch(function (e) {
        render({ ok: false, error: 'No se pudo contactar al gateway: ' + e });
      }).finally(function () {
        btn.disabled = false;
        btn.textContent = 'Resolver seleccionados con IA';
      });
    });
  }

  var sel10 = document.getElementById('ia-sel10');
  if (sel10) {
    sel10.addEventListener('click', function () {
      var all = Array.prototype.slice.call(document.querySelectorAll('input[name="sel"]'));
      all.forEach(function (c) { c.checked = false; });
      all.slice(0, 10).forEach(function (c) { c.checked = true; });
    });
  }
  var clear = document.getElementById('ia-clear');
  if (clear) {
    clear.addEventListener('click', function () {
      Array.prototype.slice.call(document.querySelectorAll('input[name="sel"]')).forEach(function (c) { c.checked = false; });
    });
  }
})();
</script>
</body>
</html>
