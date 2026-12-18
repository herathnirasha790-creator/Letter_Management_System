<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/audit_lib.php';
audit_mark_handled();

$pdo = audit_db();
$uid = (int)$_SESSION['user_id'];
$forced = false;
$s = $pdo->prepare("SELECT password, must_change_password FROM users WHERE id = ?"); $s->execute([$uid]); $u = $s->fetch();
$forced = (int)($u['must_change_password'] ?? 0) === 1;
$msg = ''; $okDone = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cur = (string)($_POST['current'] ?? ''); $n1 = (string)($_POST['new'] ?? ''); $n2 = (string)($_POST['new2'] ?? '');
    if (!audit_csrf_check()) $msg = 'Security token වැරදියි.';
    elseif (!password_verify($cur, $u['password']) && !hash_equals((string)$u['password'], $cur)) $msg = 'වත්මන් මුරපදය වැරදියි.';
    elseif (strlen($n1) < 8) $msg = 'නව මුරපදය අවම වශයෙන් අක්ෂර 8ක් විය යුතුය.';
    elseif ($n1 !== $n2) $msg = 'නව මුරපද දෙක ගැලපෙන්නේ නැත.';
    elseif ($n1 === $cur) $msg = 'නව මුරපදය පැරණි එකට වඩා වෙනස් විය යුතුය.';
    else {
        $pdo->prepare("UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?")->execute([password_hash($n1, PASSWORD_DEFAULT), $uid]);
        audit_log('PASSWORD_CHANGE', ['entity' => 'user', 'entity_id' => $uid, 'description' => 'User changed own password']);
        header('Location: ' . audit_home_for_role($_SESSION['role']));
        exit();
    }
}
?>
<!DOCTYPE html><html lang="si"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>මුරපදය වෙනස් කරන්න</title>
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Sinhala:wght@400;600;700&display=swap" rel="stylesheet">
<style>body{font-family:'Noto Sans Sinhala',sans-serif;background:#f0f4f8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
.c{background:#fff;border-radius:16px;padding:36px 40px;width:100%;max-width:430px;box-shadow:0 8px 30px rgba(10,31,61,.12)}
h2{color:#0a1f3d;margin:0 0 6px}p{color:#6b7c8f;font-size:.88rem;margin:0 0 18px}label{display:block;font-size:.8rem;font-weight:600;color:#6b7c8f;margin:12px 0 4px}
input{width:100%;box-sizing:border-box;padding:10px 12px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:.95rem}
button{margin-top:20px;width:100%;background:#0a1f3d;color:#fff;border:0;padding:12px;border-radius:8px;font-size:1rem;cursor:pointer;font-family:inherit}
.e{background:#fee2e2;color:#991b1b;padding:10px 14px;border-radius:8px;font-size:.85rem;margin-bottom:10px}a{color:#6b7c8f;font-size:.82rem;display:block;text-align:center;margin-top:14px}</style></head>
<body><div class="c"><h2>🔑 මුරපදය වෙනස් කරන්න</h2>
<p><?= $forced ? 'ආරක්ෂාව සඳහා පළමු පිවිසුමේදී ඔබගේම මුරපදයක් සකසන්න.' : 'ඔබගේ නව මුරපදය ඇතුලත් කරන්න.' ?></p>
<?php if ($msg): ?><div class="e">❌ <?= audit_h($msg) ?></div><?php endif; ?>
<form method="POST"><?= audit_csrf_field() ?>
<label>වත්මන් මුරපදය</label><input type="password" name="current" required autofocus>
<label>නව මුරපදය (අවම අක්ෂර 8)</label><input type="password" name="new" required minlength="8">
<label>නව මුරපදය නැවත</label><input type="password" name="new2" required minlength="8">
<button type="submit">💾 සුරකින්න</button></form>
<?php if (!$forced): ?><a href="javascript:history.back()">⬅ ආපසු</a><?php else: ?><a href="logout.php">🚪 ඉවත් වන්න</a><?php endif; ?></div></body></html>
