<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); exit('Admin only'); }

$pdo = audit_db();
$log = [];
$ok  = function (string $m) use (&$log) { $log[] = ['ok', $m]; };
$err = function (string $m) use (&$log) { $log[] = ['err', $m]; };

function inst_add_col(PDO $pdo, string $table, string $col, string $ddl, callable $ok, callable $err): void {
    try {
        if (audit_col_exists($pdo, $table, $col)) { $ok("$table.$col – already exists"); return; }
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $ddl");
        $ok("$table.$col – added");
    } catch (Throwable $e) { $err("$table.$col – " . $e->getMessage()); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && audit_csrf_check()) {
    // ---------- users ----------
    inst_add_col($pdo, 'users', 'full_name',            "VARCHAR(150) NULL", $ok, $err);
    inst_add_col($pdo, 'users', 'designation',          "VARCHAR(120) NULL", $ok, $err);
    inst_add_col($pdo, 'users', 'is_active',            "TINYINT(1) NOT NULL DEFAULT 1", $ok, $err);
    inst_add_col($pdo, 'users', 'must_change_password', "TINYINT(1) NOT NULL DEFAULT 0", $ok, $err);
    inst_add_col($pdo, 'users', 'last_login',           "DATETIME NULL", $ok, $err);
    inst_add_col($pdo, 'users', 'last_seen',            "DATETIME NULL", $ok, $err);
    inst_add_col($pdo, 'users', 'last_ip',              "VARCHAR(64) NULL", $ok, $err);
    inst_add_col($pdo, 'users', 'created_at',           "DATETIME NULL", $ok, $err);
    inst_add_col($pdo, 'users', 'created_by',           "INT NULL", $ok, $err);
    try {
        if (audit_col_exists($pdo, 'users', 'name')) {
            $n = $pdo->exec("UPDATE users SET full_name = name WHERE (full_name IS NULL OR full_name = '') AND name IS NOT NULL AND name <> ''");
            $ok("users.full_name copied from users.name ($n rows)");
        }
        $n = $pdo->exec("UPDATE users SET full_name = username WHERE full_name IS NULL OR full_name = ''");
        $ok("users.full_name filled from username where empty ($n rows)");
        $pdo->exec("ALTER TABLE users MODIFY role VARCHAR(30) NOT NULL DEFAULT 'user'");
        $ok("users.role widened to VARCHAR(30)");
    } catch (Throwable $e) { $err('users tidy – ' . $e->getMessage()); }

    // ---------- letters ----------
    inst_add_col($pdo, 'letters', 'primary_user_id',     "INT NULL", $ok, $err);
    inst_add_col($pdo, 'letters', 'primary_assigned_by', "INT NULL", $ok, $err);
    inst_add_col($pdo, 'letters', 'primary_assigned_at', "DATETIME NULL", $ok, $err);
    try {
        $s = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'letters' AND index_name = 'idx_letters_primary_user'");
        if (!$s->fetchColumn()) { $pdo->exec("ALTER TABLE letters ADD INDEX idx_letters_primary_user (primary_user_id)"); $ok('letters index idx_letters_primary_user added'); }
    } catch (Throwable $e) { $err('letters index – ' . $e->getMessage()); }

    // ---------- new tables ----------
    $tables = [
        'audit_logs' => "CREATE TABLE IF NOT EXISTS audit_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            created_at DATETIME NOT NULL,
            user_id INT NULL, username VARCHAR(80) NULL, full_name VARCHAR(150) NULL, role VARCHAR(30) NULL,
            action VARCHAR(40) NOT NULL, entity VARCHAR(40) NULL, entity_id VARCHAR(60) NULL, letter_id INT NULL,
            description TEXT NULL, old_values MEDIUMTEXT NULL, new_values MEDIUMTEXT NULL,
            ip_address VARCHAR(64) NULL, pc_name VARCHAR(150) NULL, browser VARCHAR(60) NULL, os VARCHAR(60) NULL,
            page VARCHAR(80) NULL, method VARCHAR(10) NULL, row_hash CHAR(64) NOT NULL,
            KEY idx_al_created (created_at), KEY idx_al_user (user_id), KEY idx_al_action (action),
            KEY idx_al_letter (letter_id), KEY idx_al_ip (ip_address)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'letter_secondary_users' => "CREATE TABLE IF NOT EXISTS letter_secondary_users (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            letter_id INT NOT NULL, user_id INT NOT NULL, assigned_by INT NULL, assigned_at DATETIME NOT NULL, note TEXT NULL,
            UNIQUE KEY uq_letter_user (letter_id, user_id), KEY idx_lsu_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'login_attempts' => "CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(80) NOT NULL, ip_address VARCHAR(64) NOT NULL, attempted_at DATETIME NOT NULL,
            KEY idx_la_user (username, ip_address), KEY idx_la_time (attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pc_registry' => "CREATE TABLE IF NOT EXISTS pc_registry (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ip_address VARCHAR(64) NOT NULL, pc_name VARCHAR(150) NOT NULL, location VARCHAR(150) NULL,
            updated_by INT NULL, updated_at DATETIME NULL, UNIQUE KEY uq_pc_ip (ip_address)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($tables as $name => $ddl) {
        try { $pdo->exec($ddl); $ok("table $name – ready"); } catch (Throwable $e) { $err("table $name – " . $e->getMessage()); }
    }

    $failed = count(array_filter($log, fn($l) => $l[0] === 'err'));
    if (!$failed) {
        audit_log('SYSTEM_UPGRADE', ['description' => 'Audit log / user management module installed', 'entity' => 'system']);
    }
}
$installed = audit_is_installed();
?>
<!DOCTYPE html>
<html lang="si"><head><meta charset="UTF-8"><title>System upgrade</title>
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Sinhala:wght@400;600;700&display=swap" rel="stylesheet">
<style>
body{font-family:'Noto Sans Sinhala',sans-serif;background:#f0f4f8;margin:0;padding:40px;color:#1a2b3c}
.card{max-width:760px;margin:0 auto;background:#fff;border-radius:16px;padding:32px 36px;box-shadow:0 8px 30px rgba(10,31,61,.1)}
h1{color:#0a1f3d;margin-top:0} .btn{background:#0a1f3d;color:#fff;border:0;padding:12px 28px;border-radius:8px;font-size:1rem;cursor:pointer;font-family:inherit}
.btn.gold{background:#d4af37;color:#0a1f3d;font-weight:700;text-decoration:none;display:inline-block}
li{margin:4px 0;font-size:.92rem} .ok{color:#047857} .err{color:#b91c1c;font-weight:600}
.note{background:#fef3c7;border:1px solid #f59e0b;border-radius:8px;padding:12px 16px;font-size:.9rem;margin:16px 0}
</style></head><body><div class="card">
<h1>🛠 Audit Log &amp; User Management – Install / Upgrade</h1>
<?php if ($installed && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
  <p class="ok"><b>✅ දැනටමත් install කර ඇත.</b> අවශ්‍ය නම් නැවත run කළ හැක (ආරක්ෂිතයි, දත්ත මැකෙන්නේ නැත).</p>
<?php else: ?>
  <p>මෙය එක් වරක් run කරන්න. පවතින දත්ත කිසිවක් මැකෙන්නේ නැත – අලුත් columns / tables පමණක් එකතු වේ.</p>
  <div class="note">⚠️ කලින් database එක backup (phpMyAdmin → Export) එකක් ගන්න.</div>
<?php endif; ?>
<?php if ($log): ?><ul><?php foreach ($log as [$t, $m]): ?><li class="<?= $t ?>"><?= $t === 'ok' ? '✔' : '✖' ?> <?= audit_h($m) ?></li><?php endforeach; ?></ul><?php endif; ?>
<form method="POST"><?= audit_csrf_field() ?><button class="btn" type="submit"><?= $installed ? 'නැවත පරීක්ෂා කරන්න' : 'Install / Upgrade' ?></button></form>
<?php if ($installed): ?><p><a class="btn gold" href="dashboard.php">➡ Dashboard</a></p><?php endif; ?>
</div></body></html>
