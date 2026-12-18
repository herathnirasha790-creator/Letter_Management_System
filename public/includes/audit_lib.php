<?php
/**
 * Audit + user-management helper library
 * - audit_log(): writes a tamper-evident (hash-chained) row to audit_logs
 * - who / when / which PC (IP + host name + browser + OS) / what changed (old -> new)
 */
if (defined('AUDIT_LIB_LOADED')) { return; }
define('AUDIT_LIB_LOADED', true);
date_default_timezone_set('Asia/Colombo');

const AUDIT_ROLES = [
    'admin'   => ['si' => 'පරිපාලක (Admin)',                 'en' => 'Administrator'],
    'person1' => ['si' => 'User 1 – ලිපි ඇතුලත්කිරීම / Scan / මූලික පැවරීම', 'en' => 'User 1 (Entry + Primary)'],
    'person2' => ['si' => 'User 2 – ද්විතීයික පැවරීම',                  'en' => 'User 2 (Secondary)'],
    'user'    => ['si' => 'නිලධාරී – තමන්ට පැවරූ ලිපි පමණක්',           'en' => 'Officer (User)'],
];

function audit_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $c = require __DIR__ . '/db_config.php';
    $pdo = new PDO("mysql:host={$c['host']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}

function audit_role_label(string $role, string $lang = 'si'): string {
    return AUDIT_ROLES[$role][$lang] ?? $role;
}

function audit_home_for_role(string $role): string {
    switch ($role) {
        case 'admin':   return 'dashboard.php';
        case 'person1': return 'dashboard.php';
        case 'person2': return 'secondary_assign.php';
        default:        return 'user_dashboard.php';
    }
}

/* ---------------- schema helpers ---------------- */
function audit_table_exists(PDO $pdo, string $t): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?");
    $s->execute([$t]);
    return (bool)$s->fetchColumn();
}
function audit_col_exists(PDO $pdo, string $t, string $c): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
    $s->execute([$t, $c]);
    return (bool)$s->fetchColumn();
}
function audit_is_installed(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!empty($_SESSION['_audit_installed'])) return $ok = true;
    try {
        $pdo = audit_db();
        $ok = audit_table_exists($pdo, 'audit_logs')
            && audit_table_exists($pdo, 'letter_secondary_users')
            && audit_col_exists($pdo, 'users', 'is_active')
            && audit_col_exists($pdo, 'letters', 'primary_user_id');
    } catch (Throwable $e) { $ok = false; }
    if ($ok && session_status() === PHP_SESSION_ACTIVE) $_SESSION['_audit_installed'] = true;
    return $ok;
}

/* ---------------- request info ---------------- */
function audit_client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function audit_pc_name(string $ip): string {
    static $cache = [];
    if (isset($cache[$ip])) return $cache[$ip];
    $name = '';
    try {
        $s = audit_db()->prepare("SELECT pc_name FROM pc_registry WHERE ip_address = ? LIMIT 1");
        $s->execute([$ip]);
        $name = (string)($s->fetchColumn() ?: '');
    } catch (Throwable $e) {}
    if ($name === '') {
        if ($ip === '::1' || $ip === '127.0.0.1') {
            $name = (gethostname() ?: 'localhost') . ' (Server PC)';
        } elseif (isset($_SESSION['_pc_cache'][$ip])) {
            $name = $_SESSION['_pc_cache'][$ip];
        } else {
            $h = @gethostbyaddr($ip);
            $name = ($h && $h !== $ip) ? $h : '';
            if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['_pc_cache'][$ip] = $name;
        }
    }
    return $cache[$ip] = $name;
}

function audit_parse_ua(string $ua): array {
    $browser = 'Unknown';
    if (stripos($ua, 'Edg/') !== false)            $browser = 'Edge';
    elseif (stripos($ua, 'OPR/') !== false)        $browser = 'Opera';
    elseif (stripos($ua, 'Firefox/') !== false)    $browser = 'Firefox';
    elseif (stripos($ua, 'Chrome/') !== false)     $browser = 'Chrome';
    elseif (stripos($ua, 'Safari/') !== false)     $browser = 'Safari';
    $os = 'Unknown';
    if (stripos($ua, 'Windows NT 10') !== false)   $os = 'Windows 10/11';
    elseif (stripos($ua, 'Windows') !== false)     $os = 'Windows';
    elseif (stripos($ua, 'Android') !== false)     $os = 'Android';
    elseif (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) $os = 'iOS';
    elseif (stripos($ua, 'Mac OS') !== false)      $os = 'macOS';
    elseif (stripos($ua, 'Linux') !== false)       $os = 'Linux';
    return [$browser, $os];
}

