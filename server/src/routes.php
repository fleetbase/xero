<?php

use Fleetbase\Http\Middleware\AdminGuard;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

$prefix         = Config::get('xero.api.routing.prefix', 'xero');
$internalPrefix = Config::get('xero.api.routing.internal_prefix', 'int');

/*
|--------------------------------------------------------------------------
| Xero Extension Routes
|--------------------------------------------------------------------------
|
| Connecting, mapping, syncing and the OAuth callback all belong to Ledger
| (`ledger/int/v1/accounting/...` and `ledger/accounting/xero/callback`). The
| extension only adds what the instance administrator's setup screen needs:
| the redirect URI to register with Xero, and a check of the app credentials.
|
*/

Route::prefix(is_string($prefix) ? $prefix : 'xero')->namespace('Fleetbase\Xero\Http\Controllers')->group(
    function ($router) use ($internalPrefix) {
        $router->prefix(is_string($internalPrefix) ? $internalPrefix : 'int')->group(
            function ($router) {
                $router->group(
                    ['prefix' => 'v1', 'middleware' => ['fleetbase.protected', AdminGuard::class]],
                    function ($router) {
                        $router->get('app', 'XeroAppController@show');
                        $router->post('app/test', 'XeroAppController@test');
                    }
                );
            }
        );
    }
);
