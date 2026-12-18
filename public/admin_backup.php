<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/backup_lib.php';
require_role(['admin']);
audit_mark_handled();

$pdo = audit_db();
$S = backup_settings($pdo);
$msg = '';

/* ---- download (admin only, logged) ---- */
if (isset($_GET['dl'])) {
    $p = backup_safe_path($_GET['dl']);
    if (!$p) { http_response_code(404); exit('Not found'); }
    audit_log('BACKUP_DOWNLOAD', ['entity' => 'backup', 'entity_id' => basename($p), 'description' => 'Backup downloaded: ' . basename($p)]);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($p) . '"');
    header('Content-Length: ' . filesize($p));
    readfile($p);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!audit_csrf_check()) { $msg = '<div class="alert alert-error">❌ Security token වැරදියි.</div>'; }
    else try {
        $act = $_POST['act'] ?? '';
        if ($act === 'backup') {
            $b = backup_create($pdo, !empty($_POST['with_files']));
            audit_log('BACKUP_CREATE', ['entity' => 'backup', 'entity_id' => $b['name'], 'description' => "Backup created: {$b['name']} (" . backup_fmt_size($b['size']) . ", {$b['note']})"]);
            $msg = '<div class="alert alert-success">✅ Backup සාදන ලදී: ' . audit_h($b['name']) . ' (' . backup_fmt_size($b['size']) . ')</div>';
            if (!empty($_POST['to_cloud']) && $S['cloud_type'] !== 'none') {
                try {
                    $where = backup_upload_cloud($S, $b['path']);
                    audit_log('BACKUP_UPLOAD', ['entity' => 'backup', 'entity_id' => $b['name'], 'description' => "Uploaded to cloud: $where"]);
                    $msg .= '<div class="alert alert-success">☁ Cloud එකට upload වුණා: ' . audit_h($where) . '</div>';
                } catch (Throwable $e) {
                    audit_log('BACKUP_FAILED', ['entity' => 'backup', 'entity_id' => $b['name'], 'description' => 'Cloud upload failed: ' . $e->getMessage()]);
                    $msg .= '<div class="alert alert-error">☁ Cloud upload අසාර්ථකයි: ' . audit_h($e->getMessage()) . '</div>';
                }
            }
            $pruned = backup_prune((int)$S['keep_local']);
        }
        elseif ($act === 'upload' || $act === 'delete') {
            $p = backup_safe_path($_POST['name'] ?? '');
            if (!$p) throw new RuntimeException('Backup file හමු නොවීය');
            if ($act === 'delete') {
                unlink($p);
                audit_log('BACKUP_DELETE', ['entity' => 'backup', 'entity_id' => basename($p), 'description' => 'Local backup deleted: ' . basename($p)]);
                $msg = '<div class="alert alert-success">✅ මකා දැමුවා (local පමණි).</div>';
            } else {
                $where = backup_upload_cloud($S, $p);
                audit_log('BACKUP_UPLOAD', ['entity' => 'backup', 'entity_id' => basename($p), 'description' => "Uploaded to cloud: $where"]);
                $msg = '<div class="alert alert-success">☁ Upload වුණා: ' . audit_h($where) . '</div>';
            }
        }
        elseif ($act === 'save') {
            $keys = ['keep_local', 'cloud_type', 'ftp_host', 'ftp_port', 'ftp_user', 'ftp_dir', 's3_endpoint', 's3_region', 's3_bucket', 's3_key', 's3_prefix'];
            foreach ($keys as $k) backup_save_setting($pdo, $k, trim((string)($_POST[$k] ?? '')));
            foreach (['include_uploads', 'auto_cloud', 'ftp_ssl'] as $k) backup_save_setting($pdo, $k, isset($_POST[$k]) ? '1' : '0');
            foreach (BACKUP_SECRET_KEYS as $k) if (($_POST[$k] ?? '') !== '') backup_save_setting($pdo, $k, (string)$_POST[$k]);
            if (!in_array($_POST['cloud_type'] ?? 'none', ['none', 'ftp', 's3'], true)) backup_save_setting($pdo, 'cloud_type', 'none');
            audit_log('BACKUP_SETTINGS', ['entity' => 'backup', 'description' => 'Backup / cloud settings updated (cloud type: ' . ($_POST['cloud_type'] ?? 'none') . ')']);
            $S = backup_settings($pdo);
            $msg = '<div class="alert alert-success">✅ Settings සුරකින ලදී.</div>';
        }
        elseif ($act === 'test') {
            $tmp = backup_dir() . '/connection_test.txt';
            file_put_contents($tmp, 'connection test ' . date('c'));
            try { $where = backup_upload_cloud($S, $tmp); $msg = '<div class="alert alert-success">✅ සම්බන්ධතාව සාර්ථකයි: ' . audit_h($where) . '</div>'; }
            finally { @unlink($tmp); }
        }
    } catch (Throwable $e) { $msg .= '<div class="alert alert-error">❌ ' . audit_h($e->getMessage()) . '</div>'; }
}

