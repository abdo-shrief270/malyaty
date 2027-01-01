<?php

// Merged by NotificationsServiceProvider::register(), so `config:cache` keeps these values as it does those of
// config/*.php. The analyser only knows that folder.
$env = fn (string $name): ?string => is_string($value = env($name)) && $value !== '' ? $value : null; // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

return [
    // The hour of the workspace's day in which the reminders of the day are made. In the app they are there at once.
    // A run that was missed is caught up by the ones of the next two hours; the same for the emails.
    'reminder_hour' => 8,

    // Push and email go out from the first hour and before the second, in the timezone of the workspace. The morning's email
    // and the summaries go out in the first. Also said in /packages/contracts/openapi/notifications.yaml.
    'from_hour' => 9,
    'to_hour' => 21,

    // What is late is told when it became so in the last days, and not what was late long before.
    'late_days' => 3,

    // Older ones are deleted.
    'keep_days' => 90,

    // All notification emails and summaries of one day (UTC, as the mail plan counts) together. The rest of the plan is for
    // sign-up and password mails, which nobody can do without.
    'daily_emails' => (int) ($env('NOTIFICATIONS_DAILY_EMAILS') ?? 40),

    // And of those, for one person in all their workspaces, so that nobody uses up everybody's.
    'daily_emails_each' => 3,

    // How long a push service keeps a message for a device that is off, in seconds. After half a day "due today" is old.
    'push_ttl' => 43200,

    // Push to browsers. `php artisan notifications:keys` prints a pair. Without both it is not offered.
    'web_push' => [
        'public_key' => $env('WEB_PUSH_PUBLIC_KEY'),
        'private_key' => $env('WEB_PUSH_PRIVATE_KEY'),
        // Whom the push service can write to: `mailto:` or https. The web app's address when it is not set.
        'subject' => $env('WEB_PUSH_SUBJECT'),
    ],

    // Push to the phone app. The service account is the JSON file of Firebase, as it is or in base64; the rest is what the app
    // needs and is not secret. Without the first three it is not offered.
    'fcm' => [
        'service_account' => $env('FCM_SERVICE_ACCOUNT'),
        'sender_id' => $env('FCM_SENDER_ID'),
        'api_key' => $env('FCM_API_KEY'),
        'android_app_id' => $env('FCM_ANDROID_APP_ID'),
        'ios_app_id' => $env('FCM_IOS_APP_ID'),
    ],
];
