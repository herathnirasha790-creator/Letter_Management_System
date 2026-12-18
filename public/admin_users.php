<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';
require_role(['admin']);
audit_mark_handled();                       // this page writes its own detailed audit entries

$pdo   = audit_db();
$myId  = (int)$_SESSION['user_id'];
$msg   = '';
$creds = [];                                // one-time credentials shown after create / reset
$hasNameCol = audit_col_exists($pdo, 'users', 'name');
$emailNullable = true;
try {
    $emailNullable = ($pdo->query("SELECT is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name='users' AND column_name='email'")->fetchColumn() !== 'NO');
} catch (Throwable $e) {}

function au_create(PDO $pdo, array $d, bool $hasNameCol, bool $emailNullable, int $by): array {
    $username = trim($d['username']);
    $full     = trim($d['full_name']);
    $role     = $d['role'];
    if (!preg_match('/^[A-Za-z0-9._-]{3,40}$/', $username)) return [false, "Username '$username' වලංගු නැත (අකුරු/ඉලක්කම්/._- , 3-40)"];
    if ($full === '')                                      return [false, "නම හිස්ය ($username)"];
    if (!isset(AUDIT_ROLES[$role]))                        return [false, "Role වලංගු නැත ($username)"];
    $s = $pdo->prepare("SELECT 1 FROM users WHERE username = ?"); $s->execute([$username]);
    if ($s->fetchColumn()) return [false, "Username '$username' දැනටමත් පවතී"];

    $plain = trim((string)$d['password']) !== '' ? trim((string)$d['password']) : audit_random_password(8);
    $cols = ['username' => $username, 'password' => password_hash($plain, PASSWORD_DEFAULT), 'role' => $role,
             'full_name' => $full, 'designation' => trim($d['designation'] ?? ''), 'is_active' => 1,
             'must_change_password' => 1, 'created_at' => date('Y-m-d H:i:s'), 'created_by' => $by];
    if ($hasNameCol) $cols['name'] = $full;
    if (!$emailNullable) $cols['email'] = $username . '@local.invalid';
    $sql = 'INSERT INTO users (' . implode(',', array_keys($cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $pdo->prepare($sql)->execute(array_values($cols));
    $id = (int)$pdo->lastInsertId();
    audit_log('USER_CREATE', ['entity' => 'user', 'entity_id' => $id, 'description' => "User created: $username ($full) as $role",
                              'new' => ['username' => $username, 'full_name' => $full, 'role' => $role, 'designation' => $cols['designation']]]);
    return [true, ['id' => $id, 'username' => $username, 'full_name' => $full, 'role' => $role, 'password' => $plain]];
}

function au_active_admins(PDO $pdo, int $exceptId = 0): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?");
    $s->execute([$exceptId]);
    return (int)$s->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!audit_csrf_check()) { $msg = '<div class="alert alert-error">❌ Security token වැරදියි. පිටුව refresh කර නැවත උත්සාහ කරන්න.</div>'; }
    else {
        $act = $_POST['act'] ?? '';
        try {
            if ($act === 'create') {
                [$ok, $r] = au_create($pdo, $_POST + ['designation' => ''], $hasNameCol, $emailNullable, $myId);
                if ($ok) { $creds[] = $r; $msg = '<div class="alert alert-success">✅ පරිශීලකයා සාදන ලදී. මුරපදය පහත පෙන්වා ඇත – දැන්ම සටහන් කරගන්න!</div>'; }
                else     { $msg = '<div class="alert alert-error">❌ ' . audit_h($r) . '</div>'; }
            }
            elseif ($act === 'bulk') {
                $defRole = $_POST['role'] ?? 'user';
                $prefix  = preg_replace('/[^a-z0-9]/i', '', $_POST['prefix'] ?? 'officer') ?: 'officer';
                $errs = [];
                $seq = 0;
                foreach (preg_split('/\R/u', (string)($_POST['lines'] ?? '')) as $line) {
                    $line = trim($line);
                    if ($line === '') continue;
                    // fields: name | username | role | designation  (separator: | or TAB; a comma is accepted when the part after it looks like a username)
                    if (!preg_match('/[|\t]/u', $line) && substr_count($line, ',') >= 1) {
                        $cp = array_map('trim', explode(',', $line));
                        if (isset($cp[1]) && preg_match('/^[A-Za-z0-9._-]{3,40}$/', $cp[1])) $line = implode('|', $cp);
                    }
                    $p = array_map('trim', preg_split('/[|\t]/u', $line));
                    $full = $p[0];
                    $uname = $p[1] ?? '';
                    $role  = (isset($p[2]) && isset(AUDIT_ROLES[$p[2]])) ? $p[2] : $defRole;
                    if ($uname === '') {
                        do { $seq++; $uname = $prefix . str_pad((string)$seq, 2, '0', STR_PAD_LEFT);
                             $c = $pdo->prepare("SELECT 1 FROM users WHERE username = ?"); $c->execute([$uname]); } while ($c->fetchColumn());
                    }
                    [$ok, $r] = au_create($pdo, ['username' => $uname, 'full_name' => $full, 'role' => $role, 'password' => '', 'designation' => $p[3] ?? ''],
                                          $hasNameCol, $emailNullable, $myId);
                    if ($ok) $creds[] = $r; else $errs[] = $r;
                }
                if ($creds) audit_log('USER_BULK_CREATE', ['entity' => 'user', 'description' => count($creds) . ' users created in bulk',
                                                          'new' => array_map(fn($c) => $c['username'], $creds)]);
                $msg = '<div class="alert alert-success">✅ ' . count($creds) . ' පරිශීලකයින් සාදන ලදී.</div>';
                if ($errs) $msg .= '<div class="alert alert-error">❌ ' . implode('<br>', array_map('audit_h', $errs)) . '</div>';
            }
            elseif ($act === 'update') {
                $id = (int)$_POST['id'];
                $s = $pdo->prepare("SELECT * FROM users WHERE id = ?"); $s->execute([$id]); $old = $s->fetch();
                if (!$old) throw new RuntimeException('User not found');
                $full = trim($_POST['full_name']); $role = $_POST['role']; $des = trim($_POST['designation'] ?? '');
                $active = isset($_POST['is_active']) ? 1 : 0;
                if (!isset(AUDIT_ROLES[$role]) || $full === '') throw new RuntimeException('වලංගු නොවන දත්ත');
                if ($id === $myId && ($role !== 'admin' || !$active)) throw new RuntimeException('ඔබටම ඔබගේ Admin භූමිකාව ඉවත් කිරීමට / අක්‍රිය කිරීමට බැහැ');
                if ($old['role'] === 'admin' && ($role !== 'admin' || !$active) && au_active_admins($pdo, $id) < 1) throw new RuntimeException('අවම වශයෙන් එක් ක්‍රියාකාරී Admin කෙනෙක් සිටිය යුතුය');
                $set = ['full_name = ?', 'role = ?', 'designation = ?', 'is_active = ?']; $par = [$full, $role, $des, $active];
                if ($hasNameCol) { $set[] = 'name = ?'; $par[] = $full; }
                $par[] = $id;
                $pdo->prepare('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($par);
                [$o, $n] = audit_diff(['full_name' => $old['full_name'], 'role' => $old['role'], 'designation' => $old['designation'], 'is_active' => $old['is_active']],
                                      ['full_name' => $full, 'role' => $role, 'designation' => $des, 'is_active' => $active]);
                if ($o || $n) {
                    $action = (isset($n['is_active'])) ? ($active ? 'USER_ENABLE' : 'USER_DISABLE') : 'USER_UPDATE';
                    audit_log($action, ['entity' => 'user', 'entity_id' => $id, 'description' => "User {$old['username']} changed: " . implode(', ', array_keys($n)), 'old' => $o, 'new' => $n]);
                }
                $msg = '<div class="alert alert-success">✅ යාවත්කාලීන කරන ලදී.</div>';
            }
            elseif ($act === 'reset') {
                $id = (int)$_POST['id'];
                $s = $pdo->prepare("SELECT username, full_name, role FROM users WHERE id = ?"); $s->execute([$id]); $u = $s->fetch();
                if (!$u) throw new RuntimeException('User not found');
                $plain = audit_random_password(8);
                $pdo->prepare("UPDATE users SET password = ?, must_change_password = 1 WHERE id = ?")->execute([password_hash($plain, PASSWORD_DEFAULT), $id]);
                audit_log('PASSWORD_RESET', ['entity' => 'user', 'entity_id' => $id, 'description' => "Password reset for {$u['username']}"]);
                try { $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$u['username']]); } catch (Throwable $e) {}
                $creds[] = ['id' => $id, 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role'], 'password' => $plain];
                $msg = '<div class="alert alert-success">✅ නව මුරපදය සාදන ලදී. (ඊළඟ පිවිසුමේදී වෙනස් කළ යුතුය)</div>';
            }
        } catch (Throwable $e) {
            $msg = '<div class="alert alert-error">❌ ' . audit_h($e->getMessage()) . '</div>';
        }
    }
}

