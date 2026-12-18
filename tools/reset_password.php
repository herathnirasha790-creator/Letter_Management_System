<?php
/**
 * Emergency password reset (command line only).
 *   php tools/reset_password.php <username> [new_password]
 * XAMPP example:  C:\xampp\php\php.exe C:\xampp\htdocs\system\tools\reset_password.php admin MyNewPass123
 * - re-activates the account, clears the forced-change flag, and lists all users when no username is given.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/../public/includes/audit_lib.php';
$pdo = audit_db();
$hasActive = audit_col_exists($pdo, 'users', 'is_active');
if ($argc < 2) {
    echo "Users in database:\n";
    foreach ($pdo->query("SELECT id, username, role" . ($hasActive ? ", is_active" : "") . " FROM users ORDER BY id") as $u) {
        echo str_pad($u['id'], 4) . str_pad($u['username'], 22) . str_pad($u['role'], 10) . ($hasActive ? ($u['is_active'] ? 'active' : 'DISABLED') : '') . "\n";
    }
    echo "\nUsage: php reset_password.php <username> [new_password]\n";
    exit(0);
}
$user = $argv[1];
$pass = $argv[2] ?? audit_random_password(10);
$s = $pdo->prepare("SELECT id FROM users WHERE username = ?"); $s->execute([$user]);
if (!($id = $s->fetchColumn())) { fwrite(STDERR, "User '$user' not found. Run without arguments to list users.\n"); exit(1); }
$set = "password = ?"; if ($hasActive) $set .= ", is_active = 1"; if (audit_col_exists($pdo, 'users', 'must_change_password')) $set .= ", must_change_password = 0";
$pdo->prepare("UPDATE users SET $set WHERE id = ?")->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
try { $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(80) NOT NULL, ip_address VARCHAR(64) NOT NULL, attempted_at DATETIME NOT NULL, KEY idx_la_user (username, ip_address), KEY idx_la_time (attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'); $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$user]); } catch (Throwable $e) {}
if (audit_is_installed()) audit_log('PASSWORD_RESET', ['username' => 'cli', 'full_name' => 'Command line', 'role' => 'system', 'entity' => 'user', 'entity_id' => $id, 'description' => "Password reset from command line for $user"]);
echo "OK. Username: $user   Password: $pass\n";
