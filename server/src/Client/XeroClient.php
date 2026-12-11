<?php

namespace Fleetbase\Xero\Client;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;

/**
 * Calls Xero's Accounting API for one connection.
 *
 * It adds what every call needs (the connection's access token, the organisation's tenant id,
 * JSON), an idempotency key on writes, and it keeps an eye on Xero's limits: each response says
 * how many calls are left for the organisation this minute and today, and once few are left
 * the client refuses further calls until the limit has had time to reset.
 *
 * A failed call throws `XeroRequestException` (Xero answered with an error) or lets Laravel's
 * `ConnectionException` through (Xero could not be reached). Neither is decided here:
 * `Support\XeroErrorClassifier` turns them into what the queue should do next.
 */
class XeroClient
{
    public function __construct(protected HttpFactory $http, protected Cache $cache)
    {
    }

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     */
    public function get(AccountingConnection $connection, string $path, array $query = [], array $headers = []): XeroResponse
    {
        return $this->send('GET', $connection, $path, $query, null, $headers);
    }

    /**
     * Create or update: Xero's POST does either, depending on whether the record is identified.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    public function post(AccountingConnection $connection, string $path, array $body, array $query = []): XeroResponse
    {
        return $this->send('POST', $connection, $path, $query, $body);
    }

    /**
     * Create only: Xero's PUT refuses a record that already exists.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    public function put(AccountingConnection $connection, string $path, array $body, array $query = []): XeroResponse
    {
        return $this->send('PUT', $connection, $path, $query, $body);
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     *
     * @throws AccountingSyncException                     when the connection has no token or no organisation
     * @throws XeroThrottledException                      when the organisation's limit is used up and the call was not sent
     * @throws XeroRequestException                        when Xero answers with an error status
     * @throws \Illuminate\Http\Client\ConnectionException when Xero cannot be reached
     */
    protected function send(string $method, AccountingConnection $connection, string $path, array $query = [], ?array $body = null, array $headers = []): XeroResponse
    {
        $token  = $connection->credential?->access_token;
        $tenant = $connection->external_id;

        if (empty($token)) {
            throw AccountingSyncException::reauthorise('The Xero connection has no access token. Reconnect Xero to carry on.', 'no_token');
        }

        if (empty($tenant)) {
            throw AccountingSyncException::reauthorise('No Xero organisation is chosen for this connection. Reconnect Xero and pick one.', 'no_tenant');
        }

        $this->refuseWhilePaused($tenant);

        $url     = rtrim((string) config('xero.api_url', 'https://api.xero.com/api.xro/2.0'), '/') . '/' . ltrim($path, '/');
        $headers = array_merge(['xero-tenant-id' => $tenant], $headers);

        if ($body !== null && ($key = $this->idempotencyKey($method, $path, $body)) !== null) {
            $headers['Idempotency-Key'] = $key;
        }

        $options = ['query' => $query];
        if ($body !== null) {
            $options['json'] = $body;
        }

        $response = $this->http
            ->acceptJson()
            ->withToken($token)
            ->withHeaders($headers)
            ->timeout((int) config('xero.timeout', 30))
            ->send($method, $url, array_filter($options, fn ($option) => $option !== []));

        $this->rememberLimits($tenant, $response);

        // Xero names each request, and its support team asks for that name when something
        // needs tracing, so it travels with both the answer and the error.
        $correlationId = $response->header('Xero-Correlation-Id') ?: null;

        if (!$response->successful()) {
            throw new XeroRequestException($method, $url, $response->status(), $response->body(), $response->headers(), $correlationId);
        }

        $data = $response->json();

        return new XeroResponse($response->status(), is_array($data) ? $data : [], $response->headers(), $correlationId);
    }

    /**
     * The key Xero uses to recognise a repeated write.
     *
     * Ledger gives one key per job and record. Xero ties a key to one exact request (method,
     * URL and body) for six minutes and rejects it on any other, so Ledger's key is combined
     * with all three: a retry of the very same request sends the same key and gets the first
     * answer back, and anything else (a second write in the job, or the same write after a
     * mapping was corrected) sends a new one.
     *
     * @param array<string, mixed> $body
     */
    protected function idempotencyKey(string $method, string $path, array $body): ?string
    {
        // Outside a push (reading lists, pulling payments) Ledger has no key, and nothing is written.
        $key = AccountingSync::idempotencyKey();

        return is_string($key) && $key !== '' ? hash('sha256', $key . '|' . $method . '|' . $path . '|' . json_encode($body)) : null;
    }

    /**
     * Stop before sending when an earlier response said the organisation is out of calls.
     */
    protected function refuseWhilePaused(string $tenant): void
    {
        $pause = $this->cache->get($this->pauseKey($tenant));

        if (is_array($pause) && isset($pause['until'], $pause['limit']) && $pause['until'] > CarbonImmutable::now()->getTimestamp()) {
            throw new XeroThrottledException((string) $pause['limit'], CarbonImmutable::createFromTimestamp((int) $pause['until'], 'UTC'));
        }
    }

    /**
     * Read what Xero says is left of the organisation's limits and note a pause when it is
     * time to stop.
     *
     * Xero counts in fixed windows and only says when a window ends on a 429 (`Retry-After`).
     * Before that the end is unknown, so the pause is a full minute for the minute limit and
     * an hour for the daily one; after the hour one call goes through to look again.
     */
    protected function rememberLimits(string $tenant, Response $response): void
    {
        if ($response->status() === 429) {
            $seconds = max(1, (int) ($response->header('Retry-After') ?: 60));
            $limit   = str_contains(strtolower((string) $response->header('X-Rate-Limit-Problem')), 'day') ? XeroThrottledException::DAY : XeroThrottledException::MINUTE;
            $this->pause($tenant, $limit, $seconds);

            return;
        }

        $day    = $response->header('X-DayLimit-Remaining');
        $minute = $response->header('X-MinLimit-Remaining');

        if (is_numeric($day) && (int) $day <= (int) config('xero.daily_reserve', 20)) {
            $this->pause($tenant, XeroThrottledException::DAY, 3600);
        } elseif (is_numeric($minute) && (int) $minute <= (int) config('xero.minute_reserve', 10)) {
            $this->pause($tenant, XeroThrottledException::MINUTE, 60);
        }
    }

    protected function pause(string $tenant, string $limit, int $seconds): void
    {
        $this->cache->put($this->pauseKey($tenant), ['limit' => $limit, 'until' => CarbonImmutable::now()->getTimestamp() + $seconds], $seconds);
    }

    protected function pauseKey(string $tenant): string
    {
        return 'xero:pause:' . $tenant;
    }
}
