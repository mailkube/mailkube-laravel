<?php

declare(strict_types=1);

/**
 * Configuration for the mailkube/mailkube-laravel package.
 *
 * Publish it with:
 *
 *     php artisan vendor:publish --tag=mailkube-config
 *
 * Publishing is optional. The package merges these defaults, so an application that only sets
 * the environment variables never needs the file at all.
 */
return [

    /*
    |---------------------------------------------------------------------------------------------
    | Credentials
    |---------------------------------------------------------------------------------------------
    |
    | Every value here is null by default, and null means "not configured" rather than "empty".
    | The package omits an unset value entirely when it builds the SDK client, so the SDK's own
    | environment fallbacks still apply. Writing an explicit null through would defeat them.
    |
    */

    'api_key' => env('MAILKUBE_API_KEY'),

    'base_url' => env('MAILKUBE_BASE_URL'),

    'timeout' => env('MAILKUBE_TIMEOUT'),

    /*
    |---------------------------------------------------------------------------------------------
    | Logging
    |---------------------------------------------------------------------------------------------
    |
    | The name of a channel from `config/logging.php`. Set it and the SDK writes its request and
    | response metadata (never bodies, never the API key) through Laravel's logging stack at debug
    | level. Leave it null and the SDK stays silent unless its own `MAILKUBE_LOG` environment
    | variable says otherwise.
    |
    */

    'log_channel' => env('MAILKUBE_LOG_CHANNEL'),

    /*
    |---------------------------------------------------------------------------------------------
    | Inbound webhooks
    |---------------------------------------------------------------------------------------------
    |
    | `path` is null by default, which means NO route is registered. An HTTP endpoint that appears
    | in an application merely because a package was installed is a surprise, so opting in is
    | explicit. Set it to something like 'webhooks/mailkube' to enable it. The path then answers
    | GET with mailkube's registration handshake and POST with deliveries.
    |
    | The routes default to the `api` middleware group, which has no session. Both are exempt from
    | Laravel's CSRF middleware in any group, because neither the probe nor a delivery carries a
    | token. Keep authentication middleware off them: the signature is the authentication.
    |
    | `secret` is read on POST alone. mailkube shows it once registration has succeeded, so the
    | handshake is answered before it is set.
    |
    */

    'webhooks' => [

        'path' => env('MAILKUBE_WEBHOOK_PATH'),

        'middleware' => ['api'],

        'secret' => env('MAILKUBE_WEBHOOK_SECRET'),

        /*
         * Seconds of clock skew tolerated on a signature timestamp. Null uses the SDK's own
         * default, which is the value the platform documents; set it only if you have a reason.
         */
        'tolerance' => env('MAILKUBE_WEBHOOK_TOLERANCE'),

    ],

];
