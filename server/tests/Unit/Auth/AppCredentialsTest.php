<?php

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Xero\Auth\AppCredentials;

beforeEach(function () {
    xeroDatabase();
    config()->set('xero.client_id', null);
    config()->set('xero.client_secret', null);
    config()->set('xero.redirect_uri', null);
});

test('nothing is configured until credentials come from somewhere', function () {
    $credentials = new AppCredentials();

    expect($credentials->configured())->toBeFalse()
        ->and($credentials->clientId())->toBeNull()
        ->and($credentials->clientSecret())->toBeNull()
        ->and($credentials->source())->toBe(AppCredentials::SOURCE_NONE);
});

test('the environment provides the credentials', function () {
    config()->set('xero.client_id', ' env-id ');
    config()->set('xero.client_secret', 'env-secret');
    $credentials = new AppCredentials();

    expect($credentials->configured())->toBeTrue()
        ->and($credentials->clientId())->toBe('env-id')
        ->and($credentials->clientSecret())->toBe('env-secret')
        ->and($credentials->source())->toBe(AppCredentials::SOURCE_ENV);
});

test('what an administrator saved is used when the environment has nothing', function () {
    AccountingCredentials::saveApp('xero', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret']);
    $credentials = new AppCredentials();

    expect($credentials->configured())->toBeTrue()
        ->and($credentials->clientId())->toBe('saved-id')
        ->and($credentials->clientSecret())->toBe('saved-secret')
        ->and($credentials->source())->toBe(AppCredentials::SOURCE_SAVED);
});

test('the environment wins over what was saved, and is never mixed with it', function () {
    AccountingCredentials::saveApp('xero', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret']);

    config()->set('xero.client_id', 'env-id');
    config()->set('xero.client_secret', 'env-secret');
    expect((new AppCredentials())->clientId())->toBe('env-id')
        ->and((new AppCredentials())->clientSecret())->toBe('env-secret');

    // Half an environment is not a pair: the saved pair is used whole.
    config()->set('xero.client_secret', '');
    expect((new AppCredentials())->clientId())->toBe('saved-id')
        ->and((new AppCredentials())->clientSecret())->toBe('saved-secret')
        ->and((new AppCredentials())->source())->toBe(AppCredentials::SOURCE_SAVED);
});

test('half-saved credentials are not configured', function () {
    AccountingCredentials::saveApp('xero', ['client_id' => 'saved-id']);

    expect((new AppCredentials())->configured())->toBeFalse()
        ->and((new AppCredentials())->source())->toBe(AppCredentials::SOURCE_NONE);
});

test('a database that cannot be read is the same as nothing saved', function () {
    Illuminate\Container\Container::getInstance()->make('db')->connection('testing')->getSchemaBuilder()->drop('ledger_accounting_credentials');

    expect((new AppCredentials())->configured())->toBeFalse();
});

test('the redirect URI is the one Ledger built unless the environment overrides it', function () {
    $credentials = new AppCredentials();

    expect($credentials->redirectUri('https://api.example.test/ledger/accounting/xero/callback'))->toBe('https://api.example.test/ledger/accounting/xero/callback');

    config()->set('xero.redirect_uri', ' https://proxy.example.test/xero/callback ');

    expect($credentials->redirectUri('https://api.example.test/ledger/accounting/xero/callback'))->toBe('https://proxy.example.test/xero/callback')
        ->and($credentials->redirectUri())->toBe('https://proxy.example.test/xero/callback');
});

test('with nothing passed, Ledger is asked for the redirect URI it would send', function () {
    // Ledger reads its system settings for this; none are stored, so it falls back to APP_URL.
    expect((new AppCredentials())->redirectUri())->toBe('https://api.example.test/ledger/accounting/xero/callback');
});

test('Xero only redirects to https, or to http on localhost', function () {
    $credentials = new AppCredentials();

    expect($credentials->redirectUriIsAllowed('https://api.example.test/ledger/accounting/xero/callback'))->toBeTrue()
        ->and($credentials->redirectUriIsAllowed('http://localhost:8000/ledger/accounting/xero/callback'))->toBeTrue()
        ->and($credentials->redirectUriIsAllowed('http://127.0.0.1:8000/ledger/accounting/xero/callback'))->toBeFalse()
        ->and($credentials->redirectUriIsAllowed('http://api.example.test/ledger/accounting/xero/callback'))->toBeFalse()
        ->and($credentials->redirectUriIsAllowed('not a url'))->toBeFalse();
});
