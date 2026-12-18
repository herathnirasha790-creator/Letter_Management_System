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

$host = 'localhost'; $dbname = 'engineering_db'; $username = 'root'; $password = '';
try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) { die("Database Error: " . $e->getMessage()); }

$lang = $_GET['lang'] ?? $_SESSION['lang'] ?? 'si';
$_SESSION['lang'] = $lang;

$t = [
    'en' => [
        'system_name' => 'Engineering Department - Scanned Letters Hub',
        'dept_name' => 'Engineering Department',
        'login_as' => 'Login as : Admin',
        'title_page' => 'Scanned Letters Hub',
        'upload_title' => 'Upload Scanned Letter',
        'search_title' => 'Search Scanned Letters',
        'serial_or_letter' => 'Serial Number / Letter No:',
        'serial_placeholder' => 'e.g. ENG_2026_001',
        'choose_file' => 'Choose Scanned File (PDF / JPG / PNG):',
        'btn_upload' => 'Save to Database',
        'search_placeholder' => 'Enter serial number or letter number...',
        'btn_search' => 'Search',
        'exit_btn' => 'Back to Dashboard',
        'switch_lang' => 'සිංහල',
        'menu_scan_letter' => 'Scan Letters',
        'date_uploaded' => 'Uploaded Date',
        'no_results' => 'No image found for this letter number.',
        'view_details' => 'View Letter Details',
        'popup_title' => 'Letter Details',
        'lbl_serial' => 'Serial Number',
        'lbl_letter_no' => 'Letter Number',
        'lbl_institute' => 'Sender Institute',
        'lbl_sender' => 'Sender',
        'lbl_designation' => 'Designation',
        'lbl_address' => 'Address',
        'lbl_receiver' => 'Receiver (Assigned To)',
        'lbl_sent_date' => 'Letter Date',
        'lbl_received_date' => 'Received Date',
        'lbl_subject' => 'Subject',
        'lbl_mail_type' => 'Mail Type',
        'lbl_status' => 'Status',
        'lbl_scan' => 'Scanned Copy',
        'letter_not_found' => 'No registered letter was found in the system for this number. Only the scanned copy is available.',
        'open_new_tab' => 'Open in new tab',
        'close' => 'Close',
        'click_hint' => 'Click the image to see the letter details'
    ],
    'si' => [
        'system_name' => 'ඉංජිනේරු දෙපාර්තමේන්තුව - Scan කළ ලිපි',
        'dept_name' => 'ඉංජිනේරු දෙපාර්තමේන්තුව',
        'login_as' => 'පිවිසුම : Admin',
        'title_page' => 'Scan කළ ලිපි (Hub)',
        'upload_title' => 'ලිපිය Scan කර උඩුගත කරන්න (Upload)',
        'search_title' => 'Scan කළ ලිපි සොයන්න (Search)',
        'serial_or_letter' => 'අනුක්‍රමික අංකය / ලිපි අංකය (Serial Number / Letter No):',
        'serial_placeholder' => 'උදා: ENG_2026_001',
        'choose_file' => 'Scan කරපු ෆයිල් එක තෝරන්න (PDF / JPG / PNG):',
        'btn_upload' => 'දත්ත ගබඩාවට එකතු කරන්න',
        'search_placeholder' => 'අනුක්‍රමික අංකය හෝ ලිපි අංකය ඇතුළත් කරන්න...',
        'btn_search' => 'සොයන්න',
        'exit_btn' => 'ප්‍රධාන පිටුවට',
        'switch_lang' => 'English',
        'menu_scan_letter' => 'Scan කළ ලිපි',
        'date_uploaded' => 'එකතු කළ දිනය',
        'no_results' => 'මෙම ලිපි අංකයට අදාළ රූපයක් හමු නොවීය.',
        'view_details' => 'ලිපියේ විස්තර බලන්න',
        'popup_title' => 'ලිපියේ විස්තර',
        'lbl_serial' => 'අනුක්‍රමික අංකය',
        'lbl_letter_no' => 'ලිපි අංකය',
        'lbl_institute' => 'එවූ ආයතනය',
        'lbl_sender' => 'එවූ අය',
        'lbl_designation' => 'තනතුර',
        'lbl_address' => 'ලිපිනය',
        'lbl_receiver' => 'ලබන්නා (පවරා ඇති නිලධාරී)',
        'lbl_sent_date' => 'ලිපියේ දිනය',
        'lbl_received_date' => 'ලැබුණු දිනය',
        'lbl_subject' => 'විෂය',
        'lbl_mail_type' => 'තැපැල් වර්ගය',
        'lbl_status' => 'තත්ත්වය',
        'lbl_scan' => 'Scan කළ පිටපත',
        'letter_not_found' => 'මෙම අංකයට අදාළ ලියාපදිංචි ලිපියක් පද්ධතියේ හමු නොවීය. Scan කළ පිටපත පමණක් පවතී.',
        'open_new_tab' => 'නව ටැබ් එකක විවෘත කරන්න',
        'close' => 'වසන්න',
        'click_hint' => 'ලිපියේ විස්තර බැලීමට රූපය මත ක්ලික් කරන්න'
    ]
];

