<?php 

if (!isset($_SESSION)) {
    session_start();
}

/* Conexion: se usa conexionbancaprueba si responde; si no, conexionbanca.
 * En parseadores1 la primera apunta a localhost y solo la segunda sirve. */
if (function_exists('mysqli_report')) {
    @mysqli_report(MYSQLI_REPORT_OFF);
}
$sella27_connDir = dirname(__DIR__) . '/Connections';
$sella27_prevDisplay = ini_set('display_errors', '0');
try {
    require_once $sella27_connDir . '/conexionbancaprueba.php';
} catch (Throwable $e) {
    $conexionbanca = null;
}
if ($sella27_prevDisplay !== false) {
    ini_set('display_errors', (string) $sella27_prevDisplay);
}
if (!isset($conexionbanca) || !($conexionbanca instanceof mysqli)) {
    require_once $sella27_connDir . '/conexionbanca.php';
}
if (!isset($conexionbanca) || !($conexionbanca instanceof mysqli)) {
    fwrite(STDERR, "Sella 2027: sin conexion a la base de datos\n");
    exit(1);
}

/* =========================================================================
 * Sella 2027 · capa de sesion, proxy y diagnostico.
 *
 * La sesion se puede entregar de tres formas (la primera que exista manda):
 *   1. 'cookie' en logros/sella_2027_config.local.php
 *   2. archivo indicado en 'cookie_file'
 *   3. tabla cookies, id_cookie=3 / cookinombre='Sella' (metodo historico)
 *
 * La cookie debe haberse generado desde la MISMA IP de salida y con el MISMO
 * User-Agent que usa este script; de lo contrario Cloudflare responde 403.
 * ========================================================================= */

function sella27_cfg(): array
{
    static $cfg = null;
    if (is_array($cfg)) {
        return $cfg;
    }
    $base = __DIR__;
    $defaults = [
        'base' => 'https://sellatuparley.com',
        'cookie' => '',
        'cookie_file' => $base . '/sella_2027_cookie.txt',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'proxy' => [
            'enabled' => false,
            'url' => '',
            'user' => '',
            'pass' => '',
        ],
        'endpoints' => [
            'deportes' => '/es/deportes',
            'byleague' => '/es/sport/games/byleague%s%s',
        ],
        'timeout' => 30,
        // true = no escribe nada en la BD. Solo se permite escribir si es false
        // y opciones_parley (id 2) esta en 3 (SELLATUPARLEY).
        'readonly' => true,
    ];
    foreach ([$base . '/sella_2027_config.local.php', dirname($base) . '/includes/sella_2027_config.local.php'] as $file) {
        if (is_file($file)) {
            $own = require $file;
            if (is_array($own)) {
                $defaults = array_replace_recursive($defaults, $own);
            }
            break;
        }
    }
    $cfg = $defaults;
    return $cfg;
}

function sella27_session(): array
{
    $cfg = sella27_cfg();
    $cookie = trim((string) ($cfg['cookie'] ?? ''));
    $source = 'config';
    $userAgent = (string) $cfg['user_agent'];

    if ($cookie === '' && is_file((string) $cfg['cookie_file'])) {
        $raw = trim((string) @file_get_contents((string) $cfg['cookie_file']));
        if ($raw !== '' && $raw[0] === '{') {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                $cookie = trim((string) ($data['cookie'] ?? ''));
                if (!empty($data['user_agent'])) {
                    $userAgent = (string) $data['user_agent'];
                }
                $source = 'json';
            }
        } else {
            $cookie = $raw;
            $source = 'file';
        }
    }

    if ($cookie === '') {
        global $conexionbanca;
        if (isset($conexionbanca) && $conexionbanca instanceof mysqli) {
            $sql = sprintf(
                "/* Origen: logros_sella_2027.php / sesion */ SELECT cookiefull FROM cookies WHERE id_cookie=3 AND cookinombre=%s LIMIT 1",
                GetSQLValueString('Sella', 'text')
            );
            $res = @mysqli_query($conexionbanca, $sql);
            if ($res) {
                $row = mysqli_fetch_assoc($res);
                if (is_array($row)) {
                    $cookie = trim((string) ($row['cookiefull'] ?? ''));
                    $source = 'db';
                }
            }
        }
    }

    $cookie = preg_replace('/^\s*Cookie:\s*/i', '', $cookie) ?? '';
    return [
        'cookie' => $cookie,
        'user_agent' => $userAgent,
        'source' => $source,
    ];
}

/**
 * Permiso de escritura. Por defecto el modulo es SOLO LECTURA.
 *
 * Para habilitar escrituras hay que poner 'readonly' => false en la config
 * local Y que el panel oficial tenga opciones_parley (id 2) = 3 (SELLATUPARLEY).
 * Asi no se pisa el flujo que este trabajando el panel de ny7.undo.it.
 */
function sella27_can_write(): bool
{
    static $can = null;
    if (is_bool($can)) {
        return $can;
    }
    $cfg = sella27_cfg();
    if (!empty($cfg['readonly'])) {
        $can = false;
        return $can;
    }
    $id2 = $GLOBALS['sella27_id2_swicht'] ?? null;
    $can = is_int($id2) && $id2 === 3;
    return $can;
}

/**
 * GET con cookies, proxy y UA. Devuelve cabeceras y cuerpo por separado.
 *
 * @return array{ok:bool,code:int,body:string,headers:string,content_type:string,effective_url:string,location:string,error:string,bytes:int}
 */
function sella27_http(string $url, array $opts = []): array
{
    $cfg = sella27_cfg();
    $sess = sella27_session();

    $headers = [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
        'Accept-Language: es-US,es-419;q=0.9,es;q=0.8,en;q=0.7',
        'Cache-Control: max-age=0',
        'Sec-Fetch-Site: none',
        'Sec-Fetch-Mode: navigate',
        'Sec-Fetch-User: ?1',
        'Sec-Fetch-Dest: document',
    ];
    if ($sess['cookie'] !== '') {
        $headers[] = 'Cookie: ' . $sess['cookie'];
    }

    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => (bool) ($opts['follow'] ?? false),
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => (int) ($opts['timeout'] ?? $cfg['timeout']),
        CURLOPT_USERAGENT => $sess['user_agent'],
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_ENCODING => 'gzip, deflate',
        CURLOPT_HEADER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    if (!empty($cfg['proxy']['enabled']) && !empty($cfg['proxy']['url'])) {
        $options[CURLOPT_PROXY] = (string) $cfg['proxy']['url'];
        if (!empty($cfg['proxy']['user'])) {
            $options[CURLOPT_PROXYUSERPWD] = (string) $cfg['proxy']['user'] . ':' . (string) $cfg['proxy']['pass'];
        }
    }
    curl_setopt_array($ch, $options);

    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $effective = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    $headersRaw = is_string($raw) ? substr($raw, 0, $headerSize) : '';
    $body = is_string($raw) ? substr($raw, $headerSize) : '';
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $headersRaw, $m)) {
        $location = trim($m[1]);
    }

    return [
        'ok' => $raw !== false,
        'code' => $code,
        'body' => $body,
        'headers' => $headersRaw,
        'content_type' => $contentType,
        'effective_url' => $effective,
        'location' => $location,
        'error' => $error,
        'bytes' => strlen($body),
    ];
}

