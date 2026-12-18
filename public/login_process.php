<?php
session_start();
require_once __DIR__ . '/includes/audit_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: login.php'); exit(); }

$inputUser = trim($_POST['username'] ?? '');
$inputPass = trim($_POST['password'] ?? '');
if ($inputUser === '' || $inputPass === '') { header('Location: login.php?error=empty'); exit(); }

try { $pdo = audit_db(); }
catch (Throwable $e) { die('Database Connection Failed'); }

$installed = audit_is_installed();

/* ---- brute-force protection: 5 wrong passwords (same user + same PC) or 20 (same PC) within 10 minutes ----
   Attempts live in their own small table, so an administrator can always clear a lock with:  DELETE FROM login_attempts;  */
const LOGIN_WINDOW = 600;
$pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(80) NOT NULL, ip_address VARCHAR(64) NOT NULL, attempted_at DATETIME NOT NULL,
    KEY idx_la_user (username, ip_address), KEY idx_la_time (attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$ip = audit_client_ip();
$pdo->exec("DELETE FROM login_attempts WHERE attempted_at < '" . date('Y-m-d H:i:s', time() - LOGIN_WINDOW) . "'");
$q = $pdo->prepare("SELECT attempted_at FROM login_attempts WHERE username = ? AND ip_address = ? ORDER BY attempted_at DESC LIMIT 5");
$q->execute([$inputUser, $ip]);
$recent = $q->fetchAll(PDO::FETCH_COLUMN);
$q = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip_address = ?"); $q->execute([$ip]);
$byIp = (int)$q->fetchColumn();
if (count($recent) >= 5 || $byIp >= 20) {
    $mins = count($recent) >= 5 ? max(1, (int)ceil((strtotime($recent[4]) + LOGIN_WINDOW - time()) / 60)) : (int)ceil(LOGIN_WINDOW / 60);
    if ($installed) audit_log('LOGIN_BLOCKED', ['user_id' => null, 'username' => $inputUser, 'full_name' => null, 'role' => null, 'description' => 'Too many failed attempts – temporarily blocked']);
    header('Location: login.php?error=locked&m=' . $mins);
    exit();
}

$stmt = $pdo->prepare('SELECT * FROM users WHERE username = :u LIMIT 1');
$stmt->execute([':u' => $inputUser]);
$user = $stmt->fetch();

$good = false;
$needsRehash = false;
if ($user) {
    if (password_verify($inputPass, $user['password'])) {
        $good = true;
        $needsRehash = password_needs_rehash($user['password'], PASSWORD_DEFAULT);
    } elseif (hash_equals((string)$user['password'], $inputPass)) {
        // legacy plain-text password: accept once and convert to a secure hash
        $good = true;
        $needsRehash = true;
    }
}

if (!$good) {
    $pdo->prepare('INSERT INTO login_attempts (username, ip_address, attempted_at) VALUES (?,?,?)')->execute([$inputUser, $ip, date('Y-m-d H:i:s')]);
    if ($installed) {
        audit_log('LOGIN_FAILED', ['user_id' => $user['id'] ?? null, 'username' => $inputUser, 'full_name' => null, 'role' => null,
                                   'description' => $user ? 'Wrong password' : 'Unknown username']);
    }
    header('Location: login.php?error=invalid');
    exit();
}

if ($installed && isset($user['is_active']) && (int)$user['is_active'] !== 1) {
    audit_log('LOGIN_FAILED', ['user_id' => $user['id'], 'username' => $user['username'], 'full_name' => null, 'role' => $user['role'],
                               'description' => 'Disabled account tried to log in']);
    header('Location: login.php?error=disabled');
    exit();
}

if ($needsRehash) {
    $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($inputPass, PASSWORD_DEFAULT), $user['id']]);
}

$pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND ip_address = ?')->execute([$inputUser, $ip]);
session_regenerate_id(true);
$role     = strtolower(trim($user['role'] ?? '')) ?: 'user';
$fullName = trim((string)($user['full_name'] ?? '')) ?: trim((string)($user['name'] ?? '')) ?: $user['username'];

$_SESSION['user_id']   = (int)$user['id'];
$_SESSION['username']  = $user['username'];
$_SESSION['user_name'] = $fullName;
$_SESSION['role']      = $role;

if ($installed) {
    $pdo->prepare('UPDATE users SET last_login = NOW(), last_seen = NOW(), last_ip = ? WHERE id = ?')
        ->execute([audit_client_ip(), $user['id']]);
    audit_log('LOGIN', ['description' => 'Logged in successfully']);
    if (!empty($user['must_change_password'])) { header('Location: change_password.php'); exit(); }
    header('Location: ' . audit_home_for_role($role));
} else {
    // module not installed yet – only the admin can continue (to run the installer)
    header('Location: ' . ($role === 'admin' ? 'install_audit.php' : 'login.php?error=disabled'));
}
exit();