$text = $t[$lang];
$opposite_lang = $lang === 'si' ? 'en' : 'si';

// ==========================================
// 1. අප්ලෝඩ් කරන කොටස (Upload Logic)
// ==========================================
$upload_message = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['upload_scan'])) {
    $letter_no = trim($_POST['letter_no']);
    
    if (isset($_FILES['scan_file']) && $_FILES['scan_file']['error'] == 0) {
        $fileTmpPath = $_FILES['scan_file']['tmp_name'];
        $fileName = $_FILES['scan_file']['name'];
        $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'pdf'];

        if (in_array($fileExtension, $allowedExtensions)) {
            $image_data = file_get_contents($fileTmpPath);
            
            try {
                $stmt = $pdo->prepare("INSERT INTO letter_images (letter_no, image_data, image_type) VALUES (?, ?, ?)");
                $stmt->bindParam(1, $letter_no);
                $stmt->bindParam(2, $image_data, PDO::PARAM_LOB);
                $stmt->bindParam(3, $fileExtension);
                $stmt->execute();
                
                $upload_message = "<div style='color:#065f46; font-weight:600; padding: 14px 18px; background: #d1fae5; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #10b981;'>✅ ලිපිය සාර්ථකව දත්ත ගබඩාවට එකතු කරන ලදී!</div>";
            } catch (PDOException $e) {
                $upload_message = "<div style='color:#991b1b; padding: 14px 18px; background: #fee2e2; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #ef4444;'>දෝෂයක්: " . htmlspecialchars($e->getMessage()) . "</div>";
            }
        } else {
            $upload_message = "<div style='color:#991b1b; padding: 14px 18px; background: #fee2e2; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #ef4444;'>අවසර ලබා දී ඇත්තේ JPG, PNG, PDF ෆයිල් පමණි.</div>";
        }
    } else {
        $upload_message = "<div style='color:#991b1b; padding: 14px 18px; background: #fee2e2; border-radius: 8px; margin-bottom: 20px; border-left: 4px solid #ef4444;'>කරුණාකර ෆයිල් එකක් තෝරන්න.</div>";
    }
}

