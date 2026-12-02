<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => env('APP_ENV') === 'production' ? false : (bool) env('APP_DEBUG', false),

    'debug_blacklist' => [
        '_ENV' => [
            'APP_KEY',
            'DB_PASSWORD',
            'REDIS_PASSWORD',
            'MAIL_PASSWORD',
            'RESEND_API_KEY',
            'AWS_ACCESS_KEY_ID',
            'AWS_SECRET_ACCESS_KEY',
            'STRIPE_KEY',
            'STRIPE_SECRET',
            'STRIPE_WEBHOOK_SECRET',
            'QUICKBOOKS_CLIENT_ID',
            'QUICKBOOKS_CLIENT_SECRET',
            'MLS_FTP_PASSWORD',
            'GOOGLE_CLIENT_SECRET',
            'PASSPORT_PRIVATE_KEY',
            'PASSPORT_PUBLIC_KEY',
        ],
        '_SERVER' => [
            'APP_KEY',
            'DB_PASSWORD',
            'REDIS_PASSWORD',
            'MAIL_PASSWORD',
            'RESEND_API_KEY',
            'AWS_ACCESS_KEY_ID',
            'AWS_SECRET_ACCESS_KEY',
            'STRIPE_KEY',
            'STRIPE_SECRET',
            'STRIPE_WEBHOOK_SECRET',
            'QUICKBOOKS_CLIENT_ID',
            'QUICKBOOKS_CLIENT_SECRET',
            'MLS_FTP_PASSWORD',
            'GOOGLE_CLIENT_SECRET',
            'PASSPORT_PRIVATE_KEY',
            'PASSPORT_PUBLIC_KEY',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    'admin_app' => env('ADMIN_APP', 'https://teams.tojuco.com/'),
    'admin_app_img' => env('ADMIN_APP_IMG', 'https://teams.tojuco.com/_next/image?url=%2Fbcfloor.png&w=384&q=75'),
    'frontend_url' => env('FRONTEND_URL', env('ADMIN_APP', 'https://teams.tojuco.com')),
    'agent_url' => env('DEFAULT_AGENT_DOMAIN', env('AGENT_APP_URL', env('AGENT_URL', env('NEXT_PUBLIC_DEFAULT_AGENT_DOMAIN', null)))),
    'vendor_url' => env('DEFAULT_VENDOR_DOMAIN', env('VENDOR_APP_URL', env('VENDOR_URL', env('NEXT_PUBLIC_DEFAULT_VENDOR_DOMAIN', null)))),

    // Platform Production Domains (3 portals)
    'prod_admin_domain' => env('PROD_ADMIN_DOMAIN', env('DEFAULT_TEAMS_DOMAIN', 'teams.tojuco.com')),
    'prod_agent_domain' => env('PROD_AGENT_DOMAIN', env('DEFAULT_AGENT_DOMAIN', env('DEFAULT_BOOKINGS_DOMAIN', null))),
    'prod_vendor_domain' => env('PROD_VENDOR_DOMAIN', env('DEFAULT_VENDOR_DOMAIN', env('DEFAULT_VENDORS_DOMAIN', null))),

    // Platform Development Domains (3 portals)
    'dev_admin_domain' => env('DEV_ADMIN_DOMAIN', env('DEFAULT_ADMIN_DOMAIN', 'admin.dev.tojuco.com')),
    'dev_agent_domain' => env('DEV_AGENT_DOMAIN', env('DEFAULT_AGENT_DOMAIN', env('NEXT_PUBLIC_DEFAULT_AGENT_DOMAIN', 'my.dev.tojuco.com'))),
    'dev_vendor_domain' => env('DEV_VENDOR_DOMAIN', env('DEFAULT_VENDOR_DOMAIN', env('NEXT_PUBLIC_DEFAULT_VENDOR_DOMAIN', 'team.dev.tojuco.com'))),
];

