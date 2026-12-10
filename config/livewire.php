<?php

/*
 * Only the keys that differ from Livewire's defaults (vendor config is merged
 * in for everything else). A top-level key replaces Livewire's whole block,
 * so temporary_file_upload repeats the defaults it keeps.
 */
return [

    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        // Default is 12MB. The raw Excel export of a center's Java POS is
        // bigger (Homs 2: 14MB); every upload field still sets its own maxSize.
        'rules' => ['required', 'file', 'max:51200'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 10,
        'cleanup' => true,
    ],

];
