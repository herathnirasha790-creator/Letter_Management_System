<?php
/**
 * Central gatekeeper – included at the top of every protected page.
 *  1. session + login check (+ disabled account / must-change-password)
 *  2. role based page access (admin / person1 / person2 / user)
 *  3. record level check: officers can only touch letters assigned to them
 *  4. automatic audit trail of every data-changing request (who, when, which PC, old -> new)
 */
require_once __DIR__ . '/audit_lib.php';
if (session_status() === PHP_SESSION_NONE) { session_start(); }

$__script = basename($_SERVER['SCRIPT_NAME'] ?? '');
$__public = ['index.php', 'login.php', 'login_process.php', 'forgot_password.php', 'register.php', 'register_process.php'];
if (in_array($__script, $__public, true)) { return; }

$__jsonPages = ['update_user_notes.php', 'check_overdue_letters.php', 'get_letter_details.php',
                'get_institute_details.php', 'marks_notifications_read.php'];
$__isAjax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') || in_array($__script, $__jsonPages, true);

function audit_deny(int $code, string $msg, bool $json): void {
    http_response_code($code);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    } else {
        echo '<!DOCTYPE html><html lang="si"><head><meta charset="UTF-8"><title>' . $code . '</title>'
           . '<style>body{font-family:"Noto Sans Sinhala",Inter,sans-serif;background:#f0f4f8;display:flex;align-items:center;justify-content:center;height:100vh;margin:0}'
           . '.b{background:#fff;padding:40px 50px;border-radius:16px;box-shadow:0 8px 30px rgba(10,31,61,.12);text-align:center;max-width:460px}'
           . 'h1{color:#0a1f3d;margin:0 0 10px}p{color:#6b7c8f}a{display:inline-block;margin-top:18px;background:#0a1f3d;color:#fff;padding:10px 26px;border-radius:8px;text-decoration:none}</style></head>'
           . '<body><div class="b"><h1>🔒 ' . $code . '</h1><p>' . htmlspecialchars($msg) . '</p><a href="javascript:history.back()">⬅ ආපසු / Back</a></div></body></html>';
    }
    exit();
}

/* ---- 1. must be logged in ---- */
if (empty($_SESSION['user_id'])) {
    if ($__isAjax) audit_deny(401, 'Unauthorized', true);
    header('Location: login.php');
    exit();
}

/* ---- the upgrade (install_audit.php) must be run once ---- */
if (!audit_is_installed()) {
    if ($__script === 'install_audit.php') { return; }
    if (($_SESSION['role'] ?? '') === 'admin') { header('Location: install_audit.php'); exit(); }
    audit_deny(503, 'පද්ධතිය යාවත්කාලීන කරමින් පවතී. Administrator අමතන්න.', $__isAjax);
}