// ==========================================
// 2. සර්ච් කරන කොටස (Search Logic)
// ==========================================
$search_letter = '';
$results = [];
if (isset($_GET['search_letter']) && trim($_GET['search_letter']) !== '') {
    $search_letter = trim($_GET['search_letter']);
    $stmt = $pdo->prepare("SELECT id, letter_no, image_type, uploaded_at FROM letter_images WHERE letter_no LIKE ? ORDER BY id DESC");
    $stmt->execute(['%' . $search_letter . '%']);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ==========================================
// 3. Scan කළ රූපයට අදාළ ලිපියේ විස්තර (Popup එකට)
// ==========================================
$letterMap = [];
foreach ($results as $r) {
    $no = $r['letter_no'];
    $L = null;
    try {
        $st = $pdo->prepare("SELECT * FROM letters WHERE serial_no = ? OR letter_no = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$no, $no]);
        $L = $st->fetch(PDO::FETCH_ASSOC);

        // exact match නැත්නම් අවසාන ඉලක්කම් වලින් සොයන්න (e.g. 012533)
        if (!$L && preg_match('/(\d{4,})$/', $no, $m)) {
            $st = $pdo->prepare("SELECT * FROM letters WHERE serial_no LIKE ? OR letter_no = ? ORDER BY id DESC LIMIT 1");
            $st->execute(['%' . $m[1], $m[1]]);
            $L = $st->fetch(PDO::FETCH_ASSOC);
        }

        if ($L) {
            // Receiver = පවරා ඇති නිලධාරී / අංශ ප්‍රධානී
            $receiver = trim((string)($L['assigned_officer'] ?? ''));
            if ($receiver === '') { $receiver = trim((string)($L['primary_section'] ?? '')); }
            if ($receiver === '') {
                $q = $pdo->prepare("SELECT section_head FROM primary_assignments WHERE letter_id = ? ORDER BY id DESC LIMIT 1");
                $q->execute([$L['id']]);
                $receiver = trim((string)$q->fetchColumn());
            }
            $d = function ($v) { return ($v && substr($v, 0, 4) !== '0000') ? $v : ''; };
            $letterMap[$r['id']] = [
                'serial_no'          => $L['serial_no'] ?? '',
                'letter_no'          => $L['letter_no'] ?? '',
                'sender_institute'   => $L['sender_institute'] ?? '',
                'sender_name'        => $L['sender_name'] ?? '',
                'sender_designation' => $L['sender_designation'] ?? '',
                'sender_address'     => $L['sender_address'] ?? '',
                'receiver'           => $receiver,
                'sent_date'          => $d($L['sent_date'] ?? ''),
                'received_date'      => $d($L['received_date'] ?? ''),
                'subject'            => $L['subject'] ?? '',
                'mail_type'          => $L['mail_type'] ?? '',
                'status'             => $L['status'] ?? '',
            ];
        }
    } catch (PDOException $e) { /* විස්තර නැතිව රූපය පමණක් පෙන්වයි */ }
    if (!isset($letterMap[$r['id']])) { $letterMap[$r['id']] = null; }
}
?>
<!DOCTYPE html>
<html lang="<?= $lang ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($text['title_page']) ?> - <?= htmlspecialchars($text['dept_name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Sinhala:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="css/sidebar.css">
    
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', 'Noto Sans Sinhala', sans-serif; }
        
        body { 
            background: #f0f4f8; 
            min-height: 100vh; 
            display: flex; 
            overflow-x: hidden; 
        }
        
        /* ============ MAIN CONTENT LAYOUT ============ */
        .main-content {
            flex: 1;
            margin-left: 270px;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            min-width: 0;
            overflow-x: hidden;
        }

        .topbar {
            background: #fff;
            padding: 16px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: 0 2px 12px rgba(10, 31, 61, 0.06);
            position: sticky;
            top: 0;
            z-index: 50;
        }

        .topbar h2 {
            color: #0a1f3d;
            font-size: 1.3rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .topbar h2::before {
            content: '';
            width: 4px;
            height: 22px;
            background: linear-gradient(180deg, #d4af37, #b8941f);
            border-radius: 2px;
        }

        .lang-switch a {
            text-decoration: none;
            color: #1e4d7b;
            font-weight: 600;
            font-size: 0.88rem;
            padding: 6px 14px;
            background: #f0f4f8;
            border-radius: 20px;
            transition: 0.2s;
            border: 1px solid #cbd5e1;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .lang-switch a:hover {
            background: #1e4d7b;
            color: #fff;
            border-color: #1e4d7b;
        }

        .content-area {
            padding: 25px 30px;
            flex: 1;
        }
        
        .container { 
            max-width: 1100px; 
            margin: 0 auto; 
            width: 100%; 
        }
        
        .card { 
            background: #fff; 
            padding: 26px 30px; 
            border-radius: 16px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.06); 
            margin-bottom: 25px; 
            border: 1px solid #e2e8f0; 
        }

        .card-header { 
            font-size: 1.15rem; 
            font-weight: 700; 
            color: #0a1f3d; 
            border-bottom: 2px solid #d4af37; 
            padding-bottom: 12px; 
            margin-bottom: 22px; 
            display: flex; 
            align-items: center; 
            justify-content: space-between; 
        }
        
        .form-group { margin-bottom: 18px; display: flex; flex-direction: column;}
        label { display: block; font-weight: 600; margin-bottom: 8px; color: #1e4d7b; font-size: 0.92rem;}
        input[type="text"], input[type="file"] { 
            width: 100%; 
            padding: 12px 14px; 
            border: 2px solid #cbd5e1; 
            border-radius: 8px; 
            font-size: 0.95rem; 
            box-sizing: border-box;
            transition: 0.2s;
        }
        input[type="text"]:focus, input[type="file"]:focus {
            outline: none;
            border-color: #1e4d7b;
            box-shadow: 0 0 0 3px rgba(30, 77, 123, 0.15);
        }
        
        .btn { 
            padding: 12px 25px; 
            background: linear-gradient(135deg, #0a1f3d, #1e4d7b); 
            color: #fff; 
            border: none; 
            border-radius: 8px; 
            font-weight: 700; 
            cursor: pointer; 
            width: 100%; 
            font-size: 0.98rem; 
            transition: 0.3s; 
            text-decoration: none; 
            display: inline-block; 
            text-align: center;
            box-shadow: 0 4px 12px rgba(10, 31, 61, 0.2);
        }
        .btn:hover { 
            background: linear-gradient(135deg, #1e4d7b, #2c6fb5); 
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(10, 31, 61, 0.25);
        }
        
        .btn-exit { 
            background: linear-gradient(135deg, #ef4444, #dc2626); 
            width: auto; 
            padding: 7px 16px; 
            font-size: 0.85rem; 
            display: inline-flex; 
            align-items: center; 
            gap: 6px; 
            box-shadow: 0 4px 10px rgba(239, 68, 68, 0.3);
            border-radius: 6px;
        }
        .btn-exit:hover { 
            background: #b91c1c; 
            transform: translateY(-1px); 
            box-shadow: 0 6px 14px rgba(239, 68, 68, 0.4);
        }
        
        .search-box { display: flex; gap: 12px; margin-bottom: 20px; }
        .search-box input { flex: 1; }
        .search-box button { width: auto; padding: 12px 32px; white-space: nowrap; }
        
        .image-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; }
        .image-card { border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; text-align: center; background: #f8fafc; box-shadow: 0 2px 8px rgba(0,0,0,0.04); }
        .image-card h4 { margin-bottom: 15px; color: #1e4d7b; font-size: 1.05rem; font-weight: 700; line-height: 1.4; }
        .image-card img { max-width: 100%; max-height: 500px; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); border: 1px solid #cbd5e1; }
        .image-card iframe { width: 100%; height: 500px; border: 1px solid #cbd5e1; border-radius: 8px; }
        
        .no-data { text-align: center; color: #6b7c8f; padding: 25px; font-style: italic; background: #f8fafc; border-radius: 8px; border: 1px dashed #cbd5e1; }

        /* ============ LETTER DETAILS POPUP ============ */
        .image-card img { cursor: zoom-in; transition: transform .2s, box-shadow .2s; }
        .image-card img:hover { transform: scale(1.01); box-shadow: 0 8px 22px rgba(10,31,61,.25); }
        .click-hint { font-size: .8rem; color: #64748b; margin-bottom: 12px; }
        .btn-details { margin-top: 14px; width: 100%; padding: 10px 16px; font-size: .92rem; }
        .pdf-wrap { position: relative; }

        .modal-overlay { position: fixed; inset: 0; background: rgba(10,31,61,.65); backdrop-filter: blur(3px);
            display: none; align-items: center; justify-content: center; z-index: 1000; padding: 20px; }
        .modal-overlay.open { display: flex; animation: fadeIn .2s ease; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        .modal-box { background: #fff; border-radius: 18px; width: 100%; max-width: 1150px; max-height: 92vh;
            display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 25px 60px rgba(0,0,0,.4); }
        .modal-head { display: flex; justify-content: space-between; align-items: center; padding: 16px 24px;
            background: linear-gradient(135deg, #0a1f3d, #1e4d7b); color: #fff; }
        .modal-head h3 { font-size: 1.15rem; font-weight: 700; }
        .modal-close { background: rgba(255,255,255,.15); border: none; color: #fff; font-size: 1.3rem; width: 36px; height: 36px;
            border-radius: 50%; cursor: pointer; transition: .2s; }
        .modal-close:hover { background: #ef4444; }
        .modal-body { display: grid; grid-template-columns: 1.15fr 1fr; gap: 0; overflow: hidden; min-height: 0; }
        .modal-preview { background: #eef2f7; padding: 18px; overflow: auto; display: flex; flex-direction: column; align-items: center; gap: 12px; }
        .modal-preview img { max-width: 100%; border-radius: 8px; border: 1px solid #cbd5e1; box-shadow: 0 4px 12px rgba(0,0,0,.12); }
        .modal-preview iframe { width: 100%; height: 70vh; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; }
        .modal-preview a.open-tab { font-size: .85rem; color: #1e4d7b; font-weight: 600; text-decoration: none; }
        .modal-preview a.open-tab:hover { text-decoration: underline; }
        .modal-details { padding: 22px 26px; overflow-y: auto; }
        .detail-row { padding: 11px 0; border-bottom: 1px solid #e8edf3; }
        .detail-row:last-child { border-bottom: none; }
        .detail-row .dl { font-size: .78rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .4px; margin-bottom: 3px; }
        .detail-row .dv { font-size: 1.02rem; font-weight: 600; color: #0a1f3d; word-break: break-word; white-space: pre-line; }
        .detail-row.hl .dv { color: #1e4d7b; font-size: 1.1rem; }
        .detail-empty { color: #94a3b8; font-weight: 400; font-style: italic; }
        .not-found-note { background: #fff7ed; border-left: 4px solid #f59e0b; color: #92400e; padding: 14px 16px; border-radius: 8px; font-weight: 600; }
        @media (max-width: 860px) { .modal-body { grid-template-columns: 1fr; overflow-y: auto; } .modal-preview iframe { height: 50vh; } }
    </style>
</head>
<body>

    <!-- ============ NOTIFICATION BELL ============ -->
    <?php include 'notification_bell.php'; ?>

    <!-- ============ COMPACT NO-SCROLL SIDEBAR ============ -->
    <?php include 'sidebar.php'; ?>

    <!-- ============ MAIN CONTENT ============ -->
    <div class="main-content">
        
        <!-- Topbar -->
        <div class="topbar">
            <h2>📷 <?= htmlspecialchars($text['title_page']) ?></h2>
            <div class="lang-switch">
                <a href="?lang=<?= $opposite_lang ?>">🌐 <?= htmlspecialchars($t[$opposite_lang]['switch_lang']) ?></a>
            </div>
        </div>

        <!-- Content Area -->
        <div class="content-area">
            <div class="container">
                
                <!-- ========================================== -->
                <!-- කොටස 1: ලිපිය Scan කර උඩුගත කරන්න -->
                <!-- ========================================== -->
                <div class="card">
                    <div class="card-header">
                        <span>📄 <?= htmlspecialchars($text['upload_title']) ?></span>
                        <a href="dashboard.php" class="btn btn-exit">🚪 <?= htmlspecialchars($text['exit_btn']) ?></a>
                    </div>
                    
                    <?= $upload_message ?>

                    <form method="POST" enctype="multipart/form-data">
                        <div class="form-group">
                            <label><?= htmlspecialchars($text['serial_or_letter']) ?></label>
                            <input type="text" name="letter_no" placeholder="<?= htmlspecialchars($text['serial_placeholder']) ?>" required>
                        </div>

                        <div class="form-group">
                            <label><?= htmlspecialchars($text['choose_file']) ?></label>
                            <input type="file" name="scan_file" accept=".jpg,.jpeg,.png,.pdf" required>
                        </div>

                        <button type="submit" name="upload_scan" class="btn">💾 <?= htmlspecialchars($text['btn_upload']) ?></button>
                    </form>
                </div>

                <!-- ========================================== -->
                <!-- කොටස 2: Scan කළ ලිපි සොයන්න -->
                <!-- ========================================== -->
                <div class="card">
                    <div class="card-header">
                        <span>🔍 <?= htmlspecialchars($text['search_title']) ?></span>
                        <a href="dashboard.php" class="btn btn-exit">🚪 <?= htmlspecialchars($text['exit_btn']) ?></a>
                    </div>
                    
                    <form method="GET" class="search-box">
                        <input type="text" name="search_letter" value="<?= htmlspecialchars($search_letter) ?>" placeholder="<?= htmlspecialchars($text['search_placeholder']) ?>">
                        <button type="submit" class="btn">🔍 <?= htmlspecialchars($text['btn_search']) ?></button>
                    </form>

                    <?php if ($search_letter !== ''): ?>
                        <div class="image-grid">
                            <?php if (count($results) > 0): ?>
                                <?php foreach ($results as $row): ?>
                                    <div class="image-card">
                                        <h4><?= htmlspecialchars($text['serial_or_letter']) ?> <?= htmlspecialchars($row['letter_no']) ?> <br><small style="font-size:0.8rem; color:#64748b; font-weight:normal;">(<?= htmlspecialchars($text['date_uploaded']) ?>: <?= $row['uploaded_at'] ?>)</small></h4>
                                        <div class="click-hint">👆 <?= htmlspecialchars($text['click_hint']) ?></div>

                                        <?php if ($row['image_type'] == 'pdf'): ?>
                                            <iframe src="get_image.php?id=<?= $row['id'] ?>"></iframe>
                                        <?php else: ?>
                                            <img src="get_image.php?id=<?= $row['id'] ?>" alt="Scanned Letter"
                                                 onclick="openLetterModal(<?= (int)$row['id'] ?>)">
                                        <?php endif; ?>

                                        <button type="button" class="btn btn-details" onclick="openLetterModal(<?= (int)$row['id'] ?>)">
                                            📋 <?= htmlspecialchars($text['view_details']) ?>
                                        </button>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="no-data">❌ <?= htmlspecialchars($text['no_results']) ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>

    </div>

    <!-- ============ LETTER DETAILS POPUP ============ -->
    <div class="modal-overlay" id="letterModal" onclick="if(event.target===this) closeLetterModal()">
        <div class="modal-box">
            <div class="modal-head">
                <h3>📋 <?= htmlspecialchars($text['popup_title']) ?></h3>
                <button type="button" class="modal-close" onclick="closeLetterModal()" title="<?= htmlspecialchars($text['close']) ?>">✕</button>
            </div>
            <div class="modal-body">
                <div class="modal-preview" id="modalPreview"></div>
                <div class="modal-details" id="modalDetails"></div>
            </div>
        </div>
    </div>

    <script>
        const LETTER_DATA = <?= json_encode($letterMap, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const IMAGE_TYPES = <?= json_encode(array_column($results, 'image_type', 'id')) ?>;
        const LBL = <?= json_encode([
            'serial' => $text['lbl_serial'], 'letter_no' => $text['lbl_letter_no'], 'institute' => $text['lbl_institute'],
            'sender' => $text['lbl_sender'], 'designation' => $text['lbl_designation'], 'address' => $text['lbl_address'],
            'receiver' => $text['lbl_receiver'], 'sent' => $text['lbl_sent_date'], 'received' => $text['lbl_received_date'],
            'subject' => $text['lbl_subject'], 'mail_type' => $text['lbl_mail_type'], 'status' => $text['lbl_status'],
            'not_found' => $text['letter_not_found'], 'open_tab' => $text['open_new_tab'],
        ], JSON_UNESCAPED_UNICODE) ?>;

        function addRow(container, label, value, highlight) {
            const row = document.createElement('div');
            row.className = 'detail-row' + (highlight ? ' hl' : '');
            const l = document.createElement('div'); l.className = 'dl'; l.textContent = label;
            const v = document.createElement('div'); v.className = 'dv';
            if (value && String(value).trim() !== '') { v.textContent = value; }
            else { v.textContent = '—'; v.classList.add('detail-empty'); }
            row.appendChild(l); row.appendChild(v); container.appendChild(row);
        }

        function openLetterModal(imageId) {
            const preview = document.getElementById('modalPreview');
            const details = document.getElementById('modalDetails');
            preview.innerHTML = ''; details.innerHTML = '';

            // වම් පැත්ත: Scan කළ රූපය / PDF
            const src = 'get_image.php?id=' + imageId;
            if (IMAGE_TYPES[imageId] === 'pdf') {
                const f = document.createElement('iframe'); f.src = src; preview.appendChild(f);
            } else {
                const im = document.createElement('img'); im.src = src; im.alt = 'Scanned Letter'; preview.appendChild(im);
            }
            const a = document.createElement('a'); a.href = src; a.target = '_blank'; a.className = 'open-tab';
            a.textContent = '↗ ' + LBL.open_tab; preview.appendChild(a);

            // දකුණු පැත්ත: ලිපියේ විස්තර
            const d = LETTER_DATA[imageId];
            if (!d) {
                const n = document.createElement('div'); n.className = 'not-found-note'; n.textContent = '⚠️ ' + LBL.not_found;
                details.appendChild(n);
            } else {
                addRow(details, LBL.serial, d.serial_no, true);
                addRow(details, LBL.letter_no, d.letter_no, true);
                addRow(details, LBL.institute, d.sender_institute);
                addRow(details, LBL.sender, d.sender_name);
                addRow(details, LBL.designation, d.sender_designation);
                addRow(details, LBL.address, d.sender_address);
                addRow(details, LBL.receiver, d.receiver, true);
                addRow(details, LBL.sent, d.sent_date);
                addRow(details, LBL.received, d.received_date);
                addRow(details, LBL.subject, d.subject);
                addRow(details, LBL.mail_type, d.mail_type);
                addRow(details, LBL.status, d.status);
            }
            document.getElementById('letterModal').classList.add('open');
            document.body.style.overflow = 'hidden';
        }

        function closeLetterModal() {
            document.getElementById('letterModal').classList.remove('open');
            document.getElementById('modalPreview').innerHTML = '';
            document.body.style.overflow = '';
        }
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeLetterModal(); });
    </script>
</body>
</html>