<?php
/* Endpoint ADMS : la pointeuse ZKTeco envoie ici ses pointages.
   Chaque pointage => une notification au parent (table notifications existante). */
require __DIR__ . '/lib.php';
require_once __DIR__ . '/sync.php';   // AJOUT : fonctions de commandes (pendingCommands, commandResults)
header('Content-Type: text/plain');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$sn = isset($_GET['SN']) ? $_GET['SN'] : '';

// Log de CHAQUE requete de la pointeuse (visible dans les logs Render)
error_log('ADMS REQ: ' . $_SERVER['REQUEST_METHOD'] . ' ' . $path . ' SN=' . $sn
    . ' table=' . (isset($_GET['table']) ? $_GET['table'] : '-')
    . ' ip=' . (isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? $_SERVER['HTTP_X_FORWARDED_FOR'] : $_SERVER['REMOTE_ADDR']));

if (strpos($path, 'getrequest') !== false) {
    /* Demande la liste des utilisateurs : sur demande, ou si on ne l'a pas encore (1 essai / 10 min). */
    $out = '';
    $main = trim(cfg('ADMS_MAIN_SN'));
    $stamp = sys_get_temp_dir() . '/pt_asked';
    $auto = !is_file(usersFile()) && (!is_file($stamp) || time() - filemtime($stamp) > 600);
    if ($sn === $main && (is_file(askFile()) || $auto)) {
        @unlink(askFile());
        touch($stamp);
        error_log('ADMS USERS demande envoyee a ' . $sn);
        $out .= 'C:' . time() . ":DATA QUERY USERINFO\n" . 'C:' . (time() + 1) . ":DATA QUERY FINGERTMP\n";
    }
    /* AJOUT : commandes en attente (page web / Java) pour cette pointeuse */
    if (in_array($sn, allSns(), true)) {
        try {
            $pc = pendingCommands($sn);
            if ($pc !== 'OK') { $out .= $pc; error_log('ADMS CMD envoyees a ' . $sn); }
        } catch (Throwable $e) { error_log('ADMS CMD erreur: ' . $e->getMessage()); }
    }
    echo $out !== '' ? $out : 'OK'; exit;
}

