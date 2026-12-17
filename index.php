<?php
/* Dashboard presences enseignants + staff, a partir des vues Supabase. */
require __DIR__ . '/lib.php';

// Mot de passe obligatoire (variable Render DASH_PASS, utilisateur libre)
if (cfg('DASH_PASS') === '') { http_response_code(503); exit('Ajoutez DASH_PASS dans Render > Environment.'); }
if (!hash_equals(cfg('DASH_PASS'), isset($_SERVER['PHP_AUTH_PW']) ? $_SERVER['PHP_AUTH_PW'] : '')) {
    header('WWW-Authenticate: Basic realm="Pointage"'); http_response_code(401); exit('Acces refuse');
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function hm($t) { return $t ? substr($t, 11, 5) : '—'; }
function sbAll($path) {
    $out = array();
    for ($off = 0; $off < 100000; $off += 1000) {
        $r = sb('GET', "$path&limit=1000&offset=$off");
        $out = array_merge($out, $r ?: array());
        if (!$r || count($r) < 1000) break;
    }
    return $out;
}
function dateParam($k, $def) { return isset($_GET[$k]) && is_string($_GET[$k]) && preg_match('/^\d{4}-\d\d-\d\d$/', $_GET[$k]) ? $_GET[$k] : $def; }

$today = date('Y-m-d');
$from = dateParam('from', date('Y-m-01')); $to = dateParam('to', $today);
$type = isset($_GET['type']) && in_array($_GET['type'], array('teacher', 'staff'), true) ? $_GET['type'] : '';
$rows = array(); $absent = array(); $error = null;

try {
    $names = array('teacher' => array(), 'staff' => array());
    foreach (sbAll('teachers?select=id,full_name&order=id') as $r) $names['teacher'][$r['id']] = $r['full_name'];
    foreach (sbAll('staff?select=id,full_name&order=id') as $r) $names['staff'][$r['id']] = $r['full_name'];

    // Horaire staff : ramadan si ses dates couvrent le jour, sinon normal
    $sched = array();
    foreach (sb('GET', 'staff_schedule?select=*') as $s) $sched[$s['mode']] = $s;
    $late = function ($d, $in) use ($sched) {
        $r = isset($sched['ramadan']) ? $sched['ramadan'] : null;
        $s = ($r && $r['active_from'] && $r['active_to'] && $d >= $r['active_from'] && $d <= $r['active_to'])
            ? $r : (isset($sched['normal']) ? $sched['normal'] : null);
        if (!$s || !$in) return 0;
        $t = strtotime("$d " . substr($in, 11, 8));
        // arrivee apres la fin du matin => comparee au debut d'apres-midi
        $start = strtotime("$d " . ($t >= strtotime("$d {$s['morning_end']}") ? $s['afternoon_start'] : $s['morning_start']));
        $m = (int)floor(($t - $start) / 60);
        return $m > (int)$s['late_tolerance_min'] ? $m : 0;
    };

    if ($type !== 'staff') foreach (sbAll("pointage_days?day=gte.$from&day=lte.$to&select=*&order=day.desc,teacher_id") as $r)
        $rows[] = array($r['day'], 'Enseignant', isset($names['teacher'][$r['teacher_id']]) ? $names['teacher'][$r['teacher_id']] : $r['teacher_id'],
            hm($r['in_time']), hm($r['out_time']), $r['presence_hours'], $r['counted_hours'], $r['status']);
    if ($type !== 'teacher') foreach (sbAll("staff_pointage_days?day=gte.$from&day=lte.$to&select=*&order=day.desc,staff_id") as $r) {
        $m = $r['is_manual'] ? 0 : $late($r['day'], $r['first_in']);
        $st = ($r['status'] === 'H' ? 'Demi-journée' : ($r['status'] === 'P' ? 'Présent' : $r['status'])) . ($m ? " · retard $m min" : '');
        $rows[] = array($r['day'], 'Staff', isset($names['staff'][$r['staff_id']]) ? $names['staff'][$r['staff_id']] : $r['staff_id'],
            hm($r['first_in']), $r['last_punch'] !== $r['first_in'] ? hm($r['last_punch']) : '—', $r['presence_hours'], '—', $st);
    }
    usort($rows, function ($a, $b) { return strcmp($b[0], $a[0]) ?: strcmp($a[2], $b[2]); });

    // Absents aujourd'hui : staff sans pointage + enseignants prevus a l'emploi du temps sans pointage
    $here = array();
    foreach (sbAll("pointage?punch_time=gte.$today&select=teacher_id,staff_id&order=id") as $p) {
        if ($p['teacher_id']) $here['teacher'][$p['teacher_id']] = 1;
        elseif ($p['staff_id']) $here['staff'][$p['staff_id']] = 1;
    }
    $days = array('Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi');
    $planned = array();
    foreach (sbAll('timetable?day_of_week=eq.' . $days[(int)date('w')] . '&select=teacher_id&order=id') as $r) $planned[$r['teacher_id']] = 1;
    foreach ($names['teacher'] as $id => $n) if (isset($planned[$id]) && !isset($here['teacher'][$id]) && $type !== 'staff') $absent[] = $n;
    foreach ($names['staff'] as $id => $n) if (!isset($here['staff'][$id]) && $type !== 'teacher') $absent[] = "$n (staff)";
} catch (Exception $e) { error_log($e->getMessage()); $error = $e->getMessage(); }

$head = array('Date', 'Type', 'Nom', 'Entrée', 'Sortie', 'Présence (h)', 'Comptées (h)', 'Statut');
if (isset($_GET['csv']) && !$error) {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"pointage_{$from}_{$to}.csv\"");
    echo "\xEF\xBB\xBF"; $o = fopen('php://output', 'w');
    foreach (array_merge(array($head), $rows) as $r)    // neutralise les formules Excel
        fputcsv($o, array_map(function ($v) { return preg_match('/^[=+\-@]/', (string)$v) ? "'$v" : $v; }, $r), ';', '"', '');
    exit;
}
?>
<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Suivi des présences</title>
<style>
body{margin:0 auto;max-width:1100px;padding:16px;font:15px/1.5 system-ui,sans-serif;color:#14213d}
form{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}input,select,button{font:inherit;padding:6px}
.w{overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{padding:8px;border-bottom:1px solid #d8dee6;text-align:left;white-space:nowrap}
.e{color:#c2410c}@media print{form{display:none}}
</style></head><body>
<h1>Suivi des présences</h1>
<?php if ($error) echo '<p class="e">' . h($error) . '</p>'; ?>
<form method="get">
<input type="date" name="from" value="<?= h($from) ?>"><input type="date" name="to" value="<?= h($to) ?>">
<select name="type"><option value="">Tous</option><option value="teacher"<?= $type === 'teacher' ? ' selected' : '' ?>>Enseignants</option><option value="staff"<?= $type === 'staff' ? ' selected' : '' ?>>Staff</option></select>
<button>Filtrer</button><button name="csv" value="1">CSV</button><button type="button" onclick="print()">Imprimer</button>
</form>
<?php if ($absent) echo '<p><b>Absents aujourd’hui (' . count($absent) . ') :</b> ' . h(implode(', ', $absent)) . '</p>'; ?>
<div class="w"><table><tr><?php foreach ($head as $c) echo '<th>' . h($c) . '</th>'; ?></tr>
<?php foreach ($rows as $r) { echo '<tr>'; foreach ($r as $c) echo '<td>' . h($c) . '</td>'; echo '</tr>'; } ?>
<?php if (!$rows) echo '<tr><td colspan="8">Aucun pointage sur cette période.</td></tr>'; ?>
</table></div></body></html>
