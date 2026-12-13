<?php

return [
    'version' => '1.0.0',
    'root' => env('IE_BACKUP_ROOT', storage_path('app/backups')),
    'state' => storage_path('app/backup-control'),
];
