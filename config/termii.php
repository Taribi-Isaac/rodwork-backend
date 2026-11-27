<?php

return [
    'api_key' => env('TERMII_API_KEY'),
    'sender_id' => env('TERMII_SENDER_ID', 'Rodwork'),
    'channel' => env('TERMII_CHANNEL', 'generic'),
    'base_url' => rtrim((string) env('TERMII_BASE_URL', 'https://api.ng.termii.com'), '/'),
];