function sella27_diag(): void
{
    $cfg = sella27_cfg();
    $sess = sella27_session();

    $names = [];
    foreach (explode(';', $sess['cookie']) as $part) {
        $kv = explode('=', trim($part), 2);
        if ($kv[0] !== '') {
            $names[] = $kv[0];
        }
    }

    header('Content-Type: text/plain; charset=utf-8');
    echo "SELLA 2027 · DIAGNOSTICO\n";
    echo 'Fecha HST: ' . date('Y-m-d H:i:s') . "\n";
    echo 'Sesion: ' . $sess['source'] . ' · cookies=' . count($names) . ' [' . implode(', ', $names) . "]\n";
    echo 'Proxy: ' . (!empty($cfg['proxy']['enabled']) ? (string) $cfg['proxy']['url'] : 'off') . "\n";
    echo 'UA: ' . $sess['user_agent'] . "\n\n";

    $ip = sella27_http('https://api.ipify.org', ['timeout' => 15]);
    echo 'IP salida: ' . ($ip['ok'] ? trim($ip['body']) : 'ERROR ' . $ip['error']) . ' (http ' . $ip['code'] . ")\n\n";

    $tests = [
        'deportes' => rtrim((string) $cfg['base'], '/') . (string) $cfg['endpoints']['deportes'],
        'login' => rtrim((string) $cfg['base'], '/') . '/es/auth/login',
    ];
    foreach ($tests as $label => $url) {
        $r = sella27_http($url, ['follow' => false]);
        echo "[$label] $url\n";
        echo '  http=' . $r['code'] . ' bytes=' . $r['bytes'] . ' ct=' . $r['content_type'] . ' loc=' . $r['location'] . ' err=' . $r['error'] . "\n";
        if (preg_match('/<title>([^<]*)<\/title>/i', $r['body'], $m)) {
            echo '  title=' . trim($m[1]) . "\n";
        }
        $snippet = trim(preg_replace('/\s+/', ' ', substr(strip_tags($r['body']), 0, 240)) ?? '');
        echo '  body=' . $snippet . "\n\n";
    }

    global $conexionbanca;
    $links = [];
    $sql = sprintf(
        "/* Origen: logros_sella_2027.php / diag enlaces */ SELECT parseo_sella FROM opciones_parley WHERE id_opcionp=%s LIMIT 1",
        GetSQLValueString(3, 'int')
    );
    $res = @mysqli_query($conexionbanca, $sql);
    if ($res) {
        $row = mysqli_fetch_assoc($res);
        if (is_array($row)) {
            foreach (explode('*', (string) ($row['parseo_sella'] ?? '')) as $item) {
                $parts = explode('-', $item);
                if (isset($parts[1]) && $parts[1] !== '') {
                    $links[] = $parts[1];
                    if (count($links) >= 2) {
                        break;
                    }
                }
            }
        }
    }
    if ($links === []) {
        $links = ['/3309/CONCACAF%20CUP'];
    }

    $fecha = date('Y-m-d');
    $base = rtrim((string) $cfg['base'], '/');
    foreach ($links as $link) {
        echo '== Liga ' . $link . " ==\n";
        $variants = [
            'es-noslash' => $base . '/es/sport/games/byleague' . $link . $fecha,
            'es-slash' => $base . '/es/sport/games/byleague' . $link . '/' . $fecha,
            'es-sin-fecha' => $base . '/es/sport/games/byleague' . $link,
            'old-noslash' => 'https://old.sellatuparley.com/sport/games/byleague' . $link . $fecha,
            'old-slash' => 'https://old.sellatuparley.com/sport/games/byleague' . $link . '/' . $fecha,
        ];
        foreach ($variants as $name => $urlVariant) {
            $r = sella27_http($urlVariant, ['follow' => false]);
            $head = trim(substr($r['body'], 0, 200));
            echo '  [' . $name . '] http=' . $r['code'] . ' bytes=' . $r['bytes'] . ' ct=' . $r['content_type'] . ' loc=' . $r['location'] . "\n";
            echo '    ' . (preg_replace('/\s+/', ' ', $head) ?? '') . "\n";
        }
        echo "\n";
    }
}

require_once __DIR__ . '/sella_2027_ui.php';

if (isset($_GET['diag']) || (PHP_SAPI === 'cli' && in_array('--diag', $argv ?? [], true))) {
    sella27_diag();
    exit;
}

// El archivo visual define esta constante y solo muestra el panel.
if (defined('SELLA27_PANEL_ONLY')) {
    sella27_panel();
    exit;
}

// Seguridad: no ejecutar si la sesión JSON tiene más de 7 días.
$sella27_cfg_age = sella27_cfg();
$sella27_cookie_file = (string) ($sella27_cfg_age['cookie_file'] ?? '');
if ($sella27_cookie_file !== '' && str_ends_with($sella27_cookie_file, '.json') && is_file($sella27_cookie_file)) {
    $sella27_sess_raw = json_decode((string) @file_get_contents($sella27_cookie_file), true);
    if (is_array($sella27_sess_raw) && !empty($sella27_sess_raw['exported_at'])) {
        $sella27_exported = strtotime((string) $sella27_sess_raw['exported_at']);
        if ($sella27_exported !== false && (time() - $sella27_exported) > 7 * 86400) {
            sella27_log('error', 'sesion vencida', ['exported_at' => $sella27_sess_raw['exported_at']]);
            $sella27_msg = 'Sesión de Sella vencida (más de 7 días). Renueva el login en pc01 y sube sella_2027_session.json.';
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, $sella27_msg . "\n");
            } else {
                echo '<p style="color:#f87171;font-family:system-ui">' . sella27_h($sella27_msg) . '</p>';
            }
            exit(2);
        }
    }
}

// En web, envolver la salida del scraper en una página simple con enlace al panel.
$sella27_web = PHP_SAPI !== 'cli';
if ($sella27_web) {
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Sella 2027 · ejecución</title></head><body style="background:#0b1220;color:#e6edf7;font-family:system-ui;padding:14px">';
    echo '<div style="margin-bottom:10px">Ejecutando Sella 2027... <a style="color:#60a5fa" href="/logros/logros_sella_2027_solo_visual.php">Ver datos guardados</a> · <a style="color:#60a5fa" href="/logros/logros_sella_2027.php?diag=1">Diagnóstico</a></div><pre style="white-space:pre-wrap;font-size:12px;line-height:1.5">';
    register_shutdown_function(static function (): void {
        echo '</pre></body></html>';
    });
}

