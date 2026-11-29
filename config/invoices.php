<?php

return [
    'ocr_url' => env('INVOICE_OCR_URL', 'http://ocr:8080'),
    'ocr_token' => env('INVOICE_OCR_TOKEN'),
    'max_pages' => 20,
    'max_kb' => 10240,
    'fields' => [
        'enabled' => env('INVOICE_LLM_ENABLED', false),
        'url' => env('INVOICE_LLM_URL', 'http://ollama:11434'),
        'model' => env('INVOICE_LLM_MODEL', 'qwen3:4b'),
        'timeout' => 180,
        'max_characters' => 24000,
    ],
    'mail' => [
        'enabled' => false, 'tenant_id' => null, 'client_id' => null,
        'client_secret' => null, 'mailbox' => null, 'start_on' => null,
    ],
];
