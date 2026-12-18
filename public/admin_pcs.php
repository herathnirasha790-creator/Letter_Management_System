<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';
require_role(['admin']);
audit_mark_handled();
$pdo = audit_db(); $msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!audit_csrf_check()) $msg = '<div class="alert alert-error">❌ Security token වැරදියි.</div>';
    else {
        $act = $_POST['act'] ?? '';
        if ($act === 'save') {
            $ip = trim($_POST['ip_address'] ?? ''); $name = trim($_POST['pc_name'] ?? ''); $loc = trim($_POST['location'] ?? '');
            if ($ip === '' || $name === '') $msg = '<div class="alert alert-error">❌ IP සහ PC නම අවශ්‍යයි.</div>';
            else {
                $pdo->prepare("INSERT INTO pc_registry (ip_address, pc_name, location, updated_by, updated_at) VALUES (?,?,?,?,?)
                               ON DUPLICATE KEY UPDATE pc_name = VALUES(pc_name), location = VALUES(location), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)")
                    ->execute([$ip, $name, $loc, $_SESSION['user_id'], date('Y-m-d H:i:s')]);
                audit_log('PC_REGISTRY', ['entity' => 'pc', 'entity_id' => $ip, 'description' => "PC name set: $ip = $name", 'new' => ['ip' => $ip, 'pc_name' => $name, 'location' => $loc]]);
                $msg = '<div class="alert alert-success">✅ සුරකින ලදී.</div>';
            }
        } elseif ($act === 'delete') {
            $pdo->prepare("DELETE FROM pc_registry WHERE id = ?")->execute([(int)$_POST['id']]);
            audit_log('PC_REGISTRY', ['entity' => 'pc', 'description' => 'PC registry entry removed', 'entity_id' => (int)$_POST['id']]);
            $msg = '<div class="alert alert-success">✅ ඉවත් කරන ලදී.</div>';
        }
    }
}
$reg = $pdo->query("SELECT * FROM pc_registry ORDER BY pc_name")->fetchAll();
$seen = $pdo->query("SELECT a.ip_address, MAX(a.pc_name) pc_name, COUNT(*) c, MAX(a.created_at) last_t,
       GROUP_CONCAT(DISTINCT COALESCE(NULLIF(a.full_name,''),a.username) SEPARATOR ', ') users
       FROM audit_logs a WHERE a.created_at >= " . $pdo->quote(date('Y-m-d', strtotime('-30 days'))) . " GROUP BY a.ip_address ORDER BY last_t DESC LIMIT 60")->fetchAll();
$regIps = array_column($reg, 'ip_address');

page_start('PC නාම · Computer Registry', '🖥');
echo $msg;
?>
<div class="alert alert-info">Browser එකකට තම PC නම server එකට කියන්න බැහැ, එබැවින් log එකේ <b>IP address</b> එක සහ (හැකි නම්) network host නම සටහන් වේ. IP එකට ඔබේම නමක් (උදා: “Registry Room PC 1”) දුන්නොත් ඉන්පසු සියලුම log වල ඒ නම පෙන්වයි. හොඳම ප්‍රතිඵලයට router එකෙන් PC වලට <b>Static IP</b> දෙන්න.</div>
<div class="grid g2">
<div class="card"><div class="card-header">➕ PC නමක් සටහන් කරන්න</div><div class="card-body">
  <form method="POST"><?= audit_csrf_field() ?><input type="hidden" name="act" value="save"><div class="fgrid">
    <div><label>IP Address</label><input type="text" name="ip_address" required placeholder="192.168.1.25"></div>
    <div><label>PC නම</label><input type="text" name="pc_name" required placeholder="Registry Room PC 1"></div>
    <div><label>ස්ථානය</label><input type="text" name="location"></div>
    <div><button class="btn green" type="submit">💾 Save</button></div></div></form></div></div>
<div class="card"><div class="card-header">📒 සටහන් කළ PC</div><div class="card-body tbl-wrap"><table>
  <tr><th>IP</th><th>PC නම</th><th>ස්ථානය</th><th></th></tr>
  <?php foreach ($reg as $r): ?><tr><td class="mono"><?= audit_h($r['ip_address']) ?></td><td><b><?= audit_h($r['pc_name']) ?></b></td><td><?= audit_h($r['location']) ?></td>
    <td><form method="POST" onsubmit="return confirm('ඉවත් කරන්නද?')"><?= audit_csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn red sm">✖</button></form></td></tr>
  <?php endforeach; if (!$reg) echo '<tr><td colspan="4" class="muted">කිසිවක් නැත</td></tr>'; ?></table></div></div>
</div>
<div class="card"><div class="card-header">🔍 අවසන් දින 30 තුළ පද්ධතිය භාවිතා කළ IP (නම දීමට පහසු වේ)</div><div class="card-body tbl-wrap"><table>
  <tr><th>IP</th><th>දැනට පෙන්වන නම</th><th>පරිශීලකයින්</th><th>ක්‍රියා ගණන</th><th>අවසන්</th><th></th></tr>
  <?php foreach ($seen as $s): ?><tr><td class="mono"><?= audit_h($s['ip_address']) ?></td><td><?= audit_h($s['pc_name']) ?><?= in_array($s['ip_address'], $regIps, true) ? ' <span class="badge b-green">සටහන්</span>' : '' ?></td>
    <td class="muted"><?= audit_h($s['users']) ?></td><td><?= (int)$s['c'] ?></td><td class="muted"><?= audit_h($s['last_t']) ?></td>
    <td><button class="btn light sm" onclick="document.querySelector('[name=ip_address]').value='<?= audit_h($s['ip_address']) ?>';document.querySelector('[name=pc_name]').focus();window.scrollTo(0,0)">නම දෙන්න</button></td></tr>
  <?php endforeach; ?></table></div></div>
<?php page_end();
