<?php

declare(strict_types=1);

return [

    'version_file' => storage_path('app/version'),

    'updates_path' => storage_path('app/updates'),

    'build_path' => public_path('build'),

    'release_signers' => base_path('config/allowed_signers'),

    'server_update_lock' => env('WIREUP_SERVER_UPDATE_LOCK', sys_get_temp_dir().'/wireup-update.lock'),

    'backup_path' => storage_path('app/backups'),

    'transfer_path' => storage_path('app/transfers'),

    'media_import_path' => storage_path('app/import'),

    'og_images' => filter_var(env('WIREUP_OG_IMAGES', true), FILTER_VALIDATE_BOOLEAN),

    'og_path' => storage_path('app/og'),

    'font_path' => storage_path('app/fonts'),

    'backups_to_keep' => 5,

    'draft_preview_days' => 7,

];