$list = backup_list();
$cron = '"' . PHP_BINARY . '" "' . __DIR__ . DIRECTORY_SEPARATOR . 'backup_cron.php"';
page_start('Backup · දත්ත උපස්ථ', '💾');
echo $msg;
$cloudLabel = ['none' => 'සකසා නැත', 'ftp' => 'FTP / FTPS', 's3' => 'S3-compatible'][$S['cloud_type']] ?? '—';
?>
<div class="grid g2">
<div class="card"><div class="card-header">💾 දැන් Backup එකක් ගන්න</div><div class="card-body">
  <p class="muted" style="margin-bottom:12px">Database සම්පූර්ණයෙන්ම (ලිපි, users, audit log ඇතුළුව) .zip එකකට ගනී.</p>
  <form method="POST"><?= audit_csrf_field() ?><input type="hidden" name="act" value="backup">
    <label style="display:flex;gap:8px;align-items:center;font-weight:500;color:inherit"><input type="checkbox" name="with_files" value="1" style="width:auto" <?= $S['include_uploads'] === '1' ? 'checked' : '' ?>> Upload කළ රූප / scan files ද ඇතුළත් කරන්න</label>
    <label style="display:flex;gap:8px;align-items:center;font-weight:500;color:inherit;margin:8px 0 16px"><input type="checkbox" name="to_cloud" value="1" style="width:auto" <?= $S['auto_cloud'] === '1' && $S['cloud_type'] !== 'none' ? 'checked' : '' ?> <?= $S['cloud_type'] === 'none' ? 'disabled' : '' ?>> ☁ Cloud එකටත් යවන්න (දැන්: <?= audit_h($cloudLabel) ?>)</label>
    <button class="btn green" type="submit">▶ Backup ගන්න</button>
  </form></div></div>

<div class="card"><div class="card-header">⏰ ස්වයංක්‍රීය (දිනපතා) Backup</div><div class="card-body">
  <p class="muted" style="margin-bottom:8px"><b>Windows Task Scheduler</b> (XAMPP server PC එකේ): Create Basic Task → Daily (උදා: රාත්‍රී 11.00) → Start a program → පහත command එක Program/script ලෙස නොව <i>cmd /c</i> සමඟ දමන්න, හෝ PHP path එක Program ලෙසත් script path එක Arguments ලෙසත් දමන්න.</p>
  <div class="mono" style="background:#f0f4f8;padding:10px;border-radius:8px;word-break:break-all"><?= audit_h($cron) ?></div>
  <p class="muted" style="margin-top:8px">Linux hosting: <span class="mono">0 23 * * * php <?= audit_h(__DIR__) ?>/backup_cron.php</span></p></div></div>
</div>

<div class="card"><div class="card-header">📦 Backup ගොනු (Server එකේ: <span class="mono"><?= audit_h(basename(backup_dir())) ?>/</span>)</div>
<div class="card-body tbl-wrap"><table>
<tr><th>ගොනුව</th><th>ප්‍රමාණය</th><th>දිනය</th><th></th></tr>
<?php if (!$list): ?><tr><td colspan="4" class="muted" style="text-align:center;padding:24px">Backup කිසිවක් නැත</td></tr><?php endif; ?>
<?php foreach ($list as $b): ?>
<tr><td class="mono"><?= audit_h($b['name']) ?></td><td><?= backup_fmt_size($b['size']) ?></td><td class="muted"><?= date('Y-m-d H:i', $b['time']) ?></td>
<td style="white-space:nowrap"><a class="btn light sm" href="?dl=<?= urlencode($b['name']) ?>">⬇ Download</a>
 <?php if ($S['cloud_type'] !== 'none'): ?><form method="POST" style="display:inline"><?= audit_csrf_field() ?><input type="hidden" name="act" value="upload"><input type="hidden" name="name" value="<?= audit_h($b['name']) ?>"><button class="btn gold sm">☁ Cloud</button></form><?php endif; ?>
 <form method="POST" style="display:inline" onsubmit="return confirm('මකා දමන්නද?')"><?= audit_csrf_field() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="name" value="<?= audit_h($b['name']) ?>"><button class="btn red sm">✖</button></form></td></tr>
<?php endforeach; ?></table>
<p class="muted" style="margin-top:12px">🔄 <b>Restore</b>: phpMyAdmin → engineering_db → Import → zip එක extract කර ඇතුළත <span class="mono">database_….sql</span> ගොනුව තෝරන්න. (රූප ගොනු <span class="mono">uploads/</span> ඇතුළට copy කරන්න.)</p></div></div>

