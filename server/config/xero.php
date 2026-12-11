<?php

/*
 * -------------------------------------------
 * Xero Extension Configuration
 * -------------------------------------------
 *
 * Fleetbase Cloud and any instance that sets XERO_CLIENT_ID and XERO_CLIENT_SECRET use the
 * Xero app named here. A self-hosted instance that leaves them empty enters its own Xero
 * app's client id and secret in the console (Admin > Xero), and Ledger keeps them encrypted.
 * The environment always wins, so an operator can lock the credentials down.
 */
return [
    'api' => [
        'version' => '0.1.0',
        'routing' => [
            'prefix'          => 'xero',
            'internal_prefix' => 'int',
        ],
    ],

    'client_id'     => env('XERO_CLIENT_ID'),
    'client_secret' => env('XERO_CLIENT_SECRET'),

    // Ledger builds the redirect URI as {base}/ledger/accounting/xero/callback. Set this only
    // when Xero must send the browser somewhere else (a proxy in front of the API, say); it has
    // to be exactly what is registered in the Xero app, and it still has to reach that route.
    'redirect_uri' => env('XERO_REDIRECT_URI'),

    // Xero's endpoints. They only change for tests.
    'authorize_url'   => env('XERO_AUTHORIZE_URL', 'https://login.xero.com/identity/connect/authorize'),
    'token_url'       => env('XERO_TOKEN_URL', 'https://identity.xero.com/connect/token'),
    'connections_url' => env('XERO_CONNECTIONS_URL', 'https://api.xero.com/connections'),
    'api_url'         => env('XERO_API_URL', 'https://api.xero.com/api.xro/2.0'),

    // What the user is asked to allow. Xero adds scopes to earlier consent and never removes
    // them, and a new scope means every user consents again, so ask only for what is used.
    'scopes' => [
        'openid',
        'profile',
        'email',
        'offline_access',
        'accounting.contacts',
        'accounting.invoices',
        'accounting.payments',
        'accounting.settings.read',
    ],

    // Seconds to wait for Xero before giving up on a call.
    'timeout' => (int) env('XERO_TIMEOUT', 30),

    // Xero allows 60 calls a minute and 1,000 (free plans) or 5,000 a day per organisation,
    // and reports what is left on every response. Sync pauses by itself once that many or
    // fewer calls are left, just before Xero would start refusing them.
    'minute_reserve' => (int) env('XERO_MINUTE_RESERVE', 10),
    'daily_reserve'  => (int) env('XERO_DAILY_RESERVE', 20),
];
