<?php
if (!isset($_SESSION)) {
    session_start();
}
require_once('../Connections/conexionbanca.php');
$MM_authorizedUsers = "A";
$MM_restrictGoTo = "../index.php";
include("../includes/comprobar_acceso.php");
require_once(__DIR__ . '/ia_admin_lib.php');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ia_equipos.php');
    exit;
}
$csrf = (string) ($_POST['csrf'] ?? '');
if (empty($_SESSION['ia_csrf']) || !hash_equals((string) $_SESSION['ia_csrf'], $csrf)) {
    http_response_code(403);
    echo 'CSRF inválido';
    exit;
}
$id = (int) ($_POST['id'] ?? 0);
$accion = (string) ($_POST['accion'] ?? '');
if ($id <= 0) {
    header('Location: ia_equipos.php');
    exit;
}
if ($accion === 'borrar') {
    mysqli_query($conexionbanca, "DELETE FROM ia_equipos_cache WHERE id=$id LIMIT 1");
    header('Location: ia_equipos.php?ok=borrado');
    exit;
}
$estado = match ($accion) {
    'aprobar' => 'aprobado',
    'rechazar' => 'rechazado',
    default => '',
};
if ($estado === '') {
    header('Location: ia_equipos.php');
    exit;
}
$usuario = mysqli_real_escape_string($conexionbanca, (string) ($_SESSION['MM_nom_usuario'] ?? 'admin'));
mysqli_query($conexionbanca, "UPDATE ia_equipos_cache SET estado='$estado', usuario='$usuario', actualizado=NOW() WHERE id=$id LIMIT 1");
header('Location: ia_equipos.php?ok=' . urlencode($estado));
exit;