<div class="card"><div class="card-header">⚙ Settings · Cloud server</div><div class="card-body">
<form method="POST"><?= audit_csrf_field() ?><input type="hidden" name="act" value="save">
<div class="fgrid">
  <div><label>Local backup කීයක් තබාගන්නද</label><input type="number" name="keep_local" min="1" max="365" value="<?= audit_h($S['keep_local']) ?>"></div>
  <div><label>Cloud වර්ගය</label><select name="cloud_type" id="ct" onchange="ctShow()">
     <option value="none" <?= $S['cloud_type'] === 'none' ? 'selected' : '' ?>>— නැත (local පමණි) —</option>
     <option value="s3" <?= $S['cloud_type'] === 's3' ? 'selected' : '' ?>>S3-compatible (AWS S3, Backblaze B2, Wasabi, Cloudflare R2)</option>
     <option value="ftp" <?= $S['cloud_type'] === 'ftp' ? 'selected' : '' ?>>FTP / FTPS server</option></select></div>
  <div><label style="display:flex;gap:8px;align-items:center;font-weight:500;color:inherit"><input type="checkbox" name="include_uploads" style="width:auto" <?= $S['include_uploads'] === '1' ? 'checked' : '' ?>> ස්වයංක්‍රීය backup හි files ඇතුළත්</label>
      <label style="display:flex;gap:8px;align-items:center;font-weight:500;color:inherit;margin-top:6px"><input type="checkbox" name="auto_cloud" style="width:auto" <?= $S['auto_cloud'] === '1' ? 'checked' : '' ?>> ස්වයංක්‍රීය backup cloud එකටත්</label></div>
</div>
<div id="s3box" style="margin-top:18px"><h4 style="color:var(--primary-dark);margin-bottom:8px">S3-compatible</h4><div class="fgrid">
  <div><label>Endpoint</label><input type="text" name="s3_endpoint" value="<?= audit_h($S['s3_endpoint']) ?>" placeholder="s3.amazonaws.com"></div>
  <div><label>Region</label><input type="text" name="s3_region" value="<?= audit_h($S['s3_region']) ?>" placeholder="us-east-1"></div>
  <div><label>Bucket</label><input type="text" name="s3_bucket" value="<?= audit_h($S['s3_bucket']) ?>"></div>
  <div><label>Folder prefix</label><input type="text" name="s3_prefix" value="<?= audit_h($S['s3_prefix']) ?>"></div>
  <div><label>Access Key ID</label><input type="text" name="s3_key" value="<?= audit_h($S['s3_key']) ?>" autocomplete="off"></div>
  <div><label>Secret Key <?= $S['s3_secret'] !== '' ? '(සුරකින ලදී – වෙනස් කිරීමට පමණක් ටයිප් කරන්න)' : '' ?></label><input type="password" name="s3_secret" autocomplete="new-password"></div>
</div><p class="muted" style="margin-top:6px">Backblaze B2 උදා: endpoint <span class="mono">s3.us-west-004.backblazeb2.com</span>, region <span class="mono">us-west-004</span>. Cloudflare R2: <span class="mono">&lt;account&gt;.r2.cloudflarestorage.com</span>, region <span class="mono">auto</span>.</p></div>
<div id="ftpbox" style="margin-top:18px"><h4 style="color:var(--primary-dark);margin-bottom:8px">FTP / FTPS</h4><div class="fgrid">
  <div><label>Host</label><input type="text" name="ftp_host" value="<?= audit_h($S['ftp_host']) ?>"></div>
  <div><label>Port</label><input type="text" name="ftp_port" value="<?= audit_h($S['ftp_port']) ?>"></div>
  <div><label>Username</label><input type="text" name="ftp_user" value="<?= audit_h($S['ftp_user']) ?>" autocomplete="off"></div>
  <div><label>Password <?= $S['ftp_pass'] !== '' ? '(සුරකින ලදී)' : '' ?></label><input type="password" name="ftp_pass" autocomplete="new-password"></div>
  <div><label>Folder</label><input type="text" name="ftp_dir" value="<?= audit_h($S['ftp_dir']) ?>"></div>
  <div><label style="display:flex;gap:8px;align-items:center;font-weight:500;color:inherit"><input type="checkbox" name="ftp_ssl" style="width:auto" <?= $S['ftp_ssl'] === '1' ? 'checked' : '' ?>> FTPS (TLS) භාවිතා කරන්න</label></div>
</div></div>
<div style="margin-top:18px"><button class="btn green" type="submit">💾 Save</button></div>
</form>
<?php if ($S['cloud_type'] !== 'none'): ?>
<form method="POST" style="margin-top:10px"><?= audit_csrf_field() ?><input type="hidden" name="act" value="test"><button class="btn light" type="submit">🔌 සම්බන්ධතාව පරීක්ෂා කරන්න (save කළ settings වලින්)</button></form>
<?php endif; ?></div></div>
<?php
page_end(<<<'JS'
function ctShow(){var v=document.getElementById('ct').value;document.getElementById('s3box').style.display=v==='s3'?'block':'none';document.getElementById('ftpbox').style.display=v==='ftp'?'block':'none';}ctShow();
JS);
