<!doctype html>
<html lang="en">
  <head>
    <!-- Required meta tags -->
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

    <!-- Bootstrap CSS -->
    <link rel="stylesheet" href="../css/bootstrap.min4.5.2.css">
    <link href="../fonts/font-awesome.min4.7.0.css" rel="stylesheet">
    <title>Hello, world!</title>
  </head>
  <body>
<table border>

<?php
        echo "<tr>";
        echo "<td>DisplayName DisplayName DisplayName</td>";
        echo "<td>RaceNum</td>";
        echo "<td>restante</td>";
        echo "<td>hora cierre</td>";
        echo "<td>status</td>";
        echo "</tr>";
if (!isset($_SESSION)) {
    session_start();
} require_once('../Connections/conexionbanca.php');
require_once(__DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_http.php');
require_once(__DIR__ . DIRECTORY_SEPARATOR . 'watchandwager_cards_file.php');
set_time_limit(0);

if (!function_exists('ww_leer_snapshot_solo_lectura')) {
    /**
     * Lee el snapshot que deja watchandwager_creador_json.php SIN moverlo,
     * renombrarlo ni borrarlo (no interfiere con los consumidores de cierre/hora).
     * Orden: publico (sin usar) -> usado.
     *
     * @return array{ok:bool,origen:string,data:?array,age:?int,error:string}
     */
    function ww_leer_snapshot_solo_lectura(): array
    {
        static $cache = null;

        if (is_array($cache)) {
            return $cache;
        }

        $root = dirname(__DIR__);
        $candidatos = [
            'publico' => [
                $root . DIRECTORY_SEPARATOR . 'watchandwager_cards.json',
                $root . DIRECTORY_SEPARATOR . 'watchandwager_cards.meta.json',
            ],
            'usado' => [
                $root . DIRECTORY_SEPARATOR . 'watchandwager_cards_usado.json',
                $root . DIRECTORY_SEPARATOR . 'watchandwager_cards_usado.meta.json',
            ],
        ];

        foreach ($candidatos as $origen => $par) {
            $payload = ww_cards_read_payload($par[0], $par[1]);

            if (!empty($payload['ok']) && is_array($payload['data'])) {
                $cache = [
                    'ok'     => true,
                    'origen' => $origen,
                    'data'   => $payload['data'],
                    'age'    => $payload['age'],
                    'error'  => '',
                ];

                return $cache;
            }
        }

        $cache = [
            'ok'     => false,
            'origen' => '',
            'data'   => null,
            'age'    => null,
            'error'  => 'Sin snapshot local (ni publico ni usado).',
        ];

        return $cache;
    }
}

$wwSnapInfo = ww_leer_snapshot_solo_lectura();
echo '<tr><td colspan="5" style="font-size:12px; padding:6px;">Fuente: '
    . ($wwSnapInfo['ok']
        ? 'snapshot ' . htmlspecialchars($wwSnapInfo['origen']) . ' (solo lectura)'
            . ($wwSnapInfo['age'] !== null ? ' &middot; ' . (int)$wwSnapInfo['age'] . ' s' : '')
        : 'descarga directa (sin snapshot local)')
    . '</td></tr>';



function new_consultaCierreWatchandWager2()
{
    $snapshotLocal = ww_leer_snapshot_solo_lectura();
    if (!empty($snapshotLocal['ok'])) {
        $fulldatos = $snapshotLocal['data'];
    } else {
        $url = 'https://www.watchandwager.com/data/cards';
        $wwFetch = ww_get_json($url, ['expected_key' => 'card_list', 'caller' => 'includes/watchandwager.php']);
        $str_datos = $wwFetch['ok'] ? $wwFetch['raw'] : '';
        $fulldatos = json_decode($str_datos, true);
    }
    $horacarr=array();
    $hipodomo=array();
    $numeroca=array();
    $restante=array();
    $horacier=array();
    if (isset($fulldatos["upcoming_races"])) {
        $g=0;

        foreach ($fulldatos["card_list"] as $data) {
            $card_id=$data["id"];
            $name_ra=$data["name"];
            $current_race=$data["current_race_number"];
            foreach ($fulldatos["card_list"][$card_id]["races"] as $race) {
                $id=$race["id"];
                $status_race[$g]=$fulldatos["card_list"][$card_id]["races"][$id]["status"];
                
                    $hipodomo[$g]=strtoupper($name_ra);
                    $numeroca[$g]=$fulldatos["card_list"][$card_id]["races"][$id]["number"];
                    $restante[$g]=$data["mtp"]+1;
                    $horacarr[$g]=horaactual();
                    $horacier[$g]=horaactual();
                    echo "<tr>";
                    echo "<td>$hipodomo[$g]</td>";
                    echo "<td>$numeroca[$g] </td>";
                    echo "<td>$restante[$g]</td>";
                    echo "<td>$status_race[$g]</td>";
                    echo "<td>";



                   $horaInicial=horaactual();
                   $segundos_horaInicial=strtotime($horaInicial);
                   $segundos_minutoAnadir=$restante[$g]*60;
                   $nuevaHora[$g]=date("H:i:s",$segundos_horaInicial+$segundos_minutoAnadir);
                   echo $nuevaHora[$g];




                    echo "</td>";
                    echo "</tr>";
                    
                    $g++;
               
            }
        }
    }
    return array($horacarr, $hipodomo, $numeroca, $restante, $horacier);
}

    list($horacarr, $hipodomo, $numeroca, $restante, $horacier)=new_consultaCierreWatchandWager2();
function new_consultaCierreWatchandWager3()
{
    $snapshotLocal = ww_leer_snapshot_solo_lectura();
    if (!empty($snapshotLocal['ok'])) {
        $fulldatos = $snapshotLocal['data'];
    } else {
        $url = 'https://www.watchandwager.com/data/cards';
        $wwFetch = ww_get_json($url, ['expected_key' => 'card_list', 'caller' => 'includes/watchandwager.php']);
        $str_datos = $wwFetch['ok'] ? $wwFetch['raw'] : '';
        $fulldatos = json_decode($str_datos, true);
    }
    $horacarr=array();
    $hipodomo=array();
    $numeroca=array();
    $restante=array();
    $horacier=array();
    if (isset($fulldatos["upcoming_races"])) {
        $g=0;

        foreach ($fulldatos["card_list"] as $data) {
            $card_id=$data["id"];
            $name_ra=$data["name"];
            $current_race=$data["current_race_number"];
            foreach ($fulldatos["card_list"][$card_id]["races"] as $race) {
                $id=$race["id"];
                $status_race=$fulldatos["card_list"][$card_id]["races"][$id]["status"];
                if ($status_race<>"O") {
                    $hipodomo3[$g]=strtoupper($name_ra);
                    $numeroca3[$g]=$fulldatos["card_list"][$card_id]["races"][$id]["number"];
                    $restante3[$g]=$data["mtp"]+1;
                    $horacarr3[$g]=horaactual();
                    $horacier3[$g]=horaactual();
                    
                    
                    $g++;
                }
            }
        }
    }
    return array($horacarr3, $hipodomo3, $numeroca3, $restante3, $horacier3);
}

    list($horacarr3, $hipodomo3, $numeroca3, $restante3, $horacier3)=new_consultaCierreWatchandWager3();
?>
</table>
  </body>
</html>