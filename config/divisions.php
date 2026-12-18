<?php
/**
 * Division configuration - Engineering Department Letter Management System
 * Each division has its own database (same structure), so letters,
 * users, serial numbers and reports of one division are fully separated.
 */

// Database server settings (shared by all divisions)
if (!defined('DB_HOST')) define('DB_HOST', '127.0.0.1');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');

// key => [database name, English name, Sinhala name, serial prefix]
function all_divisions() {
    return [
        'kurunegala'   => ['db' => 'engineering_kurunegala',   'en' => 'Kurunegala',   'si' => 'කුරුණෑගල',    'prefix' => 'KUR'],
        'rideegama'    => ['db' => 'engineering_rideegama',    'en' => 'Rideegama',    'si' => 'රිදීගම',      'prefix' => 'RID'],
        'wariyapola'   => ['db' => 'engineering_wariyapola',   'en' => 'Wariyapola',   'si' => 'වාරියපොල',    'prefix' => 'WAR'],
        'mahawa'       => ['db' => 'engineering_mahawa',       'en' => 'Mahawa',       'si' => 'මහව',         'prefix' => 'MAH'],
        'kuliyapitiya' => ['db' => 'engineering_kuliyapitiya', 'en' => 'Kuliyapitiya', 'si' => 'කුලියාපිටිය', 'prefix' => 'KUL'],
        'wennappuwa'   => ['db' => 'engineering_wennappuwa',   'en' => 'Wennappuwa',   'si' => 'වෙන්නප්පුව',  'prefix' => 'WEN'],
        'puttalam'     => ['db' => 'engineering_puttalam',     'en' => 'Puttalam',     'si' => 'පුත්තලම',     'prefix' => 'PUT'],
    ];
}

function default_division_key() {
    return 'kurunegala';
}

function is_valid_division($key) {
    return is_string($key) && array_key_exists($key, all_divisions());
}

/** Division key chosen by the logged-in user (or default). */
function current_division_key() {
    if (session_status() === PHP_SESSION_NONE) { session_start(); }
    $key = $_SESSION['division_key'] ?? '';
    return is_valid_division($key) ? $key : default_division_key();
}

/** Database name for the current division. */
function current_db_name() {
    $d = all_divisions();
    return $d[current_division_key()]['db'];
}

/** Display name of the current division. */
function current_division_name($lang = 'en') {
    $d = all_divisions();
    $k = current_division_key();
    return $d[$k][$lang === 'si' ? 'si' : 'en'];
}

/** Database name for a division key picked on login/register form. */
function db_name_for($key) {
    $d = all_divisions();
    return is_valid_division($key) ? $d[$key]['db'] : $d[default_division_key()]['db'];
}
