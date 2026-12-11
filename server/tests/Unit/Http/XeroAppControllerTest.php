<?php

use Fleetbase\Xero\Auth\AppCredentials;
use Fleetbase\Xero\Auth\XeroOAuth;
use Fleetbase\Xero\Http\Controllers\XeroAppController;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    xeroDatabase();
    config()->set('xero.client_id', 'client-id');
    config()->set('xero.client_secret', 'client-secret');
    config()->set('xero.redirect_uri', null);
});

test('the setup screen is told the redirect URI to register and where the credentials come from', function () {
    $response = (new XeroAppController())->show(new AppCredentials());

    expect($response->getData(true))->toBe([
        'redirect_uri'         => 'https://api.example.test/ledger/accounting/xero/callback',
        'redirect_uri_allowed' => true,
        'configured'           => true,
        'source'               => 'env',
    ]);
});

test('a redirect URI Xero would refuse is flagged, and no secret is ever returned', function () {
    config()->set('xero.redirect_uri', 'http://fleetbase.internal/ledger/accounting/xero/callback');
    config()->set('xero.client_id', null);

    $data = (new XeroAppController())->show(new AppCredentials())->getData(true);

    expect($data['redirect_uri_allowed'])->toBeFalse()
        ->and($data['configured'])->toBeFalse()
        ->and($data['source'])->toBe('none')
        ->and(json_encode($data))->not->toContain('client-secret');
});

test('the test button reports what Xero made of the credentials', function () {
    $accepted = (new XeroAppController())->test(new XeroOAuth(xeroHttp(['*' => HttpFactory::response(['access_token' => 'app-token'])]), new AppCredentials()));
    $refused  = (new XeroAppController())->test(new XeroOAuth(xeroHttp(['*' => HttpFactory::response(['error' => 'invalid_client'], 400)]), new AppCredentials()));

    expect($accepted->getData(true))->toBe(['ok' => true, 'message' => 'Xero accepted the client ID and secret.'])
        ->and($refused->getData(true)['ok'])->toBeFalse();
});