/* ---------------- data helpers ---------------- */
function audit_sanitize($data, int $depth = 0) {
    if (!is_array($data)) {
        if (is_string($data) && mb_strlen($data) > 500) return mb_substr($data, 0, 500) . '…[truncated]';
        return $data;
    }
    $out = [];
    foreach ($data as $k => $v) {
        if (is_string($k) && preg_match('/pass|pwd|token|csrf|secret/i', $k)) { $out[$k] = '***'; continue; }
        if (is_string($k) && preg_match('/image_data|base64/i', $k)) { $out[$k] = '[binary omitted]'; continue; }
        $out[$k] = $depth < 3 ? audit_sanitize($v, $depth + 1) : '[nested]';
    }
    return $out;
}

function audit_json($v): ?string {
    if ($v === null || $v === [] || $v === '') return null;
    $j = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    if ($j !== false && strlen($j) > 60000) $j = substr($j, 0, 60000);
    return $j === false ? null : $j;
}

/** returns [old_changed, new_changed] containing only the keys whose values differ */
function audit_diff(?array $old, ?array $new): array {
    $o = []; $n = [];
    $keys = array_unique(array_merge(array_keys($old ?? []), array_keys($new ?? [])));
    foreach ($keys as $k) {
        $a = $old[$k] ?? null; $b = $new[$k] ?? null;
        if ((string)$a !== (string)$b) { $o[$k] = $a; $n[$k] = $b; }
    }
    return [$o, $n];
}

function audit_letter_snapshot(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $ids = array_slice($ids, 0, 100);
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = audit_db()->prepare("SELECT * FROM letters WHERE id IN ($in)");
        $s->execute($ids);
        $out = [];
        foreach ($s->fetchAll() as $r) $out[(int)$r['id']] = $r;
        return $out;
    } catch (Throwable $e) { return []; }
}

function audit_max_letter_id(): int {
    try { return (int)audit_db()->query("SELECT COALESCE(MAX(id),0) FROM letters")->fetchColumn(); }
    catch (Throwable $e) { return 0; }
}

/* ---------------- the logger ---------------- */
function audit_hash_payload(array $r): string {
    return implode('|', [
        $r['created_at'], $r['user_id'], $r['username'], $r['action'], $r['entity'], $r['entity_id'],
        $r['letter_id'], $r['description'], $r['old_values'], $r['new_values'], $r['ip_address'],
    ]);
}

function audit_log(string $action, array $o = []): void {
    try {
        $pdo = audit_db();
        $ip  = audit_client_ip();
        $ua  = $_SERVER['HTTP_USER_AGENT'] ?? '';
        [$browser, $os] = audit_parse_ua($ua);
        $row = [
            'created_at'  => date('Y-m-d H:i:s'),
            'user_id'     => $o['user_id']   ?? ($_SESSION['user_id'] ?? null),
            'username'    => $o['username']  ?? ($_SESSION['username'] ?? null),
            'full_name'   => $o['full_name'] ?? ($_SESSION['user_name'] ?? null),
            'role'        => $o['role']      ?? ($_SESSION['role'] ?? null),
            'action'      => $action,
            'entity'      => $o['entity']    ?? null,
            'entity_id'   => isset($o['entity_id']) ? (string)$o['entity_id'] : null,
            'letter_id'   => $o['letter_id'] ?? null,
            'description' => $o['description'] ?? null,
            'old_values'  => audit_json($o['old'] ?? null),
            'new_values'  => audit_json($o['new'] ?? null),
            'ip_address'  => $ip,
            'pc_name'     => audit_pc_name($ip),
            'browser'     => $browser,
            'os'          => $os,
            'page'        => basename($_SERVER['SCRIPT_NAME'] ?? ''),
            'method'      => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
        ];
        $pdo->query("SELECT GET_LOCK('audit_chain', 5)");
        try {
            $prev = $pdo->query("SELECT row_hash FROM audit_logs ORDER BY id DESC LIMIT 1")->fetchColumn();
            $prev = $prev ?: str_repeat('0', 64);
            $row['row_hash'] = hash('sha256', $prev . '|' . audit_hash_payload($row));
            $cols = array_keys($row);
            $sql = 'INSERT INTO audit_logs (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
            $pdo->prepare($sql)->execute(array_values($row));
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('audit_chain')");
        }
    } catch (Throwable $e) {
        error_log('audit_log failed: ' . $e->getMessage());
    }
}

