<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Client\XeroResponse;
use Fleetbase\Xero\Client\XeroThrottledException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;

beforeEach(fn () => CarbonImmutable::setTestNow('2026-12-11 10:00:00'));
afterEach(fn () => CarbonImmutable::setTestNow());

/** Run a callback the way Ledger's queue runs a push: with a job and its key in place. */
function xeroDuringJob(string $key, callable $callback): mixed
{
    $job = new AccountingSyncJob();
    $job->forceFill(['uuid' => 'job-1']);

    return AccountingSync::during($job, $key, $callback);
}

test('every call carries the token, the organisation and asks for JSON', function () {
    $http   = xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Invoices' => [['InvoiceID' => 'inv-1']]], 200, ['Xero-Correlation-Id' => 'corr-9'])]);
    $client = xeroClient($http);

    $response = $client->get(xeroConnection(), '/Invoices/inv-1', ['unitdp' => 4], ['If-Modified-Since' => '2026-12-01T00:00:00']);

    expect($response)->toBeInstanceOf(XeroResponse::class)
        ->and($response->status)->toBe(200)
        ->and($response->correlationId)->toBe('corr-9')
        ->and($response->first('Invoices'))->toBe(['InvoiceID' => 'inv-1'])
        ->and($response->all('Invoices'))->toHaveCount(1)
        ->and($response->first('Contacts'))->toBeNull()
        ->and($response->all('Contacts'))->toBe([]);

    $http->assertSent(function (Request $request) {
        return $request->method() === 'GET'
            && $request->url() === 'https://api.xero.com/api.xro/2.0/Invoices/inv-1?unitdp=4'
            && $request->hasHeader('Authorization', 'Bearer access-token')
            && $request->hasHeader('xero-tenant-id', XERO_TEST_TENANT)
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('If-Modified-Since', '2026-12-01T00:00:00')
            && !$request->hasHeader('Idempotency-Key');
    });
});

test('a response without a JSON body reads as empty', function () {
    $client   = xeroClient(xeroHttp(['*' => Illuminate\Http\Client\Factory::response('', 204)]));
    $response = $client->post(xeroConnection(), 'Invoices/inv-1', ['Status' => 'VOIDED']);

    expect($response->status)->toBe(204)
        ->and($response->data)->toBe([])
        ->and($response->correlationId)->toBeNull()
        ->and((new XeroResponse(200, ['Invoices' => 'oops']))->all('Invoices'))->toBe([])
        ->and((new XeroResponse(200, ['Invoices' => ['oops']]))->first('Invoices'))->toBeNull();
});

test('a write outside a push carries no idempotency key', function () {
    $http = xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Contacts' => []])]);

    xeroClient($http)->put(xeroConnection(), 'Contacts', ['Name' => 'Acme']);

    $http->assertSent(fn (Request $request) => $request->method() === 'PUT' && !$request->hasHeader('Idempotency-Key') && $request['Name'] === 'Acme');
});

test('a write during a push carries a key that is the same for the same request only', function () {
    $http   = xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Invoices' => []])]);
    $client = xeroClient($http);

    xeroDuringJob('ledger-key', function () use ($client) {
        $client->put(xeroConnection(), 'Invoices', ['InvoiceNumber' => 'INV-1']);
        $client->put(xeroConnection(), 'Invoices', ['InvoiceNumber' => 'INV-1']);
        // The same job, after a mapping was corrected: another body, so another key.
        $client->put(xeroConnection(), 'Invoices', ['InvoiceNumber' => 'INV-1', 'Reference' => 'changed']);
        $client->post(xeroConnection(), 'Invoices', ['InvoiceNumber' => 'INV-1']);
        // Reading never carries one.
        $client->get(xeroConnection(), 'Invoices');
    });
    xeroDuringJob('another-key', fn () => $client->put(xeroConnection(), 'Invoices', ['InvoiceNumber' => 'INV-1']));

    $keys = $http->recorded()->map(fn (array $pair) => $pair[0]->header('Idempotency-Key')[0] ?? null)->all();

    expect($keys[0])->toBeString()->toHaveLength(64)
        ->and($keys[1])->toBe($keys[0])
        ->and($keys[2])->not->toBe($keys[0])
        ->and($keys[3])->not->toBe($keys[0])
        ->and($keys[4])->toBeNull()
        ->and($keys[5])->not->toBe($keys[0]);
});

test('a connection without a token or an organisation asks to be reconnected before any call', function () {
    $client = xeroClient(xeroHttp());

    expect(fn () => $client->get(xeroConnection([], null), 'Invoices'))
        ->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::REAUTHORISE)->and($e->error->code)->toBe('no_token');
        })
        ->and(fn () => $client->get(xeroConnection(['external_id' => null]), 'Invoices'))
        ->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::REAUTHORISE)->and($e->error->code)->toBe('no_tenant');
        });
});

