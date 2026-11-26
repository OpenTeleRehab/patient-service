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

    // iOS VoIP pushes for incoming calls (App\Helpers\ApnsService). The topic is the bundle id + `.voip`.
    'apns' => [
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APNS_TEAM_ID'),
        'key' => env('APNS_KEY'),
        // `production` or `development` (`sandbox` also works). Builds run from Xcode get sandbox tokens.
        'environment' => env('APNS_ENVIRONMENT', 'production'),
        'bundle_id' => env('APNS_BUNDLE_ID', 'org.hi.telerehabilitation'),
    ],

    // Twilio Video calls (App\Helpers\CallTokenService)
    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'api_key' => env('TWILIO_API_KEY'),
        'api_key_secret' => env('TWILIO_API_KEY_SECRET'),
    ],

    // Rocket.Chat (the patient data export's chat attachments)
    'rocket_chat' => [
        'url' => env('ROCKET_CHAT_URL'),
        'admin_user_id' => env('ROCKET_CHAT_ADMIN_USER_ID'),
        'admin_auth_token' => env('ROCKET_CHAT_ADMIN_AUTH_TOKEN'),
    ],

];
