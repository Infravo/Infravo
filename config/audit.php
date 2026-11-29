<?php

return [

    /*
    | Database connection of the audit log. Empty = default connection (development, tests). In production a separate
    | connection with a user that only has INSERT and SELECT on the audit schema (see `php artisan audit:provision`).
    */
    'connection' => env('AUDIT_DB_CONNECTION') ?: null,

    'table' => 'audit_logs',

    /* Key of the hash chain (HMAC). Keep it separate from the database; without a value it is derived from APP_KEY. */
    'hmac_key' => env('AUDIT_HMAC_KEY'),

    /* Separate schema and user for `audit:provision` (MySQL only). */
    'schema' => env('AUDIT_DB_DATABASE', 'infravo_audit'),

];
