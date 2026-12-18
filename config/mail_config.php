<?php
// config/mail_config.php

function getMailConfig() {
    $envFile = __DIR__ . '/../.env';
    $config = [
        'MAIL_DRIVER' => 'smtp',
        'SMTP_HOST' => 'smtp-relay.brevo.com',
        'SMTP_PORT' => 587,
        'SMTP_USERNAME' => '',
        'SMTP_PASSWORD' => '',
        'SMTP_ENCRYPTION' => 'tls',
        'BREVO_API_KEY' => '',
        'BREVO_FROM_EMAIL' => '',
        'FROM_EMAIL' => '',
        'FROM_NAME' => 'STI Activity System',
        'OAUTH_CLIENT_ID' => '',
        'OAUTH_CLIENT_SECRET' => '',
        'OAUTH_TENANT_ID' => 'common',
        'OAUTH_REFRESH_TOKEN' => '',
    ];

    if (file_exists($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) continue;
            
            $parts = explode('=', $line, 2);
            if (count($parts) === 2) {
                $key = trim($parts[0]);
                $value = trim($parts[1]);
                $value = trim($value, '"\''); // Remove quotes
                if (array_key_exists($key, $config)) {
                    $config[$key] = $value;
                }
            }
        }
    }

    // Apply System Administrator UI overrides from system_settings when available
    if (function_exists('getDB') && function_exists('getSystemConfigValue')) {
        try {
            $db = getDB();
            $overrideMap = [
                'mail_driver'              => 'MAIL_DRIVER',
                'brevo_api_key'            => 'BREVO_API_KEY',
                'brevo_from_email'         => 'BREVO_FROM_EMAIL',
                'mail_from_email'          => 'FROM_EMAIL',
                'mail_from_name'           => 'FROM_NAME',
                'mail_oauth_refresh_token' => 'OAUTH_REFRESH_TOKEN',
            ];
            foreach ($overrideMap as $settingKey => $cfgKey) {
                $val = getSystemConfigValue($db, $settingKey, '');
                if (is_string($val) && trim($val) !== '') {
                    $config[$cfgKey] = trim($val);
                }
            }
        } catch (\Throwable $e) {
            // Silently fall back to .env values if DB/table is unavailable
        }
    }

    return $config;
}
