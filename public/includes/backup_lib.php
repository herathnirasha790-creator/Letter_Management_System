<?php
/**
 * Backup library: SQL dump (pure PHP – no mysqldump needed), zip with uploaded files,
 * local retention, upload to FTP/FTPS or any S3-compatible cloud (AWS S3, Backblaze B2, Wasabi, Cloudflare R2, MinIO…)
 */
require_once __DIR__ . '/audit_lib.php';

function backup_dir(): string {
    $d = dirname(__DIR__, 2) . '/backups';
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    if (!is_file($d . '/.htaccess')) {
        @file_put_contents($d . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    if (!is_file($d . '/index.html')) { @file_put_contents($d . '/index.html', ''); }
    return $d;
}

/* ---------------- settings (secrets are encrypted) ---------------- */
function backup_ensure_table(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS backup_settings (k VARCHAR(60) NOT NULL PRIMARY KEY, v TEXT NULL)
                ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function backup_key(): string {
    $f = backup_dir() . '/.secret_key';
    if (!is_file($f)) { file_put_contents($f, bin2hex(random_bytes(32))); @chmod($f, 0600); }
    return hex2bin(trim(file_get_contents($f)));
}
function backup_enc(string $plain): string {
    if ($plain === '') return '';
    $iv = random_bytes(16);
    return 'enc:' . base64_encode($iv . openssl_encrypt($plain, 'aes-256-cbc', backup_key(), OPENSSL_RAW_DATA, $iv));
}
function backup_dec(string $v): string {
    if (strpos($v, 'enc:') !== 0) return $v;
    $raw = base64_decode(substr($v, 4));
    return (string)openssl_decrypt(substr($raw, 16), 'aes-256-cbc', backup_key(), OPENSSL_RAW_DATA, substr($raw, 0, 16));
}
const BACKUP_SECRET_KEYS = ['ftp_pass', 's3_secret'];
function backup_settings(PDO $pdo): array {
    backup_ensure_table($pdo);
    $def = ['keep_local' => '10', 'include_uploads' => '1', 'auto_cloud' => '1', 'cloud_type' => 'none',
            'ftp_host' => '', 'ftp_port' => '21', 'ftp_user' => '', 'ftp_pass' => '', 'ftp_dir' => '/', 'ftp_ssl' => '0',
            's3_endpoint' => 's3.amazonaws.com', 's3_region' => 'us-east-1', 's3_bucket' => '', 's3_key' => '', 's3_secret' => '', 's3_prefix' => 'engineering-mail/'];
    foreach ($pdo->query("SELECT k, v FROM backup_settings") as $r) {
        $def[$r['k']] = in_array($r['k'], BACKUP_SECRET_KEYS, true) ? backup_dec((string)$r['v']) : (string)$r['v'];
    }
    return $def;
}
function backup_save_setting(PDO $pdo, string $k, string $v): void {
    if (in_array($k, BACKUP_SECRET_KEYS, true)) $v = backup_enc($v);
    $pdo->prepare("INSERT INTO backup_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$k, $v]);
}

/* ---------------- SQL dump ---------------- */
function backup_dump_sql(PDO $pdo, string $file): int {
    $fh = fopen($file, 'wb');
    if (!$fh) throw new RuntimeException('Cannot write ' . $file);
    $db = $pdo->query("SELECT DATABASE()")->fetchColumn();
    fwrite($fh, "-- Engineering Dept Mail System backup\n-- Database: $db\n-- Date: " . date('Y-m-d H:i:s') . "\n\n"
              . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    $rows = 0;
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    foreach ($tables as [$t]) {
        $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n$create;\n\n");
        $st = $pdo->query("SELECT * FROM `$t`");
        $cols = null; $batch = [];
        $flush = function () use (&$batch, &$cols, $fh, $t) {
            if ($batch) { fwrite($fh, "INSERT INTO `$t` (" . $cols . ") VALUES\n" . implode(",\n", $batch) . ";\n"); $batch = []; }
        };
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) $cols = '`' . implode('`,`', array_keys($r)) . '`';
            $vals = [];
            foreach ($r as $v) {
                if ($v === null) $vals[] = 'NULL';
                elseif (is_int($v) || is_float($v)) $vals[] = (string)$v;
                else $vals[] = $pdo->quote((string)$v);
            }
            $batch[] = '(' . implode(',', $vals) . ')';
            $rows++;
            if (count($batch) >= 200) $flush();
        }
        $st->closeCursor();
        $flush();
        fwrite($fh, "\n");
    }
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
    fclose($fh);
    return $rows;
}

/* ---------------- create backup ---------------- */
function backup_create(PDO $pdo, bool $withFiles): array {
    @set_time_limit(0);
    $dir  = backup_dir();
    $stamp = date('Ymd_His');
    $sql  = "$dir/db_$stamp.sql";
    $rows = backup_dump_sql($pdo, $sql);
    $final = $sql; $note = '';
    if (class_exists('ZipArchive')) {
        $final = "$dir/backup_$stamp.zip";
        $zip = new ZipArchive();
        if ($zip->open($final, ZipArchive::CREATE) !== true) throw new RuntimeException('Cannot create zip');
        $zip->addFile($sql, "database_$stamp.sql");
        $files = 0;
        if ($withFiles) {
            $up = dirname(__DIR__) . '/uploads';
            if (is_dir($up)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($up, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) { if ($f->isFile()) { $zip->addFile($f->getPathname(), 'uploads/' . substr($f->getPathname(), strlen($up) + 1)); $files++; } }
            }
        }
        $zip->close();
        unlink($sql);
        $note = "$rows rows" . ($withFiles ? ", $files files" : '');
    } else {
        $gz = $sql . '.gz';
        $in = fopen($sql, 'rb'); $out = gzopen($gz, 'wb9');
        while (!feof($in)) gzwrite($out, fread($in, 1 << 20));
        fclose($in); gzclose($out); unlink($sql); $final = $gz;
        $note = "$rows rows (PHP zip extension missing – database only, gzip)";
    }
    return ['path' => $final, 'name' => basename($final), 'size' => filesize($final), 'note' => $note];
}

function backup_list(): array {
    $out = [];
    foreach (glob(backup_dir() . '/backup_*.zip') ?: [] as $f) $out[] = $f;
    foreach (glob(backup_dir() . '/db_*.sql.gz') ?: [] as $f) $out[] = $f;
    rsort($out);
    return array_map(fn($f) => ['name' => basename($f), 'path' => $f, 'size' => filesize($f), 'time' => filemtime($f)], $out);
}
function backup_safe_path(string $name): ?string {
    $name = basename($name);
    if (!preg_match('/^(backup_\d{8}_\d{6}\.zip|db_\d{8}_\d{6}\.sql\.gz)$/', $name)) return null;
    $p = backup_dir() . '/' . $name;
    return is_file($p) ? $p : null;
}
function backup_prune(int $keep): int {
    $n = 0; $all = backup_list();
    foreach (array_slice($all, max(1, $keep)) as $b) { if (@unlink($b['path'])) $n++; }
    return $n;
}

/* ---------------- FTP / FTPS ---------------- */
function backup_upload_ftp(array $s, string $path): string {
    if ($s['ftp_host'] === '') throw new RuntimeException('FTP host not set');
    $port = (int)($s['ftp_port'] ?: 21);
    $c = $s['ftp_ssl'] === '1' ? @ftp_ssl_connect($s['ftp_host'], $port, 30) : @ftp_connect($s['ftp_host'], $port, 30);
    if (!$c) throw new RuntimeException('Cannot connect to FTP server');
    try {
        if (!@ftp_login($c, $s['ftp_user'], $s['ftp_pass'])) throw new RuntimeException('FTP login failed');
        ftp_pasv($c, true);
        $dir = trim($s['ftp_dir'] ?: '/');
        if ($dir !== '/' && $dir !== '') {
            $cur = '';
            foreach (explode('/', trim($dir, '/')) as $part) { $cur .= '/' . $part; @ftp_mkdir($c, $cur); }
            if (!@ftp_chdir($c, $dir)) throw new RuntimeException("FTP folder $dir not accessible");
        }
        if (!@ftp_put($c, basename($path), $path, FTP_BINARY)) throw new RuntimeException('FTP upload failed');
        return 'ftp://' . $s['ftp_host'] . rtrim($dir, '/') . '/' . basename($path);
    } finally { @ftp_close($c); }
}

/* ---------------- S3-compatible (AWS Signature V4) ---------------- */
function backup_sigv4(string $method, string $host, string $uri, string $query, array $headers, string $payloadHash,
                      string $region, string $ak, string $sk, string $amzDate, string $service = 's3'): array {
    $date = substr($amzDate, 0, 8);
    $headers['host'] = $host;
    $headers['x-amz-date'] = $amzDate;
    $headers['x-amz-content-sha256'] = $payloadHash;
    $h = [];
    foreach ($headers as $k => $v) $h[strtolower($k)] = trim(preg_replace('/\s+/', ' ', $v));
    ksort($h);
    $canonHeaders = ''; foreach ($h as $k => $v) $canonHeaders .= "$k:$v\n";
    $signed = implode(';', array_keys($h));
    $canon = "$method\n$uri\n$query\n$canonHeaders\n$signed\n$payloadHash";
    $scope = "$date/$region/$service/aws4_request";
    $sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canon);
    $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service, hash_hmac('sha256', $region, hash_hmac('sha256', $date, 'AWS4' . $sk, true), true), true), true);
    $sig = hash_hmac('sha256', $sts, $k);
    $h['authorization'] = "AWS4-HMAC-SHA256 Credential=$ak/$scope, SignedHeaders=$signed, Signature=$sig";
    return ['headers' => $h, 'signature' => $sig];
}
function backup_upload_s3(array $s, string $path, ?string $scheme = 'https'): string {
    foreach (['s3_endpoint', 's3_bucket', 's3_key', 's3_secret'] as $r) if ($s[$r] === '') throw new RuntimeException("Cloud setting missing: $r");
    if (!function_exists('curl_init')) throw new RuntimeException('PHP curl extension is not enabled');
    $host = $s['s3_endpoint'];
    $keyName = ltrim(rtrim($s['s3_prefix'], '/') . '/' . basename($path), '/');
    $uri = '/' . rawurlencode($s['s3_bucket']) . '/' . implode('/', array_map('rawurlencode', explode('/', $keyName)));
    $hash = hash_file('sha256', $path);
    $amz = gmdate('Ymd\THis\Z');
    $sig = backup_sigv4('PUT', $host, $uri, '', ['content-type' => 'application/octet-stream'], $hash, $s['s3_region'], $s['s3_key'], $s['s3_secret'], $amz);
    $hdr = []; foreach ($sig['headers'] as $k => $v) { if ($k !== 'host') $hdr[] = "$k: $v"; }
    $fh = fopen($path, 'rb');
    $ch = curl_init("$scheme://$host$uri");
    curl_setopt_array($ch, [CURLOPT_PUT => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => filesize($path), CURLOPT_HTTPHEADER => $hdr,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3600, CURLOPT_CONNECTTIMEOUT => 30]);
    $resp = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
    curl_close($ch); fclose($fh);
    if ($resp === false) throw new RuntimeException("Upload error: $err");
    if ($code < 200 || $code >= 300) {
        $m = ''; if (preg_match('/<Message>(.*?)<\/Message>/s', (string)$resp, $mm)) $m = ' – ' . $mm[1];
        throw new RuntimeException("Cloud rejected upload (HTTP $code)$m");
    }
    return "s3://{$s['s3_bucket']}/$keyName";
}

function backup_upload_cloud(array $s, string $path): string {
    if ($s['cloud_type'] === 'ftp') return backup_upload_ftp($s, $path);
    if ($s['cloud_type'] === 's3')  return backup_upload_s3($s, $path);
    throw new RuntimeException('Cloud storage is not configured');
}

function backup_fmt_size(int $b): string {
    return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : round($b / 1024, 1) . ' KB';
}
