<?php

use App\Models\User;
use RSL\LaravelCognito\Auth\SpatieRoleAdapter;

return [

    'region' => env('COGNITO_REGION'),
    'pool_id' => env('COGNITO_POOL_ID'),
    'domain' => env('COGNITO_DOMAIN'),
    'broker_compatibility' => (bool) env('COGNITO_BROKER_COMPATIBILITY', true),
    'client_id' => env('COGNITO_CLIENT_ID'),
    'client_secret' => env('COGNITO_CLIENT_SECRET'),
    'callback_uri' => env('COGNITO_CALLBACK_URI'),
    'logout_uri' => env('COGNITO_LOGOUT_URI'),
    'allow_local_http' => (bool) env('COGNITO_ALLOW_LOCAL_HTTP', false),
    'guard' => env('COGNITO_GUARD', 'web'),
    'routes' => [
        'enabled' => (bool) env('COGNITO_ROUTES_ENABLED', true),
        'prefix' => env('COGNITO_ROUTE_PREFIX', 'cognito'),
        'name_prefix' => env('COGNITO_ROUTE_NAME_PREFIX', 'cognito.'),
    ],
    'fallback' => env('COGNITO_FALLBACK', '/dashboard'),
    'frontend_teacher_profile' => env('FRONTEND_TEACHER_PROFILE'),
    'frontend_home' => env('MUSICTEACHER_HOME_URL'),
    'attempt_limit' => (int) env('COGNITO_ATTEMPT_LIMIT', 5),
    'attempt_lifetime' => (int) env('COGNITO_ATTEMPT_LIFETIME', 300),
    'clock_skew' => (int) env('COGNITO_CLOCK_SKEW', 30),
    'connect_timeout' => (int) env('COGNITO_CONNECT_TIMEOUT', 3),
    'request_timeout' => (int) env('COGNITO_REQUEST_TIMEOUT', 10),
    'cache_store' => env('COGNITO_CACHE_STORE', 'file'),
    'cache_prefix' => env('COGNITO_CACHE_PREFIX', 'cognito:jwks:'),
    'jwks_ttl' => (int) env('COGNITO_JWKS_TTL', 3600),
    'jwks_refresh_interval' => (int) env('COGNITO_JWKS_REFRESH_INTERVAL', 30),

    'user_resolver' => null,
    'first_login_redirect' => env('COGNITO_FIRST_LOGIN_REDIRECT'),
    'protect_web_routes' => false,
    'public_routes' => [],
    'blocked_roles' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('COGNITO_BLOCKED_ROLES', ''))),
        static fn (string $role): bool => $role !== '',
    )),
    'provisioning' => [
        'model' => User::class,
        'load_migrations' => false,
        'identity_table' => 'cognito_identities',
        'claims' => ['email' => 'email', 'username' => 'cognito:username', 'name' => 'name'],
        'columns' => ['email' => 'email', 'username' => null, 'name' => 'name', 'verified_at' => 'email_verified_at', 'disabled' => null],
    ],
    'roles' => [
        'enabled' => false, 'claim' => 'custom:user_role', 'map' => [],
        'adapter' => SpatieRoleAdapter::class,
        'preserve' => ['admin', 'super_admin'],
    ],
    'migration' => [
        'enabled' => (bool) env('COGNITO_MIGRATION_ENABLED', false),
        'secret' => env('COGNITO_MIGRATION_SECRET'),
        'username_column' => null,
        'requests_per_minute' => 30,
    ],
    'sync' => [
        'registration' => (bool) env('COGNITO_SYNC_REGISTRATION', false),
        'profile' => (bool) env('COGNITO_SYNC_PROFILE', false),
        'roles' => (bool) env('COGNITO_SYNC_ROLES', false),
        'role_attribute' => 'custom:user_role',
        'connection' => env('COGNITO_QUEUE_CONNECTION', 'database'), 'queue' => 'cognito',
    ],
    'password' => [
        'enabled' => (bool) env('COGNITO_PASSWORD_ENABLED', false),
        'recent_seconds' => 300, 'requests_per_minute' => 5,
        'legacy' => false,
        'legacy_authorizer' => null,
    ],
    'access_policy' => null,
    'admin' => [
        'enabled' => (bool) env('COGNITO_ADMIN_ENABLED', false),
        'authorization' => null,
        'features' => [
            'create' => false, 'update' => false, 'delete_attributes' => false,
            'confirm_signup' => false, 'set_password' => false, 'delete_identity' => false,
            'verify_email' => false,
        ],

        'create_attributes' => [],
        'update_attributes' => [],
        'delete_attributes' => [],
    ],
];
