<?php declare(strict_types=1);

return [
    'test_api_origin' => 'https://api.ltypay.com',
    'test_console_origin' => 'https://app.ltypay.com',
    'test_widget_origin' => 'https://pay.ltypay.com',
    'console_origin' => 'https://app.tlypay.com',
    'api_origin' => 'https://api.tlypay.com',
    'widget_origin' => 'https://pay.tlypay.com',
    'connection_ttl_secs' => 900,
    'payment_recovery_delay_secs' => 120,
    'widget_action_timeout_secs' => 15,
    'api_timeout_secs' => 15,
    'api_max_response_bytes' => 65536,
    'launch_ttl_secs' => 300,
    'webhook_tolerance_secs' => 300,
    'recovery_batch_size' => 50,
    'recovery_retry_secs' => 300,
    'recovery_max_attempts' => 20,
];