/* AJOUT : resultat d'une commande envoyee par la pointeuse */
if (strpos($path, 'devicecmd') !== false) {
    try { commandResults($sn, file_get_contents('php://input')); }
    catch (Throwable $e) { error_log('ADMS CMD resultat erreur: ' . $e->getMessage()); }
    echo 'OK'; exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {            // handshake / options
    echo "GET OPTION FROM: $sn\nStamp=9999\nOpStamp=9999\nErrorDelay=30\nDelay=10\nTimeZone=1\n"
       . "TransTimes=00:00;14:00\nTransInterval=1\nTransFlag=TransData AttLog\nRealtime=1\nEncrypt=0\n";
    exit;
}

$table = isset($_GET['table']) ? $_GET['table'] : '';

/* Lignes utilisateurs : "USER PIN=1<tab>Name=..." (ou "PIN=1<tab>Name=..."). */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $table !== 'ATTLOG' && $sn === trim(cfg('ADMS_MAIN_SN'))) {
    $got = array();
    foreach (preg_split('/\r?\n/', file_get_contents('php://input')) as $line) {
        if (preg_match('/^(?:USER )?PIN=(\d+)\t(?:.*?\t)?Name=([^\t]*)/i', trim($line), $m)) $got[$m[1]] = $m[2];
    }
    if ($got) {
        file_put_contents(usersFile(), json_encode($got + deviceUsers(), JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        error_log('ADMS USERS recus: ' . count($got));
    }
}

/* Empreintes : on garde seulement les numeros de doigt par ID (jamais le modele biometrique). */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $table !== 'ATTLOG' && $sn === trim(cfg('ADMS_MAIN_SN'))
    && preg_match_all('/^FP PIN=(\d+)\tFID=(\d+)\t/m', file_get_contents('php://input'), $fp, PREG_SET_ORDER)) {
    $all = deviceFingers();
    foreach ($fp as $x) $all[$x[1]][$x[2]] = 1;
    file_put_contents(fpsFile(), json_encode($all), LOCK_EX);
    error_log('ADMS EMPREINTES recues: ' . count($fp));
}

if ($table !== 'ATTLOG') { echo 'OK'; exit; }

/* ---- Logique identique a pointe_elev.php (notifyNew), adaptee au mode "push" ---- */
define('MAX_DELAY_MIN', 60);   // pointage plus vieux que 60 min : notification annulee
define('SEEN_FILE', sys_get_temp_dir() . '/adms_seen.json');
define('LAST_FILE', sys_get_temp_dir() . '/adms_last.json');   // dernier envoi par eleve (anti-doublon entre requetes)
define('NOTIF_COOLDOWN_SEC', 600);   // un eleve : au plus 1 notification toutes les 10 min

$now = time();
$fp = fopen(SEEN_FILE . '.lock', 'c');
if ($fp) flock($fp, LOCK_EX);                                   // evite les doublons si la pointeuse reessaie en parallele
$seen = array();
if (file_exists(SEEN_FILE)) { $j = json_decode(file_get_contents(SEEN_FILE), true); if (is_array($j)) $seen = $j; }

$todo = array();
foreach (preg_split('/\r?\n/', file_get_contents('php://input')) as $line) {
    if (trim($line) === '') continue;
    $f = explode("\t", trim($line));
    if (count($f) < 2 || !ctype_digit($f[0])) {
        error_log('ADMS PUNCH ignore (ligne invalide): ' . trim($line));
        continue;
    }
    error_log('ADMS PUNCH: ID=' . $f[0] . ' time=' . $f[1] . ' SN=' . $sn);   // ID recu, meme absent de la base
    $ts = strtotime($f[1]);
    if ($ts === false || $ts < $now - 86400) continue;           // ignore > 24 h
    $k =$f[0] . '|' . $f[1];
    if (isset($seen[$k])) continue;
    if ($now - $ts > MAX_DELAY_MIN * 60) {                       // pointage trop ancien : on n'envoie rien
        $seen[$k] = 1;
        error_log('ADMS ANNULE (pointage vieux de ' . round(($now - $ts) / 60) . ' min) ID ' . $f[0] . ' ' . $f[1]);
        continue;
    }
    $todo[$k] = array('id' => $f[0], 'timestamp' => $f[1]);
}

$failed = false; $count = 0;
if ($todo) {
    try {
        /* Par paquets de 100 : 1 requete pour trouver les eleves + 1 requete pour inserer toutes les notifications.
           Un paquet n'est marque "vu" qu'une fois insere => pas de doublons, pas de perte. */
        $last = array();
        if (file_exists(LAST_FILE)) { $j = json_decode(file_get_contents(LAST_FILE), true); if (is_array($j)) $last = $j; }
        foreach (array_chunk(array_keys($todo), 100) as $chunk) {
            $pins = array();
            foreach ($chunk as $k) { $p = intval($todo[$k]['id']); if ($p > 0) $pins[$p] = 1; }
            $stu = array();
            if ($pins) {
                $rows = sb('GET', 'students?id_pointeuse=in.(' . implode(',', array_keys($pins)) . ')&select=id,id_pointeuse,first_name,last_name,parent_id');
                if (is_array($rows)) foreach ($rows as $r) $stu[intval($r['id_pointeuse'])] = $r;
            }
            $batch = array();
            foreach ($chunk as $k) {
                $a = $todo[$k];
                $p = intval($a['id']);
                if (!isset($stu[$p])) {
                    error_log('ADMS PUNCH ID=' . $p . ' introuvable dans la base (students.id_pointeuse)');
                    continue;
                }
                if (isset($last[$p]) && $now - $last[$p] < NOTIF_COOLDOWN_SEC) {   // deja notifie il y a < 10 min (meme entre requetes)
                    error_log('ADMS DOUBLON ID ' . $p . ' ignore (derniere notif il y a ' . ($now - $last[$p]) . ' s)');
                    continue;
                }
                $last[$p] = $now;
                $r = $stu[$p];
                // Eleve : un pointage = il quitte l'etablissement -> on previent le parent
                $batch[] = array(
                    'id'         => 'notif_' . substr(md5(uniqid(mt_rand(), true)), 0, 12),
                    'parent_id'  => $r['parent_id'],
                    'student_id' => $r['id'],
                    'type'       => 'attendance',
                    'title'      => 'مغادرة التلميذ',
                    'body'       => 'التلميذ(ة) ' . $r['first_name'] . ' ' . $r['last_name'] . ' بصدد المغادرة، الرجاء الالتحاق به.',
                    'is_read'    => false,
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                );
            }
            if ($batch) {
                sb('POST', 'notifications', $batch, 'return=minimal');
                file_put_contents(LAST_FILE, json_encode($last));    // enregistre seulement apres insertion reussie
            }
            foreach ($chunk as $k) $seen[$k] = 1;
            $count += count($batch);
            if ($batch) error_log('ADMS OK ' . count($batch) . ' notification(s) envoyee(s)');
        }
    } catch (Exception $e) {
        error_log('ADMS ERREUR: ' . $e->getMessage());
        $failed = true;                                           // les paquets non inseres ne sont pas marques "vus"
    }
}

foreach ($seen as $k => $v) {                                     // nettoyage > 48 h
    $p = strpos($k, '|');
    if ($p !== false && strtotime(substr($k, $p + 1)) < $now - 172800) unset($seen[$k]);
}
file_put_contents(SEEN_FILE, json_encode($seen));
if ($fp) { flock($fp, LOCK_UN); fclose($fp); }

if ($failed) { http_response_code(500); echo 'ERROR'; exit; }     // la pointeuse reessaiera
echo 'OK: ' . $count;