$sella27_games = [];
$sella27_leagues = 0;
$sella27_errors = 0;
$la = 0;
$sitelegram = 0;
$sella27_started = sella27_vet_now();
$sella27_cfg_start = sella27_cfg();
sella27_log('start', 'inicio', [
    'base' => (string) ($sella27_cfg_start['base'] ?? ''),
    'readonly' => !empty($sella27_cfg_start['readonly']),
    'proxy' => !empty($sella27_cfg_start['proxy']['enabled']),
]);
register_shutdown_function(static function () use (&$sella27_games, &$sella27_leagues, &$sella27_errors, $sella27_started): void {
    // Fuera de la ventana de la alerta no se toca el snapshot anterior.
    if ($sella27_leagues > 0) {
        sella27_write_snapshot($sella27_games, $sella27_leagues, $sella27_errors, $sella27_started);
    }
    sella27_log('end', 'fin', [
        'leagues' => $sella27_leagues,
        'games' => count($sella27_games),
        'errors' => $sella27_errors,
    ]);
});

$inicio=fechaactualbd();
$tiempo_inicial = microtime(true);
$horasistema=horaactual();

$fechahora=$inicio.' '.$horasistema;
echo $fechahora;

$fech=fechaactualbd();
$horasistema=horaactual();
$fecha=fechaactualbd();
$hora=horaactual();
//parseadores2.us.to/includes/108.json
$fechahora=$fecha.' '.$hora;
echo '.<br>';
echo $fechahora.'<br>';

$query_Recordset1_alertas = sprintf(
        "/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 1 */ SELECT * FROM 
alertas
WHERE  
idalertas=40",
        GetSQLValueString($fecha, "date")
    );
    $Recordset1_alertas = mysqli_query($conexionbanca, $query_Recordset1_alertas) or die(mysqli_error($conexionbanca));
    $row_Recordset1_alertas = mysqli_fetch_assoc($Recordset1_alertas);
    $totalRows_Recordset1_alertas = mysqli_num_rows($Recordset1_alertas);
    echo 'Idalertas= '.$row_Recordset1_alertas['Idalertas'].'<br>';

    $mini_para_repetir='-'.$row_Recordset1_alertas['mini_para_repetir'].' second';
    $tiemponorepeticion = strtotime($mini_para_repetir, strtotime($hora)) ;
    $tiemponorepeticion = date('H:i:s', $tiemponorepeticion);
    $tiemponorepeticion = $fecha.' '.$tiemponorepeticion;
    //echo 'tiemponorepeticion= '.$tiemponorepeticion.'<br>';


    $min_para_reportar='-'.$row_Recordset1_alertas['min_para_reportar'].' minute';
    $tiemporeportar = strtotime($min_para_reportar, strtotime($hora)) ;
    $tiemporeportar = date('H:i:s', $tiemporeportar);
    $tiemporeportar = $fecha.' '.$tiemporeportar;
    //echo '$tiemporeportar= '.$tiemporeportar.'<br>';

    if($row_Recordset1_alertas['horainicio']<$hora & $row_Recordset1_alertas['horafin']>$hora){}else{
        echo 'no esta en el rango de horas de trabjo si desea que se ejecute modificque la hora de ejecucion permitida<br>';}
        if($row_Recordset1_alertas['activo_archivo']==0){}else{
        echo 'no esta activo el codigo por lo tanto no se ejecutara modifiquelo en alertas para que se pueda ejecutar<br>';}
        if($tiemponorepeticion>$row_Recordset1_alertas['ultima_bien']){}else{
        echo 'no a pasado el tiempo para que se pueda ejecutar de nuevo si desea que se ejecute antes redusca o elimine el tiempo de reposo entre ejecucion en alertas para que se pueda ejecutar<br>';}
        
