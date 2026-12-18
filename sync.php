<?php
/* Synchro users/empreintes via ADMS. */
require_once __DIR__ . '/lib.php';

function mainSn() { return trim(cfg('ADMS_MAIN_SN')); }
function allSns() { return array_values(array_unique(array_filter(array_map('trim', explode(',', mainSn() . ',' . cfg('ADMS_SNS')))))); }
function clean($s) { return trim(preg_replace('/[\x00-\x1F\x7F]/', '', (string)$s)); }

function saveUsers($rows) { if ($rows) sb('POST', 'pt_users', array_values($rows), 'resolution=merge-duplicates,return=minimal'); }

/* Liste lue sur la pointeuse principale (fichiers temporaires, pas pt_users). */
function deviceFile($ext = 'json') { return sys_get_temp_dir() . '/pt_device.' . $ext; }
function readDevice($file) { return is_file($file) ? (array)json_decode(file_get_contents($file), true) : array(); }
function deviceBuffer($users, $fps) {
    $d = readDevice(deviceFile('new'));
    foreach ($users as $p => $u) $d[$p]['name'] = $u['name'];
    foreach ($fps as $f) $d[$f['pin']]['fp'][$f['fid']] = 1;
    if ($d) file_put_contents(deviceFile('new'), json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
}
/* Apres ajout / suppression, on corrige tout de suite la liste affichee (sans attendre la pointeuse). */
function deviceEdit($set = array(), $remove = array()) {
    if (!is_file(deviceFile())) return;
    $d = readDevice(deviceFile());
    foreach ($set as $p => $name) $d[$p]['name'] = $name;
    foreach ($remove as $p) unset($d[$p]);
    file_put_contents(deviceFile(), json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
}
/* Demande la liste a la pointeuse a chaque clic sur Actualiser.
   - Si une demande est encore en cours (moins de 3 min), on n'en refait pas une : sinon on
     effacerait la liste en train d'arriver.
   - Les anciennes demandes terminees sont supprimees : pt_cmds garde au plus 2 lignes DATA QUERY. */
function askDevice() {
    $stamp = deviceFile('ask');
    $age = is_file($stamp) ? time() - filemtime($stamp) : 9999;
    $q = 'pt_cmds?sn=eq.' . rawurlencode(mainSn()) . '&cmd=like.' . rawurlencode('DATA QUERY*');
    if ($age < 10) return;
    if ($age < 180 && sb('GET', $q . '&status=in.(pending,sent)&select=id&limit=1')) return;   // demande en cours
    sb('DELETE', $q);
    @unlink(deviceFile('new'));
    if (queue(array(mainSn()), array('DATA QUERY USERINFO', 'DATA QUERY FINGERTMP'))) touch($stamp);
}

/* Lignes OPERLOG de la pointeuse principale : USER ... et FP ... */
function receiveOperlog($body) {
    $users = array(); $fps = array();
    foreach (preg_split('/\r?\n/', $body) as $line) {
        if (!preg_match('/^(USER|FP) (.+)$/', trim($line), $m)) continue;
        $f = array();
        foreach (explode("\t", $m[2]) as $p) { $kv = explode('=', $p, 2); if (count($kv) == 2) $f[$kv[0]] = $kv[1]; }
        if (empty($f['PIN']) || !ctype_digit($f['PIN'])) continue;
        $pin = $f['PIN'];
        if ($m[1] === 'USER') {
            $users[$pin] = array('pin' => $pin, 'name' => clean(isset($f['Name']) ? $f['Name'] : ''),
                'pri' => (int)(isset($f['Pri']) ? $f['Pri'] : 0), 'passwd' => clean(isset($f['Passwd']) ? $f['Passwd'] : ''),
                'card' => clean(isset($f['Card']) ? $f['Card'] : ''), 'grp' => clean(isset($f['Grp']) ? $f['Grp'] : '1'));
        } elseif (isset($f['FID'], $f['TMP'])) {
            $fps[$pin . '-' . $f['FID']] = array('pin' => $pin, 'fid' => (int)$f['FID'],
                'valid' => (int)(isset($f['Valid']) ? $f['Valid'] : 1), 'tmp' => clean($f['TMP']));
        }
    }
    deviceBuffer($users, $fps);
    saveUsers($users);
    if ($fps) {
        $stubs = array();
        foreach ($fps as $x) $stubs[$x['pin']] = array('pin' => $x['pin']);
        sb('POST', 'pt_users', array_values($stubs), 'resolution=ignore-duplicates,return=minimal');
        sb('POST', 'pt_fingers', array_values($fps), 'resolution=merge-duplicates,return=minimal');
    }
}

function queue($sns, $cmds) {
    $rows = array();
    foreach (array_intersect($sns, allSns()) as $sn) foreach ($cmds as $c) $rows[] = array('sn' => $sn, 'cmd' => $c);
    foreach (array_chunk($rows, 200) as $chunk) sb('POST', 'pt_cmds', $chunk, 'return=minimal');
    return count($rows);
}

function userCmd($u) {
    return "DATA UPDATE USERINFO PIN={$u['pin']}\tName={$u['name']}\tPri={$u['pri']}\tPasswd={$u['passwd']}\tCard={$u['card']}\tGrp={$u['grp']}";
}

/* Reponse a getrequest : les commandes en attente de cette pointeuse. */
function pendingCommands($sn) {
    $rows = sb('GET', 'pt_cmds?sn=eq.' . rawurlencode($sn) . '&status=eq.pending&order=id.asc&limit=20');
    if (!$rows) return 'OK';
    $out = ''; $ids = array();
    foreach ($rows as $r) { $out .= 'C:' . $r['id'] . ':' . $r['cmd'] . "\n"; $ids[] = $r['id']; }
    sb('PATCH', 'pt_cmds?id=in.(' . implode(',', $ids) . ')', array('status' => 'sent'), 'return=minimal');
    return $out;
}

/* Resultat envoye par la pointeuse : ID=12&Return=0&CMD=DATA */
function commandResults($sn, $body) {
    foreach (preg_split('/\r?\n/', $body) as $line) {
        parse_str(trim($line), $r);
        if (!isset($r['ID'], $r['Return']) || !ctype_digit($r['ID'])) continue;
        $st = (int)$r['Return'] >= 0 ? 'ok' : 'erreur ' . (int)$r['Return'];
        sb('PATCH', 'pt_cmds?id=eq.' . $r['ID'] . '&sn=eq.' . rawurlencode($sn), array('status' => $st), 'return=minimal');
        // Derniere demande terminee : la nouvelle liste remplace l'ancienne
        if ($st === 'ok' && $sn === mainSn() && is_file(deviceFile('new'))
            && sb('GET', 'pt_cmds?id=eq.' . $r['ID'] . '&cmd=eq.' . rawurlencode('DATA QUERY FINGERTMP') . '&select=id'))
            rename(deviceFile('new'), deviceFile());
    }
}

/* Actions communes a users.php et api.php. */
function act($in) {
        $do = $in['do'] ?? '';
        $sns = (array)($in['sns'] ?? array());
        $pins = array_values(array_filter((array)($in['pins'] ?? array()), 'ctype_digit'));
        $pin = clean($in['pin'] ?? '');
        $name = mb_substr(clean($in['name'] ?? ''), 0, 24);
        $n = 0;
        if ($do === 'import') {
            $n = queue(array(mainSn()), array('DATA QUERY USERINFO', 'DATA QUERY FINGERTMP'));
        } elseif (!$sns) {
            throw new Exception('Cochez au moins une pointeuse.');
        } elseif ($do === 'save') {
            if (!preg_match('/^[1-9][0-9]{0,8}$/', $pin) || $name === '') throw new Exception('ID ou nom invalide.');
            $old = sb('GET', 'pt_users?pin=eq.' . $pin);
            $u = $old ? $old[0] : array('pin' => $pin, 'pri' => 0, 'passwd' => '', 'card' => '', 'grp' => '1');
            $u['name'] = $name;
            saveUsers(array($u));
            $n = queue($sns, array(userCmd($u)));
            if (in_array(mainSn(), $sns, true)) deviceEdit(array($pin => $name));
        } elseif (!$pins) {
            throw new Exception('Cochez au moins un utilisateur.');
        } elseif ($do === 'migrate') {
            $targets = array_diff($sns, array(mainSn()));
            foreach ($pins as $p) {
                $u = sb('GET', 'pt_users?pin=eq.' . $p);
                if (!$u) continue;
                $cmds = array(userCmd($u[0]));
                foreach (sb('GET', 'pt_fingers?pin=eq.' . $p) as $f)
                    $cmds[] = "DATA UPDATE FINGERTMP PIN=$p\tFID={$f['fid']}\tSize=" . strlen($f['tmp']) . "\tValid={$f['valid']}\tTMP={$f['tmp']}";
                $n += queue($targets, $cmds);
            }
        } elseif ($do === 'delete') {
            foreach ($pins as $p) {
                $n += queue($sns, array("DATA DELETE USERINFO PIN=$p"));
                sb('DELETE', 'pt_users?pin=eq.' . $p);
            }
            if (in_array(mainSn(), $sns, true)) deviceEdit(array(), $pins);
        }
    return $n;
}
