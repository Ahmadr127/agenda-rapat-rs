<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Agenda Public Scope
    |--------------------------------------------------------------------------
    |
    | Default scope agenda publik (internal = default). Domain internal /
    | eksternal dan filter host kini tidak digunakan.
    |
    */

    'internal_domain' => env('AGENDA_INTERNAL_DOMAIN'),
    'external_domain' => env('AGENDA_EXTERNAL_DOMAIN'),
    'default_scope' => env('AGENDA_DEFAULT_SCOPE', 'internal'),
];