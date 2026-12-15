<?php

return [
    'applicant' => [
        'name' => env('IRD_APPLICANT_NAME'),
        'pan' => env('IRD_APPLICANT_PAN'),
        'address' => env('IRD_APPLICANT_ADDRESS'),
        'phone' => env('IRD_APPLICANT_PHONE'),
        'email' => env('IRD_APPLICANT_EMAIL'),
        'contact_person' => env('IRD_APPLICANT_CONTACT_PERSON'),
    ],
    'software' => [
        'name' => env('IRD_SOFTWARE_NAME'),
        'version' => env('IRD_SOFTWARE_VERSION'),
    ],
    'hosting' => [
        'provider' => env('IRD_HOSTING_PROVIDER'),
        'provider_registration' => env('IRD_HOSTING_PROVIDER_REGISTRATION'),
        'country' => env('IRD_HOSTING_COUNTRY'),
        'server_location' => env('IRD_HOSTING_SERVER_LOCATION'),
        'server_os' => env('IRD_HOSTING_SERVER_OS'),
        'web_server' => env('IRD_HOSTING_WEB_SERVER'),
        'php_version' => env('IRD_HOSTING_PHP_VERSION'),
        'db_engine' => env('IRD_HOSTING_DB_ENGINE'),
        'db_version' => env('IRD_HOSTING_DB_VERSION'),
        'app_url' => env('IRD_HOSTING_APP_URL'),
        'app_path' => env('IRD_HOSTING_APP_PATH'),
        'ssl_provider' => env('IRD_HOSTING_SSL_PROVIDER'),
        'cpu' => env('IRD_HOSTING_CPU'),
        'memory' => env('IRD_HOSTING_MEMORY'),
        'storage' => env('IRD_HOSTING_STORAGE'),
        'offsite_backup' => env('IRD_HOSTING_OFFSITE_BACKUP'),
        'ird_access_contact' => env('IRD_HOSTING_IRD_ACCESS_CONTACT'),
    ],
];
