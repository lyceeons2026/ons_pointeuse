<?php
/* Endpoint ADMS ZKTeco (enseignants + staff). Les pointages vont dans la table pointage ;
   le trigger Supabase remplit teacher_id / staff_id et recalcule la paie. */
require __DIR__ . '/sync.php';
header('Content-Type: text/plain');

define('PUNCH_MAX_AGE_DAYS', 7);     // pointages gardes apres une coupure internet

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$sn = isset($_GET['SN']) ? $_GET['SN'] : '';
$table = isset($_GET['table']) ? $_GET['table'] : '';
error_log('ADMS REQ: ' . $_SERVER['REQUEST_METHOD'] . " $path SN=$sn table=" . ($table ?: '-'));

// ALLOWED_SN (variable Render, ex: "ABC123,DEF456"). Vide = toutes les pointeuses acceptees.
$allowed = array_filter(array_map('trim', explode(',', cfg('ALLOWED_SN'))), 'strlen');
if ($allowed && !in_array($sn, $allowed, true)) {
    error_log("ADMS REFUSE SN=$sn"); http_response_code(403); echo 'ERROR'; exit;
}
// Users/empreintes : seulement pour les SN declares (ADMS_MAIN_SN, ADMS_SNS)
$known = in_array($sn, allSns(), true);
try {
    if (strpos($path, 'getrequest') !== false) {
        $out = $known ? pendingCommands($sn) : 'OK';
        // Liste des utilisateurs pas encore recue : on la demande a la pointeuse principale (1 essai / 10 min)
        $stamp = sys_get_temp_dir() . '/pt_asked';
        if ($sn !== '' && $sn === mainSn() && (!is_file($stamp) || time() - filemtime($stamp) > 600)) {
            touch($stamp);
            if (!sb('GET', 'pt_users?select=pin&limit=1')) {
                error_log("ADMS USERS demande envoyee a $sn");
                $out = ($out === 'OK' ? '' : $out) . 'C:' . time() . ":DATA QUERY USERINFO\nC:" . (time() + 1) . ":DATA QUERY FINGERTMP\n";
            }
        }
        echo $out; exit;
    }
    if (strpos($path, 'devicecmd') !== false) {
        if ($known) commandResults($sn, file_get_contents('php://input'));
        echo 'OK'; exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $table === 'OPERLOG') {
        if ($sn !== '' && $sn === mainSn()) receiveOperlog(file_get_contents('php://input'));
        echo 'OK'; exit;
    }
} catch (Exception $e) {
    error_log('ADMS ERREUR: ' . $e->getMessage());
    http_response_code(500); echo 'ERROR'; exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo "GET OPTION FROM: $sn\nStamp=9999\nOpStamp=9999\nErrorDelay=30\nDelay=10\nTimeZone=1\n"
       . "TransTimes=00:00;14:00\nTransInterval=1\nTransFlag=TransData AttLog" . ($sn === mainSn() ? "\tOpLog\tEnrollUser\tChgUser\tEnrollFP\tChgFP" : '') . "\nRealtime=1\nEncrypt=0\n";
    exit;
}
if ($table !== 'ATTLOG') { echo 'OK'; exit; }

$now = time(); $punches = array();
foreach (preg_split('/\r?\n/', file_get_contents('php://input')) as $line) {
    if (trim($line) === '') continue;
    $f = explode("\t", trim($line));
    $ts = isset($f[1]) ? strtotime($f[1]) : false;
    if (!ctype_digit($f[0]) || strlen($f[0]) > 9 || (int)$f[0] === 0 || $ts === false) {
        error_log('ADMS PUNCH ignore (ligne invalide): ' . trim($line)); continue;
    }
    error_log("ADMS PUNCH: ID={$f[0]} time={$f[1]} SN=$sn");
    if ($ts < $now - PUNCH_MAX_AGE_DAYS * 86400 || $ts > $now + 600) {
        error_log('ADMS PUNCH ignore (date hors limite)'); continue;
    }
    $pin = (int)$f[0];
    $punches["$pin|$ts"] = array('pin' => $pin, 'ts' => $ts);
}
if (!$punches) { echo 'OK: 0'; exit; }
uasort($punches, function ($a, $b) { return $a['ts'] - $b['ts']; });

try {
    foreach (array_chunk($punches, 100) as $chunk) {
        $in = implode(',', array_unique(array_column($chunk, 'pin')));
        $emp = array();
        foreach (array('teachers', 'staff') as $t)
            foreach (sb('GET', "$t?id_pointeuse=in.($in)&select=id_pointeuse") as $r) $emp[(int)$r['id_pointeuse']] = true;

        $rows = array();               // doublons ignores par la base
        foreach ($chunk as $p) {
            if (!isset($emp[$p['pin']])) { error_log("ADMS ID={$p['pin']} inconnu (ni teacher ni staff), ignore"); continue; }
            $rows[] = array('id_pointeuse' => $p['pin'], 'punch_time' => date('Y-m-d H:i:s', $p['ts']), 'device_sn' => $sn);
        }
        if ($rows) {
            sb('POST', 'pointage?on_conflict=id_pointeuse,punch_time', $rows, 'resolution=ignore-duplicates,return=minimal');
            error_log('ADMS OK ' . count($rows) . ' pointage(s)');
        }
    }
} catch (Exception $e) {
    error_log('ADMS ERREUR: ' . $e->getMessage());
    http_response_code(500); echo 'ERROR'; exit;      // la pointeuse reessaiera
}
echo 'OK: ' . count($punches);
