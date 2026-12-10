<?php

declare(strict_types=1);

/**
 * Respuestas automaticas del chat de taquillas (chat2).
 *
 * Fase 1: DRY-RUN. Calcula y registra lo que respondería, pero NO inserta nada
 * en chat2. El envio real solo se activa con --enviar.
 *
 * Uso CLI:
 *   php includes/chat_auto.php --replay 40     procesa los ultimos 40 mensajes de usuario
 *   php includes/chat_auto.php --once          procesa mensajes nuevos (dry-run)
 *   php includes/chat_auto.php --daemon        bucle cada 5 s (dry-run)
 *   php includes/chat_auto.php --status        resumen
 *   ... anadir --enviar para publicar de verdad (Fase 2)
 *
 * Reglas:
 *   - Codigo = 3 primeros digitos del serial de venta.
 *   - El ticket debe pertenecer al solicitante (taquilla/agencia/banca segun rol).
 *   - Respeta sino_codtic y tic_caduca de la taquilla del ticket.
 *   - Agradecimientos: 3 variantes rotativas.
 */

require_once __DIR__ . '/../Connections/conexionbanca.php';

const CA_POLL_SECONDS = 5;
const CA_BOT_NAME = 'BOT';
const CA_TG_TOKEN = '5335385470:AAE0nAUC8c7ZDTPR3UPofIylv6TbkMsXGr8';
const CA_TG_CHAT = '-1001639542248';
const CA_REJECT = 'No puedo validar ese ticket con su taquilla. Verifique el número.';
const CA_RESTRICTED = 'Ese ticket no está disponible para solicitud de código. Consulte con su agente.';
const CA_THANKS = [
    'Con gusto, gracias a usted. Quedamos atentos a cualquier otra consulta.',
    'Ha sido un placer atenderle. Estamos a su disposición para cualquier otra consulta.',
    'Con gusto, gracias a usted. Estamos a la orden si necesita algo más.',
];

function ca_data_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'ww_data' . DIRECTORY_SEPARATOR . 'chat_auto';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function ca_file(string $name): string
{
    return ca_data_dir() . DIRECTORY_SEPARATOR . $name;
}

function ca_log(string $msg): void
{
    $file = ca_file('chat_auto.log');
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $msg . "\n";
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    $size = @filesize($file);
    if ($size !== false && $size > 262144) {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents($file, implode("\n", array_slice($lines, -200)) . "\n", LOCK_EX);
        }
    }
}

function ca_state(): array
{
    $raw = @file_get_contents(ca_file('estado.json'));
    $data = $raw !== false ? json_decode($raw, true) : null;
    return is_array($data) ? $data : ['last_id' => 0, 'thanks_idx' => 0];
}

