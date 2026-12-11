<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\XeroProvider;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

/** The provider as the container builds it, talking to a fake Xero. */
function xeroProvider(HttpFactory $http): XeroProvider
{
    $container = Container::getInstance();
    $container->instance(HttpFactory::class, $http);
    $container->instance('http', $http);

    return $container->make(XeroProvider::class);
}

function xeroCredential(?string $refreshToken = 'refresh-token'): AccountingCredential
{
    $credential = new AccountingCredential();
    $credential->forceFill(['uuid' => 'credential-1', 'access_token' => 'access-token', 'refresh_token' => $refreshToken]);

    return $credential;
}

const XERO_PROVIDER_REDIRECT = 'https://api.example.test/ledger/accounting/xero/callback';

beforeEach(function () {
    xeroDatabase();
    config()->set('xero.client_id', 'client-id');
    config()->set('xero.client_secret', 'client-secret');
    config()->set('xero.redirect_uri', null);
});

test('Xero says who it is and what it can do', function () {
    $provider = xeroProvider(xeroHttp());

    expect($provider)->toBeInstanceOf(AccountingProvider::class)
        ->and($provider->key())->toBe('xero')
        ->and($provider->label())->toBe('Xero')
        ->and(array_keys(array_filter($provider->capabilities())))->toEqualCanonicalizing(Capability::ALL)
        ->and(array_column($provider->credentialFields(), 'key'))->toBe(['client_id', 'client_secret'])
        ->and(array_column($provider->credentialFields(), 'secret'))->toBe([false, true])
        ->and($provider->isConfigured())->toBeTrue()
        ->and($provider->credentialSource())->toBe('env');

    config()->set('xero.client_secret', null);
    expect($provider->isConfigured())->toBeFalse()
        ->and($provider->credentialSource())->toBe('none');
});

test('the authorise URL comes from the OAuth flow', function () {
    expect(xeroProvider(xeroHttp())->authorizeUrl('state-1', XERO_PROVIDER_REDIRECT))->toStartWith('https://login.xero.com/identity/connect/authorize?')->toContain('state=state-1');
});

test('a callback is turned into tokens and the organisations just authorised, described', function () {
    $access = xeroJwt(['xero_userid' => 'user-1', 'authentication_event_id' => 'event-1']);
    $http   = xeroHttp([
        'identity.xero.com/connect/token'              => HttpFactory::response(['access_token' => $access, 'refresh_token' => 'refresh-1', 'expires_in' => 1800]),
        'api.xero.com/connections?authEventId=event-1' => HttpFactory::response([['id' => 'conn-1', 'tenantId' => 'tenant-1', 'tenantType' => 'ORGANISATION', 'tenantName' => 'Acme Ltd']]),
        'api.xero.com/api.xro/2.0/Organisation'        => HttpFactory::response(['Organisations' => [['Name' => 'Acme Limited', 'CountryCode' => 'NZ', 'BaseCurrency' => 'NZD', 'ShortCode' => 'abc']]]),
    ]);

    $result = xeroProvider($http)->handleCallback(['code' => 'the-code', 'state' => 'state-1'], XERO_PROVIDER_REDIRECT);

    expect($result->tokens->accessToken)->toBe($access)
        ->and($result->tokens->subject)->toBe('user-1')
        ->and($result->tenants)->toHaveCount(1)
        ->and($result->tenants[0]->id)->toBe('tenant-1')
        ->and($result->tenants[0]->name)->toBe('Acme Limited')
        ->and($result->tenants[0]->country)->toBe('NZ')
        ->and($result->tenants[0]->currency)->toBe('NZD');
});

