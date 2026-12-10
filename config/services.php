<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'nafath' => [
        'APP_ID' => env('NAFATH_APP_ID'),
        'APP_KEY' => env('NAFATH_APP_KEY'),
        'SERVER_URL' => env('NAFATH_SERVER_URL', 'https://rabet-nafath.api.elm.sa/nafath-sandbox'),
        'issuer' => env('NAFATH_EXPECTED_ISSUER'),
        'audience' => env('NAFATH_EXPECTED_AUDIENCE'),
        'server_public_ip' => env('NAFATH_SERVER_PUBLIC_IP'),
        'jwk_cache_seconds' => env('NAFATH_JWK_CACHE_SECONDS', 3600),
        'clock_skew_seconds' => env('NAFATH_CLOCK_SKEW_SECONDS', 30),
        'transaction_seconds' => env('NAFATH_TRANSACTION_SECONDS'),
        'http_timeout' => env('NAFATH_HTTP_TIMEOUT', 10),
        'callback_per_minute' => env('NAFATH_CALLBACK_PER_MINUTE', 600),
        'identity_claims' => ['1' => 'nin', '2' => 'iqamaNumber'],
        // Enable only after approving provider registration values and deployment prerequisites.
        'registration_enabled' => env('NAFATH_REGISTRATION_ENABLED', false),
        'service' => env('NAFATH_REGISTRATION_SERVICE'),
        'national_id_pattern' => env('NAFATH_NATIONAL_ID_PATTERN'),
        'credential_headers' => array_values(array_filter(explode(',', env('NAFATH_CREDENTIAL_HEADERS', '')))),
    ],

    'sms' => [
        'endpoint' => env('SMS_ENDPOINT', 'https://smsvas.vlserv.com/VLSMSPlatformResellerAPI/NewSendingAPI/api/SMSSender/SendSMS'),
        'username' => env('SMS_USERNAME'),
        'password' => env('SMS_PASSWORD'),
        'sender' => env('SMS_SENDER', 'Dacktra'),
        'lang' => env('SMS_LANG', 'e'),
        'country_code' => env('SMS_COUNTRY_CODE', '2'),
        'timeout' => env('SMS_TIMEOUT', 10),
    ],

    'infobip' => [
        'base_url' => env('INFOBIP_BASE_URL'),
        'api_key' => env('INFOBIP_API_KEY'),
        'whatsapp_from' => env('INFOBIP_WHATSAPP_FROM'),
        'whatsapp_template' => env('INFOBIP_WHATSAPP_TEMPLATE'),
        'whatsapp_lang' => env('INFOBIP_WHATSAPP_LANG', 'en'),
        'whatsapp_country_code' => env('INFOBIP_WHATSAPP_COUNTRY_CODE', '966'),
        'timeout' => env('INFOBIP_TIMEOUT', 10),
    ],

    'otp' => [
        'qa_phones' => array_values(array_filter(array_map('trim', explode(',', (string) env('OTP_QA_PHONES', ''))), function ($phone) {
            return $phone !== '';
        })),
    ],

    'agora' => [
        'app_id' => env('AGORA_APP_ID'),
        'app_certificate' => env('AGORA_APP_CERTIFICATE'),
    ],

];
