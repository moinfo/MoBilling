<?php

return [

    'mosms' => [
        'base_url' => env('MOSMS_BASE_URL', 'https://mosms.co.tz/api'),
        'timeout'  => env('MOSMS_TIMEOUT', 30),
        // Shared secret proving MoSMS's WhatsApp-renewal-reply webhook call
        // actually originated from MoSMS (config('services.mobilling.*')
        // on their side must hold the same value).
        'inbound_webhook_secret' => env('MOSMS_INBOUND_WEBHOOK_SECRET'),
    ],

    // Internal, session-less API for the MCP server (mobilling-mcp) to create
    // clients/orders. Gated by a shared secret header (X-Mcp-Key), not
    // auth:sanctum — scoped to one fixed tenant and attributed to one real
    // staff user, same pattern as REPLY_AUTHOR_ID/TENANT_REVIEW_AUTHOR_ID.
    'mcp_internal' => [
        'key'       => env('MCP_INTERNAL_KEY'),
        'author_id' => env('MCP_INTERNAL_AUTHOR_ID'),
        'tenant_id' => env('MCP_INTERNAL_TENANT_ID'),
    ],

    // WhatsApp Business Cloud API, coexistence mode (Embedded Signup for an existing
    // WhatsApp Business app number). app_secret/es_config_id come from the Meta dashboard
    // once Tech Provider status + the Embedded Signup configuration are set up there --
    // see docs/whatsapp-coexistence.md. webhook_verify_token is ours to generate.
    'meta_whatsapp' => [
        'app_id'               => env('META_APP_ID'),
        'app_secret'            => env('META_APP_SECRET'),
        'es_config_id'          => env('META_ES_CONFIG_ID'),
        'graph_version'         => env('META_GRAPH_VERSION', 'v27.0'),
        'webhook_verify_token'  => env('WA_WEBHOOK_VERIFY_TOKEN'),
        'system_user_token'     => env('WA_SYSTEM_USER_TOKEN'),
        'health_alert_emails'   => env('WA_HEALTH_ALERT_EMAILS', 'mohamed.amiry@moinfo.co.tz'),
        // Data-minimization (Tanzania PDPA 2022): how long WhatsApp message CONTENT is kept
        // before whatsapp:purge-old-messages deletes it. Default 2 years; the lead/contact
        // record itself is never affected by this.
        'message_retention_days' => env('WA_MESSAGE_RETENTION_DAYS', 730),
    ],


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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Firebase Cloud Messaging (mobile push). Path to a service-account JSON;
    // unset = push disabled, all FCM sends become silent no-ops.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS'),
    ],

];
