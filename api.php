<?php
/* API texte (colonnes separees par tabulation) pour l'application Java. */
require __DIR__ . '/sync.php';
header('Content-Type: text/plain; charset=utf-8');
$pass = cfg('ADMIN_PASS');
if ($pass === '' || !isset($_SERVER['PHP_AUTH_PW']) || !hash_equals($pass, $_SERVER['PHP_AUTH_PW'])) {
    http_response_code(401); exit("M\tMot de passe incorrect\n");
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_SERVER['HTTP_X_API'])) { http_response_code(403); exit; }
        echo "M\t" . act($_POST) . " commande(s) en attente\n";
    }
    foreach (allSns() as $sn) echo "S\t$sn\t" . ($sn === mainSn() ? 1 : 0) . "\n";
    $users = sb('GET', 'pt_users?order=pin.asc&limit=1000');
    // Liste affichee : celle de la pointeuse, pas pt_users
    if ($_SERVER['REQUEST_METHOD'] === 'GET') askDevice();
    $device = readDevice(deviceFile());
    ksort($device);
    foreach ($device as $p => $d)
        echo "U\t$p\t" . clean($d['name'] ?? '') . "\t" . count($d['fp'] ?? array()) . "\n";
    if (!$device && $_SERVER['REQUEST_METHOD'] === 'GET') echo "M\tListe demandee a la pointeuse, actualisez dans 30 s\n";
    /* Etat de chaque pointeuse secondaire, d'apres les commandes envoyees. */
    $fids = array();
    foreach (sb('GET', 'pt_fingers?select=pin,fid&limit=10000') as $f) $fids[$f['pin']][] = $f['fid'];
    foreach (allSns() as $sn) {
        if ($sn === mainSn()) continue;
        $info = array(); $fing = array();
        for ($off = 0; $off < 50000; $off += 1000) {
            $rows = sb('GET', 'pt_cmds?sn=eq.' . rawurlencode($sn) . '&select=cmd,status&order=id.asc&limit=1000&offset=' . $off);
            foreach ($rows as $c) {
                if (!preg_match('/^DATA (UPDATE USERINFO|UPDATE FINGERTMP|DELETE USERINFO) PIN=(\d+)/', $c['cmd'], $m)) continue;
                $p = $m[2];
                if ($m[1] === 'DELETE USERINFO') { unset($info[$p], $fing[$p]); }
                elseif ($m[1] === 'UPDATE USERINFO') { $info[$p] = $c; }
                elseif (preg_match('/FID=(\d+)/', $c['cmd'], $x)) { $fing[$p][$x[1]] = $c['status']; }
            }
            if (count($rows) < 1000) break;
        }
        foreach ($users as $u) {
            $p = $u['pin'];
            if (!isset($info[$p]) || $info[$p]['cmd'] !== userCmd($u)) continue;
            $st = array($info[$p]['status']);
            foreach ($fids[$p] ?? array() as $fid) $st[] = $fing[$p][$fid] ?? 'absent';
            if (count(array_diff($st, array('ok'))) === 0) echo "D\t$sn\t$p\t1\n";
            elseif (count(array_diff($st, array('ok', 'pending', 'sent'))) === 0) echo "D\t$sn\t$p\t2\n";
        }
    }
    foreach (sb('GET', 'pt_cmds?select=id,sn,status&cmd=not.like.' . rawurlencode('DATA QUERY*') . '&order=id.desc&limit=1') as $c)
        echo "C\t{$c['id']}\t{$c['sn']}\t{$c['status']}\n";
} catch (Exception $e) { http_response_code(500); echo "M\t" . clean($e->getMessage()) . "\n"; }