test('an error answer is thrown with everything the log needs', function () {
    $body   = xeroValidationError('Invoice # must be unique.');
    $client = xeroClient(xeroHttp(['*' => Illuminate\Http\Client\Factory::response($body, 400, ['Xero-Correlation-Id' => 'corr-4'])]));

    try {
        $client->put(xeroConnection(), 'Invoices', ['InvoiceNumber' => 'INV-1']);
        $this->fail('Expected the 400 to be thrown.');
    } catch (XeroRequestException $e) {
        expect($e->status)->toBe(400)
            ->and($e->method)->toBe('PUT')
            ->and($e->url)->toBe('https://api.xero.com/api.xro/2.0/Invoices')
            ->and($e->correlationId)->toBe('corr-4')
            ->and($e->json()['Type'])->toBe('ValidationException')
            ->and($e->header('xero-correlation-id'))->toBe('corr-4')
            ->and($e->header('Retry-After'))->toBeNull()
            ->and($e->getMessage())->toContain('HTTP 400');
    }
});

test('an error with a plain text body has no JSON, and headers may be plain strings', function () {
    $e = new XeroRequestException('GET', 'https://api.xero.com/x', 503, 'The Xero API is currently offline for maintenance', ['Retry-After' => '30', 'X-Empty' => []]);

    expect($e->json())->toBe([])
        ->and($e->header('retry-after'))->toBe('30')
        ->and($e->header('X-Empty'))->toBeNull();
});

test('Xero being unreachable is left for the classifier', function () {
    $http = xeroHttp(fn () => throw new ConnectionException('Connection timed out'));

    expect(fn () => xeroClient($http)->get(xeroConnection(), 'Invoices'))->toThrow(ConnectionException::class);
});

test('calls stop for a minute once the minute limit is nearly used', function () {
    $http   = xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Invoices' => []], 200, ['X-MinLimit-Remaining' => '10', 'X-DayLimit-Remaining' => '4000'])]);
    $client = xeroClient($http);

    // The call that brought the news still succeeds.
    $client->get(xeroConnection(), 'Invoices');

    try {
        $client->get(xeroConnection(), 'Invoices');
        $this->fail('Expected the second call to be held back.');
    } catch (XeroThrottledException $e) {
        expect($e->limit)->toBe(XeroThrottledException::MINUTE)
            ->and($e->retryAt->format('H:i:s'))->toBe('10:01:00')
            ->and($e->getMessage())->toContain('minute limit');
    }

    // Another organisation has its own limits.
    $client->get(xeroConnection(['external_id' => 'another-tenant']), 'Invoices');
    $http->assertSentCount(2);

    // And once the minute is over the first one may call again.
    CarbonImmutable::setTestNow('2026-12-11 10:01:01');
    $client->get(xeroConnection(), 'Invoices');
    $http->assertSentCount(3);
});

test('calls stop for an hour once the daily limit is nearly used', function () {
    $client = xeroClient(xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Invoices' => []], 200, ['X-MinLimit-Remaining' => '50', 'X-DayLimit-Remaining' => '20'])]));
    $client->get(xeroConnection(), 'Invoices');

    expect(fn () => $client->get(xeroConnection(), 'Invoices'))->toThrow(function (XeroThrottledException $e) {
        expect($e->limit)->toBe(XeroThrottledException::DAY)->and($e->retryAt->format('H:i:s'))->toBe('11:00:00');
    });
});

test('plenty left of both limits pauses nothing', function () {
    $http   = xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Invoices' => []], 200, ['X-MinLimit-Remaining' => '59', 'X-DayLimit-Remaining' => '4999'])]);
    $client = xeroClient($http);

    $client->get(xeroConnection(), 'Invoices');
    $client->get(xeroConnection(), 'Invoices');

    $http->assertSentCount(2);
});

test('a 429 is thrown and holds later calls back for as long as Xero says', function (array $headers, string $limit, string $until) {
    $http   = xeroHttp(['*' => Illuminate\Http\Client\Factory::response('', 429, $headers)]);
    $client = xeroClient($http);

    expect(fn () => $client->get(xeroConnection(), 'Invoices'))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(429))
        ->and(fn () => $client->get(xeroConnection(), 'Invoices'))->toThrow(function (XeroThrottledException $e) use ($limit, $until) {
            expect($e->limit)->toBe($limit)->and($e->retryAt->format('H:i:s'))->toBe($until);
        });

    $http->assertSentCount(1);
})->with([
    'minute limit'    => [['Retry-After' => '42', 'X-Rate-Limit-Problem' => 'minute'], 'minute', '10:00:42'],
    'daily limit'     => [['Retry-After' => '7200', 'X-Rate-Limit-Problem' => 'day'], 'day', '12:00:00'],
    'no time given'   => [[], 'minute', '10:01:00'],
]);

test('a pause that is malformed or over is ignored', function () {
    $cache = new CacheRepository(new ArrayStore());
    $http  = xeroHttp(['*' => Illuminate\Http\Client\Factory::response(['Invoices' => []])]);

    $cache->put('xero:pause:' . XERO_TEST_TENANT, 'nonsense', 60);
    xeroClient($http, $cache)->get(xeroConnection(), 'Invoices');

    $cache->put('xero:pause:' . XERO_TEST_TENANT, ['limit' => 'minute', 'until' => CarbonImmutable::now()->getTimestamp() - 5], 60);
    xeroClient($http, $cache)->get(xeroConnection(), 'Invoices');

    $http->assertSentCount(2);
});
