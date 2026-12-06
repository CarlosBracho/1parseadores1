<?php
/**
 * Script: watchandwager_reconfirmador_simulcast.php
 * Propósito: Módulo de Seguridad y Reconfirmación de Carreras Simulcast.
 * No altera ni interfiere con los scripts creadores originales.
 * Verifica el estado en la API de WatchAndWager y en la Base de Datos, y corrige discrepancias.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once('../Connections/conexionbanca.php');

$hoy = fechaactualbd();
$hora_actual = horaactual();
$dia_semana = (int)date('N', strtotime($hoy)); // 1=Lunes, 2=Martes, 3=Miércoles, ..., 7=Domingo
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reconfirmador de Carreras Simulcast</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f4f6f9; margin: 20px; color: #333; }
        .container { max-width: 1000px; margin: 0 auto; background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
        h2 { color: #1a5276; border-bottom: 2px solid #2980b9; padding-bottom: 10px; margin-top: 0; }
        .meta { font-size: 14px; color: #666; margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 15px; font-size: 13px; }
        th, td { border: 1px solid #ddd; padding: 8px 12px; text-align: left; }
        th { background: #2980b9; color: white; }
        tr:nth-child(even) { background: #f9f9f9; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 4px; font-weight: bold; font-size: 11px; }
        .badge-success { background: #27ae60; color: white; }
        .badge-warning { background: #f39c12; color: white; }
        .badge-info { background: #2980b9; color: white; }
        .badge-secondary { background: #7f8c8d; color: white; }
        .summary-box { display: flex; gap: 15px; margin-top: 20px; }
        .summary-card { flex: 1; padding: 15px; border-radius: 6px; text-align: center; color: white; }
        .bg-blue { background: #3498db; }
        .bg-green { background: #2ecc71; }
        .bg-orange { background: #e67e22; }
    </style>
</head>
<body>
<div class="container">
    <h2>Reconfirmador y Auditor de Carreras Simulcast</h2>
    <div class="meta">
        <strong>Fecha:</strong> <?php echo $hoy; ?> | 
        <strong>Hora:</strong> <?php echo $hora_actual; ?> | 
        <strong>Día:</strong> <?php echo date('l', strtotime($hoy)); ?> (<?php echo $dia_semana; ?>)
    </div>

<?php
// 1. Configuración de conexión HTTP con User-Agent
$opts = [
    "http" => [
        "method" => "GET",
        "header" => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36\r\n",
        "timeout" => 15
    ]
];
$context = stream_context_create($opts);

// 2. Consultar API WatchAndWager para recolectar información de Simulcast en tiempo real
$simulcast_detectado_api = [];

$cardsUrl = 'https://www.watchandwager.com/data/cards';
$cardsJson = @file_get_contents($cardsUrl, false, $context);

if ($cardsJson) {
    $cardsData = json_decode($cardsJson, true);
    $cardList = $cardsData['card_list'] ?? [];

    foreach ($cardList as $cardId => $card) {
        $apiTrackName = trim($card['name'] ?? '');
        $apiKey = strtoupper($apiTrackName);

        $esSimulcastCard = (stripos($apiTrackName, 'Simulcast') !== false);
        $motivoCard = $esSimulcastCard ? "API Card Name contiene 'Simulcast'" : "";

        // Regla de calendario Laurel Park en Lunes/Martes/Miércoles
        $esLaurel = (strpos($apiKey, 'LAUREL') !== false);
        if ($esLaurel && in_array($dia_semana, [1, 2, 3])) {
            $esSimulcastCard = true;
            $motivoCard = "Laurel Park opera como Simulcast (Lunes a Miércoles)";
        }

        $simulcast_detectado_api[$apiKey] = [
            'card_id' => $cardId,
            'nombre_api' => $apiTrackName,
            'es_simulcast_card' => $esSimulcastCard,
            'motivo' => $motivoCard,
            'races' => []
        ];

        if (!$esSimulcastCard) {
            $detailUrl = "https://www.watchandwager.com/cards/{$cardId}?results=true";
            $detailJson = @file_get_contents($detailUrl, false, $context);
            if ($detailJson) {
                $detailData = json_decode($detailJson, true);
                $cardRacecardName = $detailData['racecard']['name'] ?? '';
                if (stripos($cardRacecardName, 'Simulcast') !== false) {
                    $simulcast_detectado_api[$apiKey]['es_simulcast_card'] = true;
                    $simulcast_detectado_api[$apiKey]['motivo'] = "Detalle Racecard contiene 'Simulcast'";
                } else {
                    $races = $detailData['racecard']['races'] ?? [];
                    foreach ($races as $rNum => $rInfo) {
                        $rName = $rInfo['name'] ?? '';
                        $rDesc = $rInfo['description'] ?? '';
                        $rCond = $rInfo['conditions'] ?? '';
                        if (stripos($rName, 'Simulcast') !== false || stripos($rDesc, 'Simulcast') !== false || stripos($rCond, 'Simulcast') !== false) {
                            $simulcast_detectado_api[$apiKey]['races'][$rNum] = true;
                        }
                    }
                }
            }
        }
    }
}

// 3. Obtener carreras de hoy registradas en la base de datos
$query_carreras = sprintf(
    "SELECT c.cod_carrera, c.cod_hipodromo, c.nom_hipodromo, c.nom_hipodromo_hpi, c.num_carrera, c.simulcast
     FROM carrera c
     WHERE c.fec_carrera = %s
     ORDER BY c.nom_hipodromo ASC, c.num_carrera ASC",
    GetSQLValueString($hoy, "date")
);
$res_carreras = mysqli_query($conexionbanca, $query_carreras) or die(mysqli_error($conexionbanca));

$total_revisadas = 0;
$total_corregidas = 0;
$total_simulcast = 0;
$total_normales = 0;

echo "<table>";
echo "<thead><tr>
        <th>ID</th>
        <th>Hipódromo</th>
        <th>Carrera</th>
        <th>Estado en BD</th>
        <th>Detección Real</th>
        <th>Acción / Motivo</th>
      </tr></thead><tbody>";

while ($car = mysqli_fetch_assoc($res_carreras)) {
    $total_revisadas++;
    $codCarrera  = (int)$car['cod_carrera'];
    $nomHipo     = strtoupper(trim($car['nom_hipodromo']));
    $nomHpi      = strtoupper(trim($car['nom_hipodromo_hpi']));
    $raceNum     = (int)$car['num_carrera'];
    $simulcastBD = (int)$car['simulcast'];

    $debeSerSimulcast = false;
    $motivoDeteccion = "";

    // A. Regla por nombre en BD
    if (stripos($nomHipo, 'SIMULCAST') !== false || stripos($nomHpi, 'SIMULCAST') !== false) {
        $debeSerSimulcast = true;
        $motivoDeteccion = "Nombre en BD contiene 'SIMULCAST'";
    }

    // B. Regla calendario Laurel Park (Lunes a Miércoles)
    if (!$debeSerSimulcast && ($nomHipo === 'LAUREL PARK' || $nomHpi === 'LAUREL' || strpos($nomHipo, 'LAUREL') !== false)) {
        if (in_array($dia_semana, [1, 2, 3])) {
            $debeSerSimulcast = true;
            $motivoDeteccion = "Laurel Park opera como Simulcast (Lunes a Miércoles)";
        }
    }

    // C. Verificación contra API WatchAndWager
    if (!$debeSerSimulcast && isset($simulcast_detectado_api[$nomHpi])) {
        $apiInfo = $simulcast_detectado_api[$nomHpi];
        if (!empty($apiInfo['es_simulcast_card'])) {
            $debeSerSimulcast = true;
            $motivoDeteccion = $apiInfo['motivo'];
        } elseif (!empty($apiInfo['races'][$raceNum])) {
            $debeSerSimulcast = true;
            $motivoDeteccion = "Carrera #$raceNum especificada como Simulcast en API";
        }
    }

    $esperado = $debeSerSimulcast ? 1 : 0;
    $accionTexto = "";

    if ($simulcastBD !== $esperado) {
        $updateSQL = sprintf(
            "UPDATE carrera SET simulcast = %s WHERE cod_carrera = %s",
            GetSQLValueString($esperado, "int"),
            GetSQLValueString($codCarrera, "int")
        );
        mysqli_query($conexionbanca, $updateSQL);
        $total_corregidas++;
        $accionTexto = "<span class='badge badge-warning'>CORREGIDO: " . ($esperado == 1 ? "Puesto a SIMULCAST" : "Puesto a NORMAL") . "</span> <br><small>$motivoDeteccion</small>";
    } else {
        if ($esperado === 1) {
            $accionTexto = "<span class='badge badge-info'>Confirmado Simulcast</span> <br><small>$motivoDeteccion</small>";
        } else {
            $accionTexto = "<span class='badge badge-secondary'>Confirmado Normal</span>";
        }
    }

    if ($esperado === 1) {
        $total_simulcast++;
    } else {
        $total_normales++;
    }

    echo "<tr>
            <td>$codCarrera</td>
            <td><strong>{$car['nom_hipodromo']}</strong></td>
            <td>#$raceNum</td>
            <td>" . ($simulcastBD == 1 ? "<span class='badge badge-info'>SIMULCAST (1)</span>" : "<span class='badge badge-secondary'>NORMAL (0)</span>") . "</td>
            <td>" . ($esperado == 1 ? "<span class='badge badge-info'>SIMULCAST (1)</span>" : "<span class='badge badge-secondary'>NORMAL (0)</span>") . "</td>
            <td>$accionTexto</td>
          </tr>";
}

echo "</tbody></table>";
?>

    <div class="summary-box">
        <div class="summary-card bg-blue">
            <h3><?php echo $total_revisadas; ?></h3>
            <p>Carreras Auditadas</p>
        </div>
        <div class="summary-card bg-green">
            <h3><?php echo $total_simulcast; ?></h3>
            <p>Total en Simulcast</p>
        </div>
        <div class="summary-card bg-orange">
            <h3><?php echo $total_corregidas; ?></h3>
            <p>Discrepancias Corregidas</p>
        </div>
    </div>
</div>
</body>
</html>