function ca_state_save(array $state): void
{
    @file_put_contents(ca_file('estado.json'), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function ca_record(array $row): void
{
    @file_put_contents(ca_file('decisiones.jsonl'), json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

function ca_activo(): bool
{
    return is_file(ca_file('activo'));
}

function ca_max_id(): int
{
    $db = ca_db();
    $res = $db->query('SELECT COALESCE(MAX(id), 0) AS m FROM chat2');
    $id = (int) ($res->fetch_assoc()['m'] ?? 0);
    $res->free();
    return $id;
}

function ca_ya_respondido(array $msg): bool
{
    $db = ca_db();
    $id = (int) $msg['id'];
    $taq = (int) $msg['id_taquilla'];
    $st = $db->prepare("SELECT id FROM chat2 WHERE id > ? AND id_taquilla = ? AND from1 = 'Soporte' LIMIT 1");
    $st->bind_param('ii', $id, $taq);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row !== null;
}

function ca_telegram(array $msg, string $respuesta): bool
{
    $texto = "🤖 Se respondió automáticamente\n"
        . 'Respuesta: ' . $respuesta . "\n"
        . 'Pregunta: ' . ca_norm((string) $msg['message']) . "\n"
        . 'Taquilla: ' . (string) $msg['from1'] . ' (#' . (int) $msg['id_taquilla'] . ')';

    $ch = curl_init('https://api.telegram.org/bot' . CA_TG_TOKEN . '/sendMessage');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['chat_id' => CA_TG_CHAT, 'text' => $texto]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $json = is_string($raw) ? json_decode($raw, true) : null;
    if ($code !== 200 || !is_array($json) || ($json['ok'] ?? false) !== true) {
        ca_log('TELEGRAM error http=' . $code . ' ' . $err . ' ' . (is_string($raw) ? substr($raw, 0, 160) : ''));
        return false;
    }
    ca_log('TELEGRAM ok msg_id=' . (string) ($json['result']['message_id'] ?? '?'));
    return true;
}

function ca_db(): mysqli
{
    global $conexionbanca;
    if (!$conexionbanca instanceof mysqli) {
        throw new RuntimeException('BD no disponible');
    }
    if (!@$conexionbanca->ping()) {
        throw new RuntimeException('BD desconectada');
    }
    $conexionbanca->set_charset('utf8mb4');
    return $conexionbanca;
}

function ca_norm(string $msg): string
{
    $msg = trim($msg);
    $msg = preg_replace('/\s+/u', ' ', $msg) ?? $msg;
    return $msg;
}

function ca_canal(string $msg): string
{
    $m = mb_strtolower(ltrim($msg));
    if (str_starts_with($m, 'nacionales')) {
        return 'nacionales';
    }
    if (str_starts_with($m, 'animalitos')) {
        return 'animalitos';
    }
    if (str_starts_with($m, 'parley')) {
        return 'parley';
    }
    return 'americanas';
}

/**
 * Extrae el ticket. Si hay mas de uno distinto devuelve null (ambiguo).
 */
function ca_ticket(string $msg): ?string
{
    if (preg_match_all('/\b(\d{10,13})\b/', $msg, $m) === 0) {
        return null;
    }
    $vals = array_values(array_unique($m[1]));
    return count($vals) === 1 ? $vals[0] : null;
}

function ca_pide_codigo(string $msg): bool
{
    return preg_match('/(codigo|código|serial|sereal|clave|pasar|pasame|pasen|favor|anular|eliminar|buscame|consigueme)/iu', $msg) === 1;
}

function ca_es_agradecimiento(string $msg): bool
{
    $m = mb_strtolower(ca_norm($msg));
    if ($m === '' || mb_strlen($m) > 70) {
        return false;
    }
    if (preg_match('/\d{6,}/', $m) === 1) {
        return false;
    }
    return preg_match('/^(ok[.,!¡ ]*)?(muchas |mil |infinitas |enormes )?gracias\b|^gracias\b|bendiciones|dios te bendiga|^ok gracias\b/iu', $m) === 1;
}

function ca_solicitante(array $msg): ?array
{
    $db = ca_db();
    $nom = trim((string) ($msg['from1'] ?? ''));
    $idTaq = (int) ($msg['id_taquilla'] ?? 0);

    $sql = "SELECT u.id_usuario, u.nom_usuario, u.tip_usuario, u.cod_taquilla,
                   t.cod_agencia, a.cod_banca
            FROM usuario u
            LEFT JOIN taquilla t ON t.cod_taquilla = u.cod_taquilla
            LEFT JOIN agencia a ON a.cod_agencia = t.cod_agencia
            WHERE u.nom_usuario = ?";
    if ($idTaq > 0) {
        $sql .= ' AND u.cod_taquilla = ?';
    }
    $sql .= ' LIMIT 1';

    $st = $db->prepare($sql);
    if ($idTaq > 0) {
        $st->bind_param('si', $nom, $idTaq);
    } else {
        $st->bind_param('s', $nom);
    }
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

function ca_dueno(int $idUsuario): ?array
{
    $db = ca_db();
    $st = $db->prepare("SELECT u.id_usuario, u.nom_usuario, u.tip_usuario, u.cod_taquilla,
            t.cod_agencia, a.cod_banca
        FROM usuario u
        LEFT JOIN taquilla t ON t.cod_taquilla = u.cod_taquilla
        LEFT JOIN agencia a ON a.cod_agencia = t.cod_agencia
        WHERE u.id_usuario = ? LIMIT 1");
    $st->bind_param('i', $idUsuario);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

function ca_permite(array $sol, array $dueno): bool
{
    $rol = strtoupper((string) ($sol['tip_usuario'] ?? ''));
    if ($rol === 'A' || $rol === 'S') {
        return true;
    }
    if ($rol === 'D') {
        return (int) $sol['cod_banca'] > 0 && (int) $sol['cod_banca'] === (int) $dueno['cod_banca'];
    }
    if ($rol === 'G') {
        return (int) $sol['cod_agencia'] > 0 && (int) $sol['cod_agencia'] === (int) $dueno['cod_agencia'];
    }
    // U, C y cualquier otro: misma taquilla.
    return (int) $sol['cod_taquilla'] > 0 && (int) $sol['cod_taquilla'] === (int) $dueno['cod_taquilla'];
}

/**
 * @return array<string,mixed>|null
 */
function ca_buscar(string $canal, string $ticket): ?array
{
    $db = ca_db();

    if ($canal === 'americanas') {
        $st = $db->prepare("SELECT v.ticket, v.ser_venta AS ser, v.id_usuario, v.fec_venta AS fecha, v.hor_venta AS hora,
                c.nom_hipodromo, c.num_carrera
            FROM venta v
            LEFT JOIN carrera c ON c.cod_carrera = v.cod_carrera
            WHERE v.ticket = ? ORDER BY v.cod_tventa");
        $st->bind_param('s', $ticket);
        $st->execute();
        $res = $st->get_result();
        $filas = [];
        while ($r = $res->fetch_assoc()) { $filas[] = $r; }
        $st->close();
        if ($filas === []) { return null; }
        return ['modulo' => 'americanas', 'ser' => (string) $filas[0]['ser'], 'id_usuario' => (int) $filas[0]['id_usuario'],
            'fecha' => (string) $filas[0]['fecha'], 'hora' => (string) $filas[0]['hora'], 'filas' => $filas];
    }

    if ($canal === 'nacionales') {
        $st = $db->prepare("SELECT vh.ticket_hnac AS ticket, vh.ser_venta_hnac AS ser, vh.id_usuario,
                vh.fec_venta_hnac AS fecha, vh.hor_venta_hnac AS hora,
                hh.nom_hipodromo_hnac AS nom_hipodromo, ch.num_carrera_hnac AS num_carrera
            FROM venta_hnac vh
            LEFT JOIN carrera_hnac ch ON ch.cod_carrera_hnac = vh.cod_carrera_hnac
            LEFT JOIN hipodromo_hnac hh ON hh.cod_hipodromo_hnac = ch.cod_hipodromo_hnac
            WHERE vh.ticket_hnac = ? ORDER BY vh.cod_tventa_hnac");
        $st->bind_param('s', $ticket);
        $st->execute();
        $res = $st->get_result();
        $filas = [];
        while ($r = $res->fetch_assoc()) { $filas[] = $r; }
        $st->close();
        if ($filas === []) { return null; }
        return ['modulo' => 'nacionales', 'ser' => (string) $filas[0]['ser'], 'id_usuario' => (int) $filas[0]['id_usuario'],
            'fecha' => (string) $filas[0]['fecha'], 'hora' => (string) $filas[0]['hora'], 'filas' => $filas];
    }

    if ($canal === 'animalitos') {
        $st = $db->prepare("SELECT a.num_ticket_ani5 AS ticket, a.ser_venta_ani5 AS ser, a.id_usuario_ani5 AS id_usuario,
                a.fechahora_creacion_ani5 AS fecha, l.nom_loteria, an.num_animal, an.nom_animal
            FROM ani5_jugadas a
            LEFT JOIN loterias l ON l.id_loteria = a.id_loteria_ani5
            LEFT JOIN animales an ON an.id_animal = a.id_animalito_ani5
            WHERE a.num_ticket_ani5 = ? ORDER BY a.linea_ticket_ani5");
        $st->bind_param('s', $ticket);
        $st->execute();
        $res = $st->get_result();
        $filas = [];
        while ($r = $res->fetch_assoc()) { $filas[] = $r; }
        $st->close();
        if ($filas === []) { return null; }
        return ['modulo' => 'animalitos', 'ser' => (string) $filas[0]['ser'], 'id_usuario' => (int) $filas[0]['id_usuario'],
            'fecha' => (string) $filas[0]['fecha'], 'filas' => $filas];
    }

    // parley
    $st = $db->prepare("SELECT p.nticketp4 AS ticket, p.ser_ventap4 AS ser, p.id_usuariop4 AS id_usuario,
            p.equipop4, p.logrop4
        FROM p4jugadas p WHERE p.nticketp4 = ? ORDER BY p.numerojp4");
    $st->bind_param('s', $ticket);
    $st->execute();
    $res = $st->get_result();
    $filas = [];
    while ($r = $res->fetch_assoc()) { $filas[] = $r; }
    $st->close();
    if ($filas === []) { return null; }
    return ['modulo' => 'parley', 'ser' => (string) $filas[0]['ser'], 'id_usuario' => (int) $filas[0]['id_usuario'],
        'fecha' => '', 'filas' => $filas];
}

/**
 * Motivo de restriccion o null si puede darse el codigo.
 */
function ca_restriccion(string $canal, int $codTaquilla, string $fecha, string $hora): ?string
{
    // Animalitos y Parley: el panel permite tickets de dias anteriores.
    if ($canal !== 'americanas' && $canal !== 'nacionales') {
        return null;
    }

    $db = ca_db();
    $tie = 0;

    if ($canal === 'americanas') {
        $st = $db->prepare('SELECT sino_codtic, tie_reclamo FROM taquilla_opc_ame WHERE cod_taquilla = ? LIMIT 1');
        $st->bind_param('i', $codTaquilla);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if ($r) {
            if ((int) $r['sino_codtic'] === 1) {
                return 'sino_codtic';
            }
            $tie = (int) $r['tie_reclamo'];
        }
    } else {
        $st = $db->prepare('SELECT sino_codtic, sino_codtich FROM taquilla_opc_hnac WHERE cod_taquilla = ? LIMIT 1');
        $st->bind_param('i', $codTaquilla);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if ($r && ((int) $r['sino_codtic'] === 1 || (int) $r['sino_codtich'] === 1)) {
            return 'sino_codtic';
        }
    }

    // El panel solo entrega codigo de tickets vendidos HOY.
    $hoy = fechaactualbd();
    if ($fecha !== '' && $fecha !== $hoy) {
        return 'fecha_anterior';
    }

    // Americanas: limite de minutos desde la venta (tie_reclamo; 0 = 180 por defecto).
    if ($canal === 'americanas' && $fecha !== '' && $hora !== '') {
        if ($tie <= 0) {
            $tie = 180;
        }
        $tz = new DateTimeZone('Pacific/Honolulu');
        try {
            $venta = new DateTimeImmutable($fecha . ' ' . $hora, $tz);
            $ahora = new DateTimeImmutable('now', $tz);
            $minutos = ($ahora->getTimestamp() - $venta->getTimestamp()) / 60;
            if ($minutos > $tie) {
                return 'tiempo';
            }
        } catch (Throwable $e) {
            return 'tiempo';
        }
    }

    return null;
}

function ca_lista(array $items, int $max = 4): string
{
    $items = array_values(array_unique(array_filter(array_map('trim', $items), static fn (string $v): bool => $v !== '')));
    if (count($items) > $max) {
        return implode(', ', array_slice($items, 0, $max)) . '…';
    }
    return implode(', ', $items);
}

function ca_respuesta_codigo(array $ticket): string
{
    $codigo = substr($ticket['ser'], 0, 3);
    $lineas = ['Código: ' . $codigo];

    if ($ticket['modulo'] === 'americanas' || $ticket['modulo'] === 'nacionales') {
        $hips = [];
        $carreras = [];
        foreach ($ticket['filas'] as $f) {
            $hip = trim((string) ($f['nom_hipodromo'] ?? ''));
            $num = (int) ($f['num_carrera'] ?? 0);
            if ($hip !== '') { $hips[$hip] = true; }
            if ($num > 0) { $carreras[$num] = true; }
        }
        $hipTxt = ca_lista(array_keys($hips), 2);
        $carTxt = ca_lista(array_map(static fn (int $n): string => (string) $n, array_keys($carreras)), 6);
        if ($hipTxt !== '') {
            $lineas[] = $hipTxt . ($carTxt !== '' ? ' · Carrera ' . (str_contains($carTxt, ',') ? 's ' : '') . $carTxt : '');
        }
    } elseif ($ticket['modulo'] === 'animalitos') {
        $lot = '';
        $animals = [];
        foreach ($ticket['filas'] as $f) {
            if ($lot === '') { $lot = trim((string) ($f['nom_loteria'] ?? '')); }
            $n = trim((string) ($f['num_animal'] ?? ''));
            $a = trim((string) ($f['nom_animal'] ?? ''));
            if ($a !== '') { $animals[] = $a . ($n !== '' ? ' ' . $n : ''); }
        }
        $lineas[] = ($lot !== '' ? $lot . ' · ' : '') . ca_lista($animals);
    } else {
        $equipos = [];
        foreach ($ticket['filas'] as $f) {
            $e = trim((string) ($f['equipop4'] ?? ''));
            if ($e !== '') { $equipos[] = $e; }
        }
        $lineas[] = 'Parley · ' . ca_lista($equipos);
    }

    $lineas[] = 'Ticket ' . (string) $ticket['filas'][0]['ticket'];
    return implode(' · ', array_filter($lineas, static fn (string $v): bool => $v !== ''));
}

/**
 * Clasifica y decide la respuesta de un mensaje.
 *
 * @return array{tipo:string, respuesta:string, motivo:string, canal:string, ticket:string, codigo:string}
 */
function ca_decidir(array $msg): array
{
    $texto = ca_norm((string) ($msg['message'] ?? ''));
    $canal = ca_canal($texto);
    $ticket = ca_ticket($texto);

    if ($ticket === null && preg_match_all('/\b(\d{10,13})\b/', $texto, $mm) > 1) {
        return ['tipo' => 'ambiguo', 'respuesta' => '', 'motivo' => 'varios tickets', 'canal' => $canal, 'ticket' => '', 'codigo' => ''];
    }

    if ($ticket !== null && (ca_pide_codigo($texto) || preg_match('/^\s*\d{10,13}\s*$/u', $texto) === 1 || $canal !== 'americanas')) {
        $datos = ca_buscar($canal, $ticket);
        if ($datos === null) {
            // Fallback: probar los otros modulos.
            foreach (['americanas', 'nacionales', 'animalitos', 'parley'] as $alt) {
                if ($alt === $canal) { continue; }
                $datos = ca_buscar($alt, $ticket);
                if ($datos !== null) { $canal = $alt; break; }
            }
        }
        if ($datos === null) {
            return ['tipo' => 'rechazo', 'respuesta' => CA_REJECT, 'motivo' => 'ticket inexistente', 'canal' => $canal, 'ticket' => $ticket, 'codigo' => ''];
        }

        $sol = ca_solicitante($msg);
        $dueno = ca_dueno((int) $datos['id_usuario']);
        if ($sol === null || $dueno === null || !ca_permite($sol, $dueno)) {
            return ['tipo' => 'rechazo', 'respuesta' => CA_REJECT, 'motivo' => 'ticket ajeno', 'canal' => $canal, 'ticket' => $ticket, 'codigo' => ''];
        }

        $motivo = ca_restriccion($canal, (int) $dueno['cod_taquilla'], (string) $datos['fecha'], (string) ($datos['hora'] ?? ''));
        if ($motivo !== null) {
            return ['tipo' => 'restringido', 'respuesta' => CA_RESTRICTED, 'motivo' => $motivo, 'canal' => $canal, 'ticket' => $ticket, 'codigo' => ''];
        }

        return ['tipo' => 'codigo', 'respuesta' => ca_respuesta_codigo($datos), 'motivo' => '',
            'canal' => $canal, 'ticket' => $ticket, 'codigo' => substr((string) $datos['ser'], 0, 3)];
    }

    if (ca_es_agradecimiento($texto)) {
        $state = ca_state();
        $idx = (int) ($state['thanks_idx'] ?? 0) % count(CA_THANKS);
        $state['thanks_idx'] = ($idx + 1) % count(CA_THANKS);
        ca_state_save($state);
        return ['tipo' => 'agradecimiento', 'respuesta' => CA_THANKS[$idx], 'motivo' => '', 'canal' => $canal, 'ticket' => '', 'codigo' => ''];
    }

    return ['tipo' => 'no_aplica', 'respuesta' => '', 'motivo' => 'sin ticket ni agradecimiento', 'canal' => $canal, 'ticket' => '', 'codigo' => ''];
}

function ca_enviar(array $msg, string $respuesta): bool
{
    $db = ca_db();
    $to = (string) $msg['from1'];
    $idTaq = (int) $msg['id_taquilla'];
    $idMsg = (int) $msg['id'];
    $fecha = fechaactualbd();
    $hora = horaactual();

    $db->begin_transaction();
    try {
        $st = $db->prepare("INSERT INTO chat2 (from1, to1, message, sentdate, senttime, recd, id_taquilla, tipo, nom_sup)
            VALUES ('Soporte', ?, ?, ?, ?, 0, ?, 0, ?)");
        $bot = CA_BOT_NAME;
        $st->bind_param('ssssis', $to, $respuesta, $fecha, $hora, $idTaq, $bot);
        $st->execute();
        $st->close();

        $st = $db->prepare('UPDATE chat2 SET recd = 0 WHERE id_taquilla = ? AND from1 = ? AND id <= ?');
        $st->bind_param('isi', $idTaq, $to, $idMsg);
        $st->execute();
        $st->close();

        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollback();
        ca_log('ERROR envio: ' . $e->getMessage());
        return false;
    }
}

function ca_procesar(array $msg, bool $enviar): array
{
    $decision = ca_decidir($msg);
    $enviado = false;
    if ($decision['respuesta'] !== '' && $decision['tipo'] !== 'no_aplica') {
        if ($enviar && ca_activo()) {
            $enviado = ca_enviar($msg, $decision['respuesta']);
            if ($enviado) {
                ca_telegram($msg, $decision['respuesta']);
            }
        }
        ca_record([
            'id_mensaje' => (int) $msg['id'],
            'id_taquilla' => (int) $msg['id_taquilla'],
            'usuario' => (string) $msg['from1'],
            'mensaje' => ca_norm((string) $msg['message']),
            'tipo' => $decision['tipo'],
            'canal' => $decision['canal'],
            'ticket' => $decision['ticket'],
            'codigo' => $decision['codigo'],
            'motivo' => $decision['motivo'],
            'respuesta' => $decision['respuesta'],
            'enviado' => $enviado,
            'creado' => date('Y-m-d H:i:s'),
        ]);
    }
    return $decision + ['enviado' => $enviado];
}

function ca_mensajes(?int $limit = null, int $desdeId = 0): array
{
    $db = ca_db();
    $sql = "SELECT id, id_taquilla, from1, message, sentdate, senttime
            FROM chat2 WHERE from1 <> 'Soporte'";
    if ($desdeId > 0) {
        $sql .= ' AND id > ?';
    }
    $sql .= ' ORDER BY id DESC';
    if ($limit !== null) {
        $sql .= ' LIMIT ' . (int) $limit;
    }
    if ($desdeId > 0) {
        $st = $db->prepare($sql);
        if ($st === false) {
            throw new RuntimeException('BD prepare: ' . $db->error);
        }
        $st->bind_param('i', $desdeId);
        $st->execute();
        $res = $st->get_result();
    } else {
        $res = $db->query($sql);
        if ($res === false) {
            throw new RuntimeException('BD query: ' . $db->error);
        }
    }
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $out[] = $r;
    }
    $res->free();
    return array_reverse($out);
}

function ca_replay(int $n, bool $enviar): void
{
    $msgs = ca_mensajes($n);
    $count = 0;
    $stats = [];
    foreach ($msgs as $m) {
        $d = ca_procesar($m, $enviar);
        $stats[$d['tipo']] = ($stats[$d['tipo']] ?? 0) + 1;
        if ($d['tipo'] === 'no_aplica') { continue; }
        $count++;
        echo '#', $m['id'], ' ', $m['sentdate'], ' ', $m['senttime'], ' | ', $m['from1'], ' | ',
            mb_substr(ca_norm((string) $m['message']), 0, 70), "\n";
        echo '   -> [', $d['tipo'], '] ', str_replace("\n", ' | ', $d['respuesta']), "\n";
    }
    echo "\nProcesados con respuesta: $count / ", count($msgs), "\n";
    echo 'Tipos: ', json_encode($stats, JSON_UNESCAPED_UNICODE), "\n";
    echo 'Modo: ', $enviar ? 'ENVIO REAL' : 'DRY-RUN (nada enviado)', "\n";
}

function ca_once(bool $enviar): void
{
    $state = ca_state();
    $last = (int) ($state['last_id'] ?? 0);
    if ($last <= 0) {
        $state['last_id'] = ca_max_id();
        ca_state_save($state);
        ca_log('estado inicializado en id ' . $state['last_id']);
        echo 'Estado inicializado en id ', $state['last_id'], " (no se procesa historial)\n";
        return;
    }

    $msgs = ca_mensajes(null, $last);
    $count = 0;
    $enviados = 0;
    $maxPorCiclo = 20;

    foreach ($msgs as $m) {
        $state['last_id'] = max($last, (int) $m['id']);
        $last = (int) $state['last_id'];

        if (ca_ya_respondido($m)) {
            ca_state_save($state);
            continue;
        }

        $d = ca_procesar($m, $enviar);
        ca_state_save($state);

        if ($d['respuesta'] !== '' && $d['tipo'] !== 'no_aplica') {
            $count++;
            echo '#', $m['id'], ' ', $m['from1'], ' -> ', $d['tipo'], ': ', str_replace("\n", ' | ', $d['respuesta']),
                $d['enviado'] ? ' [ENVIADO]' : ' [dry-run]', "\n";
        }
        if ($d['enviado']) {
            $enviados++;
            if ($enviados >= $maxPorCiclo) {
                break;
            }
        }
    }

    echo 'Nuevos con respuesta: ', $count, ' (', $enviar ? (ca_activo() ? 'envio real' : 'envio desactivado') : 'dry-run', ")\n";
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
$enviar = in_array('--enviar', $argv, true);
$mode = '--status';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--') && $arg !== '--enviar') { $mode = $arg; }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo CLI');
}

switch ($mode) {
    case '--replay':
        $n = 30;
        $idx = array_search('--replay', $argv, true);
        if ($idx !== false && isset($argv[$idx + 1]) && ctype_digit($argv[$idx + 1])) {
            $n = (int) $argv[$idx + 1];
        }
        ca_replay($n, $enviar);
        break;
    case '--once':
        ca_once($enviar);
        break;
    case '--daemon':
        ca_log('daemon inicio ' . ($enviar ? 'ENVIO' : 'dry-run'));
        while (true) {
            try {
                ca_once($enviar);
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                ca_log('ERROR ciclo: ' . $msg);
                if (str_contains($msg, 'desconectada') || str_contains($msg, 'prepare')
                    || str_contains($msg, 'gone away') || str_contains($msg, 'query')) {
                    ca_log('Reiniciando proceso para reconectar');
                    exit(1);
                }
            }
            sleep(CA_POLL_SECONDS);
        }
    case '--status':
    default:
        $state = ca_state();
        $db = ca_db();
        $res = $db->query("SELECT COUNT(*) c FROM chat2 WHERE from1 <> 'Soporte'");
        $total = (int) ($res->fetch_assoc()['c'] ?? 0);
        $res->free();
        echo 'chat2 mensajes de usuarios: ', $total, "\n";
        echo 'ultimo id procesado: ', (int) ($state['last_id'] ?? 0), "\n";
        echo 'variante agradecimiento: ', (int) ($state['thanks_idx'] ?? 0), "\n";
        echo 'interruptor: ', ca_activo() ? 'ACTIVO' : 'PAUSADO', "\n";
        echo 'modo: ', $enviar ? 'ENVIO REAL' : 'DRY-RUN', "\n";
        break;
}
}
