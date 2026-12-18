<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/audit_labels.php';
require_role(['admin']);

$pdo = audit_db();
$from = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
$to   = $_GET['to']   ?? date('Y-m-d');
$uid  = (int)($_GET['user_id'] ?? 0);
$act  = trim($_GET['action'] ?? '');
$ip   = trim($_GET['ip'] ?? '');
$q    = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$per  = 50;

$where = ['a.created_at >= :f', 'a.created_at <= :t'];
$par   = [':f' => $from . ' 00:00:00', ':t' => $to . ' 23:59:59'];
if ($uid) { $where[] = 'a.user_id = :u'; $par[':u'] = $uid; }
if ($act !== '') { $where[] = 'a.action = :a'; $par[':a'] = $act; }
if ($ip !== '') { $where[] = '(a.ip_address LIKE :ip OR a.pc_name LIKE :ip)'; $par[':ip'] = "%$ip%"; }
if ($q !== '') { $where[] = '(a.description LIKE :q OR l.serial_no LIKE :q OR l.letter_no LIKE :q OR a.username LIKE :q OR a.full_name LIKE :q)'; $par[':q'] = "%$q%"; }
$W = implode(' AND ', $where);
$base = "FROM audit_logs a LEFT JOIN letters l ON l.id = a.letter_id LEFT JOIN pc_registry r ON r.ip_address = a.ip_address WHERE $W";

/* ---- CSV export ---- */
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_log_' . date('Ymd_His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Time', 'Username', 'Name', 'Role', 'Action', 'Description', 'Serial No', 'Letter No', 'IP', 'PC Name', 'Browser', 'OS', 'Old values', 'New values']);
    $st = $pdo->prepare("SELECT a.*, COALESCE(r.pc_name, a.pc_name) AS pc_name, l.serial_no, l.letter_no $base ORDER BY a.id DESC LIMIT 50000");
    $st->execute($par);
    while ($r = $st->fetch()) {
        fputcsv($out, [$r['id'], $r['created_at'], $r['username'], $r['full_name'], $r['role'], $r['action'], $r['description'],
                       $r['serial_no'], $r['letter_no'], $r['ip_address'], $r['pc_name'], $r['browser'], $r['os'], $r['old_values'], $r['new_values']]);
    }
    exit();
}

$verify = null;
if (isset($_GET['verify'])) {
    $verify = audit_verify_chain();
    audit_log('AUDIT_VERIFY', ['entity' => 'audit', 'description' => $verify['ok'] ? "Chain verified OK ({$verify['checked']} rows)" : "Chain BROKEN at row {$verify['broken_id']}"]);
}

