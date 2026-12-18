# Audit Log + User Management upgrade

## Install (one time)
1. phpMyAdmin → engineering_db → Export (backup!)
2. Copy this folder over the old `system` folder (htdocs/system).
3. Log in as `admin` (or CC / AO / chathu) → the system opens **install_audit.php** → press **Install / Upgrade**.
   (adds new columns/tables only – nothing is deleted. Safe to run again.)
4. Admin → **පරිශීලක කළමනාකරණය** → Bulk box: one person per line
   `Full name | username | role | designation`  (username/role/designation optional)
   → the 31 accounts are created and a printable list of passwords is shown ONCE.
   Every user must change the password at first login.

## Roles
| role | what they see |
|---|---|
| admin | everything + Admin Dashboard, Audit Log, Users, PC names |
| person1 | data entry (add letters) + primary assignment of letters to a user |
| person2 | secondary assignment of letters to users |
| user | only the letters assigned to him (primary or secondary) |

## New pages
admin_users.php · audit_log.php · admin_pcs.php · change_password.php · install_audit.php

## Backup (admin_backup.php)
- Admin → Backup: "Backup ගන්න" = database (+ uploads) → zip in `system/backups/` (web-blocked), download / delete / retention.
- Cloud: S3-compatible (AWS S3, Backblaze B2, Wasabi, Cloudflare R2) or FTP/FTPS. Secrets are stored encrypted.
- Daily automatic backup: Windows Task Scheduler → `"C:\xampp\php\php.exe" "C:\xampp\htdocs\system\public\backup_cron.php"`
- Restore: phpMyAdmin → Import the `database_….sql` inside the zip.

## Login problems
- Wrong-password lock: 5 wrong attempts (same user, same PC) = locked 10 minutes. To unlock immediately run in phpMyAdmin:  `DELETE FROM login_attempts;`
- Lost admin password: phpMyAdmin → SQL →
  `UPDATE users SET password='Admin@12345', is_active=1, must_change_password=0 WHERE username='admin';`
  (it is converted to a secure hash automatically at the first login)
- Never delete the admin row in phpMyAdmin. Manage users from Admin → පරිශීලක කළමනාකරණය.
