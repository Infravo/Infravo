<?php

return [
    'gf_threshold_eur' => env('PROCUREMENT_GF_THRESHOLD', '500.00'),
    'approval_reminder_days' => 2,
    'sap' => [
        'enabled' => env('PROCUREMENT_SAP_ENABLED', false),
        'base_url' => env('SAP_SL_URL'), 'company_db' => env('SAP_SL_COMPANY_DB'),
        'username' => env('SAP_SL_USER'), 'password' => env('SAP_SL_PASSWORD'),
        'ca_bundle' => env('SAP_SL_CA_BUNDLE'), 'timeout' => 20,
        'default_gl_account' => env('SAP_DEFAULT_GL_ACCOUNT'),
        'udf' => ['infravo_id' => 'U_InfravoID', 'approved_by' => 'U_GenehmigtVon', 'approved_at' => 'U_GenehmigtAm'],
    ],
];
