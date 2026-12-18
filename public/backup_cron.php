<?php
// Run from the command line / Task Scheduler / cron only.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__ . '/includes/backup_lib.php';

try {
    $pdo = audit_db();
    $S = backup_settings($pdo);
    $b = backup_create($pdo, $S['include_uploads'] === '1');
    audit_log('BACKUP_CREATE', ['username' => 'scheduler', 'full_name' => 'Scheduled backup', 'role' => 'system', 'entity' => 'backup', 'entity_id' => $b['name'],
                                'description' => "Scheduled backup: {$b['name']} (" . backup_fmt_size($b['size']) . ", {$b['note']})"]);
    echo "Backup created: {$b['name']}\n";
    if ($S['auto_cloud'] === '1' && $S['cloud_type'] !== 'none') {
        try {
            $where = backup_upload_cloud($S, $b['path']);
            audit_log('BACKUP_UPLOAD', ['username' => 'scheduler', 'full_name' => 'Scheduled backup', 'role' => 'system', 'entity' => 'backup', 'entity_id' => $b['name'], 'description' => "Uploaded to cloud: $where"]);
            echo "Uploaded: $where\n";
        } catch (Throwable $e) {
            audit_log('BACKUP_FAILED', ['username' => 'scheduler', 'full_name' => 'Scheduled backup', 'role' => 'system', 'entity' => 'backup', 'entity_id' => $b['name'], 'description' => 'Cloud upload failed: ' . $e->getMessage()]);
            fwrite(STDERR, 'Cloud upload failed: ' . $e->getMessage() . "\n");
        }
    }
    backup_prune((int)$S['keep_local']);
} catch (Throwable $e) {
    try { audit_log('BACKUP_FAILED', ['username' => 'scheduler', 'full_name' => 'Scheduled backup', 'role' => 'system', 'description' => 'Backup failed: ' . $e->getMessage()]); } catch (Throwable $x) {}
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
