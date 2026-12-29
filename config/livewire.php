<?php

declare(strict_types=1);

use Filament\Http\Middleware\Authenticate;

// Temporary file uploads only, Livewire merges its own defaults for every other key.
// temporary_file_upload is replaced as a whole, so all of its keys are listed. Apart from
// middleware they are the package defaults: the upload route would only check the URL signature
// and accept files from guests.
return [
    'temporary_file_upload' => [
        'disk' => null,
        'rules' => null,
        'directory' => null,
        'middleware' => ['web', Authenticate::class, 'throttle:20,1,livewire-upload'],
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];