$st = $pdo->prepare("SELECT COUNT(*) $base"); $st->execute($par);
$total = (int)$st->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$page = min($page, $pages);
$st = $pdo->prepare("SELECT a.*, COALESCE(r.pc_name, a.pc_name) AS pc_name, l.serial_no, l.letter_no $base ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$st->execute($par);
$rows = $st->fetchAll();

$users   = $pdo->query("SELECT id, username, full_name FROM users ORDER BY full_name")->fetchAll();
$actions = $pdo->query("SELECT DISTINCT action FROM audit_logs ORDER BY action")->fetchAll(PDO::FETCH_COLUMN);
$qs = $_GET; unset($qs['page'], $qs['verify'], $qs['export']);
$link = fn($p) => '?' . http_build_query($qs + ['page' => $p]);

page_start('Audit Log · ක්‍රියාකාරකම් වාර්තාව', '🧾');
if ($verify): ?>
  <div class="alert <?= $verify['ok'] ? 'alert-success' : 'alert-error' ?>">
    <?= $verify['ok'] ? "✅ Log සම්පූර්ණයි – පේළි {$verify['checked']} ක් පරීක්ෂා කළා. කිසිදු වෙනස් කිරීමක් / මැකීමක් නැත."
                      : "🚨 Log වෙනස් කර ඇත! පේළිය #{$verify['broken_id']} හි සිට දත්ත වෙනස් වී හෝ මැකී ඇත (පරීක්ෂා කළ සාමාන්‍ය පේළි {$verify['checked']})." ?>
  </div>
<?php endif; ?>
<div class="card no-print"><div class="card-header">🔎 පෙරහන් (Filters)
  <span><a class="btn light sm" href="?verify=1">🛡 Log සම්පූර්ණත්වය පරීක්ෂා කරන්න</a>
        <a class="btn green sm" href="<?= audit_h('?' . http_build_query($qs + ['export' => 1])) ?>">⬇ CSV Export</a></span></div>
<div class="card-body"><form method="GET"><div class="fgrid">
  <div><label>සිට</label><input type="date" name="from" value="<?= audit_h($from) ?>"></div>
  <div><label>දක්වා</label><input type="date" name="to" value="<?= audit_h($to) ?>"></div>
  <div><label>පරිශීලකයා</label><select name="user_id"><option value="0">— සියල්ල —</option>
     <?php foreach ($users as $u): ?><option value="<?= $u['id'] ?>" <?= $uid === (int)$u['id'] ? 'selected' : '' ?>><?= audit_h(($u['full_name'] ?: $u['username']) . ' (' . $u['username'] . ')') ?></option><?php endforeach; ?></select></div>
  <div><label>ක්‍රියාව</label><select name="action"><option value="">— සියල්ල —</option>
     <?php foreach ($actions as $a): ?><option value="<?= audit_h($a) ?>" <?= $act === $a ? 'selected' : '' ?>><?= audit_h(audit_action_meta($a)[0]) ?></option><?php endforeach; ?></select></div>
  <div><label>IP / PC නම</label><input type="text" name="ip" value="<?= audit_h($ip) ?>"></div>
  <div><label>සෙවීම (ලිපි අංකය / විස්තර / නම)</label><input type="text" name="q" value="<?= audit_h($q) ?>"></div>
  <div><button class="btn" type="submit">🔍 Filter</button> <a class="btn light" href="audit_log.php">✖ Clear</a></div>
</div></form></div></div>

<div class="card"><div class="card-header">පේළි <?= number_format($total) ?> ක් · පිටුව <?= $page ?> / <?= $pages ?></div>
<div class="card-body tbl-wrap"><table>
<tr><th>#</th><th>වේලාව</th><th>පරිශීලකයා</th><th>ක්‍රියාව</th><th>විස්තරය</th><th>ලිපිය</th><th>IP</th><th>PC නම</th><th>Browser / OS</th><th></th></tr>
<?php if (!$rows): ?><tr><td colspan="10" style="text-align:center;padding:30px" class="muted">වාර්තා නැත</td></tr><?php endif; ?>
<?php foreach ($rows as $r): [$lbl, $cls] = audit_action_meta($r['action']); $hasDetail = $r['old_values'] || $r['new_values']; ?>
<tr>
  <td class="muted"><?= $r['id'] ?></td>
  <td style="white-space:nowrap"><?= audit_h(substr($r['created_at'], 0, 10)) ?><br><b><?= audit_h(substr($r['created_at'], 11)) ?></b></td>
  <td><b><?= audit_h($r['full_name'] ?: $r['username'] ?: '—') ?></b><br><span class="muted">@<?= audit_h($r['username']) ?> · <?= audit_h($r['role']) ?></span></td>
  <td><span class="badge <?= $cls ?>"><?= audit_h($lbl) ?></span></td>
  <td style="max-width:320px"><?= audit_h($r['description']) ?></td>
  <td><?= $r['serial_no'] ? '<b>' . audit_h($r['serial_no']) . '</b>' . ($r['letter_no'] ? '<br><span class="muted">' . audit_h($r['letter_no']) . '</span>' : '') : ($r['letter_id'] ? '<span class="muted">#' . (int)$r['letter_id'] . '</span>' : '') ?></td>
  <td class="mono"><?= audit_h($r['ip_address']) ?></td>
  <td><?= audit_h($r['pc_name']) ?></td>
  <td class="muted"><?= audit_h($r['browser']) ?><br><?= audit_h($r['os']) ?></td>
  <td><?php if ($hasDetail): ?><button class="btn light sm" onclick='showDetail(this)' data-old="<?= audit_h($r['old_values']) ?>" data-new="<?= audit_h($r['new_values']) ?>" data-title="<?= audit_h('#' . $r['id'] . ' · ' . $lbl) ?>">විස්තර</button><?php endif; ?></td>
</tr>
<?php endforeach; ?></table>
<div class="pager no-print">
  <?php for ($i = max(1, $page - 4); $i <= min($pages, $page + 4); $i++): ?>
    <?= $i === $page ? "<span class='cur'>$i</span>" : '<a href="' . audit_h($link($i)) . '">' . $i . '</a>' ?>
  <?php endfor; ?>
</div></div></div>

<div class="modal" id="dModal"><div class="modal-box">
  <div class="modal-head"><span id="dTitle">විස්තර</span><button class="modal-x" onclick="closeM('dModal')">×</button></div>
  <div class="modal-body tbl-wrap"><table class="diff" id="dTable"></table></div></div></div>
<?php
page_end(<<<'JS'
function esc(s){return String(s===null||s===undefined?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function showDetail(b){var o={},n={};try{o=JSON.parse(b.dataset.old||'null')||{}}catch(e){}try{n=JSON.parse(b.dataset.new||'null')||{}}catch(e){}
if(Array.isArray(o))o={};if(Array.isArray(n)){var t={};n.forEach(function(v,i){t[i+1]=v});n=t}
var keys=Object.keys(Object.assign({},o,n));var h='<tr><th>Field</th><th>පැරණි අගය (Old)</th><th>නව අගය (New)</th></tr>';
keys.forEach(function(k){var ov=typeof o[k]==='object'?JSON.stringify(o[k]):o[k],nv=typeof n[k]==='object'?JSON.stringify(n[k]):n[k];
h+='<tr><td>'+esc(k)+'</td><td class="old">'+esc(ov)+'</td><td class="new">'+esc(nv)+'</td></tr>'});
document.getElementById('dTable').innerHTML=h;document.getElementById('dTitle').textContent=b.dataset.title;openM('dModal');}
JS);