//hora de inicio y hora de fin y si esta activo
if($row_Recordset1_alertas['horainicio']<$hora & $row_Recordset1_alertas['horafin']>$hora & $row_Recordset1_alertas['activo_archivo']==0 & $tiemponorepeticion>$row_Recordset1_alertas['ultima_bien']){




$query_Recordset111 = sprintf("/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 2 */ SELECT * 
	FROM 
	cookies 
	WHERE
    id_cookie = 3 AND cookinombre = %s
    LIMIT 1",
	GetSQLValueString("Sella", "text"));   
$Recordset111 = mysqli_query($conexionbanca, $query_Recordset111) or die(mysqli_error($conexionbanca));
$row_Recordset111 = mysqli_fetch_assoc($Recordset111);
$totalRows_Recordset111 = mysqli_num_rows($Recordset111);


$cookiefull=$row_Recordset111['cookiefull'];
$cookie='Cookie:'.$cookiefull;


$query_RecordsetLG =  sprintf(
	"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 3 */ SELECT
	Id_p3logrosp3, idjuegop3, equipop3, tipojugadap3, logroABoRLp3, logrop3
	FROM  
	p3logros
	WHERE logrodtp3 >= %s  AND Id_p3logrosp3 >= 0 ORDER BY Id_p3logrosp3 DESC",
	GetSQLValueString($inicio . ' 00:00:00', "date")
  );


  if ($resultLG = mysqli_query($conexionbanca, $query_RecordsetLG) or die(mysqli_error($conexionbanca))) {
	while ($rowLG = $resultLG->fetch_array()) {
	  $ArrayLogros[] = $rowLG;
	}
	mysqli_free_result($resultLG);
  }


  $query_RecordsetAE =  sprintf(
	"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 4 */ SELECT
   Id_p1equiposp1,nomequipop1,deportep1,nomsella, array_sella, nomequipop1
  FROM  
  p1equipos
"
  );


  if ($resultAE = mysqli_query($conexionbanca, $query_RecordsetAE) or die(mysqli_error($conexionbanca))) {
	while ($rowAE = $resultAE->fetch_array()) {
	  $ArrayEquipos[] = $rowAE;
	}
	mysqli_free_result($resultAE);
  }


  $ArrayJuegos[] = array('Id_p2juegosp2' => '99999', 'nomequipop11' => '99999', 'nommara1' => '99999', 'nommarapais1' => '99999', 'idequipo1p2' => '99999', 'nomequipop12' => '99999', 'nommara2' => '99999', 'nommarapais2' => '99999', 'idequipo2p2' => '99999', 'iniciodtp2' => '99999', 'deportep2' => '99999', 'parseconp2' => '99999');

  $query_RecordsetAJ =  sprintf(
	"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 5 */ SELECT
	Id_p2juegosp2, idequipo1p2, idequipo2p2, deportep2, competicionp2, iniciodtp2, parseconp2
	FROM  
	p2juegos
	WHERE 
	iniciodtp2 >= %s  ORDER BY Id_p2juegosp2 DESC",
	GetSQLValueString($fechahora, "date")
  );


  if ($resultAJ = mysqli_query($conexionbanca, $query_RecordsetAJ) or die(mysqli_error($conexionbanca))) {
	while ($rowAJ = $resultAJ->fetch_array()) {
	  $ArrayJuegos[] = $rowAJ;
	}
	mysqli_free_result($resultAJ);
  }

function verificarlogro($yaestaequipo1cod, $logro, $tipojugada, $idjuego, $equipo1o2, $logrodate, $ArrayLogros2, $Fechahoramarafun, $valorabrl)
  {
    global $conexionbanca;
    if (!sella27_can_write()) {
      return array(0);
    }
    $yaestalg = 0;
    $yaestalgperonoigual = 0;
    $Id_p3logrosp3 = 0;
    $logroactualizado = 0;
    foreach ($ArrayLogros2 as $clave => $valor2) {
      if ($valor2["idjuegop3"] == $idjuego && $valor2["equipop3"] == $equipo1o2 && $valor2["tipojugadap3"] == $tipojugada) {
        $yaestalg = 1;
        $Id_p3logrosp3 = $valor2["Id_p3logrosp3"];
      }
    }

    if ($idjuego > 0 && $yaestalg == 1) {

      //var_dump($ArrayLogros2);
      foreach ($ArrayLogros2 as $clave => $valor2) {
        if ($valor2["idjuegop3"] == $idjuego && $valor2["equipop3"] == $equipo1o2 && $valor2["tipojugadap3"] == $tipojugada && $valor2["logrop3"] == $logro  && $valor2["logroABoRLp3"] == $valorabrl) {
          $yaestalgperonoigual = 1;
          $Id_p3logrosp3 = $valor2["Id_p3logrosp3"];
          // var_dump($valor2["logroABoRLp3"]);
        }
      }
    }


    if ($idjuego > 0 && $yaestalg == 0 && $yaestaequipo1cod > 0) {


      $insertSQL = sprintf(
        "/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 6 */ INSERT 
    INTO p3logros
    (idjuegop3, Id_p1equiposp3, equipop3, tipojugadap3, logrop3, logrodtp3, logroABoRLp3, actxp3) 
    VALUES (%s, %s, %s, %s, %s, %s, %s, %s)",
        GetSQLValueString($idjuego, "int"),
        GetSQLValueString($yaestaequipo1cod, "int"),
        GetSQLValueString($equipo1o2, "int"),
        GetSQLValueString($tipojugada, "text"),
        GetSQLValueString($logro, "text"),
        GetSQLValueString($logrodate, "date"),
        GetSQLValueString($valorabrl, "text"),
        GetSQLValueString(1, "int")
      );

      $Result111 = mysqli_query($conexionbanca, $insertSQL) or die(mysqli_error($conexionbanca));

      $insertSQL = sprintf(
        "/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 7 */ INSERT 
    INTO p7histolg
    (idjuegop7, Id_p1equiposp7, equipop7, tipojugadap7, logrop7, logroABoRLp7, actxp7) 
    VALUES (%s, %s, %s, %s, %s, %s, %s)",
        GetSQLValueString($idjuego, "int"),
        GetSQLValueString($yaestaequipo1cod, "int"),
        GetSQLValueString($equipo1o2, "int"),
        GetSQLValueString($tipojugada, "text"),
        GetSQLValueString($logro, "text"),
        GetSQLValueString($valorabrl, "text"),
        GetSQLValueString(1, "int")
      );

      $Result111 = mysqli_query($conexionbanca, $insertSQL) or die(mysqli_error($conexionbanca));
    }
    //echo 'error1 '.$idjuego.' error2 '.$yaestalgperonoigual.' error2 '.$Id_p3logrosp3;
    if ($idjuego > 0 && $yaestalgperonoigual == 0 &&  $Id_p3logrosp3 > 0) {
      //echo ' es distinto';
      $logroactualizado = 1;
      $insertSQL1 = sprintf(
        "/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 8 */ UPDATE p3logros 
        SET logrop3=%s, logroABoRLp3=%s	
        WHERE 
        actxp3<>%s AND
        Id_p3logrosp3=%s",

        GetSQLValueString($logro, "text"),
        GetSQLValueString($valorabrl, "text"),
        GetSQLValueString(55, "int"),
        GetSQLValueString($Id_p3logrosp3, "int")
      );

      $Result1 = mysqli_query($conexionbanca, $insertSQL1) or die(mysqli_error($conexionbanca));

      $insertSQL = sprintf(
        "/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 9 */ INSERT 
      INTO p7histolg
      (idjuegop7, Id_p1equiposp7, equipop7, tipojugadap7, logrop7, logroABoRLp7, actxp7) 
    VALUES (%s, %s, %s, %s, %s, %s, %s)",
        GetSQLValueString($idjuego, "int"),
        GetSQLValueString($yaestaequipo1cod, "int"),
        GetSQLValueString($equipo1o2, "int"),
        GetSQLValueString($tipojugada, "text"),
        GetSQLValueString($logro, "text"),
        GetSQLValueString($valorabrl, "text"),
        GetSQLValueString(1, "int")
      );

      $Result111 = mysqli_query($conexionbanca, $insertSQL) or die(mysqli_error($conexionbanca));
    }





    return array($logroactualizado);
  }




  $query_Recordset18D =  sprintf(
	"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 10 */ SELECT  
*
		  FROM  opciones_parley
		  WHERE id_opcionp=%s
		  LIMIT 1",
	GetSQLValueString(2, "int")
  );
  $Recordset18D = mysqli_query($conexionbanca, $query_Recordset18D) or die(mysqli_error($conexionbanca));
  $row_Recordset18D = mysqli_fetch_assoc($Recordset18D);
  $totalRows_Recordset18D = mysqli_num_rows($Recordset18D);
  $sella27_id2_swicht = (int) ($row_Recordset18D['Swicht'] ?? -1);
  $GLOBALS['sella27_id2_swicht'] = $sella27_id2_swicht;

  echo '<br>';
  if ($row_Recordset18D['Swicht'] == 0) {
	echo 'esta autorizado a crear con Manual<br>';
  }
  if ($row_Recordset18D['Swicht'] == 1) {
	echo 'esta autorizado a crear con MARA<br>';
  }
  if ($row_Recordset18D['Swicht'] == 2) {
	echo 'esta autorizado a crear con WININ<br>';
  }
  if ($row_Recordset18D['Swicht'] == 3) {
	echo 'esta autorizado a crear con SELLA<br>';
  }

  $sella27_cfg_now = sella27_cfg();
  if (!sella27_can_write()) {
	echo '<br><b>MODO SOLO LECTURA</b>: no se escribira en la BD (readonly='
		. (!empty($sella27_cfg_now['readonly']) ? '1' : '0')
		. ', opciones_parley id2=' . $sella27_id2_swicht . ').<br>';
  } else {
	echo '<br><b>MODO ESCRITURA</b>: opciones_parley id2=3 (SELLATUPARLEY).<br>';
  }
  echo '<br>';

$query_Recordset1 =  sprintf(
	"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 11 */ SELECT  
*
			FROM  opciones_parley
			WHERE id_opcionp=%s
			LIMIT 3",
	GetSQLValueString(3, "int")
);
		$Recordset1 = mysqli_query($conexionbanca, $query_Recordset1) or die(mysqli_error($conexionbanca));
		$row_Recordset1 = mysqli_fetch_assoc($Recordset1);
		$totalRows_Recordset1 = mysqli_num_rows($Recordset1);

		$JuegosQEstan = ',';
		$juego=0;

$ARRAY=explode('*',$row_Recordset1['parseo_sella']);

// Ligas de fútbol (2) y hockey (5) que sí existen en la BD y antes se saltaban.
$sella27_extra = [
    '/371/UEFA CHAMPIONS LEAGUE/',
    '/238/UEFA EUROPA LEAGUE/',
    '/2412/UEFA EUROPA CONFERENCE LEAGUE /',
    '/252/INGLATERRA CHAMPIONSHIP/',
    '/61/ITALIA SERIE B/',
    '/26/COLOMBIA PRIMERA A/',
    '/2372/IRLANDA DEL NORTE PREMIERSHIP/',
    '/389/INGLAT NACIONAL NORTE/',
    '/390/INGLAT NACIONAL SUR/',
    '/2402/LIGA DE CAMPEONES AFC/',
    '/7/NHL USA/',
    '/680/AHL USA/',
    '/648/CANADA OHL/',
    '/683/CANADA WHL/',
    '/963/CANADA QUEBEC JUNIOR/',
    '/558/RUSIA KHL/',
];

foreach ($ARRAY as $link){

	$link2=explode('-',$link);
	$linkPath=(string) ($link2[1] ?? '');
	if (isset($link2[2])) {
		$linkPath = $link2[1].'-'.$link2[2];
	}
	$link3 = str_replace('%20', ' ', $linkPath);
	$pref = trim((string) ($link2[0] ?? ''));
	$extra = in_array($link3, $sella27_extra, true);
if(($pref !== '' && in_array($pref, ['0','1','4'], true)) || $extra){
	if ($linkPath === '' || $linkPath[0] !== '/') {
		continue;
	}
	$link=$linkPath; $deporte=(int) $pref; $fecha=$inicio;
	$FechaTxt = fechaactualbd();
//echo $link3;

$sella27_cfg_prod = sella27_cfg();
$url = rtrim((string) $sella27_cfg_prod['base'], '/') . sprintf((string) $sella27_cfg_prod['endpoints']['byleague'], $link, $fecha);

echo $url.'<br>';

$sella27_resp = sella27_http($url, ['follow' => false]);
$result2 = $sella27_resp['body'];
if ($sella27_resp['code'] !== 200) {
	echo 'HTTP ' . $sella27_resp['code'] . ' ' . $sella27_resp['location'] . '<br>';
}





//$str_datos = get_url_contents($url); 
//$fp = fopen('capital_dividendos_conall.json', 'x'); 
//fwrite($fp, $str_datos); 
//fclose($fp);
$fulldatos = json_decode($result2,true); 
$sella27_leagues++;
$sella27_count = is_array($fulldatos) ? count($fulldatos) : 0;
$sella27_level = ($sella27_resp['code'] === 200 && is_array($fulldatos)) ? 'info' : 'error';
if ($sella27_level === 'error') {
    $sella27_errors++;
}
sella27_log($sella27_level, 'liga', [
    'liga' => (string) $link3,
    'deporte' => (int) $deporte,
    'http' => (int) $sella27_resp['code'],
    'games' => $sella27_count,
    'bytes' => (int) $sella27_resp['bytes'],
]);
//echo '<br>';
//var_dump($fulldatos); 
if($fulldatos<>NULL){

	
echo '<br>';
$x=0;
foreach($fulldatos as $Parseo) {
	if (!isset($Parseo['Team']['0'], $Parseo['Team']['1'])) {
		continue;
	}
	if (!isset($Parseo['odds']) || !is_array($Parseo['odds'])) {
		$Parseo['odds'] = [];
	}
	foreach (['FT', 'HT'] as $periodo) {
		if (!isset($Parseo['odds'][$periodo]) || !is_array($Parseo['odds'][$periodo])) {
			$Parseo['odds'][$periodo] = [];
		}
		foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9', '14', '15', '16', '17', '18', '19'] as $clave) {
			if (!isset($Parseo['odds'][$periodo][$clave]) || !is_array($Parseo['odds'][$periodo][$clave])) {
				$Parseo['odds'][$periodo][$clave] = ['odd' => '', 'factor' => ''];
			}
		}
	}
	$Parseo['time'] = (string) ($Parseo['time'] ?? '');
	$idjuego = 0;

	$sacocompeticion= explode('/', $link3);
$competicion=$sacocompeticion[2];

	//var_dump($sacocompeticion[2]);
	
if($Parseo['Team']['0']['first']==0){
 $equipo2=$Parseo['Team']['0']['team_name'];  
 $equipo1=$Parseo['Team']['1']['team_name'];
}else{$equipo1=$Parseo['Team']['0']['team_name'];
	$equipo2=$Parseo['Team']['1']['team_name'];}

$sella27_games[] = [
    'deporte' => (int) $deporte,
    'deporte_nombre' => sella27_sport_name((int) $deporte),
    'liga' => (string) $link3,
    'equipo1' => (string) $equipo1,
    'equipo2' => (string) $equipo2,
    'time' => (string) ($Parseo['time'] ?? ''),
    'odds' => $Parseo['odds']['FT'] ?? [],
    // Cuotas completas tal como llegan (FT + HT) para el historial.
    'odds_full' => is_array($Parseo['odds'] ?? null) ? $Parseo['odds'] : [],
];



$ml1=$ml2=$altalogro=$bajalogro=$empate=$runline1=$runline2=$ml15=$ml25=$altalogro5=$bajalogro5=$empate5=$SI=$NO=$AP1=$AP2=$HCE1=$HCE2=$Srunline1=$Srunline2='';
$altafactor=$bajafactor=$runline1factor=$runline2factor=$runline15factor=$runline25factor=$altafactor5=$bajafactor5=$HCE1factor=$HCE2factor='';
$deportenom='';
if($deporte==0){///BEISBOL LOGROS
	$deportenom='beisbol';
	$ml1=$Parseo['odds']['FT']['1']['odd']; $ml2=$Parseo['odds']['FT']['2']['odd'];
	$altalogro=$Parseo['odds']['FT']['5']['odd']; $altafactor=$Parseo['odds']['FT']['5']['factor'];
	$bajalogro=$Parseo['odds']['FT']['6']['odd']; $bajafactor=$Parseo['odds']['FT']['6']['factor'];
	
	$runline1=$Parseo['odds']['FT']['3']['odd']; $runline1factor=$Parseo['odds']['FT']['3']['factor'];
	$runline2=$Parseo['odds']['FT']['4']['odd']; $runline2factor=$Parseo['odds']['FT']['4']['factor'];
	$Srunline1=$Parseo['odds']['FT']['8']['odd']; $Srunline1factor=$Parseo['odds']['FT']['8']['factor'];
	$Srunline2=$Parseo['odds']['FT']['9']['odd']; $Srunline2factor=$Parseo['odds']['FT']['9']['factor'];
	$SI=$Parseo['odds']['FT']['14']['odd']; $NO=$Parseo['odds']['FT']['15']['odd']; 
	$AP1=$Parseo['odds']['FT']['16']['odd']; $AP2=$Parseo['odds']['FT']['17']['odd'];
	$HCE1=$Parseo['odds']['FT']['18']['odd']; $HCE1factor=$Parseo['odds']['FT']['18']['factor'];
	$HCE2=$Parseo['odds']['FT']['19']['odd']; $HCE2factor=$Parseo['odds']['FT']['19']['factor'];
	
	//// medio tiempo 
	$ml15=$Parseo['odds']['HT']['1']['odd']; $ml25=$Parseo['odds']['HT']['2']['odd'];
	$runline15=$Parseo['odds']['HT']['3']['odd']; $runline15factor=$Parseo['odds']['HT']['3']['factor'];
	$runline25=$Parseo['odds']['HT']['4']['odd']; $runline25factor=$Parseo['odds']['HT']['4']['factor'];
	$altalogro5=$Parseo['odds']['HT']['5']['odd']; $altafactor5=$Parseo['odds']['HT']['5']['factor'];
	$bajalogro5=$Parseo['odds']['HT']['6']['odd']; $bajafactor5=$Parseo['odds']['HT']['6']['factor'];
	//echo '<br>'.$equipo1.'<br>';
	echo '<br>'.$equipo1.' ML '.$ml1.' RUNLINE '.$runline1.' factor '.$runline1factor.' SRUNLINE '.$Srunline1.' factor '.$Srunline1factor.' ALTA '.$altalogro.' factor '.$altafactor.' SI '.$SI.' anota primero1 '.$AP1.' HCE '.$HCE1.' factor '.$HCE1factor.'<br>';
	echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml15.' RUNLINE '.$runline15.' factor '.$runline15factor.' ALTA '.$altalogro5.' factor '.$altafactor5.'<br>';
	
	
	echo '<br>'.$equipo2.' ML '.$ml2.' RUNLINE '.$runline2.' factor '.$runline2factor.' SRUNLINE '.$Srunline2.' factor '.$Srunline2factor.' BAJA '.$bajalogro.' factor '.$bajafactor.' NO '.$NO.' anota primero2 '.$AP2.' HCE '.$HCE2.' factor '.$HCE2factor.'<br>';
	echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml25.' RUNLINE '.$runline25.' factor '.$runline25factor.' ALTA '.$bajalogro5.' factor '.$bajafactor5.'<br>';
	echo $Parseo['time'].'<br>'.'<br>';
	

	}elseif($deporte==2){///FUTBOL LOGROS
		$deportenom='futbol';
	//var_dump($Parseo['odds']['HT']).'<br>';
	
	$ml1=$Parseo['odds']['FT']['1']['odd']; $ml2=$Parseo['odds']['FT']['2']['odd'];
	$altalogro=$Parseo['odds']['FT']['5']['odd']; $altafactor=$Parseo['odds']['FT']['5']['factor'];
	$bajalogro=$Parseo['odds']['FT']['6']['odd']; $bajafactor=$Parseo['odds']['FT']['6']['factor'];
	
	$empate=$Parseo['odds']['FT']['7']['odd']; 
	
	
	//// medio tiempo 
	$ml15=$Parseo['odds']['HT']['1']['odd']; $ml25=$Parseo['odds']['HT']['2']['odd'];
	$altalogro5=$Parseo['odds']['HT']['5']['odd']; $altafactor5=$Parseo['odds']['HT']['5']['factor'];
	$bajalogro5=$Parseo['odds']['HT']['6']['odd']; $bajafactor5=$Parseo['odds']['HT']['6']['factor'];
	$empate5=$Parseo['odds']['HT']['7']['odd']; 


	echo '<br>'.$equipo1.' ML '.$ml1.' Empate '.$empate.' ALTA '.$altalogro.' factor '.$altafactor.'<br>';
echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml15.' EMPATE5 '.$empate5.' ALTA '.$altalogro5.' factor '.$altafactor5.'<br>';


echo '<br>'.$equipo2.' ML '.$ml2.' Empate '.$empate.' BAJA '.$bajalogro.' factor '.$bajafactor.'<br>';
echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml25.' EMPATE5 '.$empate5.' ALTA '.$bajalogro5.' factor '.$bajafactor5.'<br>';
echo $Parseo['time'].'<br>'.'<br>';


	}elseif($deporte==1){
		$deportenom='baloncesto';
		$ml1=$Parseo['odds']['FT']['1']['odd']; $ml2=$Parseo['odds']['FT']['2']['odd'];
		$altalogro=$Parseo['odds']['FT']['5']['odd']; $altafactor=$Parseo['odds']['FT']['5']['factor'];
		$bajalogro=$Parseo['odds']['FT']['6']['odd']; $bajafactor=$Parseo['odds']['FT']['6']['factor'];
		
		$runline1=$Parseo['odds']['FT']['3']['odd']; $runline1factor=$Parseo['odds']['FT']['3']['factor'];
		$runline2=$Parseo['odds']['FT']['4']['odd']; $runline2factor=$Parseo['odds']['FT']['4']['factor'];
		
		//// medio tiempo 
		$ml15=$Parseo['odds']['HT']['1']['odd'] ?? ''; $ml25=$Parseo['odds']['HT']['2']['odd'] ?? '';
		$runline15=$Parseo['odds']['HT']['3']['odd'] ?? ''; $runline15factor=$Parseo['odds']['HT']['3']['factor'] ?? '';
		$runline25=$Parseo['odds']['HT']['4']['odd'] ?? ''; $runline25factor=$Parseo['odds']['HT']['4']['factor'] ?? '';
		$altalogro5=$Parseo['odds']['HT']['5']['odd'] ?? ''; $altafactor5=$Parseo['odds']['HT']['5']['factor'] ?? '';
		$bajalogro5=$Parseo['odds']['HT']['6']['odd'] ?? ''; $bajafactor5=$Parseo['odds']['HT']['6']['factor'] ?? '';
		

		echo '<br>'.$equipo1.' ML '.$ml1.' RUNLINE '.$runline1.' factor '.$runline1factor.' ALTA '.$altalogro.' factor '.$altafactor.'<br>';
		echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml15.' RUNLINE '.$runline15.' factor '.$runline15factor.' ALTA '.$altalogro5.' factor '.$altafactor5.'<br>';
		
		
		echo '<br>'.$equipo2.' ML '.$ml2.' RUNLINE '.$runline2.' factor '.$runline2factor.' BAJA '.$bajalogro.' factor '.$bajafactor.'<br>';
		echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml25.' RUNLINE '.$runline25.' factor '.$runline25factor.' ALTA '.$bajalogro5.' factor '.$bajafactor5.'<br>';
		echo $Parseo['time'].'<br>'.'<br>';

	}elseif($deporte==4){
		$deportenom='futbolamericano';
		$ml1=$Parseo['odds']['FT']['1']['odd']; $ml2=$Parseo['odds']['FT']['2']['odd'];
		$altalogro=$Parseo['odds']['FT']['5']['odd']; $altafactor=$Parseo['odds']['FT']['5']['factor'];
		$bajalogro=$Parseo['odds']['FT']['6']['odd']; $bajafactor=$Parseo['odds']['FT']['6']['factor'];
		
		$runline1=$Parseo['odds']['FT']['3']['odd']; $runline1factor=$Parseo['odds']['FT']['3']['factor'];
		$runline2=$Parseo['odds']['FT']['4']['odd']; $runline2factor=$Parseo['odds']['FT']['4']['factor'];
		
		//// medio tiempo 
		$ml15=$Parseo['odds']['HT']['1']['odd'] ?? ''; $ml25=$Parseo['odds']['HT']['2']['odd'] ?? '';
		$runline15=$Parseo['odds']['HT']['3']['odd'] ?? ''; $runline15factor=$Parseo['odds']['HT']['3']['factor'] ?? '';
		$runline25=$Parseo['odds']['HT']['4']['odd'] ?? ''; $runline25factor=$Parseo['odds']['HT']['4']['factor'] ?? '';
		$altalogro5=$Parseo['odds']['HT']['5']['odd'] ?? ''; $altafactor5=$Parseo['odds']['HT']['5']['factor'] ?? '';
		$bajalogro5=$Parseo['odds']['HT']['6']['odd'] ?? ''; $bajafactor5=$Parseo['odds']['HT']['6']['factor'] ?? '';
		

	
echo '<br>'.$equipo1.' ML '.$ml1.' RUNLINE '.$runline1.' factor '.$runline1factor.' ALTA '.$altalogro.' factor '.$altafactor.'<br>';
echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml15.' RUNLINE '.$runline15.' factor '.$runline15factor.' ALTA '.$altalogro5.' factor '.$altafactor5.'<br>';


echo '<br>'.$equipo2.' ML '.$ml2.' RUNLINE '.$runline2.' factor '.$runline2factor.' BAJA '.$bajalogro.' factor '.$bajafactor.'<br>';
echo ' MEDIO TIEMPO LOGROS'.' ML5 '.$ml25.' RUNLINE '.$runline25.' factor '.$runline25factor.' ALTA '.$bajalogro5.' factor '.$bajafactor5.'<br>';
echo $Parseo['time'].'<br>'.'<br>';
	}		
	
	
if(isset($equipo1)){
//esto solo se utiliza para crear juegos
	if(empty($ArrayJuegos)){

		$ArrayJuegos[] = array('Id_p2juegosp2' => '99999', 'nomequipop11' => '99999', 'nommara1' => '99999', 'nommarapais1' => '99999', 'idequipo1p2' => '99999', 'nomequipop12' => '99999', 'nommara2' => '99999', 'nommarapais2' => '99999', 'idequipo2p2' => '99999', 'iniciodtp2' => '99999', 'deportep2' => '99999', 'parseconp2' => '99999');

	}
	//fin de crear juegos
	$parseconp2=0;
	$yaestajuego = 0;
	$yaestaequipo1 = 0;
                $yaestaequipo2 = 0;
                $yaestaequipo1cod = 0;
                $yaestaequipo2cod = 0;
			$yaestajuegohorajuego = 0;
	foreach ($ArrayJuegos as $clave => $valor2) {
		foreach ($ArrayEquipos as  $ArrayEquipos2) {

          $sellamuchos=$ArrayEquipos2["array_sella"]; 

		  if($ArrayEquipos2["deportep1"] == $deporte){
                $lop = explode(",,", $sellamuchos);
                foreach ($lop as $datos) {
                  
                  
                
                  
		  if (trim(strtolower($datos)) == trim(strtolower($equipo1)) OR trim(strtolower($ArrayEquipos2["nomequipop1"])) == trim(strtolower($equipo1))  && $ArrayEquipos2["deportep1"] == $deporte) {

			$yaestaequipo1 = 1;
			$yaestaequipo1cod = $ArrayEquipos2["Id_p1equiposp1"];
	
		  }
		  if (trim(strtolower($datos)) == trim(strtolower($equipo2)) OR trim(strtolower($ArrayEquipos2["nomequipop1"])) == trim(strtolower($equipo2))  && $ArrayEquipos2["deportep1"] == $deporte) {
			$yaestaequipo2 = 1;
			$yaestaequipo2cod = $ArrayEquipos2["Id_p1equiposp1"];
		  }
		
		  if ($yaestaequipo1 == 1 && $yaestaequipo2 == 1) {
			 
	  if ($valor2["idequipo1p2"] == $yaestaequipo1cod && $valor2["idequipo2p2"] == $yaestaequipo2cod) {
		$parseconp2 = $valor2["parseconp2"];
		$idjuego = $valor2["Id_p2juegosp2"];
		$yaestajuego = 1;
	  }
	  	  
	}
		  
		}
	}
		}
		
		}


		if($idjuego > 0){
			echo $idjuego."parseconp2=" . $parseconp2 . '<br>';
			if ($JuegosQEstan == ',') {
				$JuegosQEstan = $idjuego;
			  } else {
				$JuegosQEstan = ',' . $JuegosQEstan . ',' . $idjuego;
			  }
			  $juego++;
		}else{
			echo 'REVISAR LOS EQUIPOS PARA INGRESAR JUEGO <br>';
		}

		if ($parseconp2 == 3) {
			
		$nov = "";
		if ($idjuego > 0) {

			// SI ACTUALIZA LOS LOGROS POR MARA, ESTE CODIGO VA A SER QUE ACTUALIZE EL JUEGO
			$insertSQL24 = sprintf(
				"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 12 */ UPDATE p2juegos 
			SET  p2vecesactualizado=p2vecesactualizado+1		
			WHERE 
			Id_p2juegosp2 = %s",                  
				GetSQLValueString($idjuego, "int")
			  );
			  //$Result1 = mysqli_query($conexionbanca, $insertSQL1) or die(mysqli_error($conexionbanca));
			  if (sella27_can_write()) {
			  	$Result24 = mysqli_query($conexionbanca, $insertSQL24);
			  }

			$Fechahorasella = $Parseo['time'];
                $Fechahorasella = strtotime('-6 hour', strtotime($Fechahorasella));
                $Fechahorasella = date('Y-m-d H:i:s', $Fechahorasella);
			$logrodate = $Fechahorasella;
			


			if ($deporte <> 6) {
			  $tipojugada = 'ML';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $ml1, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'ML';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $ml2, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'RL';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $runline1, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $runline1factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'RL';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $runline2, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $runline2factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'A';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $altalogro, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $altafactor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }
			  $tipojugada = 'B';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $bajalogro, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $bajafactor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'SI';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $SI, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }

			  $tipojugada = 'NO';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $NO, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }

			  $tipojugada = 'AP';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $AP1, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }

			  $tipojugada = 'AP';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $AP2, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }



			  $tipojugada = 'AG';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $HCE1, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $HCE1factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }

			  $tipojugada = 'BG';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $HCE2, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $HCE2factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }

			  $tipojugada = 'SRL';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $Srunline1, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $Srunline1factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'SRL';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $Srunline2, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $Srunline2factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }



			  //var_dump($datoscurl2223[25][0]);




			  $tipojugada = 'EML';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $empate, $tipojugada, $idjuego, 0, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = 'E5ML';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $empate5, $tipojugada, $idjuego, 0, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }



			  $tipojugada = '5ML';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $ml15, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = '5ML';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $ml25, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $nov);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = '5RL';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $runline15, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $runline15factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = '5RL';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $runline25, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $runline25factor);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = '5A';
			  list($logroactualizado) = verificarlogro($yaestaequipo1cod, $altalogro5, $tipojugada, $idjuego, 1, $logrodate, $ArrayLogros, $Fechahorasella, $altafactor5);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }


			  $tipojugada = '5B';
			  list($logroactualizado) = verificarlogro($yaestaequipo2cod, $bajalogro5, $tipojugada, $idjuego, 2, $logrodate, $ArrayLogros, $Fechahorasella, $bajafactor5);
			  if ($logroactualizado == 1) {
				$la++;
				$logroactualizado = 0;
			  }
			} else {
			} //finaliza la inversion de los equipos si es futbol
		  }
		   }
		   if ($row_Recordset18D['Swicht'] == 3) {

		   if($idjuego==0){

			$Fechahorasella = $Parseo['time'];
                $Fechahorasella = strtotime('-6 hour', strtotime($Fechahorasella));
                $Fechahorasella = date('Y-m-d H:i:s', $Fechahorasella);
			$logrodate = $Fechahorasella;
			$query_Recordsetvrfjuego =  sprintf(
				"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 13 */ SELECT  
deportep2
	  FROM  p2juegos
	  WHERE 
	  iniciodtp2=%s
	  AND idequipo1p2=%s
	  AND idequipo2p2=%s",
				GetSQLValueString($FechaTxt . ' 00:00:00', "date"),
				GetSQLValueString($yaestaequipo1cod, "int"),
				GetSQLValueString($yaestaequipo2cod, "int")
			  );
			  $Recordsetvrfjuego = mysqli_query($conexionbanca, $query_Recordsetvrfjuego) or die(mysqli_error($conexionbanca));
			  $row_Recordsetvrfjuego = mysqli_fetch_assoc($Recordsetvrfjuego);
			  $totalRows_Recordsetvrfjuego = mysqli_num_rows($Recordsetvrfjuego);

			

			  if ($totalRows_Recordsetvrfjuego == 0) {
			
			if ($yaestaequipo1 == 1 && $yaestaequipo2 == 1) {
				
echo 'ESTE JUEGO SE CREARA'.$yaestaequipo1cod.'    '.$yaestaequipo2cod;



				$insertSQL = sprintf(
				  "/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 14 */ INSERT 
INTO p2juegos
(idequipo1p2, idequipo2p2, deportep2, competicionp2, iniciodtp2, jexterno, parseconp2 ) 
VALUES (%s, %s, %s, %s, %s, %s, %s)",
				  GetSQLValueString($yaestaequipo1cod, "int"),
				  GetSQLValueString($yaestaequipo2cod, "int"),
				  GetSQLValueString($deportenom, "text"),
				  GetSQLValueString($competicion, "text"),
				  GetSQLValueString($logrodate, "date"),
				  GetSQLValueString(0, "int"),
				  GetSQLValueString(3, "int")
				);
				if (sella27_can_write()) {
					$Result1 = mysqli_query($conexionbanca, $insertSQL) or die(mysqli_error($conexionbanca));
				} else {
					echo ' (omitido: solo lectura)';
				}
			  
			
			}}
		   
		}}
		   $idjuego = 0;
		
}}



}
}
}

