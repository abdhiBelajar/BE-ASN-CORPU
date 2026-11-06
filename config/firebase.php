<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Firebase Project ID
    |--------------------------------------------------------------------------
    */
    'project_id' => env('FIREBASE_PROJECT_ID'),

    /*
    |--------------------------------------------------------------------------
    | Firebase Service Account Credentials Path
    |--------------------------------------------------------------------------
    | Path relatif dari base_path() atau path absolut menuju file JSON
    | Service Account Firebase Admin SDK.
    */
    'credentials' => env('FIREBASE_CREDENTIALS', 'storage/app/firebase/service-account.json'),
];

