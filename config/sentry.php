<?php

use App\Services\Monitoring\ErrorReport;

/*
 * Sentry emails the maintainer when the live site hits an error. App\Services\Monitoring\ErrorReport
 * decides what an alert may contain; the switches here stop anything else being gathered at all.
 * The package fills in any setting missing from this file, and its own defaults gather more, so
 * tests/Feature/Monitoring/ErrorReportTest.php checks that every switch the package has is off here.
 */
return [
    // Only the live site reports errors, whatever is in a development or test environment.
    'dsn' => env('APP_ENV') === 'production' ? env('SENTRY_LARAVEL_DSN') : null,

    // The git commit that scripts/release.sh gives the running container.
    'release' => env('APP_RELEASE_IDENTIFIER'),
    'environment' => env('APP_ENV', 'production'),
    'server_name' => 'website',

    'before_send' => [ErrorReport::class, 'keepOnlyWhatIsAllowed'],

    // Errors only: no performance traces, scheduled-task check-ins, logs or metrics.
    'before_send_transaction' => [ErrorReport::class, 'sendNothing'],
    'before_send_check_in' => [ErrorReport::class, 'sendNothing'],
    'before_send_log' => [ErrorReport::class, 'sendNothing'],
    'before_send_metric' => [ErrorReport::class, 'sendNothing'],
    'traces_sample_rate' => null,
    'profiles_sample_rate' => null,
    'enable_logs' => false,
    'enable_metrics' => false,
    'spotlight' => false,

    // Without this, the site's requests to other services would carry Sentry headers.
    'trace_propagation_targets' => [],

    // The default integrations read the request, the server and the source code around an error.
    'default_integrations' => false,
    'send_default_pii' => false,
    'max_request_body_size' => 'none',
    'context_lines' => null,
    'max_breadcrumbs' => 0,

    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'queue_info' => false,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],

    'crons' => [
        'monitor_scheduled_tasks' => false,
    ],

    'tracing' => [
        'queue_job_transactions' => false,
        'queue_jobs' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'sql_origin' => false,
        'views' => false,
        'livewire' => false,
        'http_client_requests' => false,
        'http_client_requests_origin' => false,
        'cache' => false,
        'redis_commands' => false,
        'redis_origin' => false,
        'notifications' => false,
        'missing_routes' => false,
        'continue_after_response' => false,
        'gen_ai' => false,
        'gen_ai_invoke_agent' => false,
        'gen_ai_chat' => false,
        'gen_ai_execute_tool' => false,
        'gen_ai_embeddings' => false,
        'gen_ai_evaluate' => false,
        'default_integrations' => false,
    ],
];
