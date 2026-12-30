<?php
/**
 * RTX SMS - SMPP Secure Credentials Configuration
 * 
 * IMPORTANT: This file contains sensitive credentials.
 * - DO NOT commit this file to version control
 * - Add to .gitignore
 * - Use environment variables in production
 * - Rotate passwords regularly
 */

return [
    // SMPP Server Credentials (for supplier to connect)
    'smpp' => [
        'host' => env('SMPP_HOST', '127.0.0.1'),
        'port' => (int)env('SMPP_PORT', 2775),
        
        // Inbound credentials (supplier connects with these)
        'inbound' => [
            'system_id' => env('SMPP_INBOUND_USER', ''),
            'password' => env('SMPP_INBOUND_PASS', ''),
        ],
        
        // Admin credentials (for Jasmin management)
        'admin' => [
            'username' => env('SMPP_ADMIN_USER', ''),
            'password' => env('SMPP_ADMIN_PASS', ''),
        ],
    ],
    
    // Webhook Configuration
    'webhook' => [
        'api_key' => env('SMPP_WEBHOOK_KEY', ''),
        'url' => env('WEBHOOK_URL', 'http://127.0.0.1:8080/api/smpp.php'),
    ],
    
    // Jasmin Database Connection
    'jasmin_db' => [
        'host' => env('JASMIN_DB_HOST', 'localhost'),
        'port' => (int)env('JASMIN_DB_PORT', 3306),
        'database' => env('JASMIN_DB_NAME', 'mbc_sms'),
        'username' => env('JASMIN_DB_USER', 'jasmin_user'),
        'password' => env('JASMIN_DB_PASS', ''),
    ],
    
    // Redis for Jasmin queue
    'redis' => [
        'host' => env('REDIS_HOST', 'localhost'),
        'port' => (int)env('REDIS_PORT', 6379),
        'db' => (int)env('REDIS_DB', 0),
    ],
    
    // Payout Distribution (percentages)
    'payout_distribution' => [
        'manager_rate' => 0.05,    // Manager gets 5% of each SMS
        'agent_rate' => 0.10,      // Agent gets 10% override
        'client_rate' => 1.0,      // Client gets 100% of their rate
    ],
];

/**
 * Helper function to get environment variables
 */
function env(string $key, $default = null) {
    $value = getenv($key);
    if ($value === false) {
        return $default;
    }
    return $value;
}
