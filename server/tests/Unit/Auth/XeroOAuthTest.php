<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Xero\Auth\AppCredentials;
use Fleetbase\Xero\Auth\XeroOAuth;
use Fleetbase\Xero\Client\XeroRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-11 10:00:00');
    config()->set('xero.client_id', 'client-id');
    config()->set('xero.client_secret', 'client-secret');
    config()->set('xero.redirect_uri', null);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function xeroOAuth(HttpFactory $http): XeroOAuth
{
    return new XeroOAuth($http, new AppCredentials());
}

const XERO_TEST_REDIRECT = 'https://api.example.test/ledger/accounting/xero/callback';

test('the authorise URL asks Xero for a code with the scopes sync needs', function () {
    $url = xeroOAuth(xeroHttp())->authorizeUrl('state-123', XERO_TEST_REDIRECT);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://login.xero.com/identity/connect/authorize?')
        ->and($query)->toBe([
            'response_type' => 'code',
            'client_id'     => 'client-id',
            'redirect_uri'  => XERO_TEST_REDIRECT,
            'scope'         => 'openid profile email offline_access accounting.contacts accounting.invoices accounting.payments accounting.settings.read',
            'state'         => 'state-123',
        ])
        // Spaces in the scope are %20, which is what Xero documents.
        ->and($url)->toContain('scope=openid%20profile');
});

test('the redirect URI from the environment replaces the one Ledger built', function () {
    config()->set('xero.redirect_uri', 'https://proxy.example.test/callback');

    expect(xeroOAuth(xeroHttp())->authorizeUrl('s', XERO_TEST_REDIRECT))->toContain('redirect_uri=https%3A%2F%2Fproxy.example.test%2Fcallback');
});

test('nobody is sent to Xero without app credentials or with a redirect URI Xero would refuse', function () {
    expect(fn () => xeroOAuth(xeroHttp())->authorizeUrl('s', 'http://api.example.test/ledger/accounting/xero/callback'))
        ->toThrow(RuntimeException::class, 'Xero only accepts an https redirect URI');

    config()->set('xero.client_secret', null);
    AppCredentialsWithoutDatabase::$saved = [];

    expect(fn () => (new XeroOAuth(xeroHttp(), new AppCredentialsWithoutDatabase()))->authorizeUrl('s', XERO_TEST_REDIRECT))
        ->toThrow(RuntimeException::class, 'An administrator must add Xero app credentials');
});

/** App credentials whose saved values come from the test instead of the database. */
class AppCredentialsWithoutDatabase extends AppCredentials
{
    public static array $saved = [];

    protected function saved(): array
    {
        return static::$saved;
    }
}

test('a code is exchanged for tokens that say who connected and until when', function () {
    $access = xeroJwt(['xero_userid' => 'user-from-access', 'authentication_event_id' => 'event-1', 'scope' => ['openid', 'accounting.invoices']]);
    $id     = xeroJwt(['xero_userid' => 'user-1', 'sub' => 'sub-1', 'email' => 'pat@example.test', 'given_name' => 'Pat', 'family_name' => 'Lee']);
    $http   = xeroHttp(['identity.xero.com/connect/token' => HttpFactory::response(['access_token' => $access, 'id_token' => $id, 'refresh_token' => 'refresh-1', 'expires_in' => 1800, 'token_type' => 'Bearer'])]);

    $tokens = xeroOAuth($http)->exchangeCode('the-code', XERO_TEST_REDIRECT);

    expect($tokens->accessToken)->toBe($access)
        ->and($tokens->refreshToken)->toBe('refresh-1')
        ->and($tokens->expiresAt->format('Y-m-d H:i:s'))->toBe('2026-12-11 10:30:00')
        // Xero's refresh tokens last 60 days.
        ->and($tokens->refreshExpiresAt->format('Y-m-d'))->toBe('2027-02-09')
        ->and($tokens->scopes)->toBe(['openid', 'accounting.invoices'])
        ->and($tokens->subject)->toBe('user-1')
        ->and($tokens->meta)->toBe(['authentication_event_id' => 'event-1', 'xero_user_name' => 'Pat Lee', 'xero_user_email' => 'pat@example.test']);

    $http->assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === 'https://identity.xero.com/connect/token'
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('client-id:client-secret'))
            && $request->isForm()
            && $request->data() === ['grant_type' => 'authorization_code', 'code' => 'the-code', 'redirect_uri' => XERO_TEST_REDIRECT];
    });
});