$openSql = audit_resolved_sql('l.status');
$users = $pdo->query("SELECT u.*,
    (SELECT COUNT(*) FROM letters l WHERE l.primary_user_id = u.id AND NOT $openSql) AS open_primary,
    (SELECT COUNT(*) FROM letter_secondary_users s JOIN letters l ON l.id = s.letter_id WHERE s.user_id = u.id AND NOT $openSql) AS open_secondary
    FROM users u ORDER BY u.is_active DESC, FIELD(u.role,'admin','person1','person2','user'), u.full_name")->fetchAll();
$cnt = ['all' => count($users), 'active' => 0];
foreach ($users as $u) if ($u['is_active']) $cnt['active']++;
$roleBadge = ['admin' => 'b-red', 'person1' => 'b-gold', 'person2' => 'b-purple', 'user' => 'b-blue'];

page_start('පරිශීලක කළමනාකරණය · User Management', '👥');
echo $msg;
?>
<?php if ($creds): ?>
<div class="card" id="credsCard">
  <div class="card-header">🔑 පිවිසුම් විස්තර (මෙය නැවත පෙන්වන්නේ නැත!)
    <span class="no-print"><button class="btn gold sm" onclick="window.print()">🖨 Print</button></span></div>
  <div class="card-body tbl-wrap">
    <div class="alert alert-info">මුරපද hash කර ගබඩා කර ඇති නිසා පසුව බැලිය නොහැක. දැන්ම print කර හෝ සටහන් කර අදාළ නිලධාරීන්ට දෙන්න. ඔවුන් පළමු පිවිසුමේදී මුරපදය වෙනස් කළ යුතුය.</div>
    <table><tr><th>#</th><th>නම</th><th>Username</th><th>Password</th><th>Role</th></tr>
    <?php foreach ($creds as $i => $c): ?>
      <tr><td><?= $i + 1 ?></td><td><?= audit_h($c['full_name']) ?></td><td class="mono"><b><?= audit_h($c['username']) ?></b></td>
          <td class="mono"><b><?= audit_h($c['password']) ?></b></td><td><?= audit_h(audit_role_label($c['role'])) ?></td></tr>
    <?php endforeach; ?></table>
  </div>
</div>
<?php endif; ?>

<div class="grid g4 no-print" style="margin-bottom:22px">
  <div class="stat"><div class="n"><?= $cnt['all'] ?></div><div class="l">මුළු පරිශීලකයින්</div></div>
  <div class="stat good"><div class="n"><?= $cnt['active'] ?></div><div class="l">ක්‍රියාකාරී</div></div>
  <div class="stat warn"><div class="n"><?= $cnt['all'] - $cnt['active'] ?></div><div class="l">අක්‍රිය</div></div>
</div>

<div class="card no-print"><div class="card-header">ℹ️ Role එකකින් ලැබෙන ප්‍රවේශය</div><div class="card-body tbl-wrap"><table>
<tr><th>Role</th><th>පිවිසුණු පසු පෙනෙන්නේ</th></tr>
<tr><td><span class="badge b-red">පරිපාලක</span></td><td>සියල්ල: Admin Dashboard, ලිපි, Audit Log, පරිශීලකයින්, Backup</td></tr>
<tr><td><span class="badge b-gold">User 1</span></td><td>ලිපි දත්ත ඇතුලත් කිරීම, Scan කළ ලිපි, සාමාන්‍ය / ලියාපදිංචි ලිපි, <b>මූලික පැවරීම</b> (ලිපිය නිලධාරියෙකුට පැවරීම) පමණි</td></tr>
<tr><td><span class="badge b-purple">User 2</span></td><td>User 1 විසින් මූලික පැවරුම් කළ ලිපි වලට <b>ද්විතීයික පැවරීම</b> පමණි</td></tr>
<tr><td><span class="badge b-blue">නිලධාරී</span></td><td>තමන්ට (මූලික / ද්විතීයික ලෙස) පැවරුණු ලිපි පමණි. වෙනත් කිසිවක් නැත</td></tr>
</table></div></div>

<div class="grid g2 no-print">
  <div class="card"><div class="card-header">➕ අලුත් පරිශීලකයෙකු</div><div class="card-body">
    <form method="POST"><?= audit_csrf_field() ?><input type="hidden" name="act" value="create">
      <div class="fgrid">
        <div><label>සම්පූර්ණ නම *</label><input type="text" name="full_name" required></div>
        <div><label>Username *</label><input type="text" name="username" required pattern="[A-Za-z0-9._-]{3,40}"></div>
        <div><label>Role *</label><select name="role"><?php foreach (AUDIT_ROLES as $k => $v): ?><option value="<?= $k ?>" <?= $k === 'user' ? 'selected' : '' ?>><?= audit_h($v['si']) ?></option><?php endforeach; ?></select></div>
        <div><label>Password (හිස් නම් auto-generate)</label><input type="text" name="password" autocomplete="off"></div>
        <div><button class="btn green" type="submit">✔ සාදන්න</button></div>
      </div>
    </form></div></div>

  <div class="card"><div class="card-header">📋 එකවර පරිශීලකයින් බොහෝ ගණනක් (Bulk)</div><div class="card-body">
    <form method="POST"><?= audit_csrf_field() ?><input type="hidden" name="act" value="bulk">
      <label>එක පේළියකට එක් අයෙකු: <span class="mono">නම | username | role | තනතුර</span> (username, role, තනතුර optional). Username දුන්නේ නැත්නම් officer01, officer02… ලෙස auto සෑදේ – සෑදුණු පසු පෙන්වන ලැයිස්තුව බලන්න!</label>
      <textarea name="lines" rows="6" placeholder="කමල් පෙරේරා&#10;සුනිල් සිල්වා | sunil | user | ඉංජිනේරු&#10;නිමල් ප්‍රනාන්දු | nimal | person1"></textarea>
      <div class="fgrid" style="margin-top:10px">
        <div><label>Default role</label><select name="role"><?php foreach (AUDIT_ROLES as $k => $v): ?><option value="<?= $k ?>" <?= $k === 'user' ? 'selected' : '' ?>><?= audit_h($v['si']) ?></option><?php endforeach; ?></select></div>
        <div><label>Auto username prefix</label><input type="text" name="prefix" value="officer"></div>
        <div><button class="btn green" type="submit">✔ සියල්ල සාදන්න</button></div>
      </div>
    </form></div></div>
</div>

<div class="card no-print"><div class="card-header">👥 සියලුම පරිශීලකයින්</div>
<div class="card-body tbl-wrap"><table>
<tr><th>#</th><th>නම</th><th>Username</th><th>Role</th><th>තනතුර</th><th>තත්ත්වය</th><th>අවසන් පිවිසුම</th><th>අවසන් IP</th><th>විවෘත ලිපි (P / S)</th><th></th></tr>
<?php foreach ($users as $i => $u): $online = $u['last_seen'] && time() - strtotime($u['last_seen']) < 300; ?>
<tr>
  <td><?= $i + 1 ?></td>
  <td><b><?= audit_h($u['full_name'] ?: $u['username']) ?></b></td>
  <td class="mono"><?= audit_h($u['username']) ?></td>
  <td><span class="badge <?= $roleBadge[$u['role']] ?? 'b-gray' ?>"><?= audit_h(audit_role_label($u['role'], 'en')) ?></span></td>
  <td><?= audit_h($u['designation']) ?></td>
  <td><?php if (!$u['is_active']): ?><span class="badge b-red">අක්‍රිය</span><?php elseif ($online): ?><span class="dot"></span>Online<?php else: ?><span class="badge b-green">ක්‍රියාකාරී</span><?php endif; ?>
      <?php if ($u['must_change_password']): ?><br><span class="muted">මුරපදය වෙනස් කළ යුතුය</span><?php endif; ?></td>
  <td class="muted"><?= $u['last_login'] ? audit_h($u['last_login']) : '—' ?></td>
  <td class="mono"><?= audit_h($u['last_ip']) ?></td>
  <td><?= (int)$u['open_primary'] ?> / <?= (int)$u['open_secondary'] ?></td>
  <td style="white-space:nowrap">
    <button class="btn light sm" onclick='editUser(<?= json_encode(['id' => (int)$u['id'], 'full_name' => $u['full_name'], 'role' => $u['role'], 'designation' => $u['designation'], 'is_active' => (int)$u['is_active'], 'username' => $u['username'], 'self' => (int)$u['id'] === $myId], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>✏ Edit</button>
    <form method="POST" style="display:inline" onsubmit="return confirm('<?= audit_h($u['username']) ?> ගේ මුරපදය reset කරන්නද?')"><?= audit_csrf_field() ?><input type="hidden" name="act" value="reset"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button class="btn gold sm" type="submit">🔑 Reset</button></form>
  </td>
</tr>
<?php endforeach; ?></table></div></div>

<div class="modal" id="editModal"><div class="modal-box" style="max-width:560px">
  <div class="modal-head"><span id="eTitle">Edit</span><button class="modal-x" onclick="closeM('editModal')">×</button></div>
  <div class="modal-body"><form method="POST"><?= audit_csrf_field() ?><input type="hidden" name="act" value="update"><input type="hidden" name="id" id="eId">
    <div class="fgrid">
      <div><label>සම්පූර්ණ නම</label><input type="text" name="full_name" id="eName" required></div>
      <div><label>තනතුර</label><input type="text" name="designation" id="eDes"></div>
      <div><label>Role</label><select name="role" id="eRole"><?php foreach (AUDIT_ROLES as $k => $v): ?><option value="<?= $k ?>"><?= audit_h($v['si']) ?></option><?php endforeach; ?></select></div>
      <div><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="is_active" id="eActive" style="width:auto"> ක්‍රියාකාරී ගිණුමක්</label></div>
    </div>
    <p class="muted" style="margin:12px 0">⚠ පරිශීලකයින් මකා දැමිය නොහැක (audit log රැක ගැනීමට) – අක්‍රිය කරන්න.</p>
    <button class="btn green" type="submit">💾 Save</button></form></div></div></div>
<?php
page_end(<<<'JS'
function editUser(u){['selfRole','selfAct'].forEach(function(i){var e=document.getElementById(i);if(e)e.remove();});document.getElementById('eId').value=u.id;document.getElementById('eName').value=u.full_name||'';
document.getElementById('eDes').value=u.designation||'';document.getElementById('eRole').value=u.role;
document.getElementById('eActive').checked=!!u.is_active;document.getElementById('eTitle').textContent='✏ '+u.username;
document.getElementById('eRole').disabled=u.self;document.getElementById('eActive').disabled=u.self;
if(u.self){var h=document.createElement('input');h.type='hidden';h.name='role';h.value=u.role;h.id='selfRole';var old=document.getElementById('selfRole');if(old)old.remove();document.getElementById('eRole').parentNode.appendChild(h);
var a=document.getElementById('selfAct');if(a)a.remove();var h2=document.createElement('input');h2.type='hidden';h2.name='is_active';h2.value='1';h2.id='selfAct';document.getElementById('eActive').parentNode.appendChild(h2);}
openM('editModal');}
JS);
