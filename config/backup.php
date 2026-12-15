<?php

return [
    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 2555),
    'mysql_path' => env('MYSQL_PATH', 'mysql'),
    'mysqldump_path' => env('MYSQLDUMP_PATH') ?: 'mysqldump',
];