/* ---- refresh the user from the database on every request ---- */
try {
    $__pdo = audit_db();
    $__st = $__pdo->prepare("SELECT id, username, role, is_active, must_change_password, last_seen,
                                    COALESCE(NULLIF(full_name,''), NULLIF(username,'')) AS display_name
                             FROM users WHERE id = ? LIMIT 1");
    $__st->execute([(int)$_SESSION['user_id']]);
    $__u = $__st->fetch();
} catch (Throwable $e) { $__u = false; }

if (!$__u || (int)$__u['is_active'] !== 1) {
    $_SESSION = [];
    session_destroy();
    if ($__isAjax) audit_deny(401, 'Account disabled', true);
    header('Location: login.php?error=disabled');
    exit();
}
$_SESSION['username']  = $__u['username'];
$_SESSION['user_name'] = $__u['display_name'];
$_SESSION['role']      = strtolower(trim($__u['role'] ?: 'user'));
$__role = $_SESSION['role'];

if ((int)$__u['must_change_password'] === 1 && !in_array($__script, ['change_password.php', 'logout.php'], true)) {
    header('Location: change_password.php');
    exit();
}
if (!$__u['last_seen'] || time() - strtotime($__u['last_seen']) > 60) {
    try {
        $__pdo->prepare("UPDATE users SET last_seen = NOW(), last_ip = ? WHERE id = ?")
              ->execute([audit_client_ip(), (int)$_SESSION['user_id']]);
    } catch (Throwable $e) {}
}

/* ---- 2. role based page access ---- */
$__common = ['logout.php', 'profile.php', 'change_password.php', 'get_image.php', 'get_letter_details.php',
             'get_institute_details.php', 'notification_bell.php', 'marks_notifications_read.php',
             'check_overdue_letters.php', 'user_dashboard.php', 'officer_dashboard.php',
             'update_user_notes.php', 'submit_completed.php', 'install_audit.php'];
$__matrix = [
    // search.php = all-letters search (view only). update_letter.php / delete_letter.php are ADMIN ONLY.
    'person1' => ['dashboard.php', 'scanned_letters_hub.php', 'normal_letters.php', 'registered_letters.php',
                  'process_letter.php', 'ocr_reader.php', 'primary_assign.php', 'search.php'],
    'person2' => ['secondary_assign.php', 'search.php'],
    'user'    => ['search.php'],
];
if ($__role !== 'admin') {
    $allowed = array_merge($__common, $__matrix[$__role] ?? []);
    if ($__script === 'install_audit.php' || !in_array($__script, $allowed, true)) {
        audit_log('ACCESS_DENIED', ['description' => "Tried to open $__script", 'entity' => 'page', 'entity_id' => $__script]);
        audit_deny(403, 'ඔබට මෙම පිටුවට ප්‍රවේශ වීමට අවසර නැත. / You do not have permission to open this page.', $__isAjax);
    }
}

/* ---- 3. record level protection for officers ---- */
if ($__role !== 'admin') {
    $__checkIds = [];
    if ($__script === 'update_user_notes.php' && !empty($_POST['letter_id'])) $__checkIds[] = (int)$_POST['letter_id'];
    if ($__script === 'submit_completed.php' && !empty($_POST['complete_letters']) && is_array($_POST['complete_letters']))
        foreach ($_POST['complete_letters'] as $x) $__checkIds[] = (int)$x;
    if ($__role === 'user' && in_array($__script, ['get_letter_details.php'], true) && isset($_GET['id'])) $__checkIds[] = (int)$_GET['id'];
    foreach ($__checkIds as $__lid) {
        if (!audit_user_owns_letter((int)$_SESSION['user_id'], $__lid, (string)$_SESSION['user_name'])) {
            audit_log('ACCESS_DENIED', ['description' => "Tried to access letter #$__lid that is not assigned to this user",
                                        'entity' => 'letter', 'entity_id' => $__lid, 'letter_id' => $__lid]);
            audit_deny(403, 'මෙම ලිපිය ඔබට පවරා නොමැත. / This letter is not assigned to you.', $__isAjax);
        }
    }
}

/* ---- 4. automatic audit trail ---- */
function audit_finish_request(string $script, array $ids, array $before, int $maxBefore, array $post): void {
    if (!empty($GLOBALS['AUDIT_HANDLED'])) return;
    $map = [
        'process_letter.php' => 'LETTER_CREATE', 'update_letter.php' => 'LETTER_UPDATE', 'delete_letter.php' => 'LETTER_DELETE',
        'primary_assign.php' => 'PRIMARY_ASSIGN', 'secondary_assign.php' => 'SECONDARY_ASSIGN',
        'change_primary_assign.php' => 'PRIMARY_CHANGE', 'update_user_notes.php' => 'OFFICER_UPDATE',
        'submit_completed.php' => 'LETTER_COMPLETE', 'scanned_letters_hub.php' => 'SCAN_UPLOAD', 'profile.php' => 'PROFILE_UPDATE',
    ];
    $base  = $map[$script] ?? ('POST_' . strtoupper(basename($script, '.php')));
    $after = audit_letter_snapshot($ids);
    $logged = 0;

    // newly created letters
    $maxAfter = audit_max_letter_id();
    if ($maxAfter > $maxBefore) {
        $new = audit_letter_snapshot(range($maxBefore + 1, min($maxAfter, $maxBefore + 20)));
        foreach ($new as $lid => $row) {
            audit_log('LETTER_CREATE', ['entity' => 'letter', 'entity_id' => $lid, 'letter_id' => $lid,
                'description' => 'New letter entered: ' . (($row['serial_no'] ?? '') ?: $lid) . (!empty($row['letter_no']) ? ' (' . $row['letter_no'] . ')' : ''),
                'new' => $row]);
            $logged++;
        }
    }
    foreach ($ids as $lid) {
        $old = $before[$lid] ?? null; $new = $after[$lid] ?? null;
        $src = $old ?? $new ?? [];
        $label = ($src['serial_no'] ?? '') ?: (($src['letter_no'] ?? '') ?: ('#' . $lid));
        if ($old && !$new) {
            audit_log('LETTER_DELETE', ['entity' => 'letter', 'entity_id' => $lid, 'letter_id' => $lid,
                'description' => "Letter $label deleted", 'old' => $old]);
            $logged++;
        } elseif ($old && $new) {
            [$o, $n] = audit_diff($old, $new);
            if ($o || $n) {
                $action = $base;
                if (isset($n['status']) && audit_is_resolved($n['status']) && !audit_is_resolved($o['status'] ?? '')) $action = 'LETTER_COMPLETE';
                audit_log($action, ['entity' => 'letter', 'entity_id' => $lid, 'letter_id' => $lid,
                    'description' => "Letter $label changed: " . implode(', ', array_keys($n)), 'old' => $o, 'new' => $n]);
                $logged++;
            }
        }
    }
    if (!$logged && isset($map[$script]) && !in_array($script, ['process_letter.php', 'update_letter.php', 'delete_letter.php'], true)) {
        audit_log($base, ['entity' => 'page', 'entity_id' => $script, 'description' => 'Form submitted',
            'letter_id' => $ids[0] ?? null, 'new' => audit_sanitize($post)]);
    }
}

$__quiet = ['marks_notifications_read.php', 'check_overdue_letters.php', 'notification_bell.php'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !in_array($__script, $__quiet, true)) {
    $__ids = [];
    if (!empty($_POST['letter_id']) && is_numeric($_POST['letter_id'])) $__ids[] = (int)$_POST['letter_id'];
    if (!empty($_POST['complete_letters']) && is_array($_POST['complete_letters']))
        foreach ($_POST['complete_letters'] as $x) $__ids[] = (int)$x;
    $__ids = array_values(array_unique($__ids));
    register_shutdown_function('audit_finish_request', $__script, $__ids, audit_letter_snapshot($__ids),
                               audit_max_letter_id(), audit_sanitize($_POST));
}

// exports / printouts via GET
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
    ($__script === 'print_search_report.php' || isset($_GET['export']) || isset($_GET['csv']) || isset($_GET['download']))) {
    audit_log('EXPORT', ['entity' => 'page', 'entity_id' => $__script, 'description' => "Export / print from $__script",
                         'new' => audit_sanitize($_GET)]);
}
