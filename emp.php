<?php
/* Enseignants et staff absents de la pointeuse principale (application Java). */
require __DIR__ . '/sync.php';
header('Content-Type: text/plain; charset=utf-8');
$pass = cfg('ADMIN_PASS');
if ($pass === '' || !isset($_SERVER['PHP_AUTH_PW']) || !hash_equals($pass, $_SERVER['PHP_AUTH_PW'])) {
    http_response_code(401); exit("M\tMot de passe incorrect\n");
}

function key24($s) { return mb_strtolower(trim(mb_substr(clean($s), 0, 24))); }

/* cle "type:uuid" => fiche, avec etat : nouveau | lier (meme nom deja sur la pointeuse) | absent */
function missingEmployees(&$next) {
    $users = array();
    foreach (sb('GET', 'pt_users?select=pin,name&order=pin.asc&limit=10000') as $u) $users[(int)$u['pin']] = $u['name'];
    $all = array(); $taken = array(); $next = $users ? max(array_keys($users)) : 0;
    foreach (array('teacher' => 'teachers', 'staff' => 'staff') as $type => $table)
        foreach (sb('GET', "$table?select=id,full_name,id_pointeuse&order=full_name.asc&limit=1000") as $r) {
            $pin = (int)$r['id_pointeuse'];
            if ($pin) { $taken[$pin] = true; $next = max($next, $pin); }
            $all["$type:{$r['id']}"] = array('type' => $type, 'table' => $table, 'id' => $r['id'], 'name' => $r['full_name'], 'pin' => $pin);
        }
    $byName = array();                 // noms de la pointeuse encore lies a personne
    foreach ($users as $pin => $name) if (!isset($taken[$pin]) && key24($name) !== '') $byName[key24($name)][] = $pin;
    $out = array();
    foreach ($all as $k => $e) {
        if ($e['pin']) {
            if (isset($users[$e['pin']])) continue;
            $e['state'] = 'absent';
        } elseif (count($byName[key24($e['name'])] ?? array()) === 1) {
            $e['pin'] = $byName[key24($e['name'])][0]; $e['state'] = 'lier';
        } else $e['state'] = 'nouveau';
        $out[$k] = $e;
    }
    return $out;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_SERVER['HTTP_X_API'])) { http_response_code(403); exit; }
        if (mainSn() === '') throw new Exception('ADMS_MAIN_SN manquant dans Render.');
        $missing = missingEmployees($next); $done = 0;
        foreach (array_slice(array_unique((array)($_POST['emp'] ?? array())), 0, 30) as $k) {
            if (!is_string($k) || !isset($missing[$k])) continue;
            $e = $missing[$k];
            $pin = $e['pin'] ?: ++$next;
            if ($e['state'] !== 'absent')
                sb('PATCH', "{$e['table']}?id=eq." . rawurlencode($e['id']), array('id_pointeuse' => (string)$pin), 'return=minimal');
            if ($e['state'] !== 'lier') {
                $u = array('pin' => $pin, 'name' => mb_substr(clean($e['name']), 0, 24), 'pri' => 0, 'passwd' => '', 'card' => '', 'grp' => '1');
                saveUsers(array($u));
                queue(array(mainSn()), array(userCmd($u)));
            }
            $done++;
        }
        echo "M\t$done personne(s) traitee(s)\n";
    }
    foreach (missingEmployees($next) as $k => $e)
        echo "E\t$k\t" . clean($e['name']) . "\t" . ($e['pin'] ?: '') . "\t{$e['state']}\n";
} catch (Exception $e) { http_response_code(500); echo "M\t" . clean($e->getMessage()) . "\n"; }