if ($la > 0) {
    $msj = 'SELLATUPARLEY  Se act ' . $la . ' lg  ';
    $sitelegram = 1;
  }
 
  if ($sitelegram == 1) {
    $msjx = utf8_encode($msj);
    $post = [
      'chat_id' => -4098425891,
      'text' => $msjx,
    ];
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, "https://api.telegram.org/bot309341364:AAETe6H8z5HXbqdv5XhpTEY-nsfBKtYQ0mE/sendMessage");
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 7);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_exec($ch);
    curl_close($ch);
  }

  if ($juego <> 0) {

	$fechahora5 = strtotime('-5 minute', strtotime($fechahora));
	$fechahora5 = date('Y-m-d H:i:s', $fechahora5);



	///.$JuegosQEstan
	$query_Recordset1b = '';
	if ($row_Recordset18D['Swicht'] == 3) {
	  $query_Recordset1b = sprintf(
		"/* PARSEADORES1 logros\logros_sella_2027.php - QUERY 15 */ SELECT Id_p2juegosp2 FROM p2juegos WHERE 
iniciodtp2 > %s AND
idequipo1p2 > 0 AND
idequipo1p2 > 0 AND
parseconp2 = 3 AND 
  jexterno = 0 
ORDER BY iniciodtp2 
DESC",

		GetSQLValueString($fechahora, "date")
	  );
	}
	$row_Recordset1b = null;
	$totalRows_Recordset1b = 0;
	if ($query_Recordset1b !== '') {
		$Recordset1b = mysqli_query($conexionbanca, $query_Recordset1b) or die(mysqli_error($conexionbanca));
		$row_Recordset1b = mysqli_fetch_assoc($Recordset1b);
		$totalRows_Recordset1b = mysqli_num_rows($Recordset1b);
	}
	$juxp = 0;
	if ($totalRows_Recordset1b > 0) {

	 
	}
  }
}


$tiempo_final = microtime(true);
//Restamos los dos tiempos
$tiempo_ejecucion = $tiempo_final - $tiempo_inicial;

echo 'La página tard&oacute; '.round($tiempo_ejecucion,4).' segundos en ejecutarse';


