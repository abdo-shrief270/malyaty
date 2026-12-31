<?php

// Merged by AccountDataServiceProvider::register(), so `config:cache` keeps these values as it does those of config/*.php.
// How long a closed workspace and a deleted account can be brought back is `product.deletion_days`.
return [
    // Below this folder of the attachments disk, one folder per user.
    'directory' => 'exports',

    // How many days a finished copy can be downloaded. The email and the settings page name the number, and
    // /packages/contracts/openapi/account_data.yaml.
    'export_days' => 7,

    'exports_per_hour' => 3,

    // How long the download link works that the settings page asks for.
    'link_minutes' => 5,

    // A copy that is not finished after so many minutes never will be: the user may ask again.
    'stuck_minutes' => 60,
];