test('when Xero lists nothing for this authorisation, everything the user connected is offered', function () {
    $access = xeroJwt(['authentication_event_id' => 'event-1']);
    $many   = array_map(fn (int $n) => ['id' => "conn-{$n}", 'tenantId' => "tenant-{$n}", 'tenantType' => 'ORGANISATION', 'tenantName' => "Org {$n}"], range(1, 11));
    $http   = xeroHttp([
        'identity.xero.com/connect/token'              => HttpFactory::response(['access_token' => $access]),
        'api.xero.com/connections?authEventId=event-1' => HttpFactory::response([]),
        'api.xero.com/connections'                     => HttpFactory::response($many),
    ]);

    $result = xeroProvider($http)->handleCallback(['code' => 'the-code'], XERO_PROVIDER_REDIRECT);

    // More organisations than are worth a call each: they are listed by name only.
    expect($result->tenants)->toHaveCount(11)->and($result->tenants[0]->country)->toBeNull();
    $http->assertSentCount(3);
});

test('a token that names no authorisation lists every organisation once', function () {
    $http = xeroHttp([
        'identity.xero.com/connect/token' => HttpFactory::response(['access_token' => 'opaque']),
        'api.xero.com/connections'        => HttpFactory::response([]),
    ]);

    expect(xeroProvider($http)->handleCallback(['code' => 'the-code'], XERO_PROVIDER_REDIRECT)->tenants)->toBe([]);
    $http->assertSentCount(2);
});

test('a callback without consent or without a code tells the user what happened', function () {
    $provider = xeroProvider(xeroHttp());

    expect(fn () => $provider->handleCallback(['error' => 'access_denied'], XERO_PROVIDER_REDIRECT))->toThrow(RuntimeException::class, 'access was not allowed')
        ->and(fn () => $provider->handleCallback(['error' => 'server_error'], XERO_PROVIDER_REDIRECT))->toThrow(RuntimeException::class, 'Xero did not complete the connection (server_error). Try again.')
        ->and(fn () => $provider->handleCallback(['state' => 'state-1'], XERO_PROVIDER_REDIRECT))->toThrow(RuntimeException::class, 'without an authorisation code')
        ->and(fn () => $provider->handleCallback(['code' => ['array']], XERO_PROVIDER_REDIRECT))->toThrow(RuntimeException::class, 'without an authorisation code');
});

test('a refresh returns the new token pair', function () {
    $http = xeroHttp(['*' => HttpFactory::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 1800])]);

    $tokens = xeroProvider($http)->refresh(xeroCredential());

    expect($tokens->accessToken)->toBe('new-access')->and($tokens->refreshToken)->toBe('new-refresh');
    $http->assertSent(fn (Request $request) => $request['refresh_token'] === 'refresh-token');
});

test('a refresh Xero refuses says whether to reconnect or to fix the app credentials', function () {
    $refuse = fn (int $status, array $body) => fn () => xeroProvider(xeroHttp(['*' => HttpFactory::response($body, $status)]))->refresh(xeroCredential());

    expect($refuse(400, ['error' => 'invalid_grant']))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::REAUTHORISE)
            ->and($e->error->code)->toBe('refresh_refused')
            ->and($e->error->providerStatus)->toBe(400)
            ->and($e->error->providerBody)->toContain('invalid_grant')
            ->and($e->getPrevious())->toBeInstanceOf(XeroRequestException::class);
    })->and($refuse(400, ['error' => 'invalid_client']))->toThrow(function (AccountingSyncException $e) {
        // Reconnecting would not help: the queue keeps trying until an administrator fixes it.
        expect($e->error->class)->toBe(SyncError::RETRY)->and($e->error->code)->toBe('invalid_client');
    })->and($refuse(503, []))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(503));

    expect(fn () => xeroProvider(xeroHttp())->refresh(xeroCredential(null)))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::REAUTHORISE)->and($e->error->code)->toBe('no_refresh_token');
    });
});

