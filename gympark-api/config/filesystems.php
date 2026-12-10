<?php

// "serve" is off so that the framework registers no /storage routes: the application has no file uploads.
return [
    'default' => 'local',
    'disks' => [
        'local' => ['driver' => 'local', 'root' => storage_path('app/private'), 'serve' => false],
        'public' => ['driver' => 'local', 'root' => storage_path('app/public'), 'serve' => false],
    ],
];
