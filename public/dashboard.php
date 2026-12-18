<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}
date_default_timezone_set('Asia/Colombo');

// ==========================================
// ලොග් වී ඇති පරිශීලකයාගේ Role එක ලබා ගැනීම
// ==========================================
$user_role = strtolower(trim($_SESSION['role'] ?? 'guest'));

// --- Database Connection ---
$host = 'localhost';
$dbname = 'engineering_db';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database Connection Failed: " . $e->getMessage());
}

// ==========================================
// Sender Directory Table (100+ entries support)
// ==========================================
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS sender_directory (
        id INT AUTO_INCREMENT PRIMARY KEY,
        institute VARCHAR(255) NOT NULL,
        person_name VARCHAR(255) DEFAULT '',
        designation VARCHAR(255) DEFAULT '',
        email VARCHAR(255) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $cntDir = (int)$pdo->query("SELECT COUNT(*) FROM sender_directory")->fetchColumn();
    if ($cntDir === 0) {
        $seed = [
            ['කුරුණෑගල නගර සභාව', 'ඉං.පී ආර් ඩබ් හේවාවිතාරණ', 'පරිපාලන නිලධාරී', ''],
            ['ශ්‍රී ලංකා ඉංජිනේරු ආයතනය', 'කේ ජී එන් ගාල්ලගේ', 'ලේකම් (විභාග)', ''],
            ['වයඹ ඉංජිනේරු දෙපාර්තමේන්තුව', 'ජේ ඒ ඒ එල් ජයසිංහ', 'අතිරේක දිස්ත්‍රික් ලේකම්', ''],
            ['ප්‍රාදේශීය ඉංජිනේරු කාර්යාලය - වයඹ පළාත', 'අයි.එම්.ආර්. ඉලංගකෝන්', 'ලේකම්', '']
        ];
        $ins = $pdo->prepare("INSERT INTO sender_directory (institute, person_name, designation, email) VALUES (?, ?, ?, ?)");
        foreach ($seed as $row) {
            $ins->execute($row);
        }
    }
} catch (PDOException $e) {}

// ==========================================
// Auto-Check Overdue Letters (හැම පැයකට වරක්)
// ==========================================
$lastCheck = $_SESSION['last_overdue_check'] ?? 0;
if (time() - $lastCheck > 3600) {
    try {
        $overdueStmt = $pdo->prepare("SELECT id, letter_no, assigned_officer, due_date, 
                                      DATEDIFF(CURDATE(), due_date) AS days_overdue
                                      FROM letters 
                                      WHERE status = 'unresolved' 
                                      AND due_date IS NOT NULL
                                      AND due_date < CURDATE()
                                      AND (is_notified = 0 OR is_notified IS NULL)");
        $overdueStmt->execute();
        $overdueLetters = $overdueStmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($overdueLetters as $letter) {
            $officer = $letter['assigned_officer'] ?? 'නොදනී';
            $days = $letter['days_overdue'];
            $msg = "⚠️ ලිපි අංකය: " . $letter['letter_no'] . " - නිලධාරියා: " . $officer . " - දින " . $days . "ක් ප්‍රමාද වී ඇත.";
            $notif = $pdo->prepare("INSERT INTO notifications (letter_id, message, is_read, created_at) VALUES (?, ?, 0, NOW())");
            $notif->execute([$letter['id'], $msg]);
            $update = $pdo->prepare("UPDATE letters SET is_notified = 1 WHERE id = ?");
            $update->execute([$letter['id']]);
        }
        $_SESSION['last_overdue_check'] = time();
    } catch (PDOException $e) {}
}

// --- Language Settings ---
if (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'si'])) {
    $_SESSION['lang'] = $_GET['lang'];
}
$lang = isset($_SESSION['lang']) ? $_SESSION['lang'] : 'si';

// ==========================================
// 🔧 AUTO GENERATE & CONFIGURE SERIAL NUMBER
// ==========================================
$currentYear = date('Y');

function getStartSerialNumber($pdo, $default = 13292) {
    if (isset($_SESSION['custom_start_number']) && is_numeric($_SESSION['custom_start_number'])) {
        return (int)$_SESSION['custom_start_number'];
    }
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'start_serial_number' LIMIT 1");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        if ($val && is_numeric($val)) return (int)$val;
    } catch (PDOException $e) {}
    return $default;
}

$start_number = getStartSerialNumber($pdo, 13292);

function getNextSerialNumber($pdo, $currentYear, $start_number) {
    $max_number = 0;
    try {
        $stmt = $pdo->prepare("SELECT serial_no FROM letters WHERE serial_no IS NOT NULL AND serial_no != ''");
        $stmt->execute();
        $allLetters = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $allLetters = [];
    }
    foreach ($allLetters as $letter) {
        $ref = trim($letter['serial_no'] ?? '');
        if (empty($ref)) continue;
        if (preg_match('/ENG[_\-\/]' . $currentYear . '[_\-\/](\d+)/i', $ref, $m)) {
            $num = intval($m[1]);
            if ($num >= $start_number && $num > $max_number) $max_number = $num;
            continue;
        }
        if (preg_match('/^(\d{5,6})$/', $ref, $m)) {
            $num = intval($m[1]);
            if ($num >= $start_number && $num > $max_number) $max_number = $num;
            continue;
        }
    }
    $next_number = ($max_number >= $start_number) ? $max_number + 1 : $start_number;
    $padded_number = str_pad($next_number, 6, '0', STR_PAD_LEFT);
    $full_serial = 'ENG_' . $currentYear . '_' . $padded_number;
    return ['next_number' => $next_number, 'padded' => $padded_number, 'full_serial' => $full_serial];
}

$serialData = getNextSerialNumber($pdo, $currentYear, $start_number);
$auto_serial_only = $serialData['padded'];
$auto_serial_no = $serialData['full_serial'];
$auto_letter_no = $auto_serial_no;

