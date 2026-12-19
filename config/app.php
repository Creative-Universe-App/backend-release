<?php

return [
    'development_admin' => env('CU_DEVELOPMENT_ADMIN', false),
    'development_password_change' => env('CU_DEVELOPMENT_PASSWORD_CHANGE', false),
    'development_portal' => env('CU_DEVELOPMENT_PORTAL', false),
    'development_mysql_login' => env('CU_DEVELOPMENT_MYSQL_LOGIN', false),
    'staging_portal_gateway_token' => env('CU_STAGING_PORTAL_GATEWAY_TOKEN'),
    'doran_api_url' => env('DORAN_API_URL'),
    'doran_api_key' => env('DORAN_API_KEY'),
    'doran_api_subject_field' => env('DORAN_API_SUBJECT_FIELD'),
    'doran_api_name_field' => env('DORAN_API_NAME_FIELD'),
    'development_design_calendar' => json_decode((string) env('CU_DEVELOPMENT_DESIGN_CALENDAR', ''), true),
    'development_design_external_categories' => json_decode((string) env('CU_DEVELOPMENT_DESIGN_EXTERNAL_CATEGORIES', ''), true),
    'development_creative_profile_specializations' => json_decode((string) env('CU_DEVELOPMENT_CREATIVE_PROFILE_SPECIALIZATIONS', ''), true),
    'development_creative_assessment_rubrics' => json_decode((string) env('CU_DEVELOPMENT_CREATIVE_ASSESSMENT_RUBRICS', ''), true),
    'development_doran_accounts' => json_decode((string) env('CU_DEVELOPMENT_DORAN_ACCOUNTS', ''), true),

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

    'debug' => (bool) env('APP_DEBUG', false),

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
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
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
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
