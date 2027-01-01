<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Notification Pipeline Mode ('new' | 'legacy')
    |--------------------------------------------------------------------------
    | Allows instant rollback to legacy observers without code redeployment.
    */
    'pipeline' => env('NOTIFICATIONS_PIPELINE', 'legacy'),

    /*
    |--------------------------------------------------------------------------
    | Dedicated Queue Connection & Name
    |--------------------------------------------------------------------------
    */
    'queue_connection' => env('NOTIFICATIONS_QUEUE_CONNECTION', 'redis_notifications'),
    'queue_name'       => env('NOTIFICATIONS_QUEUE', 'notifications'),

    /*
    |--------------------------------------------------------------------------
    | Delivery TTL (seconds)
    |--------------------------------------------------------------------------
    | FCM jobs skip deliveries older than this TTL and mark them 'expired'.
    */
    'delivery_ttl_seconds' => (int) env('NOTIFICATION_DELIVERY_TTL_SECONDS', 86400),

    /*
    |--------------------------------------------------------------------------
    | Firebase Cloud Messaging (FCM) Settings
    |--------------------------------------------------------------------------
    */
    'fcm_enabled' => filter_var(env('FCM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'firebase_credentials' => env('FIREBASE_CREDENTIALS'),
    'android_channel_id' => env('NOTIFICATIONS_ANDROID_CHANNEL_ID', 'gtd_shipping_updates'),

    /*
    |--------------------------------------------------------------------------
    | Web Realtime Broadcasting (Laravel Reverb)
    |--------------------------------------------------------------------------
    */
    'realtime_enabled' => filter_var(env('NOTIFICATIONS_REALTIME_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