// AJAX endpoints
if (isset($_GET['action'])) {
    if ($_GET['action'] === 'get_next_number') {
        header('Content-Type: application/json');
        echo json_encode([
            'serial_no' => $auto_serial_only,
            'full_serial' => $auto_serial_no,
            'next_number' => $serialData['next_number'],
            'current_year' => $currentYear
        ]);
        exit();
    }
    
    if ($_GET['action'] === 'set_start_number') {
        header('Content-Type: application/json');
        $rawNum = $_GET['number'] ?? ($_POST['number'] ?? '');
        $cleanNum = preg_replace('/\D/', '', $rawNum);
        if (!empty($cleanNum)) {
            $intNum = (int)$cleanNum;
            $_SESSION['custom_start_number'] = $intNum;
            try {
                $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('start_serial_number', :val) ON DUPLICATE KEY UPDATE setting_value = :val");
                $stmt->execute([':val' => (string)$intNum]);
            } catch (Exception $e) {}
            $nextData = getNextSerialNumber($pdo, $currentYear, $intNum);
            echo json_encode([
                'success' => true,
                'start_number' => $intNum,
                'padded' => $nextData['padded'],
                'full_serial' => $nextData['full_serial'],
                'current_year' => $currentYear,
                'message' => 'Starting serial set to ' . $nextData['full_serial']
            ]);
            exit();
        } else {
            echo json_encode(['success' => false, 'error' => 'Invalid number']);
            exit();
        }
    }

    if ($_GET['action'] === 'get_sender_directory') {
        header('Content-Type: application/json');
        try {
            $q = trim($_GET['q'] ?? '');
            if ($q !== '') {
                $stmt = $pdo->prepare("SELECT id, institute, person_name, designation FROM sender_directory 
                    WHERE institute LIKE :q OR person_name LIKE :q OR designation LIKE :q 
                    ORDER BY id DESC LIMIT 500");
                $stmt->execute([':q' => '%' . $q . '%']);
            } else {
                $stmt = $pdo->query("SELECT id, institute, person_name, designation FROM sender_directory ORDER BY id DESC LIMIT 500");
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $rows, 'total' => count($rows)]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'data' => []]);
        }
        exit();
    }

    if ($_GET['action'] === 'save_sender_entry') {
        header('Content-Type: application/json');
        $institute = trim($_POST['institute'] ?? $_GET['institute'] ?? '');
        $person_name = trim($_POST['person_name'] ?? $_GET['person_name'] ?? '');
        $designation = trim($_POST['designation'] ?? $_GET['designation'] ?? '');

        if ($institute === '' && $person_name === '' && $designation === '') {
            echo json_encode(['success' => false, 'error' => 'Empty fields']);
            exit();
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO sender_directory (institute, person_name, designation, email) VALUES (?, ?, ?, '')");
            $stmt->execute([$institute, $person_name, $designation]);
            $id = $pdo->lastInsertId();
            echo json_encode([
                'success' => true,
                'entry' => [
                    'id' => $id,
                    'institute' => $institute,
                    'person_name' => $person_name,
                    'designation' => $designation
                ]
            ]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    // Bulk Add 100+ entries at once (without email)
    if ($_GET['action'] === 'bulk_save_sender_entries') {
        header('Content-Type: application/json');
        $rawText = $_POST['bulk_text'] ?? '';
        $lines = preg_split('/\r\n|\r|\n/', $rawText);
        $added = [];
        $errors = 0;

        try {
            $stmt = $pdo->prepare("INSERT INTO sender_directory (institute, person_name, designation, email) VALUES (?, ?, ?, '')");
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') continue;

                $sep = (strpos($line, '|') !== false) ? '|' : "\t";
                $parts = array_map('trim', explode($sep, $line));

                $institute = $parts[0] ?? '';
                $person_name = $parts[1] ?? '';
                $designation = $parts[2] ?? '';

                if ($institute === '' && $person_name === '' && $designation === '') {
                    $errors++;
                    continue;
                }

                $stmt->execute([$institute, $person_name, $designation]);
                $added[] = [
                    'id' => $pdo->lastInsertId(),
                    'institute' => $institute,
                    'person_name' => $person_name,
                    'designation' => $designation
                ];
            }
            echo json_encode(['success' => true, 'added' => $added, 'count' => count($added), 'errors' => $errors]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    // Delete a directory entry
    if ($_GET['action'] === 'delete_sender_entry') {
        header('Content-Type: application/json');
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['success' => false]);
            exit();
        }
        try {
            $stmt = $pdo->prepare("DELETE FROM sender_directory WHERE id = ?");
            $stmt->execute([$id]);
            echo json_encode(['success' => true, 'id' => $id]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }
}

// Load Sender Directory for UI
$sender_directory = [];
try {
    $sender_directory = $pdo->query("SELECT id, institute, person_name, designation FROM sender_directory ORDER BY id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $sender_directory = [];
}

// --- Normal & Registered ලිපි සංඛ්‍යාලේඛන ---
$stmt_norm_count = $pdo->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN LOWER(status) = 'resolved' OR status = 'විසඳූ' OR status = 'ක්‍රියා කර ඇත' THEN 1 ELSE 0 END) as resolved,
    SUM(CASE WHEN (LOWER(status) != 'resolved' AND status != 'විසඳූ' AND status != 'ක්‍රියා කර ඇත') OR status IS NULL THEN 1 ELSE 0 END) as unresolved
    FROM letters WHERE LOWER(mail_type) = 'normal'");
$norm_counts = $stmt_norm_count->fetch(PDO::FETCH_ASSOC);

$stmt_reg_count = $pdo->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN LOWER(status) = 'resolved' OR status = 'විසඳූ' OR status = 'ක්‍රියා කර ඇත' THEN 1 ELSE 0 END) as resolved,
    SUM(CASE WHEN (LOWER(status) != 'resolved' AND status != 'විසඳූ' AND status != 'ක්‍රියා කර ඇත') OR status IS NULL THEN 1 ELSE 0 END) as unresolved
    FROM letters WHERE LOWER(mail_type) = 'registered'");
$reg_counts = $stmt_reg_count->fetch(PDO::FETCH_ASSOC);

$total_letters = $pdo->query("SELECT COUNT(*) FROM letters")->fetchColumn();
$total_unresolved = $pdo->query("SELECT COUNT(*) FROM letters WHERE (LOWER(status) != 'resolved' AND status != 'විසඳූ' AND status != 'ක්‍රියා කර ඇත') OR status IS NULL")->fetchColumn();
$total_resolved = $pdo->query("SELECT COUNT(*) FROM letters WHERE LOWER(status) = 'resolved' OR status = 'විසඳූ' OR status = 'ක්‍රියා කර ඇත'")->fetchColumn();

// --- දෝෂ පණිවිඩ ---
$error_message = isset($_SESSION['error_message']) ? $_SESSION['error_message'] : '';
$success_message = isset($_SESSION['success_message']) ? $_SESSION['success_message'] : '';
unset($_SESSION['error_message']);
unset($_SESSION['success_message']);

if (isset($_GET['added']) && $_GET['added'] == '1') {
    $added_serial = htmlspecialchars($_GET['serial'] ?? '');
    $last_id = isset($_SESSION['last_letter_id']) ? (int)$_SESSION['last_letter_id'] : 0;
    $primary_link = $last_id > 0 ? "primary_assign.php?letter_id={$last_id}" : "primary_assign.php";
    $success_message = "<div style='display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;'>
        <div>✅ <strong>{$added_serial}</strong> " . ($lang === 'si' ? 'ලිපිය සාර්ථකව පද්ධතියට ඇතුලත් කරන ලදී!' : 'letter successfully added!') . "</div>
        <a href='{$primary_link}' class='btn btn-primary' style='padding:6px 14px; font-size:0.85rem; text-decoration:none; white-space:nowrap;'>
            " . ($lang === 'si' ? 'මූලික පැවරීමට යන්න 📌 ➡️' : 'Go to Primary Assign 📌 ➡️') . "
        </a>
    </div>";
}

$t = [
    'en' => [
        'system_name' => 'Engineering Dept Mail System', 'dept_name' => 'Engineering Department', 'login_as' => 'Login as : Admin',
        'menu_add_letter' => 'Add Letter Data', 'menu_normal_letters' => 'Normal Mail Letters', 'menu_registered_letters' => 'Registered Mail Letters',
        'stat_normal_title' => 'Normal Mail Letters', 'stat_registered_title' => 'Registered Mail Letters', 'stat_total_letters' => 'Total Letters',
        'stat_total_unresolved' => 'Total Action Not Taken', 'stat_total_resolved' => 'Total Action Taken', 'view_letters_btn' => 'View Letters List',
        'letters_unit' => 'Letters', 'unresolved_tag' => 'Action Not Taken', 'resolved_tag' => 'Action Taken',
        'menu_primary_assign' => 'Primary Assigned Letters', 'menu_secondary_assign' => 'Secondary Assigned Letters', 'menu_unresolved' => 'Action Not Taken Letters',
        'menu_all_unresolved' => 'All Letters - Action Not Taken', 'menu_all_resolved' => 'All Letters - Action Taken', 'menu_search' => 'All Letters - Search',
        'menu_reports' => 'Reports', 'menu_rep_unresolved' => 'Action Not Taken Letters', 'menu_rep_answered' => 'Answered Letters', 'menu_rep_filed' => 'Filed Letters',
        'menu_change_assign' => 'Change Primary Assignment', 'menu_exit' => 'Exit', 'menu_profile' => 'Profile', 'menu_scan_letter' => 'Scan Letters',
        'menu_monthly_report' => 'Monthly Report', 'title_add_letter' => 'Add Letter Data', 'section_letter_info' => 'Letter Information',
        'section_sender_info' => 'Sender Information', 'section_content' => 'Letter Content', 'section_scan_upload' => 'Scan / Upload Letter',
        'section_quick_scan' => 'Quick Scan from Scanner', 'section_ocr' => 'OCR - Read Letter Text', 'serial_no' => 'Serial No', 'letter_no' => 'Letter Number',
        'sent_date' => 'Date Sent', 'received_date' => 'Date Received', 'sender' => 'Sender', 'add_new' => 'Add New', 'subject' => 'Subject / Matter',
        'normal_mail' => 'Normal Mail', 'registered_mail' => 'Registered Mail', 'btn_exit' => 'Exit', 'btn_clear' => 'Clear All', 'btn_save_next' => 'Correct - Next',
        'select_option' => '-- Select --', 'switch_lang' => 'English', 'name' => 'Name', 'designation' => 'Designation', 'institute' => 'Institute',
        'email' => 'Email Address', 'email_error' => 'Please enter a valid email address.', 'add_institute_prompt' => 'Enter new institute name:',
        'add_name_prompt' => 'Enter new name:', 'add_designation_prompt' => 'Enter new designation:', 'auto_generate' => 'Auto Generate', 'mail_type' => 'Mail Type',
        'scan_instructions_title' => 'How to Scan and Upload the Letter:', 'scan_step_1' => 'Open your Scanner Software', 'scan_step_2' => 'Place letter on scanner and scan',
        'scan_step_3' => 'Save as PDF or JPG to Desktop', 'scan_step_4' => 'Click "Choose File" button below', 'scan_step_5' => 'Select the file and click Save',
        'scan_hint' => 'Allowed: PDF, JPG, PNG (Max 5MB)', 'selected_file' => 'Selected File:', 'quick_scan_desc' => 'Place the letter on the scanner and click the button below.',
        'scan_now_btn' => 'Scan Now', 'scanning_text' => 'Scanning...', 'scan_success_msg' => 'Letter scanned successfully! Now click "Correct - Next".',
        'scanned_preview' => 'Scanned Letter:', 'try_again_btn' => 'Try Again', 'scan_not_available' => 'Scanner not accessible directly. Please follow the steps below:',
        'use_choose_file' => 'Please use "Choose File" option above to upload the scanned letter.', 'ocr_title' => 'OCR - Read Letter Text',
        'ocr_desc' => 'Select the scanned letter image and click the button below. OCR will read and show the text.', 'ocr_btn' => 'Read with OCR',
        'ocr_result_label' => 'Text from OCR:', 'ocr_copy_btn' => 'Copy Text', 'ocr_processing' => 'Processing OCR... Please wait.', 'ocr_success' => 'OCR completed successfully!',
        'ocr_empty' => '(Empty - no text detected)', 'ocr_alert_no_file' => 'Please select the scanned letter image first!', 'ocr_alert_too_large' => 'File size cannot exceed 10MB!',
        'ocr_copy_success' => 'Text copied successfully!'
    ],
    'si' => [
        'system_name' => 'ඉංජිනේරු දෙපාර්තමේන්තුව', 'dept_name' => 'ඉංජිනේරු දෙපාර්තමේන්තුව', 'login_as' => 'පිවිසුම : Admin',
        'menu_add_letter' => 'ලිපි දත්ත ඇතුලත් කිරීම', 'menu_normal_letters' => 'සාමාන්‍ය තැපැල් ලිපි', 'menu_registered_letters' => 'ලියාපදිංචි තැපැල් ලිපි',
        'stat_normal_title' => 'සාමාන්‍ය තැපැල් ලිපි', 'stat_registered_title' => 'ලියාපදිංචි තැපැල් ලිපි', 'stat_total_letters' => 'මුළු ලිපි ගණන',
        'stat_total_unresolved' => 'මුළු ක්‍රියාකාර නොමැති ලිපි', 'stat_total_resolved' => 'මුළු ක්‍රියා කර ඇති ලිපි', 'view_letters_btn' => 'ලිපි ලැයිස්තුව බලන්න',
        'letters_unit' => 'ලිපි', 'unresolved_tag' => 'ක්‍රියාකාර නොමැත', 'resolved_tag' => 'ක්‍රියා කර ඇත',
        'menu_primary_assign' => 'මූලික පැවරුමට ඇති ලිපි', 'menu_secondary_assign' => 'ද්විතීයික පැවරුමට ඇති ලිපි', 'menu_unresolved' => 'ක්‍රියාකාර නොමැති ලිපි',
        'menu_all_unresolved' => 'ලිපි සියල්ල - ක්‍රියාකාර නොමැත', 'menu_all_resolved' => 'ලිපි සියල්ල - ක්‍රියා කර ඇත', 'menu_search' => 'ලිපි සියල්ල - සෙවීමට',
        'menu_reports' => 'වාර්තා', 'menu_rep_unresolved' => 'ක්‍රියාකාර නොමැති ලිපි', 'menu_rep_answered' => 'පිළිතුරු සපයන ලද ලිපි', 'menu_rep_filed' => 'දෛනික ලැබුණු ලිපි වාර්තාව',
        'menu_change_assign' => 'මූලික පැවරුම වෙනස් කිරීමට', 'menu_exit' => 'ඉවත් වන්න', 'menu_profile' => 'පැතිකඩ', 'menu_scan_letter' => 'Scan කළ ලිපි',
        'menu_monthly_report' => 'මාසික වාර්තාව', 'title_add_letter' => 'ලිපි දත්ත ඇතුලත් කිරීම', 'section_letter_info' => 'ලිපි තොරතුරු',
        'section_sender_info' => 'එවන්නාගේ තොරතුරු', 'section_content' => 'ලිපියේ අන්තර්ගතය', 'section_scan_upload' => 'ලිපිය Scan / උඩුගත කරන්න',
        'section_quick_scan' => 'Scanner එකෙන් කෙලින්ම Scan කරන්න', 'section_ocr' => 'OCR මගින් ලිපියේ අකුරු කියවන්න', 'serial_no' => 'අනුක්‍රමික අංකය',
        'letter_no' => 'ලිපි අංකය', 'sent_date' => 'ලිපිය එවා ඇති දිනය', 'received_date' => 'ලිපිය ලැබුණු දිනය', 'sender' => 'එවන්නා',
        'add_new' => 'අළුතෙන් ඇතුලත් කරන්න', 'subject' => 'කාරණය', 'normal_mail' => 'සාමාන්‍ය තැපෑල', 'registered_mail' => 'ලියාපදිංචි තැපෑල',
        'btn_exit' => 'ඉවත් වන්න', 'btn_clear' => 'සියල්ල මකන්න', 'btn_save_next' => 'නිවැරදි - මීළඟ', 'select_option' => '-- තෝරන්න --',
        'switch_lang' => 'සිංහල', 'name' => 'නම', 'designation' => 'තනතුර', 'institute' => 'ආයතනය', 'email' => 'ඊමේල් ලිපිනය',
        'email_error' => 'කරුණාකර වලංගු ඊමේල් ලිපිනයක් ඇතුළත් කරන්න.', 'add_institute_prompt' => 'නව ආයතනයේ නම ඇතුළත් කරන්න:',
        'add_name_prompt' => 'නව නම ඇතුළත් කරන්න:', 'add_designation_prompt' => 'නව තනතුර ඇතුළත් කරන්න:', 'auto_generate' => 'ස්වයංක්‍රීය', 'mail_type' => 'තැපෑල වර්ගය',
        'scan_instructions_title' => 'ලිපිය Scan කර උඩුගත කරන්නේ මෙසේයි:', 'scan_step_1' => 'ඔබගේ Scanner Software එක විවෘත කරන්න', 'scan_step_2' => 'ලිපිය Scanner එකේ තබා Scan කරන්න',
        'scan_step_3' => 'PDF හෝ JPG ලෙස Desktop එකට Save කරන්න', 'scan_step_4' => 'පහත "Choose File" බොත්තම ඔබන්න', 'scan_step_5' => 'ෆයිල් එක තෝරා Save කරන්න',
        'scan_hint' => 'අවසර ලබා දී ඇති ෆයිල්: PDF, JPG, PNG (උපරිම 5MB)', 'selected_file' => 'තෝරාගත් ෆයිල්:', 'quick_scan_desc' => 'ලිපිය Scanner එකේ තබා පහත බොත්තම ඔබන්න.',
        'scan_now_btn' => 'දැන් Scan කරන්න', 'scanning_text' => 'Scan කරමින්...', 'scan_success_msg' => 'ලිපිය සාර්ථකව Scan කරන ලදී! දැන් "නිවැරදි - මීළඟ" ඔබන්න.',
        'scanned_preview' => 'Scan කළ ලිපිය:', 'try_again_btn' => 'නැවත උත්සාහ කරන්න', 'scan_not_available' => 'Scanner එකට කෙලින්ම පිවිසිය නොහැක. කරුණාකර පහත පියවර අනුගමනය කරන්න:',
        'use_choose_file' => 'කරුණාකර ඉහත "Choose File" විකල්පය භාවිතා කර Scan කළ ලිපිය උඩුගත කරන්න.', 'ocr_title' => 'OCR මගින් ලිපියේ අකුරු කියවන්න',
        'ocr_desc' => 'Scan කළ ලිපියේ රූපය තෝරා පහත බොත්තම ඔබන්න. OCR එය කියවා අකුරු පෙන්වයි.', 'ocr_btn' => 'OCR මගින් කියවන්න',
        'ocr_result_label' => 'OCR මගින් ලබාගත් අකුරු:', 'ocr_copy_btn' => 'අකුරු කොපි කරන්න', 'ocr_processing' => 'OCR ක්‍රියාත්මක වෙමින්... කරුණාකර රැඳී සිටින්න.',
        'ocr_success' => 'OCR සාර්ථකව සම්පූර්ණ විය!', 'ocr_empty' => '(හිස් - අකුරු හඳුනාගත නොහැක)', 'ocr_alert_no_file' => 'කරුණාකර Scan කළ ලිපියේ රූපය තෝරන්න!',
        'ocr_alert_too_large' => 'ෆයිල් ප්‍රමාණය 10MB ට වඩා වැඩි විය නොහැක!', 'ocr_copy_success' => 'අකුරු කොපි කරන ලදී!'
    ]
];

$text = $t[$lang];
$opposite_lang = $lang === 'si' ? 'en' : 'si';
?>
<!DOCTYPE html>
<html lang="<?= $lang ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $text['system_name'] ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Sinhala:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/sidebar.css">
    
    <style>
        :root { --primary-dark: #0a1f3d; --primary: #1e4d7b; --primary-light: #2c6fb5; --gold: #d4af37; --gold-light: #f4d03f; --gold-dark: #b8941f; --text-dark: #1a2b3c; --text-muted: #6b7c8f; --bg-light: #f0f4f8; --white: #ffffff; --success: #10b981; --danger: #ef4444; --warning: #f59e0b; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', 'Noto Sans Sinhala', sans-serif; }
        body { background: var(--bg-light); min-height: 100vh; display: flex; overflow-x: hidden; }
        .main-content { flex: 1; margin-left: 270px; display: flex; flex-direction: column; min-height: 100vh; }
        .topbar { background: #fff; padding: 18px 30px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 2px 12px rgba(10, 31, 61, 0.06); position: sticky; top: 0; z-index: 50; }
        .topbar h2 { color: var(--primary-dark); font-size: 1.3rem; font-weight: 700; display: flex; align-items: center; gap: 10px; }
        .topbar h2::before { content: ''; width: 4px; height: 22px; background: linear-gradient(180deg, var(--gold), var(--gold-dark)); border-radius: 2px; }
        .lang-switch a { padding: 8px 18px; background: #f1f5f9; color: var(--primary-dark); text-decoration: none; border-radius: 20px; font-size: 0.85rem; font-weight: 600; transition: all 0.3s; display: inline-flex; align-items: center; gap: 6px; }
        .lang-switch a:hover { background: var(--primary); color: #fff; transform: translateY(-1px); }
        .content-area { padding: 30px; flex: 1; }
        .card { background: #fff; border-radius: 16px; box-shadow: 0 8px 30px rgba(10, 31, 61, 0.08); overflow: hidden; border: 1px solid rgba(10, 31, 61, 0.04); margin-bottom: 25px; }
        .card-header { background: linear-gradient(135deg, var(--primary-dark), var(--primary)); color: #fff; padding: 18px 30px; font-size: 1rem; font-weight: 700; display: flex; align-items: center; gap: 10px; border-bottom: 3px solid var(--gold); }
        .card-body { padding: 35px 30px; }
        .form-section { margin-bottom: 30px; padding-bottom: 25px; border-bottom: 1px dashed #e2e8f0; }
        .form-section:last-of-type { border-bottom: none; }
        .section-label { font-size: 0.75rem; font-weight: 800; color: var(--gold-dark); text-transform: uppercase; letter-spacing: 1.5px; margin-bottom: 18px; display: flex; align-items: center; gap: 8px; }
        .section-label::before { content: ''; width: 6px; height: 6px; background: var(--gold); border-radius: 50%; }
        .form-group { display: flex; align-items: center; margin-bottom: 20px; gap: 15px; }
        .form-group label { width: 180px; font-weight: 600; color: var(--text-dark); font-size: 0.85rem; flex-shrink: 0; }
        .form-control { flex: 1; padding: 11px 15px; border: 2px solid #e2e8f0; border-radius: 8px; font-size: 0.88rem; transition: all 0.3s; background: #f8fafc; color: var(--text-dark); font-family: inherit; }
        .form-control:focus { outline: none; border-color: var(--primary); background: #fff; box-shadow: 0 0 0 4px rgba(30, 77, 123, 0.1); }
        .form-control.is-invalid { border-color: var(--danger); }
        textarea.form-control { min-height: 100px; resize: vertical; }
        .input-with-btn { display: flex; gap: 10px; flex: 1; flex-wrap: wrap; }
        .input-with-btn .form-control { min-width: 150px; }
        .btn-icon { padding: 10px 14px; border: none; border-radius: 8px; background: linear-gradient(135deg, var(--gold), var(--gold-dark)); color: #fff; font-weight: 700; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 0.85rem; transition: all 0.3s; white-space: nowrap; box-shadow: 0 4px 10px rgba(212, 175, 55, 0.3); min-width: 40px; }
        .btn-icon:hover { transform: translateY(-2px); box-shadow: 0 6px 15px rgba(212, 175, 55, 0.4); }
        .radio-group { display: flex; gap: 30px; padding: 12px 0; }
        .radio-group label { display: flex; align-items: center; gap: 8px; font-weight: 500; color: var(--text-dark); cursor: pointer; font-size: 0.88rem; width: auto; }
        .radio-group input[type="radio"] { width: 18px; height: 18px; accent-color: var(--primary); cursor: pointer; }
        .error-msg { color: var(--danger); font-size: 0.75rem; margin-top: 5px; display: none; font-weight: 600; }
        .form-actions { display: flex; justify-content: flex-end; gap: 12px; margin-top: 30px; padding-top: 25px; border-top: 2px solid #f1f5f9; }
        .btn { padding: 12px 28px; border: none; border-radius: 8px; font-size: 0.88rem; font-weight: 700; cursor: pointer; transition: all 0.3s; display: inline-flex; align-items: center; gap: 8px; font-family: inherit; text-decoration: none; }
        .btn-danger { background: linear-gradient(135deg, #ef4444, #dc2626); color: #fff; box-shadow: 0 4px 12px rgba(239, 68, 68, 0.3); }
        .btn-danger:hover { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(239, 68, 68, 0.4); }
        .btn-secondary { background: #e2e8f0; color: var(--text-dark); }
        .btn-secondary:hover { background: #cbd5e1; transform: translateY(-2px); }
        .btn-primary { background: linear-gradient(135deg, var(--primary-dark), var(--primary)); color: #fff; box-shadow: 0 4px 12px rgba(30, 77, 123, 0.3); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(30, 77, 123, 0.4); }
        .scan-box { background: linear-gradient(135deg, #f0f7ff, #e0f2fe); border: 3px dashed #1e4d7b; border-radius: 16px; padding: 35px 30px; text-align: center; }
        .scan-icon-big { font-size: 4rem; color: #1e4d7b; margin-bottom: 15px; display: block; animation: pulse 2s infinite; }
        @keyframes pulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.08); } }
        .btn-scan-now { padding: 18px 45px; background: linear-gradient(135deg, #1e4d7b, #0a1f3d); color: #fff; border: none; border-radius: 12px; font-size: 1.1rem; font-weight: 700; cursor: pointer; transition: all 0.3s; display: inline-flex; align-items: center; gap: 12px; box-shadow: 0 6px 20px rgba(30, 77, 123, 0.4); font-family: inherit; }
        .btn-scan-now:hover:not(:disabled) { transform: translateY(-3px); box-shadow: 0 10px 30px rgba(30, 77, 123, 0.5); }
        .scan-status { display: none; margin-top: 20px; padding: 15px 20px; border-radius: 10px; font-weight: 600; font-size: 0.88rem; }
        .scan-instructions-box { background: #fff; border-left: 4px solid #1e4d7b; padding: 20px 25px; border-radius: 10px; margin-bottom: 25px; text-align: left; box-shadow: 0 2px 8px rgba(30, 77, 123, 0.08); }
        .scan-instructions-box h4 { color: #1e4d7b; font-size: 0.95rem; margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
        .scan-instructions-box ol { color: #4a5568; font-size: 0.85rem; line-height: 2; padding-left: 22px; }
        .ocr-box { background: #fff8e1; border: 2px dashed #ffc107; border-radius: 12px; padding: 25px; text-align: center; }
        .ocr-file-input { padding: 12px; background: #fff; border: 2px solid #ffc107; border-radius: 8px; max-width: 400px; margin: 0 auto 20px; display: block; cursor: pointer; width: 100%; }
        .btn-ocr { padding: 15px 40px; background: linear-gradient(135deg, #f59e0b, #d97706); color: #fff; border: none; border-radius: 10px; font-size: 1rem; font-weight: 700; cursor: pointer; transition: all 0.3s; font-family: inherit; display: inline-flex; align-items: center; gap: 10px; box-shadow: 0 6px 15px rgba(245, 158, 11, 0.4); }
        .btn-ocr:hover { transform: translateY(-3px); box-shadow: 0 10px 25px rgba(245, 158, 11, 0.5); }
        .ocr-status { display: none; margin-top: 20px; padding: 15px; border-radius: 8px; font-weight: 600; text-align: left; }
        .ocr-result { display: none; margin-top: 20px; text-align: left; background: #fff; padding: 20px; border-radius: 8px; border: 1px solid #e5e7eb; }
        .ocr-result label { display: block; font-weight: 700; color: #1e4d7b; margin-bottom: 10px; }
        .ocr-text { white-space: pre-wrap; font-family: 'Courier New', monospace; font-size: 0.85rem; color: #374151; background: #f9fafb; padding: 15px; border-radius: 6px; max-height: 300px; overflow-y: auto; margin-bottom: 10px; }
        .btn-copy { padding: 8px 20px; background: #1e4d7b; color: #fff; border: none; border-radius: 6px; cursor: pointer; font-weight: 600; font-family: inherit; }
        @media (max-width: 992px) { .main-content { margin-left: 230px; } }
        @media (max-width: 768px) { .main-content { margin-left: 0; } .form-group { flex-direction: column; align-items: flex-start; } .form-group label { width: 100%; } .form-actions { flex-direction: column; } .btn { width: 100%; justify-content: center; } }
        .mail-type-cards-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-bottom: 25px; }
        .mail-stat-card { background: #ffffff; border-radius: 14px; padding: 20px 24px; box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05); border: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; transition: all 0.3s ease; position: relative; }
        .mail-stat-card:hover { transform: translateY(-3px); box-shadow: 0 8px 24px rgba(10, 31, 61, 0.12); }
        .normal-mail-card { border-left: 5px solid #0284c7; } .registered-mail-card { border-left: 5px solid #d97706; } .total-mail-card { border-left: 5px solid #8b5cf6; } .total-unresolved-card { border-left: 5px solid #f59e0b; } .total-resolved-card { border-left: 5px solid #10b981; }
        .card-icon-bubble { font-size: 2.2rem; width: 58px; height: 58px; border-radius: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .normal-mail-card .card-icon-bubble { background: #e0f2fe; } .registered-mail-card .card-icon-bubble { background: #fef3c7; } .total-mail-card .card-icon-bubble { background: #f3e8ff; } .total-unresolved-card .card-icon-bubble { background: #fef3c7; } .total-resolved-card .card-icon-bubble { background: #d1fae5; }
        .card-info { flex: 1; margin: 0 16px; }
        .card-title-text { font-size: 0.95rem; font-weight: 700; color: #1e293b; margin-bottom: 4px; }
        .card-count-num { font-size: 1.65rem; font-weight: 800; color: #0a1f3d; line-height: 1.2; }
        .card-count-label { font-size: 0.82rem; font-weight: 500; color: #64748b; }
        .card-pills-row { display: flex; gap: 8px; margin-top: 6px; flex-wrap: wrap; }
        .pill-badge { font-size: 0.72rem; font-weight: 600; padding: 3px 8px; border-radius: 20px; }
        .pill-unresolved { background: #fee2e2; color: #991b1b; } .pill-resolved { background: #d1fae5; color: #065f46; }
        .card-action-btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 15px; border-radius: 8px; text-decoration: none; font-weight: 600; font-size: 0.82rem; transition: all 0.2s ease; white-space: nowrap; }
        .normal-mail-card .card-action-btn { background: #e0f2fe; color: #0369a1; } .normal-mail-card .card-action-btn:hover { background: #0284c7; color: #ffffff; }
        .registered-mail-card .card-action-btn { background: #fef3c7; color: #b45309; } .registered-mail-card .card-action-btn:hover { background: #d97706; color: #ffffff; }
        .serial-input-group { display: flex; align-items: stretch; width: 100%; border-radius: 8px; overflow: hidden; border: 2px solid #e2e8f0; background: #f8fafc; transition: all 0.3s; }
        .serial-input-group:focus-within { border-color: var(--primary); background: #fff; box-shadow: 0 0 0 4px rgba(30, 77, 123, 0.1); }
        .serial-prefix { background: linear-gradient(135deg, var(--primary-dark), var(--primary)); color: #fff; padding: 11px 15px; font-weight: 700; font-size: 0.88rem; white-space: nowrap; display: flex; align-items: center; font-family: 'Courier New', monospace; letter-spacing: 0.5px; }
        .serial-number-input { flex: 1; padding: 11px 15px; border: none; background: transparent; font-size: 0.88rem; color: var(--text-dark); font-family: 'Courier New', monospace; font-weight: 700; letter-spacing: 1px; min-width: 100px; outline: none; }
        .serial-preview { padding: 11px 18px; background: linear-gradient(135deg, #10b981, #059669); color: #fff; font-weight: 700; font-size: 0.8rem; display: flex; align-items: center; white-space: nowrap; font-family: 'Courier New', monospace; letter-spacing: 0.5px; border-left: 2px solid #e2e8f0; cursor: pointer; }
        
        .serial-settings-panel { display: none; margin-top: 12px; padding: 16px 20px; background: #f0f7ff; border: 2px solid #1e4d7b; border-radius: 10px; width: 100%; box-shadow: 0 4px 12px rgba(30, 77, 123, 0.1); }
        .serial-settings-inner { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .serial-settings-panel input[type="text"] { padding: 9px 12px; border: 2px solid #cbd5e1; border-radius: 8px; font-family: 'Courier New', monospace; font-weight: 700; font-size: 0.92rem; letter-spacing: 1px; width: 150px; background: #fff; color: #0a1f3d; }

        .dir-modal-overlay { display: none; position: fixed; inset: 0; background: rgba(10, 31, 61, 0.6); z-index: 99998; align-items: center; justify-content: center; padding: 20px; }
        .dir-modal-overlay.active { display: flex; }
        .dir-modal-box { background: #fff; border-radius: 14px; width: 100%; max-width: 860px; max-height: 92vh; display: flex; flex-direction: column; box-shadow: 0 20px 50px rgba(0,0,0,0.35); border: 2px solid var(--primary); overflow: hidden; }
        .dir-modal-header { background: linear-gradient(135deg, var(--primary-dark), var(--primary)); color: #fff; padding: 16px 22px; font-weight: 700; display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid var(--gold); }
        .dir-modal-header button { background: none; border: none; color: #fff; font-size: 1.3rem; cursor: pointer; }
        .dir-modal-body { padding: 18px 22px; overflow-y: auto; flex: 1; }
        .dir-modal-footer { padding: 14px 22px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc; }
        .dir-list-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 0.85rem; }
        .dir-list-table th, .dir-list-table td { padding: 9px 10px; border-bottom: 1px solid #e2e8f0; text-align: left; }
        .dir-list-table th { background: #f1f5f9; font-weight: 700; color: #334155; position: sticky; top: 0; }
        .dir-list-table tr:hover { background: #f0f7ff; cursor: pointer; }
        .dir-add-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; background: #f8fafc; padding: 14px; border-radius: 10px; border: 1px solid #cbd5e1; margin-bottom: 12px; }
        .dir-add-grid input { padding: 9px 12px; border: 2px solid #cbd5e1; border-radius: 8px; font-size: 0.86rem; font-family: inherit; background: #fff; }
        .dir-add-grid input:focus { outline: none; border-color: var(--primary); }
        @media (max-width: 768px) { .dir-add-grid { grid-template-columns: 1fr; } }
        .sender-quick-bar { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 16px; padding: 14px 16px; background: #f0f7ff; border: 2px solid #bfdbfe; border-radius: 10px; }
        .sender-quick-bar select { flex: 1; min-width: 260px; padding: 10px 12px; border: 2px solid #1e4d7b; border-radius: 8px; font-size: 0.88rem; font-weight: 600; background: #fff; color: #0a1f3d; }
        .bulk-box { background: #fffbeb; border: 2px solid #f59e0b; border-radius: 10px; padding: 14px; margin-bottom: 16px; }
        .bulk-box textarea { width: 100%; min-height: 95px; padding: 10px; border: 2px solid #fcd34d; border-radius: 8px; font-family: 'Courier New', monospace; font-size: 0.82rem; background: #fff; margin-top: 8px; }
        .bulk-box textarea:focus { outline: none; border-color: #d97706; }
    </style>
</head>
<body>

    <?php include 'notification_bell.php'; ?>
    <?php include 'sidebar.php'; ?>

    <div class="main-content">
        
        <div class="topbar">
            <h2>
                <?php 
                if ($user_role == 'person2') {
                    echo $lang === 'si' ? 'ද්විතීයික පැවරුම් (Secondary Assign)' : 'Secondary Assignments';
                } else {
                    echo $text['title_add_letter'];
                }
                ?>
            </h2>
            <div class="lang-switch">
                <a href="?lang=<?= $opposite_lang ?>">🌐 <?= $t[$opposite_lang]['switch_lang'] ?></a>
            </div>
        </div>

        <div class="content-area">
            
            <?php if (!empty($error_message)): ?>
                <div style="background: #fee2e2; color: #991b1b; padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #ef4444; font-weight: 600;">
                    <?= $error_message ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($success_message)): ?>
                <div style="background: #d1fae5; color: #065f46; padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #10b981; font-weight: 600;">
                    <?= $success_message ?>
                </div>
            <?php endif; ?>

            <?php if ($user_role == 'admin' || $user_role == 'person1'): ?>
                
                <div class="mail-type-cards-grid" style="grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));">
                    <div class="mail-stat-card total-mail-card">
                        <div class="card-icon-bubble">📚</div>
                        <div class="card-info">
                            <div class="card-title-text"><?= $text['stat_total_letters'] ?></div>
                            <div class="card-count-num"><?= (int)($total_letters ?? 0) ?> <span class="card-count-label"><?= $text['letters_unit'] ?></span></div>
                        </div>
                    </div>
                    <div class="mail-stat-card total-unresolved-card">
                        <div class="card-icon-bubble">⏳</div>
                        <div class="card-info">
                            <div class="card-title-text"><?= $text['stat_total_unresolved'] ?></div>
                            <div class="card-count-num" style="color: #d97706;"><?= (int)($total_unresolved ?? 0) ?> <span class="card-count-label"><?= $text['letters_unit'] ?></span></div>
                        </div>
                    </div>
                    <div class="mail-stat-card total-resolved-card">
                        <div class="card-icon-bubble">✅</div>
                        <div class="card-info">
                            <div class="card-title-text"><?= $text['stat_total_resolved'] ?></div>
                            <div class="card-count-num" style="color: #10b981;"><?= (int)($total_resolved ?? 0) ?> <span class="card-count-label"><?= $text['letters_unit'] ?></span></div>
                        </div>
                    </div>
                </div>

                <div class="mail-type-cards-grid">
                    <div class="mail-stat-card normal-mail-card">
                        <div class="card-icon-bubble">✉️</div>
                        <div class="card-info">
                            <div class="card-title-text"><?= $text['stat_normal_title'] ?></div>
                            <div class="card-count-num"><?= (int)($norm_counts['total'] ?? 0) ?> <span class="card-count-label"><?= $text['letters_unit'] ?></span></div>
                            <div class="card-pills-row">
                                <span class="pill-badge pill-unresolved">⏳ <?= (int)($norm_counts['unresolved'] ?? 0) ?> <?= $text['unresolved_tag'] ?></span>
                                <span class="pill-badge pill-resolved">✅ <?= (int)($norm_counts['resolved'] ?? 0) ?> <?= $text['resolved_tag'] ?></span>
                            </div>
                        </div>
                        <a href="normal_letters.php" class="card-action-btn"><span><?= $text['view_letters_btn'] ?></span><span>➔</span></a>
                    </div>

                    <div class="mail-stat-card registered-mail-card">
                        <div class="card-icon-bubble">📮</div>
                        <div class="card-info">
                            <div class="card-title-text"><?= $text['stat_registered_title'] ?></div>
                            <div class="card-count-num"><?= (int)($reg_counts['total'] ?? 0) ?> <span class="card-count-label"><?= $text['letters_unit'] ?></span></div>
                            <div class="card-pills-row">
                                <span class="pill-badge pill-unresolved">⏳ <?= (int)($reg_counts['unresolved'] ?? 0) ?> <?= $text['unresolved_tag'] ?></span>
                                <span class="pill-badge pill-resolved">✅ <?= (int)($reg_counts['resolved'] ?? 0) ?> <?= $text['resolved_tag'] ?></span>
                            </div>
                        </div>
                        <a href="registered_letters.php" class="card-action-btn"><span><?= $text['view_letters_btn'] ?></span><span>➔</span></a>
                    </div>
                </div>
                
                <div class="card">
                    <div class="card-header">
                        📝 <?= $text['title_add_letter'] ?>
                    </div>
                    <div class="card-body">
                        <form action="process_letter.php" method="POST" enctype="multipart/form-data" id="letterForm">
                            
                            <input type="hidden" name="full_serial_no" id="full_serial_no" value="<?= htmlspecialchars($auto_serial_no) ?>">

                            <div class="form-section">
                                <div class="section-label">📄 <?= $text['section_letter_info'] ?></div>

                                <div class="form-group" style="align-items: flex-start;">
                                    <label style="padding-top: 10px;"><?= $text['serial_no'] ?></label>
                                    <div style="flex: 1; width: 100%;">
                                        <div style="display: flex; align-items: center; width: 100%; gap: 10px; flex-wrap: wrap;">
                                            <div class="serial-input-group" style="flex: 1; min-width: 300px;">
                                                <span class="serial-prefix" id="serialPrefix">ENG_<?= $currentYear ?>_</span>
                                                <input type="text" class="serial-number-input" name="serial_number" id="serial_number" value="<?= htmlspecialchars($auto_serial_only) ?>" placeholder="013292" required maxlength="6" inputmode="numeric" autocomplete="off">
                                                <span class="serial-preview" id="serialPreview"><?= htmlspecialchars($auto_serial_no) ?></span>
                                            </div>
                                            <button type="button" class="btn-icon" id="serialGearBtn" style="padding: 11px 18px; font-size: 1.1rem;">⚙️</button>
                                        </div>

                                        <div id="serialSettingsPanel" class="serial-settings-panel">
                                            <div class="serial-settings-inner">
                                                <span style="font-weight: 700; color: #0a1f3d; font-size: 0.85rem;">
                                                    ⚙️ <?= $lang === 'si' ? 'අනුක්‍රමික අංකය සංස්කරණය කරන්න:' : 'Edit Serial Number:' ?>
                                                </span>
                                                <span style="font-weight: 700; color: #1e4d7b; font-family: 'Courier New', monospace;">ENG_<?= $currentYear ?>_</span>
                                                <input type="text" id="inline_serial_input" value="<?= htmlspecialchars($auto_serial_only) ?>" maxlength="6" inputmode="numeric" autocomplete="off">
                                                <button type="button" class="btn btn-primary" id="serialApplyBtn" style="padding: 8px 16px; font-size: 0.82rem;">
                                                    ✅ <?= $lang === 'si' ? 'යොදන්න' : 'Apply' ?>
                                                </button>
                                                <button type="button" class="btn btn-secondary" id="serialCloseBtn" style="padding: 8px 14px; font-size: 0.82rem;">
                                                    ✖ <?= $lang === 'si' ? 'වසන්න' : 'Close' ?>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label><?= $text['letter_no'] ?></label>
                                    <input type="text" class="form-control" name="letter_no" id="letter_no">
                                </div>

                                <div class="form-group">
                                    <label><?= $text['sent_date'] ?></label>
                                    <input type="date" class="form-control" name="sent_date" required>
                                </div>

                                <div class="form-group">
                                    <label><?= $text['received_date'] ?></label>
                                    <input type="date" class="form-control" name="received_date" required>
                                </div>
                            </div>

                            <div class="form-section">
                                <div class="section-label">👤 <?= $text['section_sender_info'] ?></div>

                                <div class="sender-quick-bar">
                                    <span style="font-weight: 700; color: #0a1f3d; font-size: 0.85rem;">
                                        📋 <?= $lang === 'si' ? 'එවන්නා තෝරන්න (ආයතනය + නම + තනතුර):' : 'Select Sender (Institute + Name + Designation):' ?>
                                    </span>
                                    <select id="sender_quick_select">
                                        <option value="">-- <?= $lang === 'si' ? 'ලැයිස්තුවෙන් තෝරන්න' : 'Select from list' ?> --</option>
                                        <?php foreach ($sender_directory as $idx => $sd): ?>
                                            <option value="<?= $idx ?>" data-inst="<?= htmlspecialchars($sd['institute']) ?>" data-name="<?= htmlspecialchars($sd['person_name']) ?>" data-desig="<?= htmlspecialchars($sd['designation']) ?>">
                                                <?= htmlspecialchars($sd['institute']) ?> | <?= htmlspecialchars($sd['person_name']) ?> | <?= htmlspecialchars($sd['designation']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="button" class="btn-icon" id="openSenderDirBtn" style="padding: 10px 16px; font-size: 0.85rem;">
                                        ➕ <?= $lang === 'si' ? 'තෝරන්න / අළුතෙන් එක් කරන්න (100+)' : 'Select / Add New (100+)' ?>
                                    </button>
                                </div>

                                <div class="form-group">
                                    <label><?= $text['sender'] ?></label>
                                    <div class="input-with-btn">
                                        <input type="text" class="form-control" name="sender_name" id="sender_name" list="sender_name_list" placeholder="👤 <?= $text['name'] ?>" required>
                                        <datalist id="sender_name_list">
                                            <?php foreach ($sender_directory as $sd): if (!empty($sd['person_name'])): ?>
                                                <option value="<?= htmlspecialchars($sd['person_name']) ?>">
                                            <?php endif; endforeach; ?>
                                        </datalist>
                                        <button type="button" class="btn-icon" id="addNameBtn">➕</button>

                                        <input type="text" class="form-control" name="sender_designation" id="sender_designation" list="sender_designation_list" placeholder="💼 <?= $text['designation'] ?>" required>
                                        <datalist id="sender_designation_list">
                                            <?php foreach ($sender_directory as $sd): if (!empty($sd['designation'])): ?>
                                                <option value="<?= htmlspecialchars($sd['designation']) ?>">
                                            <?php endif; endforeach; ?>
                                        </datalist>
                                        <button type="button" class="btn-icon" id="addDesigBtn">➕</button>

                                        <input type="text" class="form-control" name="sender_institute" id="sender_institute" list="sender_institute_list" placeholder="🏢 <?= $text['institute'] ?>" required>
                                        <datalist id="sender_institute_list">
                                            <?php foreach ($sender_directory as $sd): if (!empty($sd['institute'])): ?>
                                                <option value="<?= htmlspecialchars($sd['institute']) ?>">
                                            <?php endif; endforeach; ?>
                                        </datalist>
                                        <button type="button" class="btn-icon" id="addInstBtn">➕</button>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label><?= $text['email'] ?></label>
                                    <input type="email" class="form-control" name="sender_email" id="sender_email" placeholder="example@domain.com">
                                </div>
                                <div class="error-msg" id="emailError"><?= $text['email_error'] ?></div>
                            </div>

                            <div class="form-section">
                                <div class="section-label">📝 <?= $text['section_content'] ?></div>
                                <div class="form-group">
                                    <label><?= $text['subject'] ?></label>
                                    <textarea class="form-control" name="subject" required></textarea>
                                </div>
                                <div class="form-group">
                                    <label><?= $text['mail_type'] ?></label>
                                    <div class="radio-group">
                                        <label><input type="radio" name="mail_type" value="normal" checked> 📬 <?= $text['normal_mail'] ?></label>
                                        <label><input type="radio" name="mail_type" value="registered"> 📮 <?= $text['registered_mail'] ?></label>
                                    </div>
                                </div>
                            </div>

                            <div class="form-section">
                                <div class="section-label">📎 <?= $text['section_scan_upload'] ?></div>
                                <div class="form-group" style="flex-direction: column; align-items: stretch;">
                                    
                                    <div class="scan-instructions-box">
                                        <h4>📌 <?= $text['scan_instructions_title'] ?></h4>
                                        <ol>
                                            <li><?= $text['scan_step_1'] ?></li>
                                            <li><?= $text['scan_step_2'] ?></li>
                                            <li><?= $text['scan_step_3'] ?></li>
                                            <li><?= $text['scan_step_4'] ?></li>
                                            <li><?= $text['scan_step_5'] ?></li>
                                        </ol>
                                    </div>

                                    <div style="background: #f8fafc; border: 2px dashed #cbd5e1; border-radius: 12px; padding: 30px 25px; text-align: center; margin-bottom: 25px;">
                                        <div style="font-size: 3rem; color: #1e4d7b; margin-bottom: 15px;">📄</div>
                                        <input type="file" class="form-control" name="letter_file" id="letter_file" accept=".pdf,.jpg,.jpeg,.png" style="padding: 12px; cursor: pointer; max-width: 400px; margin: 0 auto; display: block; background: #fff; border: 2px solid #cbd5e1; border-radius: 8px;">
                                        <small style="color: #6b7c8f; font-size: 0.78rem; display: block; margin-top: 12px;">📌 <?= $text['scan_hint'] ?></small>
                                    </div>
                                    <div id="filePreview" style="display: none; margin-top: 10px; padding: 15px 20px; background: #d1fae5; border-left: 4px solid #10b981; border-radius: 8px;">
                                        <label style="display: block; margin-bottom: 6px; font-weight: 700; color: #065f46; font-size: 0.82rem;">✅ <?= $text['selected_file'] ?></label>
                                        <div id="fileName" style="color: #065f46; font-weight: 600; font-size: 0.88rem; word-break: break-all;"></div>
                                    </div>

                                    <div class="scan-box" style="margin-bottom: 25px;">
                                        <span class="scan-icon-big">🖨️</span>
                                        <h4 style="color: #1e4d7b; margin-bottom: 10px;"><?= $text['section_quick_scan'] ?></h4>
                                        <p style="color: #4a5568; margin-bottom: 20px; font-size: 0.9rem;"><?= $text['quick_scan_desc'] ?></p>
                                        <button type="button" class="btn-scan-now" id="scanBtn">
                                            <i class="fas fa-camera"></i> <?= $text['scan_now_btn'] ?>
                                        </button>
                                        <div id="scanStatus" class="scan-status"></div>
                                    </div>

                                    <div class="ocr-box">
                                        <h4 style="color: #b45309; margin-bottom: 10px; font-size: 1.1rem;">🔍 <?= $text['ocr_title'] ?></h4>
                                        <p style="color: #6b7280; margin-bottom: 20px; font-size: 0.9rem;"><?= $text['ocr_desc'] ?></p>
                                        
                                        <input type="file" id="ocrFile" class="ocr-file-input" accept="image/*">
                                        <button type="button" class="btn-ocr" id="ocrBtn">
                                            <i class="fas fa-font"></i> <?= $text['ocr_btn'] ?>
                                        </button>
                                        
                                        <div id="ocrStatus" class="ocr-status"></div>
                                        
                                        <div id="ocrResult" class="ocr-result">
                                            <label><?= $text['ocr_result_label'] ?></label>
                                            <div id="ocrText" class="ocr-text"></div>
                                            <button type="button" class="btn-copy" id="ocrCopyBtn">📋 <?= $text['ocr_copy_btn'] ?></button>
                                        </div>
                                    </div>

                                </div>
                            </div>

                            <div class="form-actions">
                                <button type="button" class="btn btn-danger" id="exitBtn">🚪 <?= $text['btn_exit'] ?></button>
                                <button type="reset" class="btn btn-secondary">🗑️ <?= $text['btn_clear'] ?></button>
                                <button type="submit" class="btn btn-primary">💾 <?= $text['btn_save_next'] ?></button>
                            </div>
                        </form>
                    </div>
                </div>

            <?php endif; ?>

        </div>
    </div>

    <!-- Sender Directory Modal (Without Email - Fixed) -->
    <div id="senderDirModal" class="dir-modal-overlay">
        <div class="dir-modal-box">
            <div class="dir-modal-header">
                <span>📋 <?= $lang === 'si' ? 'එවන්නාගේ ආයතන / නම / තනතුරු ලැයිස්තුව (100+)' : 'Sender Directory (100+)' ?></span>
                <button type="button" id="closeSenderDirBtn">✖</button>
            </div>
            <div class="dir-modal-body">
                
                <!-- 1. Single Add (3 Fields Only: Institute, Name, Designation) -->
                <div style="font-weight: 700; color: #0a1f3d; margin-bottom: 8px; font-size: 0.9rem;">
                    ➕ <?= $lang === 'si' ? 'අළුතෙන් එක් කර Save කරන්න (එකවර Form එකට එයි):' : 'Add New & Save (fills form automatically):' ?>
                </div>
                <div class="dir-add-grid">
                    <input type="text" id="dir_new_institute" placeholder="🏢 <?= $text['institute'] ?>">
                    <input type="text" id="dir_new_name" placeholder="👤 <?= $text['name'] ?>">
                    <input type="text" id="dir_new_designation" placeholder="💼 <?= $text['designation'] ?>">
                </div>
                <div style="margin-bottom: 16px; display: flex; justify-content: flex-end;">
                    <button type="button" class="btn btn-primary" id="saveNewDirBtn" style="padding: 9px 18px; font-size: 0.85rem;">
                        💾 <?= $lang === 'si' ? 'Save කර Form එකට ගන්න' : 'Save & Fill Form' ?>
                    </button>
                </div>

                <!-- 2. Bulk Add 100+ at once -->
                <div class="bulk-box">
                    <div style="font-weight: 700; color: #92400e; font-size: 0.88rem;">
                        📥 <?= $lang === 'si' ? '100+ එකවර Bulk ඇතුළත් කිරීම (පේළියකට එකක්):' : 'Bulk Add 100+ at once (one per line):' ?>
                    </div>
                    <div style="font-size: 0.78rem; color: #78350f; margin-top: 4px;">
                        <?= $lang === 'si' ? 'ආකෘතිය: ආයතනය | නම | තනතුර' : 'Format: Institute | Name | Designation' ?>
                    </div>
                    <textarea id="bulk_sender_text" placeholder="කුරුණෑගල නගර සභාව | ඉං.පී ආර් ඩබ් හේවාවිතාරණ | පරිපාලන නිලධාරී
ශ්‍රී ලංකා ඉංජිනේරු ආයතනය | කේ ජී එන් ගාල්ලගේ | ලේකම් (විභාග)
වයඹ ඉංජිනේරු දෙපාර්තමේන්තුව | ජේ ඒ ඒ එල් ජයසිංහ | අතිරේක දිස්ත්‍රික් ලේකම්"></textarea>
                    <div style="margin-top: 10px; display: flex; justify-content: flex-end;">
                        <button type="button" class="btn btn-primary" id="bulkSaveDirBtn" style="padding: 8px 16px; font-size: 0.84rem; background: linear-gradient(135deg, #d97706, #b45309);">
                            📥 <?= $lang === 'si' ? 'Bulk Save (100+ එකවර)' : 'Bulk Save' ?>
                        </button>
                    </div>
                </div>

                <!-- 3. Search & List (No Email Column) -->
                <div style="display: flex; gap: 10px; margin-bottom: 10px;">
                    <input type="text" id="dir_search_input" class="form-control" placeholder="🔍 <?= $lang === 'si' ? 'ආයතනය / නම / තනතුර සෙවීමට...' : 'Search...' ?>" style="background:#fff;">
                </div>

                <div style="font-size: 0.8rem; color: #64748b; margin-bottom: 4px;">
                    <?= $lang === 'si' ? 'පේළියක් click කළ විට තුනම එකවර Form එකට පිරේ. මුළු ගණන:' : 'Click a row to fill all 3 fields. Total:' ?>
                    (<strong id="dirCountLabel"><?= count($sender_directory) ?></strong>)
                </div>

                <table class="dir-list-table">
                    <thead>
                        <tr>
                            <th>🏢 <?= $text['institute'] ?></th>
                            <th>👤 <?= $text['name'] ?></th>
                            <th>💼 <?= $text['designation'] ?></th>
                            <th style="width: 130px;"></th>
                        </tr>
                    </thead>
                    <tbody id="dirTableBody"></tbody>
                </table>
            </div>
            <div class="dir-modal-footer">
                <button type="button" class="btn btn-secondary" id="closeSenderDirBtn2" style="padding: 9px 18px; font-size: 0.85rem;">
                    ✖ <?= $lang === 'si' ? 'වසන්න' : 'Close' ?>
                </button>
            </div>
        </div>
    </div>

    <script>
    (function () {
        'use strict';

        var SENDER_DIRECTORY = <?= json_encode($sender_directory, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

        var L = <?= json_encode([
            'year'          => (string)$currentYear,
            'defaultNum'    => (string)$auto_serial_only,
            'invalidNum'    => $lang === 'si' ? 'කරුණාකර වලංගු අංකයක් ඇතුළත් කරන්න.' : 'Please enter a valid number.',
            'updatedOk'     => $lang === 'si' ? 'සාර්ථකව යාවත්කාලීන කරන ලදී!' : 'updated successfully!',
            'fillAll'       => $lang === 'si' ? 'කරුණාකර අවශ්‍ය සියලුම තොරතුරු පිරවන්න.' : 'Please fill all required fields.',
            'fileTooBig'    => '❌ ෆයිල් ප්‍රමාණය 5MB ට වඩා වැඩි විය නොහැක!',
            'savedSender'   => $lang === 'si' ? 'එවන්නාගේ තොරතුරු සාර්ථකව එක් කර Form එකට යොදන ලදී!' : 'Sender details saved!',
            'bulkSaved'     => $lang === 'si' ? 'එකවර ඇතුළත් කරන ලදී!' : 'Bulk entries saved!',
            'deletedOk'     => $lang === 'si' ? 'ඉවත් කරන ලදී!' : 'Deleted!',
            'ocrParsed'     => $lang === 'si' ? '✅ OCR මගින් නම, තනතුර සහ ආයතනය ස්වයංක්‍රීයව පිරවීය!' : '✅ OCR extracted Name, Designation & Institute!',
            'ocrParseNone'  => $lang === 'si' ? '⚠️ OCR පෙළෙන් නම/තනතුර/ආයතනය හඳුනාගැනීමට නොහැකි විය.' : '⚠️ Could not auto-detect all 3 fields from OCR.',
            'ocrNA'         => $text['scan_not_available'],
            'useChoose'     => $text['use_choose_file'],
            'ocrNoFile'     => $text['ocr_alert_no_file'],
            'ocrTooLarge'   => $text['ocr_alert_too_large'],
            'ocrProcessing' => $text['ocr_processing'],
            'ocrSuccess'    => $text['ocr_success'],
            'ocrEmpty'      => $text['ocr_empty'],
            'ocrCopyOk'     => $text['ocr_copy_success'],
            'ocrLoadFail'   => $lang === 'si' ? 'OCR library එක load කළ නොහැක.' : 'Could not load OCR library.',
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;

        function $(id) { return document.getElementById(id); }
        function on(id, ev, fn) { var el = $(id); if (el) el.addEventListener(ev, fn); }

        function toast(message, ok) {
            var t = document.createElement('div');
            t.style.cssText = 'position:fixed;top:20px;right:20px;padding:14px 22px;color:#fff;border-radius:10px;font-weight:600;z-index:99999;box-shadow:0 8px 25px rgba(0,0,0,.25);background:' + (ok ? '#10b981' : '#ef4444');
            t.textContent = message;
            document.body.appendChild(t);
            setTimeout(function () { t.style.opacity = '0'; setTimeout(function () { t.remove(); }, 300); }, 3000);
        }

        /* ---------------- Serial number ---------------- */
        function setSerial(num6) {
            var full = 'ENG_' + L.year + '_' + num6;
            if ($('serial_number'))  $('serial_number').value = num6;
            if ($('inline_serial_input')) $('inline_serial_input').value = num6;
            if ($('serialPreview'))  $('serialPreview').textContent = full;
            if ($('full_serial_no')) $('full_serial_no').value = full;
            return full;
        }

        function previewSerial(num6) {
            var full = 'ENG_' + L.year + '_' + num6;
            if ($('inline_serial_input')) $('inline_serial_input').value = num6;
            if ($('serialPreview'))  $('serialPreview').textContent = full;
            if ($('full_serial_no')) $('full_serial_no').value = full;
        }

        function toggleSerialPanel(e) {
            if (e) { e.preventDefault(); e.stopPropagation(); }
            var panel = $('serialSettingsPanel');
            if (!panel) return;
            var open = panel.style.display === 'block';
            panel.style.display = open ? 'none' : 'block';
            if (!open) {
                var inp = $('inline_serial_input'), main = $('serial_number');
                if (inp) { inp.value = (main && main.value) || L.defaultNum; inp.focus(); inp.select(); }
            }
        }

        function applySerial() {
            var inp = $('inline_serial_input');
            if (!inp) return;
            var clean = inp.value.replace(/\D/g, '');
            if (!clean) { alert(L.invalidNum); inp.focus(); return; }
            var padded = clean.padStart(6, '0').slice(-6);
            var full = setSerial(padded);
            var panel = $('serialSettingsPanel');
            if (panel) panel.style.display = 'none';

            fetch('dashboard.php?action=set_start_number&number=' + encodeURIComponent(padded) + '&_t=' + Date.now(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (r) { return r.json(); }).then(function (d) {
                if (d && d.success) toast('✅ ' + full + ' ' + L.updatedOk, true);
            }).catch(function () {});
        }

        /* ---------------- Sender Directory ---------------- */
        function fillSenderFields(inst, name, desig) {
            if ($('sender_institute')) $('sender_institute').value = inst || '';
            if ($('sender_name')) $('sender_name').value = name || '';
            if ($('sender_designation')) $('sender_designation').value = desig || '';
            ['sender_institute', 'sender_name', 'sender_designation'].forEach(function (id) {
                var el = $(id);
                if (el) el.classList.remove('is-invalid');
            });
        }

        function addToDatalist(listId, value) {
            if (!value) return;
            var dl = $(listId);
            if (!dl) return;
            var exists = Array.prototype.some.call(dl.options, function (o) { return o.value === value; });
            if (!exists) {
                var opt = document.createElement('option');
                opt.value = value;
                dl.appendChild(opt);
            }
        }

        function refreshQuickSelect() {
            var sel = $('sender_quick_select');
            if (!sel) return;
            var current = sel.value;
            sel.innerHTML = '';
            var first = document.createElement('option');
            first.value = '';
            first.textContent = '-- තෝරන්න --';
            sel.appendChild(first);
            SENDER_DIRECTORY.forEach(function (sd, idx) {
                var o = document.createElement('option');
                o.value = idx;
                o.setAttribute('data-inst', sd.institute || '');
                o.setAttribute('data-name', sd.person_name || '');
                o.setAttribute('data-desig', sd.designation || '');
                o.textContent = (sd.institute || '') + ' | ' + (sd.person_name || '') + ' | ' + (sd.designation || '');
                sel.appendChild(o);
            });
            sel.value = current;
        }

        function renderDirectoryTable(filterText) {
            var tbody = $('dirTableBody');
            if (!tbody) return;
            var q = (filterText || '').toLowerCase().trim();
            var list = SENDER_DIRECTORY.filter(function (sd) {
                if (!q) return true;
                return ((sd.institute || '') + ' ' + (sd.person_name || '') + ' ' + (sd.designation || '')).toLowerCase().indexOf(q) !== -1;
            });
            if ($('dirCountLabel')) $('dirCountLabel').textContent = list.length;
            tbody.innerHTML = '';
            if (list.length === 0) {
                var trEmpty = document.createElement('tr');
                trEmpty.innerHTML = '<td colspan="4" style="text-align:center;color:#64748b;padding:20px;">දත්ත නැත / No entries</td>';
                tbody.appendChild(trEmpty);
                return;
            }
            list.forEach(function (sd) {
                var tr = document.createElement('tr');
                var td1 = document.createElement('td'); td1.textContent = sd.institute || '';
                var td2 = document.createElement('td'); td2.textContent = sd.person_name || '';
                var td3 = document.createElement('td'); td3.textContent = sd.designation || '';
                var td4 = document.createElement('td');
                td4.style.whiteSpace = 'nowrap';

                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-primary';
                btn.style.cssText = 'padding:5px 9px;font-size:0.75rem;margin-right:4px;';
                btn.textContent = 'තෝරන්න';
                btn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    fillSenderFields(sd.institute, sd.person_name, sd.designation);
                    closeSenderDirModal();
                    toast('✅ තෝරන ලදී!', true);
                });

                var delBtn = document.createElement('button');
                delBtn.type = 'button';
                delBtn.className = 'btn btn-danger';
                delBtn.style.cssText = 'padding:5px 8px;font-size:0.75rem;';
                delBtn.textContent = '🗑️';
                delBtn.addEventListener('click', function (e) {
                    e.stopPropagation();
                    deleteDirectoryEntry(sd.id);
                });

                td4.appendChild(btn);
                td4.appendChild(delBtn);
                tr.appendChild(td1); tr.appendChild(td2); tr.appendChild(td3); tr.appendChild(td4);
                tr.addEventListener('click', function () {
                    fillSenderFields(sd.institute, sd.person_name, sd.designation);
                    closeSenderDirModal();
                    toast('✅ තෝරන ලදී!', true);
                });
                tbody.appendChild(tr);
            });
        }

        function openSenderDirModal() {
            var m = $('senderDirModal');
            if (m) {
                m.classList.add('active');
                if ($('dir_search_input')) $('dir_search_input').value = '';
                renderDirectoryTable('');
            }
        }
        function closeSenderDirModal() {
            var m = $('senderDirModal');
            if (m) m.classList.remove('active');
        }

        function saveNewDirectoryEntry() {
            var inst = ($('dir_new_institute') ? $('dir_new_institute').value.trim() : '');
            var name = ($('dir_new_name') ? $('dir_new_name').value.trim() : '');
            var desig = ($('dir_new_designation') ? $('dir_new_designation').value.trim() : '');

            if (!inst && !name && !desig) { alert(L.fillAll); return; }

            var fd = new FormData();
            fd.append('institute', inst);
            fd.append('person_name', name);
            fd.append('designation', desig);

            fetch('dashboard.php?action=save_sender_entry', {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.success && d.entry) {
                    SENDER_DIRECTORY.unshift(d.entry);
                    addToDatalist('sender_institute_list', d.entry.institute);
                    addToDatalist('sender_name_list', d.entry.person_name);
                    addToDatalist('sender_designation_list', d.entry.designation);
                    refreshQuickSelect();
                    renderDirectoryTable($('dir_search_input') ? $('dir_search_input').value : '');
                    fillSenderFields(d.entry.institute, d.entry.person_name, d.entry.designation);
                    if ($('dir_new_institute')) $('dir_new_institute').value = '';
                    if ($('dir_new_name')) $('dir_new_name').value = '';
                    if ($('dir_new_designation')) $('dir_new_designation').value = '';
                    closeSenderDirModal();
                    toast('✅ ' + L.savedSender, true);
                } else {
                    toast('❌ Save failed', false);
                }
            })
            .catch(function () {
                var entry = { id: Date.now(), institute: inst, person_name: name, designation: desig };
                SENDER_DIRECTORY.unshift(entry);
                addToDatalist('sender_institute_list', inst);
                addToDatalist('sender_name_list', name);
                addToDatalist('sender_designation_list', desig);
                refreshQuickSelect();
                fillSenderFields(inst, name, desig);
                closeSenderDirModal();
                toast('✅ ' + L.savedSender, true);
            });
        }

        function bulkSaveDirectoryEntries() {
            var ta = $('bulk_sender_text');
            if (!ta || !ta.value.trim()) {
                alert('කරුණාකර පේළි ඇතුළත් කරන්න / Please paste lines first.');
                return;
            }
            var fd = new FormData();
            fd.append('bulk_text', ta.value);

            fetch('dashboard.php?action=bulk_save_sender_entries', {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.success) {
                    (d.added || []).forEach(function (entry) {
                        SENDER_DIRECTORY.unshift(entry);
                        addToDatalist('sender_institute_list', entry.institute);
                        addToDatalist('sender_name_list', entry.person_name);
                        addToDatalist('sender_designation_list', entry.designation);
                    });
                    refreshQuickSelect();
                    renderDirectoryTable($('dir_search_input') ? $('dir_search_input').value : '');
                    ta.value = '';
                    toast('✅ ' + d.count + ' ' + L.bulkSaved, true);
                } else {
                    toast('❌ Bulk save failed', false);
                }
            })
            .catch(function () {
                toast('❌ Network error', false);
            });
        }

        function deleteDirectoryEntry(id) {
            if (!confirm('මෙය ඉවත් කිරීමට අවශ්‍යද? / Delete this entry?')) return;
            var fd = new FormData();
            fd.append('id', id);
            fetch('dashboard.php?action=delete_sender_entry', {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.success) {
                    SENDER_DIRECTORY = SENDER_DIRECTORY.filter(function (x) { return String(x.id) !== String(id); });
                    refreshQuickSelect();
                    renderDirectoryTable($('dir_search_input') ? $('dir_search_input').value : '');
                    toast('🗑️ ' + L.deletedOk, true);
                }
            })
            .catch(function () {
                SENDER_DIRECTORY = SENDER_DIRECTORY.filter(function (x) { return String(x.id) !== String(id); });
                refreshQuickSelect();
                renderDirectoryTable('');
            });
        }

        function syncFromDirectoryField(fieldId) {
            var val = ($(fieldId) ? $(fieldId).value.trim() : '');
            if (!val) return;
            var found = SENDER_DIRECTORY.find(function (sd) {
                if (fieldId === 'sender_institute') return (sd.institute || '').trim() === val;
                if (fieldId === 'sender_name') return (sd.person_name || '').trim() === val;
                if (fieldId === 'sender_designation') return (sd.designation || '').trim() === val;
                return false;
            });
            if (found) {
                fillSenderFields(found.institute, found.person_name, found.designation);
            }
        }

        /* ---------------- OCR ---------------- */
        function loadTesseract() {
            return new Promise(function (resolve, reject) {
                if (window.Tesseract) return resolve(window.Tesseract);
                var s = document.createElement('script');
                s.src = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
                s.onload = function () { window.Tesseract ? resolve(window.Tesseract) : reject(new Error('no Tesseract')); };
                s.onerror = function () { reject(new Error('load failed')); };
                document.head.appendChild(s);
            });
        }

        function extractSenderFromOCR(rawText) {
            var text = (rawText || '').replace(/\r/g, '\n');
            var lines = text.split('\n').map(function (l) { return l.trim(); }).filter(function (l) { return l.length > 1; });
            var result = { institute: '', person_name: '', designation: '' };

            var lowerText = text.toLowerCase();
            var bestEntry = null, bestScore = 0;
            SENDER_DIRECTORY.forEach(function (sd) {
                var score = 0;
                if (sd.institute && sd.institute.length > 2 && lowerText.indexOf(sd.institute.toLowerCase()) !== -1) score += 3;
                if (sd.person_name && sd.person_name.length > 2 && lowerText.indexOf(sd.person_name.toLowerCase()) !== -1) score += 2;
                if (sd.designation && sd.designation.length > 2 && lowerText.indexOf(sd.designation.toLowerCase()) !== -1) score += 2;
                if (score > bestScore) { bestScore = score; bestEntry = sd; }
            });
            if (bestEntry && bestScore >= 2) {
                result.institute = bestEntry.institute || '';
                result.person_name = bestEntry.person_name || '';
                result.designation = bestEntry.designation || '';
            }

            var instKeywords = ['දෙපාර්තමේන්තුව', 'සභාව', 'කාර්යාලය', 'ආයතනය', 'පළාත්', 'දිස්ත්‍රික්', 'නගර', 'Department', 'Ministry', 'Council', 'Office', 'Institute'];
            var desigKeywords = ['ලේකම්', 'නිලධාරී', 'අධ්‍යක්ෂ', 'ඉංජිනේරු', 'සහකාර', 'ප්‍රධාන', 'Secretary', 'Director', 'Engineer', 'Officer'];
            var nameKeywords = ['ඉං.', 'මහතා', 'මිය', 'Mr.', 'Mrs.', 'Ms.', 'Eng.'];

            if (!result.institute) {
                for (var i = 0; i < lines.length; i++) {
                    if (instKeywords.some(function (k) { return lines[i].indexOf(k) !== -1; })) { result.institute = lines[i]; break; }
                }
            }
            if (!result.designation) {
                for (var j = 0; j < lines.length; j++) {
                    if (desigKeywords.some(function (k) { return lines[j].indexOf(k) !== -1; }) && lines[j].length <= 60) { result.designation = lines[j]; break; }
                }
            }
            if (!result.person_name) {
                for (var k = 0; k < lines.length; k++) {
                    if (nameKeywords.some(function (kw) { return lines[k].indexOf(kw) !== -1; }) && lines[k] !== result.designation && lines[k].length <= 60) { result.person_name = lines[k]; break; }
                }
            }
            return result;
        }

        function processOCR() {
            var f = $('ocrFile'), status = $('ocrStatus'), result = $('ocrResult'), out = $('ocrText'), btn = $('ocrBtn');
            if (!f || !f.files || !f.files.length) { alert(L.ocrNoFile); return; }
            var file = f.files[0];
            if (file.size > 10 * 1024 * 1024) { alert(L.ocrTooLarge); return; }

            status.style.display = 'block'; status.style.background = '#e0f2fe'; status.style.color = '#0284c7';
            status.textContent = L.ocrProcessing;
            result.style.display = 'none';
            btn.disabled = true;

            loadTesseract().then(function (T) {
                return T.recognize(file, 'eng+sin');
            }).then(function (res) {
                var txt = (res && res.data && res.data.text) ? res.data.text : '';
                out.textContent = txt.trim() === '' ? L.ocrEmpty : txt;
                result.style.display = 'block';

                var extracted = extractSenderFromOCR(txt);
                var filledAny = false;
                if (extracted.institute || extracted.person_name || extracted.designation) {
                    if (extracted.institute && $('sender_institute')) { $('sender_institute').value = extracted.institute; filledAny = true; }
                    if (extracted.person_name && $('sender_name')) { $('sender_name').value = extracted.person_name; filledAny = true; }
                    if (extracted.designation && $('sender_designation')) { $('sender_designation').value = extracted.designation; filledAny = true; }
                }
                if (filledAny) {
                    status.style.background = '#d1fae5'; status.style.color = '#065f46';
                    status.textContent = '✅ ' + L.ocrSuccess + ' — ' + L.ocrParsed;
                    toast(L.ocrParsed, true);
                } else {
                    status.style.background = '#fef3c7'; status.style.color = '#b45309';
                    status.textContent = '✅ ' + L.ocrSuccess + ' — ' + L.ocrParseNone;
                }
            }).catch(function (err) {
                status.style.background = '#fee2e2'; status.style.color = '#991b1b';
                status.textContent = '❌ ' + (err && err.message === 'load failed' ? L.ocrLoadFail : 'Error processing OCR.');
            }).then(function () { btn.disabled = false; });
        }

        function copyOCR() {
            var el = $('ocrText'); if (!el) return;
            var text = el.textContent;
            function done() { alert(L.ocrCopyOk); }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function () { legacyCopy(text); done(); });
            } else { legacyCopy(text); done(); }
        }
        function legacyCopy(text) {
            var ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta);
            ta.select(); try { document.execCommand('copy'); } catch (e) {} ta.remove();
        }

        function quickScan() {
            var s = $('scanStatus'); if (!s) return;
            s.style.display = 'block'; s.style.background = '#fef3c7'; s.style.color = '#b45309';
            s.textContent = '⚠️ ' + L.ocrNA;
            setTimeout(function () { s.appendChild(document.createElement('br')); s.appendChild(document.createTextNode(L.useChoose)); }, 800);
        }

        function validateForm(e) {
            var ok = true;
            var email = $('sender_email'), emailErr = $('emailError');
            if (email) email.classList.remove('is-invalid');
            if (emailErr) emailErr.style.display = 'none';

            ['serial_number', 'sender_name', 'sender_designation', 'sender_institute'].forEach(function (id) {
                var el = $(id);
                if (el && (!el.value || el.value.trim() === '')) { el.classList.add('is-invalid'); ok = false; }
                else if (el) el.classList.remove('is-invalid');
            });
            if (email && email.value.trim() !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
                email.classList.add('is-invalid'); if (emailErr) emailErr.style.display = 'block'; ok = false;
            }
            if (!ok) { e.preventDefault(); alert(L.fillAll); }
        }

        function init() {
            var recDate = document.querySelector('input[name="received_date"]');
            if (recDate && !recDate.value) recDate.value = new Date().toISOString().split('T')[0];

            on('serialGearBtn', 'click', toggleSerialPanel);
            on('serialPreview', 'click', toggleSerialPanel);
            on('serialApplyBtn', 'click', applySerial);
            on('serialCloseBtn', 'click', toggleSerialPanel);
            var inline = $('inline_serial_input');
            if (inline) {
                inline.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); applySerial(); } });
                inline.addEventListener('input', function () { this.value = this.value.replace(/\D/g, '').slice(0, 6); });
            }
            var main = $('serial_number');
            if (main) main.addEventListener('input', function () {
                this.value = this.value.replace(/\D/g, '').slice(0, 6);
                previewSerial(this.value.padStart(6, '0'));
            });

            on('sender_quick_select', 'change', function () {
                if (this.value === '') return;
                var opt = this.options[this.selectedIndex];
                fillSenderFields(opt.getAttribute('data-inst'), opt.getAttribute('data-name'), opt.getAttribute('data-desig'));
                toast('✅ එවන්නාගේ තොරතුරු පිරවීය!', true);
            });

            on('openSenderDirBtn', 'click', openSenderDirModal);
            on('addNameBtn', 'click', openSenderDirModal);
            on('addDesigBtn', 'click', openSenderDirModal);
            on('addInstBtn', 'click', openSenderDirModal);
            on('closeSenderDirBtn', 'click', closeSenderDirModal);
            on('closeSenderDirBtn2', 'click', closeSenderDirModal);
            on('saveNewDirBtn', 'click', saveNewDirectoryEntry);
            on('bulkSaveDirBtn', 'click', bulkSaveDirectoryEntries);

            var dirSearch = $('dir_search_input');
            if (dirSearch) dirSearch.addEventListener('input', function () { renderDirectoryTable(this.value); });

            ['sender_institute', 'sender_name', 'sender_designation'].forEach(function (id) {
                var el = $(id);
                if (el) {
                    el.addEventListener('change', function () { syncFromDirectoryField(id); });
                    el.addEventListener('blur', function () { syncFromDirectoryField(id); });
                }
            });

            var lf = $('letter_file');
            if (lf) lf.addEventListener('change', function (e) {
                var file = e.target.files[0]; if (!file) return;
                if (file.size > 5 * 1024 * 1024) { alert(L.fileTooBig); e.target.value = ''; return; }
                $('fileName').textContent = '✅ ' + file.name + ' (' + (file.size / 1024).toFixed(2) + ' KB)';
                $('filePreview').style.display = 'block';
            });

            var form = $('letterForm');
            if (form) {
                form.addEventListener('submit', validateForm);
                form.addEventListener('reset', function () {
                    setTimeout(function () {
                        setSerial(L.defaultNum);
                        var fp = $('filePreview'); if (fp) fp.style.display = 'none';
                        if ($('sender_quick_select')) $('sender_quick_select').value = '';
                    }, 10);
                });
            }

            on('scanBtn', 'click', quickScan);
            on('ocrBtn', 'click', processOCR);
            on('ocrCopyBtn', 'click', copyOCR);
            on('exitBtn', 'click', function () { window.location.href = 'logout.php'; });

            renderDirectoryTable('');
        }

        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
        else init();
    })();
    </script>
</body>
</html>