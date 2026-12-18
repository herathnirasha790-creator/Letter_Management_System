<?php
// Self-registration is disabled – accounts are created by the administrator (admin_users.php)
header('Location: login.php?error=noreg');
exit();
