<?php


if (!isset($_SESSION)) {
    session_start();
} require_once('../Connections/conexionbanca.php');

//incluyo el código de la clase stoper
include_once('class.stoper.php');
//instancio un objeto de la clase stoper
$s = new Stoper();

echo 'Empiezo...<br>';
//ejecuto el método Start() para que el objeto stoper comience a contar el tiempo
$s->Start();
include('../includes/mtp_funcion.php');
$fech=fechaactualbd();
$horasistema=horaactual();
$query_Recordset1 = sprintf(
    "/* PARSEADORES1 new\includes\ret_tvg_rb2tiempo.php - QUERY 1 */ SELECT * FROM carrera, hipodromo 
	WHERE
	carrera.nom_hipodromo=hipodromo.nom_hipodromo AND
	carrera.est_confirmacion=1 AND
	carrera.est_cierre!=3 AND
	hipodromo.bus_retirado!=0 AND
	carrera.fec_carrera=%s ORDER BY carrera.hor_carrera DESC LIMIT 0, 15",
    GetSQLValueString($fech, "date")
);
$Recordset1 = mysqli_query($conexionbanca, $query_Recordset1) or die(mysqli_error($conexionbanca));
$row_Recordset1 = mysqli_fetch_assoc($Recordset1);
$totalRows_Recordset1 = mysqli_num_rows($Recordset1);
?>
<?php
if ($totalRows_Recordset1>0) {
    do {
        if ($row_Recordset1['bus_retirado']==1) { //BASIC TVG
            $pos = strpos($row_Recordset1['dir_retirado'], "http://basic.tvg.com/");
            if ($pos !== false) {
                $url=$row_Recordset1['dir_retirado'];
                $ext=$row_Recordset1['ext_retirado'];
                $car=$row_Recordset1['num_carrera'];
                list($horse, $oddss, $retiro, $cantProg)=consultaTVGRetirados($url, $ext, $car, $fech);
                if ($cantProg!=$row_Recordset1['can_caballos'] && $cantProg>0) {
                    $cod_carrera=$row_Recordset1['cod_carrera'];
                    $updateSQL2 = sprintf(
                        "/* PARSEADORES1 new\includes\ret_tvg_rb2tiempo.php - QUERY 2 */ UPDATE carrera SET can_caballos=%s 
										  WHERE cod_carrera=%s",
                        GetSQLValueString($cantProg, "int"),
                        GetSQLValueString($cod_carrera, "int")
                    );
                    $Result2 = mysqli_query($conexionbanca, $updateSQL2) or die(mysqli_error($conexionbanca));
                }
                if (isset($retiro[0])) {
                    $ejemRetir="-";
                    foreach ($retiro as $ejem) {
                        $cod_carrera=$row_Recordset1['cod_carrera'];
                        $estado=RetiradosSimple($cod_carrera, $ejem);
                        $ejemRetir=$ejemRetir.$ejem."-";
                        if ($estado==0) { // retirar caballo
                            $insertSQL = sprintf(
                                "/* PARSEADORES1 new\includes\ret_tvg_rb2tiempo.php - QUERY 3 */ INSERT IGNORE INTO retirados 
										(cod_carrera, num_rcaballo) VALUES (%s, %s)",
                                GetSQLValueString($cod_carrera, "int"),
                                GetSQLValueString($ejem, "int")
                            );
                            $Result = mysqli_query($conexionbanca, $insertSQL) or die(mysqli_error($conexionbanca));
                        }
                    } ?>
					<?php
                }
            }
        }
        if ($row_Recordset1['bus_retirado']==2) { //RACEBETS
            $cod_carrera=$row_Recordset1['cod_carrera'];
            $id=$row_Recordset1['cod_pagina_rb'];
            if ($row_Recordset1['num_carrera']>1) {
                $id=($row_Recordset1['cod_pagina_rb']+$row_Recordset1['num_carrera'])-1;
            }
            $car=$row_Recordset1['num_carrera'];
            list($retiro, $cantProgramados, $cantRetirados)=consultaRacebetsRetirados($id, $car);
            if ($cantProgramados!=$row_Recordset1['can_caballos']) {
                $updateSQL2 = sprintf(
                    "/* PARSEADORES1 new\includes\ret_tvg_rb2tiempo.php - QUERY 4 */ UPDATE carrera SET can_caballos=%s 
									  WHERE cod_carrera=%s",
                    GetSQLValueString($cantProgramados, "int"),
                    GetSQLValueString($cod_carrera, "int")
                );
                $Result2 = mysqli_query($conexionbanca, $updateSQL2) or die(mysqli_error($conexionbanca));
            }
            if (isset($retiro[0]) && $retiro[0]!="") {
                $ejemRetir="-";
                foreach ($retiro as $ejem) {
                    $cod_carrera=$row_Recordset1['cod_carrera'];
                    $estado=RetiradosSimple($cod_carrera, $ejem);
                    $ejemRetir=$ejemRetir.$ejem."-";
                    if ($estado==0) { // retirar caballo
                        $insertSQL = sprintf(
                            "/* PARSEADORES1 new\includes\ret_tvg_rb2tiempo.php - QUERY 5 */ INSERT IGNORE INTO retirados 
									(cod_carrera, num_rcaballo) VALUES (%s, %s)",
                            GetSQLValueString($cod_carrera, "int"),
                            GetSQLValueString($ejem, "int")
                        );
                        $Result = mysqli_query($conexionbanca, $insertSQL) or die(mysqli_error($conexionbanca));
                    }
                } ?>
				<?php
            }
        }
    } while ($row_Recordset1 = mysqli_fetch_assoc($Recordset1));
}
mysqli_free_result($Recordset1);


//paro la cuenta del tiempo por el objeto stoper con el método Stop()
$s->Stop();

//acabo mostrando el tiempo total de ejecución del script
echo $s->showResult('Tiempo total de ejecución: ').'<br>';
$tiempo = $s->showResult(' ');

include("abre_conexion.php");
$_GRABAR_SQL = "/* PARSEADORES1 new\includes\ret_tvg_rb2tiempo.php - QUERY 6 */ INSERT INTO $tabla_db2 (tiempo) VALUES ('$tiempo')";
mysql_query($_GRABAR_SQL);
include("cierra_conexion.php");
?>