/** Call from pages that write their own detailed audit entry so the generic logger skips them */
function audit_mark_handled(): void { $GLOBALS['AUDIT_HANDLED'] = true; }

/** verifies the hash chain; returns ['ok'=>bool,'checked'=>int,'broken_id'=>?int] */
function audit_verify_chain(): array {
    $pdo = audit_db();
    $prev = str_repeat('0', 64);
    $checked = 0;
    $last = 0;
    while (true) {
        $s = $pdo->prepare("SELECT * FROM audit_logs WHERE id > ? ORDER BY id ASC LIMIT 1000");
        $s->execute([$last]);
        $rows = $s->fetchAll();
        if (!$rows) break;
        foreach ($rows as $r) {
            $exp = hash('sha256', $prev . '|' . audit_hash_payload($r));
            if (!hash_equals($exp, (string)$r['row_hash'])) {
                return ['ok' => false, 'checked' => $checked, 'broken_id' => (int)$r['id']];
            }
            $prev = $r['row_hash'];
            $last = (int)$r['id'];
            $checked++;
        }
    }
    return ['ok' => true, 'checked' => $checked, 'broken_id' => null];
}

/* ---------------- access helpers ---------------- */
function audit_user_owns_letter(int $uid, int $letterId, string $fullName = ''): bool {
    try {
        $pdo = audit_db();
        $s = $pdo->prepare("SELECT 1 FROM letters WHERE id = :l AND (primary_user_id = :u
              OR (:n <> '' AND (assigned_officer = :n OR primary_section = :n OR sec_section = :n))) LIMIT 1");
        $s->execute([':l' => $letterId, ':u' => $uid, ':n' => $fullName]);
        if ($s->fetchColumn()) return true;
        $s = $pdo->prepare("SELECT 1 FROM letter_secondary_users WHERE letter_id = ? AND user_id = ? LIMIT 1");
        $s->execute([$letterId, $uid]);
        if ($s->fetchColumn()) return true;
        if ($fullName !== '') {   // legacy assignments made by section-head name
            foreach (['primary_assignments', 'secondary_assignments'] as $t) {
                $s = $pdo->prepare("SELECT 1 FROM $t WHERE letter_id = ? AND section_head = ? LIMIT 1");
                $s->execute([$letterId, $fullName]);
                if ($s->fetchColumn()) return true;
            }
        }
        return false;
    } catch (Throwable $e) { return false; }
}

function audit_resolved_statuses(): array {
    return ['resolved', 'solved', 'completed', 'විසඳූ', 'විසඳා ඇත', 'ක්‍රියා කර ඇත'];
}
function audit_is_resolved($status): bool {
    return in_array(mb_strtolower(trim((string)$status)), array_map('mb_strtolower', audit_resolved_statuses()), true);
}

/* ---------------- CSRF + misc ---------------- */
function audit_csrf_token(): string {
    if (empty($_SESSION['_csrf'])) $_SESSION['_csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['_csrf'];
}
function audit_csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(audit_csrf_token()) . '">';
}
function audit_csrf_check(): bool {
    return isset($_POST['_csrf'], $_SESSION['_csrf']) && hash_equals($_SESSION['_csrf'], (string)$_POST['_csrf']);
}
function audit_random_password(int $len = 8): string {
    $alpha = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < $len; $i++) $p .= $alpha[random_int(0, strlen($alpha) - 1)];
    return $p;
}
function audit_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** SQL fragment: "(LOWER(col) IN ('resolved',...))" for the statuses that mean "action taken" */
function audit_resolved_sql(string $col = 'status'): string {
    $pdo = audit_db();
    $q = array_map(fn($s) => $pdo->quote($s), audit_resolved_statuses());
    return "(LOWER($col) IN (" . implode(',', $q) . "))";
}
