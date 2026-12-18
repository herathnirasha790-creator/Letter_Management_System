<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
date_default_timezone_set('Asia/Colombo');

// Temporarily hardcode user ID until login is fully implemented
$added_by = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : 1; 

require_once '../config/database.php';

// ==========================================
// 🔧 AUTO GENERATE SERIAL NUMBER FUNCTION
// Format: ENG_2026_013292
// ==========================================
function getStartSerialNumber($conn, $default = 13292) {
    if (isset($_SESSION['custom_start_number']) && is_numeric($_SESSION['custom_start_number'])) {
        return (int)$_SESSION['custom_start_number'];
    }
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'start_serial_number' LIMIT 1");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        if ($val && is_numeric($val)) {
            return (int)$val;
        }
    } catch (Exception $e) {}
    return $default;
}

function getNextSerialNumber($conn, $currentYear, $start_number = 13292) {
    $max_number = 0;
    
    try {
        // serial_no පමණක් පරීක්ෂා කිරීම (letter_no වල අඩංගු බාහිර ලිපි අංක බලපෑම් නොකිරීමට)
        $stmt = $conn->prepare("
            SELECT serial_no 
            FROM letters 
            WHERE serial_no IS NOT NULL AND serial_no != ''
        ");
        $stmt->execute();
        $allLetters = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $allLetters = [];
    }
    
    foreach ($allLetters as $letter) {
        $ref = trim($letter['serial_no'] ?? '');
        if (empty($ref)) continue;
        
        // Pattern 1: ENG_2026_013292 → extract 013292
        if (preg_match('/ENG[_\-\/]' . $currentYear . '[_\-\/](\d+)/i', $ref, $m)) {
            $num = intval($m[1]);
            if ($num >= $start_number && $num > $max_number) $max_number = $num;
            continue;
        }
        
        // Pattern 2: Pure number like 013292 or 13292
        if (preg_match('/^(\d{5,6})$/', $ref, $m)) {
            $num = intval($m[1]);
            if ($num >= $start_number && $num > $max_number) $max_number = $num;
            continue;
        }
    }
    
    // Calculate next number
    if ($max_number >= $start_number) {
        $next_number = $max_number + 1;
    } else {
        $next_number = $start_number;
    }
    
    // Format with 6 digits: 013292
    $padded_number = str_pad($next_number, 6, '0', STR_PAD_LEFT);
    
    // Full serial: ENG_2026_013292
    $full_serial = 'ENG_' . $currentYear . '_' . $padded_number;
    
    return [
        'next_number' => $next_number,
        'padded' => $padded_number,
        'full_serial' => $full_serial,
        'max_found' => $max_number
    ];
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $db = new Database();
    $conn = $db->getConnection();

    if ($conn) {
        // ==========================================
        // 🔧 SERIAL NUMBER GENERATION
        // ==========================================
        $currentYear = date('Y');
        
        $start_number = getStartSerialNumber($conn, 13292);
        $serialData = getNextSerialNumber($conn, $currentYear, $start_number);
        $auto_full_serial = $serialData['full_serial'];    // "ENG_2026_013292"
        $auto_padded = $serialData['padded'];              // "013292"
        
        // User ගෙන් එන values
        $posted_serial = trim($_POST['serial_number'] ?? $_POST['serial_no'] ?? '');
        $posted_full = trim($_POST['full_serial_no'] ?? '');
        $letter_no_input = trim($_POST['letter_no'] ?? '');
        
        // ==========================================
        // 🔧 DECIDE SERIAL NUMBER
        // ==========================================
        // Priority:
        // 1. full_serial_no (hidden field) → "ENG_2026_013292"
        // 2. serial_number (6 digits) → "013292" → convert to "ENG_2026_013292"
        // 3. Auto-generate → "ENG_2026_013292"
        
        if (!empty($posted_full) && preg_match('/^ENG[_\-\/]\d{4}[_\-\/]\d+$/i', $posted_full)) {
            // Hidden field එකේ සම්පූර්ණ අංකය තියෙනවා
            $serial_no = $posted_full;
        } elseif (!empty($posted_serial)) {
            // 6 ඉලක්කම් අංකය → "ENG_2026_013292"
            $clean_num = preg_replace('/\D/', '', $posted_serial);
            if (!empty($clean_num)) {
                $padded = str_pad($clean_num, 6, '0', STR_PAD_LEFT);
                $serial_no = 'ENG_' . $currentYear . '_' . $padded;
            } else {
                $serial_no = $auto_full_serial;
            }
        } else {
            // Auto-generate
            $serial_no = $auto_full_serial;
        }
        
        // ==========================================
        // 🔧 DECIDE LETTER_NO
        // ==========================================
        // අතින් ටයිප් කළ අංකය හෝ හිස් නම් serial number එකම letter_no එකට දාන්න
        if (!empty($letter_no_input)) {
            $letter_no = $letter_no_input;
        } else {
            $letter_no = $serial_no;  // "ENG_2026_013292"
        }

        $sent_date = $_POST['sent_date'];
        $received_date = $_POST['received_date'];
        $sender_name = $_POST['sender_name'];
        $sender_designation = $_POST['sender_designation'];
        $sender_institute = $_POST['sender_institute'];
        $subject = $_POST['subject'];
        $mail_type = $_POST['mail_type']; // 'normal' හෝ 'registered'
        
        // ==========================================
        // 🔧 DUPLICATE CHECK
        // ==========================================
        $checkStmt = $conn->prepare("SELECT id FROM letters WHERE serial_no = :serial_no LIMIT 1");
        $checkStmt->execute([':serial_no' => $serial_no]);
        $existingLetter = $checkStmt->fetch(PDO::FETCH_ASSOC);

        try {
            if ($existingLetter) {
                // Update existing
                $new_letter_id = (int)$existingLetter['id'];
                $sql = "UPDATE letters SET 
                        serial_no = :serial_no,
                        letter_no = :letter_no,
                        sent_date = :sent_date, 
                        received_date = :received_date, 
                        sender_name = :sender_name, 
                        sender_designation = :sender_designation, 
                        sender_institute = :sender_institute, 
                        subject = :subject, 
                        mail_type = :mail_type, 
                        added_by = :added_by, 
                        status = 'unresolved' 
                        WHERE id = :id";
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    ':serial_no' => $serial_no,
                    ':letter_no' => $letter_no,
                    ':sent_date' => $sent_date,
                    ':received_date' => $received_date,
                    ':sender_name' => $sender_name,
                    ':sender_designation' => $sender_designation,
                    ':sender_institute' => $sender_institute,
                    ':subject' => $subject,
                    ':mail_type' => $mail_type,
                    ':added_by' => $added_by,
                    ':id' => $new_letter_id
                ]);
            } else {
                // Insert new
                $sql = "INSERT INTO letters (serial_no, letter_no, sent_date, received_date, sender_name, sender_designation, sender_institute, subject, mail_type, added_by, status) 
                        VALUES (:serial_no, :letter_no, :sent_date, :received_date, :sender_name, :sender_designation, :sender_institute, :subject, :mail_type, :added_by, 'unresolved')";
                $stmt = $conn->prepare($sql);
                $stmt->execute([
                    ':serial_no' => $serial_no,
                    ':letter_no' => $letter_no,
                    ':sent_date' => $sent_date,
                    ':received_date' => $received_date,
                    ':sender_name' => $sender_name,
                    ':sender_designation' => $sender_designation,
                    ':sender_institute' => $sender_institute,
                    ':subject' => $subject,
                    ':mail_type' => $mail_type,
                    ':added_by' => $added_by
                ]);
                $new_letter_id = (int)$conn->lastInsertId();
            }

            // Store in Session so primary and secondary assign pages can auto-fill this letter
            $_SESSION['last_letter_id'] = $new_letter_id;
            $_SESSION['last_serial_no'] = $serial_no;
            $_SESSION['last_letter_no'] = $letter_no;

            // ==========================================
            // 1. Primary Assignments
            // ==========================================
            try {
                $checkPa = $conn->prepare("SELECT id FROM primary_assignments WHERE letter_id = :letter_id LIMIT 1");
                $checkPa->execute([':letter_id' => $new_letter_id]);
                $existingPa = $checkPa->fetch(PDO::FETCH_ASSOC);

                if ($existingPa) {
                    $sqlPa = "UPDATE primary_assignments SET 
                              serial_no = :serial_no,
                              letter_no = :letter_no,
                              received_date = :received_date, 
                              subject = :subject, 
                              sender_name = :sender_name, 
                              sender_designation = :sender_designation, 
                              sender_institute = :sender_institute, 
                              mail_type = :mail_type 
                              WHERE id = :id";
                    $stmtPa = $conn->prepare($sqlPa);
                    $stmtPa->execute([
                        ':serial_no' => $serial_no,
                        ':letter_no' => $letter_no,
                        ':received_date' => $received_date,
                        ':subject' => $subject,
                        ':sender_name' => $sender_name,
                        ':sender_designation' => $sender_designation,
                        ':sender_institute' => $sender_institute,
                        ':mail_type' => $mail_type,
                        ':id' => $existingPa['id']
                    ]);
                } else {
                    $sqlPa = "INSERT INTO primary_assignments 
                              (letter_id, serial_no, letter_no, received_date, subject, sender_name, sender_designation, sender_institute, mail_type) 
                              VALUES 
                              (:letter_id, :serial_no, :letter_no, :received_date, :subject, :sender_name, :sender_designation, :sender_institute, :mail_type)";
                    $stmtPa = $conn->prepare($sqlPa);
                    $stmtPa->execute([
                        ':letter_id' => $new_letter_id,
                        ':serial_no' => $serial_no,
                        ':letter_no' => $letter_no,
                        ':received_date' => $received_date,
                        ':subject' => $subject,
                        ':sender_name' => $sender_name,
                        ':sender_designation' => $sender_designation,
                        ':sender_institute' => $sender_institute,
                        ':mail_type' => $mail_type
                    ]);
                }
            } catch (Exception $ePa) {
                // Ignore if exists
            }

            // ==========================================
            // 2. Secondary Assignments
            // ==========================================
            try {
                $sender_details = trim("$sender_name - $sender_designation - $sender_institute");
                $checkSa = $conn->prepare("SELECT id FROM secondary_assignments WHERE letter_id = :letter_id LIMIT 1");
                $checkSa->execute([':letter_id' => $new_letter_id]);
                $existingSa = $checkSa->fetch(PDO::FETCH_ASSOC);

                if ($existingSa) {
                    $sqlSa = "UPDATE secondary_assignments SET 
                              serial_no = :serial_no,
                              letter_no = :letter_no,
                              subject = :subject, 
                              sender_details = :sender_details 
                              WHERE id = :id";
                    $stmtSa = $conn->prepare($sqlSa);
                    $stmtSa->execute([
                        ':serial_no' => $serial_no,
                        ':letter_no' => $letter_no,
                        ':subject' => $subject,
                        ':sender_details' => $sender_details,
                        ':id' => $existingSa['id']
                    ]);
                } else {
                    $sqlSa = "INSERT INTO secondary_assignments 
                              (letter_id, serial_no, letter_no, subject, sender_details) 
                              VALUES 
                              (:letter_id, :serial_no, :letter_no, :subject, :sender_details)";
                    $stmtSa = $conn->prepare($sqlSa);
                    $stmtSa->execute([
                        ':letter_id' => $new_letter_id,
                        ':serial_no' => $serial_no,
                        ':letter_no' => $letter_no,
                        ':subject' => $subject,
                        ':sender_details' => $sender_details
                    ]);
                }
            } catch (Exception $eSa) {
                // Ignore if exists
            }
            
            // ==========================================
            // 🔧 REDIRECT: Dashboard එකට යන්න
            // ==========================================
            // ලිපිය සාර්ථකව ඇතුලත් වුණා කියන පණිවිඩය පෙන්නන්න dashboard එකට යනවා
            header("Location: dashboard.php?added=1&serial=" . urlencode($serial_no));
            exit();
            
        } catch(PDOException $e) {
            die("Error inserting data: " . $e->getMessage());
        }
    }
}
?>