test('tokens without an id token or a refresh token are still read', function () {
    $access = xeroJwt(['xero_userid' => 'user-from-access']);
    $http   = xeroHttp(['*' => HttpFactory::response(['access_token' => $access, 'scope' => 'openid  email'])]);

    $tokens = xeroOAuth($http)->exchangeCode('the-code', XERO_TEST_REDIRECT);

    expect($tokens->subject)->toBe('user-from-access')
        ->and($tokens->refreshToken)->toBeNull()
        ->and($tokens->refreshExpiresAt)->toBeNull()
        ->and($tokens->scopes)->toBe(['openid', 'email'])
        // Xero's access tokens last 30 minutes when it does not say.
        ->and($tokens->expiresAt->format('H:i'))->toBe('10:30')
        ->and($tokens->meta)->toBe([]);
});

test('an opaque token has no claims', function () {
    $oauth = xeroOAuth(xeroHttp());

    expect($oauth->claims('opaque-token'))->toBe([])
        ->and($oauth->claims(null))->toBe([])
        ->and($oauth->claims('a.!!!.c'))->toBe([])
        ->and($oauth->claims('a.' . base64_encode('"just a string"') . '.c'))->toBe([])
        ->and($oauth->claims(xeroJwt(['sub' => 'x'])))->toBe(['sub' => 'x']);
});

test('a refused code tells the user why', function (int $status, array $body, string $reason) {
    $http = xeroHttp(['*' => HttpFactory::response($body, $status)]);

    expect(fn () => xeroOAuth($http)->exchangeCode('the-code', XERO_TEST_REDIRECT))
        ->toThrow(RuntimeException::class, "Xero did not complete the connection: {$reason}. Try again.");
})->with([
    'expired code'    => [400, ['error' => 'invalid_grant'], 'the authorisation code had expired or was already used'],
    'bad credentials' => [400, ['error' => 'invalid_client'], "Xero did not accept this instance's Xero app credentials"],
    'anything else'   => [500, [], 'Xero answered with HTTP 500'],
]);

test('an answer without an access token is refused', function () {
    $http = xeroHttp(['*' => HttpFactory::response(['token_type' => 'Bearer'])]);

    expect(fn () => xeroOAuth($http)->exchangeCode('the-code', XERO_TEST_REDIRECT))->toThrow(RuntimeException::class, 'Xero did not return an access token.');
});

test('a refresh sends the refresh token and returns the new pair', function () {
    $http = xeroHttp(['*' => HttpFactory::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 1800])]);

    $tokens = xeroOAuth($http)->refresh('old-refresh');

    expect($tokens->accessToken)->toBe('new-access')->and($tokens->refreshToken)->toBe('new-refresh')->and($tokens->subject)->toBeNull();
    $http->assertSent(fn (Request $request) => $request->data() === ['grant_type' => 'refresh_token', 'refresh_token' => 'old-refresh']);
});

test('a refused refresh is thrown as Xero answered it', function () {
    $http = xeroHttp(['*' => HttpFactory::response(['error' => 'invalid_grant'], 400, ['Xero-Correlation-Id' => 'corr-2'])]);

    expect(fn () => xeroOAuth($http)->refresh('old-refresh'))->toThrow(function (XeroRequestException $e) {
        expect($e->status)->toBe(400)->and($e->json()['error'])->toBe('invalid_grant')->and($e->correlationId)->toBe('corr-2');
    });
});

test('app credentials are checked without involving a user', function () {
    $http = xeroHttp(['*' => HttpFactory::response(['access_token' => 'app-token'])]);

    expect(xeroOAuth($http)->checkAppCredentials())->toBe(['ok' => true, 'message' => 'Xero accepted the client ID and secret.']);
    $http->assertSent(fn (Request $request) => $request->data() === ['grant_type' => 'client_credentials', 'scope' => 'app.connections']);
});

test('the check tells wrong credentials from everything else', function () {
    $wrong   = xeroOAuth(xeroHttp(['*' => HttpFactory::response(['error' => 'invalid_client'], 400)]))->checkAppCredentials();
    $scope   = xeroOAuth(xeroHttp(['*' => HttpFactory::response(['error' => 'invalid_scope'], 400)]))->checkAppCredentials();
    $down    = xeroOAuth(xeroHttp(['*' => HttpFactory::response('', 503)]))->checkAppCredentials();
    $offline = xeroOAuth(xeroHttp(fn () => throw new ConnectionException('no route')))->checkAppCredentials();

    config()->set('xero.client_id', null);
    AppCredentialsWithoutDatabase::$saved = [];
    $missing                              = (new XeroOAuth(xeroHttp(), new AppCredentialsWithoutDatabase()))->checkAppCredentials();

    expect($wrong['ok'])->toBeFalse()
        ->and($wrong['message'])->toContain('does not recognise')
        // Xero looked the credentials up before it objected to the scope, so they are right.
        ->and($scope['ok'])->toBeTrue()
        ->and($down)->toBe(['ok' => false, 'message' => 'Xero is unavailable right now. Try again in a few minutes.'])
        ->and($offline)->toBe(['ok' => false, 'message' => 'Xero could not be reached from this server.'])
        ->and($missing)->toBe(['ok' => false, 'message' => 'Enter a client ID and a client secret first.']);
});