test('disconnecting removes this organisation\'s connection in Xero and nothing else', function () {
    $http = xeroHttp([
        'api.xero.com/connections' => HttpFactory::response([
            ['id' => 'conn-other', 'tenantId' => 'another-tenant', 'tenantType' => 'ORGANISATION', 'tenantName' => 'Other'],
            ['id' => 'conn-1', 'tenantId' => XERO_TEST_TENANT, 'tenantType' => 'ORGANISATION', 'tenantName' => 'Acme Ltd'],
        ]),
        'api.xero.com/connections/conn-1' => HttpFactory::response('', 204),
    ]);

    xeroProvider($http)->disconnect(xeroSavedConnection());

    $calls = $http->recorded()->map(fn (array $pair) => $pair[0]->method() . ' ' . $pair[0]->url())->all();
    expect($calls)->toBe(['GET https://api.xero.com/connections', 'DELETE https://api.xero.com/connections/conn-1']);
});

test('disconnecting leaves Xero alone when there is nothing to remove or someone else still uses it', function () {
    // The organisation is no longer among the user's connections.
    $gone = xeroHttp(['api.xero.com/connections' => HttpFactory::response([])]);
    xeroProvider($gone)->disconnect(xeroSavedConnection());
    $gone->assertSentCount(1);

    // No token, or no organisation chosen yet.
    $silent = xeroHttp();
    xeroProvider($silent)->disconnect(xeroConnection([], null));
    xeroProvider($silent)->disconnect(xeroConnection(['external_id' => null]));
    $silent->assertNothingSent();

    // Another company on this instance is connected to the same organisation.
    xeroSavedConnection(['company_uuid' => 'company-2', 'external_id' => 'shared-tenant']);
    xeroProvider($silent)->disconnect(xeroSavedConnection(['company_uuid' => 'company-3', 'external_id' => 'shared-tenant']));
    $silent->assertNothingSent();
});

test('everything else is handed to the class that knows how', function () {
    xeroDefaultMappings($connection = xeroSavedConnection(['provider_state' => ['short_code' => 'abc']]));
    $http = xeroApi([
        'GET Currencies'               => ['Currencies' => [['Code' => 'USD']]],
        'GET Contacts/contact_abc123'  => ['Contacts' => [['ContactID' => 'xero-contact-1']]],
        'PUT Invoices'                 => ['Invoices' => [['InvoiceID' => 'xero-inv-1', 'Total' => 110.0]]],
        'GET Invoices/xero-inv-1'      => ['Invoices' => [['InvoiceID' => 'xero-inv-1', 'Status' => 'AUTHORISED', 'AmountDue' => 110.0]]],
        'POST Invoices/xero-inv-1'     => ['Invoices' => [['InvoiceID' => 'xero-inv-1', 'Status' => 'VOIDED']]],
        'PUT Payments'                 => ['Payments' => [['PaymentID' => 'xero-pay-1']]],
        'GET Payments?*'               => ['Payments' => [['PaymentID' => 'xero-pay-9', 'Amount' => 5, 'Invoice' => ['InvoiceID' => 'xero-inv-1']]]],
    ]);
    $provider     = xeroProvider($http);
    $customerLink = xeroLink(['local_type' => AccountingLink::TYPE_CUSTOMER, 'external_id' => 'xero-contact-1']);
    $invoiceLink  = xeroLink(['external_id' => 'xero-inv-1']);

    expect($provider->fetchReferenceData($connection, ReferenceKind::CURRENCY))->toHaveCount(1)
        ->and($provider->pushContact($connection, xeroCustomer())->externalId)->toBe('xero-contact-1')
        ->and($provider->pushInvoice($connection, xeroInvoice(), $customerLink)->externalId)->toBe('xero-inv-1')
        ->and($provider->pushPayment($connection, xeroPayment(), xeroInvoice(), $invoiceLink)->externalId)->toBe('xero-pay-1')
        ->and($provider->voidInvoice($connection, xeroInvoice(), $invoiceLink)->state)->toBe(PushResult::VOIDED)
        ->and($provider->pullPayments($connection)[0]->externalId)->toBe('xero-pay-9')
        ->and($provider->classify(new XeroRequestException('GET', 'https://api.xero.com/x', 503))->class)->toBe(SyncError::RETRY)
        ->and($provider->deepLink($connection, $invoiceLink))->toContain('InvoiceID=xero-inv-1');
});
