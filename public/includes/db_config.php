<?php
// Database settings used by the audit / user-management module.
// Change these in ONE place if the hosting credentials change.
return [
    'host' => getenv('DB_HOST') ?: 'localhost',
    'name' => getenv('DB_DATABASE') ?: 'engineering_db',
    'user' => getenv('DB_USERNAME') ?: 'root',
    'pass' => getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '',
];