test('only organisations are listed as tenants', function () {
    $http = xeroHttp(['api.xero.com/connections*' => HttpFactory::response([
        ['id' => 'conn-1', 'authEventId' => 'event-1', 'tenantId' => 'tenant-1', 'tenantType' => 'ORGANISATION', 'tenantName' => 'Acme Ltd'],
        ['id' => 'conn-2', 'authEventId' => 'event-1', 'tenantId' => 'tenant-2', 'tenantType' => 'PRACTICEMANAGER', 'tenantName' => 'A practice'],
        ['id' => 'conn-3', 'authEventId' => 'event-1', 'tenantId' => 'tenant-3', 'tenantType' => 'ORGANISATION', 'tenantName' => ''],
        ['id' => 'conn-4', 'tenantType' => 'ORGANISATION'],
        'not a connection',
    ])]);

    $tenants = xeroOAuth($http)->tenants('access-token', 'event-1');

    expect($tenants)->toHaveCount(2)
        ->and($tenants[0])->toBeInstanceOf(Tenant::class)
        ->and($tenants[0]->id)->toBe('tenant-1')
        ->and($tenants[0]->name)->toBe('Acme Ltd')
        ->and($tenants[0]->attributes)->toBe(['connection_id' => 'conn-1', 'auth_event_id' => 'event-1'])
        ->and($tenants[1]->name)->toBe('Xero organisation');

    $http->assertSent(fn (Request $request) => $request->url() === 'https://api.xero.com/connections?authEventId=event-1' && $request->hasHeader('Authorization', 'Bearer access-token'));
});

test('listing tenants without an event asks for all of them, and a refusal is thrown', function () {
    $http = xeroHttp(['*' => HttpFactory::response([])]);
    expect(xeroOAuth($http)->tenants('access-token'))->toBe([]);
    $http->assertSent(fn (Request $request) => $request->url() === 'https://api.xero.com/connections');

    $refusing = xeroHttp(['*' => HttpFactory::response(['Detail' => 'TokenExpired'], 401)]);
    expect(fn () => xeroOAuth($refusing)->tenants('access-token'))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(401));
});

test('a tenant is filled in with its country, currency and short code', function () {
    $http = xeroHttp(['api.xero.com/api.xro/2.0/Organisation' => HttpFactory::response(['Organisations' => [[
        'Name' => 'Acme Limited', 'CountryCode' => 'NZ', 'BaseCurrency' => 'NZD', 'ShortCode' => '!23eYt', 'IsDemoCompany' => false,
    ]]])]);

    $tenant = xeroOAuth($http)->describeTenant('access-token', new Tenant('tenant-1', 'Acme Ltd', attributes: ['connection_id' => 'conn-1']));

    expect($tenant->id)->toBe('tenant-1')
        ->and($tenant->name)->toBe('Acme Limited')
        ->and($tenant->country)->toBe('NZ')
        ->and($tenant->currency)->toBe('NZD')
        ->and($tenant->attributes)->toBe(['connection_id' => 'conn-1', 'short_code' => '!23eYt', 'is_demo' => false]);

    $http->assertSent(fn (Request $request) => $request->hasHeader('xero-tenant-id', 'tenant-1'));
});

test('a tenant that cannot be described is returned as it was', function () {
    $tenant = new Tenant('tenant-1', 'Acme Ltd');

    expect(xeroOAuth(xeroHttp(['*' => HttpFactory::response('', 403)]))->describeTenant('access-token', $tenant))->toBe($tenant)
        ->and(xeroOAuth(xeroHttp(['*' => HttpFactory::response(['Organisations' => []])]))->describeTenant('access-token', $tenant))->toBe($tenant)
        ->and(xeroOAuth(xeroHttp(fn () => throw new ConnectionException('no route')))->describeTenant('access-token', $tenant))->toBe($tenant);
});

test('a connection is deleted by its own id', function () {
    $http = xeroHttp(['*' => HttpFactory::response('', 204)]);

    xeroOAuth($http)->deleteConnection('access-token', 'conn-1');

    $http->assertSent(fn (Request $request) => $request->method() === 'DELETE' && $request->url() === 'https://api.xero.com/connections/conn-1');

    expect(fn () => xeroOAuth(xeroHttp(['*' => HttpFactory::response('', 404)]))->deleteConnection('access-token', 'conn-1'))->toThrow(XeroRequestException::class);
});
