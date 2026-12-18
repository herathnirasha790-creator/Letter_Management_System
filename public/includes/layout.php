<?php
/** Shared page frame for the admin / assignment pages (re-uses the existing sidebar) */
require_once __DIR__ . '/audit_lib.php';

function page_start(string $title, string $icon = ''): void {
    global $lang, $text, $curLang;
    $lang = $_SESSION['lang'] ?? 'si';
    $curLang = $lang;
    echo '<!DOCTYPE html><html lang="si"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . audit_h($title) . ' – Engineering Dept Mail System</title>'
       . '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Sinhala:wght@400;500;600;700;800&display=swap" rel="stylesheet">'
       . '<link rel="stylesheet" href="css/sidebar.css"><link rel="stylesheet" href="css/admin.css"></head><body>';
    include __DIR__ . '/../sidebar.php';
    echo '<div class="main-content"><div class="topbar"><h2>' . $icon . ' ' . audit_h($title) . '</h2>'
       . '<div class="who">👤 ' . audit_h($_SESSION['user_name'] ?? '') . ' · ' . audit_h(audit_role_label($_SESSION['role'] ?? 'user')) . '</div></div>'
       . '<div class="content-area">';
}

function page_end(string $extraScript = ''): void {
    echo '</div></div><script>function openM(id){document.getElementById(id).classList.add("open")}'
       . 'function closeM(id){document.getElementById(id).classList.remove("open")}'
       . 'document.querySelectorAll(".modal").forEach(function(m){m.addEventListener("click",function(e){if(e.target===m)m.classList.remove("open")})});'
       . $extraScript . '</script></body></html>';
}

function require_role(array $roles): void {
    if (!in_array($_SESSION['role'] ?? '', $roles, true)) {
        http_response_code(403);
        exit('Forbidden');
    }
}
