<?php
require __DIR__ . '/sync.php';
$pass = cfg('ADMIN_PASS');
if ($pass === '' || !isset($_SERVER['PHP_AUTH_PW']) || !hash_equals($pass, $_SERVER['PHP_AUTH_PW'])) {
    header('WWW-Authenticate: Basic realm="Pointeuse"'); http_response_code(401); exit('Acces refuse');
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$token = hash_hmac('sha256', 'csrf', $pass);
$msg = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($token, (string)($_POST['token'] ?? ''))) exit('Token invalide');
        $n = act($_POST);
        $msg = "$n commande(s) en attente. Actualisez dans quelques secondes.";
    }
    $users = sb('GET', 'pt_users?order=pin.asc&limit=1000');
    $fps = array();
    foreach (sb('GET', 'pt_fingers?select=pin&limit=10000') as $f) $fps[$f['pin']] = ($fps[$f['pin']] ?? 0) + 1;
    $cmds = sb('GET', 'pt_cmds?select=id,sn,status&order=id.desc&limit=15');
} catch (Exception $e) { $msg = $e->getMessage(); $users = $users ?? array(); $fps = $fps ?? array(); $cmds = array(); }
?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Utilisateurs des pointeuses</title>
<style>
body{font:15px system-ui,sans-serif;max-width:900px;margin:20px auto;padding:0 12px;color:#14213d}
table{width:100%;border-collapse:collapse}td,th{padding:8px;border-bottom:1px solid #d8dee6;text-align:left}
input,button{font:inherit;padding:7px 10px;margin:4px 4px 4px 0}
</style></head><body>
<h1>Utilisateurs des pointeuses</h1>
<p><a href="users.php">Actualiser</a></p>
<p><b><?= h($msg) ?></b></p>
<form method="post">
<input type="hidden" name="token" value="<?= h($token) ?>">
<fieldset><legend>Pointeuses</legend>
<?php foreach (allSns() as $sn) { ?><label><input type="checkbox" name="sns[]" value="<?= h($sn) ?>"> <?= h($sn) . ($sn === mainSn() ? ' (principale)' : '') ?></label> <?php } ?>
</fieldset>
<p><input name="pin" placeholder="ID"><input name="name" placeholder="Nom" maxlength="24">
<button name="do" value="save">Ajouter / Modifier le nom</button></p>
<p><button name="do" value="import">Importer de la principale</button>
<button name="do" value="migrate">Migrer les cochés</button>
<button name="do" value="delete" onclick="return confirm('Supprimer les utilisateurs cochés et leurs empreintes ?')">Supprimer les cochés</button></p>
<table><tr><th><input type="checkbox" onclick="document.querySelectorAll('[name=&quot;pins[]&quot;]').forEach(c=>c.checked=this.checked)"></th><th>ID</th><th>Nom</th><th>Empreintes</th></tr>
<?php foreach ($users as $u) { ?><tr><td><input type="checkbox" name="pins[]" value="<?= h($u['pin']) ?>"></td><td><?= h($u['pin']) ?></td><td><?= h($u['name']) ?></td><td><?= $fps[$u['pin']] ?? 0 ?></td></tr><?php } ?>
</table></form>
<h3>Dernières commandes</h3>
<?php foreach ($cmds as $c) { ?><div>#<?= h($c['id']) ?> · <?= h($c['sn']) ?> · <?= h($c['status']) ?></div><?php } ?>
</body></html>
