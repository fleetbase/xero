<?php

namespace Fleetbase\Xero\Auth;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Xero\Client\XeroRequestException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Xero's OAuth 2.0 authorization-code flow, and the connections (organisations) a token reaches.
 *
 * One token set belongs to one Xero user and covers every organisation that user connected to
 * the app, so nothing here knows about a Fleetbase company: Ledger stores what this returns.
 */
class XeroOAuth
{
    /** Xero's refresh tokens last 60 days from the last time they were used. */
    public const REFRESH_TOKEN_DAYS = 60;

    /** How many organisations are looked up for their country and currency after a callback. */
    public const DESCRIBE_LIMIT = 10;

    public function __construct(protected HttpFactory $http, protected AppCredentials $credentials)
    {
    }

    /**
     * Where the user's browser goes to allow the connection.
     *
     * @throws \RuntimeException when the instance has no Xero app, or its redirect URI is one Xero would refuse
     */
    public function authorizeUrl(string $state, string $redirectUri): string
    {
        if (!$this->credentials->configured()) {
            throw new \RuntimeException('An administrator must add Xero app credentials before anyone can connect.');
        }

        $redirectUri = $this->credentials->redirectUri($redirectUri);

        // Xero would show its own error page; saying it here tells the user what to fix.
        if (!$this->credentials->redirectUriIsAllowed($redirectUri)) {
            throw new \RuntimeException("Xero only accepts an https redirect URI, and this instance's is {$redirectUri}. Set the public https address of the API, then try again.");
        }

        $query = http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->credentials->clientId(),
            'redirect_uri'  => $redirectUri,
            'scope'         => implode(' ', (array) config('xero.scopes', [])),
            'state'         => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return rtrim((string) config('xero.authorize_url'), '?') . '?' . $query;
    }

    /**
     * Trade the code Xero sent to the callback for tokens.
     *
     * @throws \RuntimeException with a message for the user when Xero refuses the code
     */
    public function exchangeCode(string $code, string $redirectUri): TokenSet
    {
        try {
            return $this->tokenSet($this->token([
                'grant_type'   => 'authorization_code',
                'code'         => $code,
                'redirect_uri' => $this->credentials->redirectUri($redirectUri),
            ]));
        } catch (XeroRequestException $e) {
            $reason = match ($e->json()['error'] ?? null) {
                'invalid_grant'  => 'the authorisation code had expired or was already used',
                'invalid_client' => "Xero did not accept this instance's Xero app credentials",
                default          => 'Xero answered with HTTP ' . $e->status,
            };

            throw new \RuntimeException("Xero did not complete the connection: {$reason}. Try again.", 0, $e);
        }
    }

    /**
     * Get a new access and refresh token. Xero retires the refresh token that was sent, so the
     * pair returned must be saved; if the answer is lost, the old one still works for 30 minutes.
     *
     * @throws XeroRequestException when Xero refuses; a 400 means the refresh token is no longer good
     */
    public function refresh(string $refreshToken): TokenSet
    {
        return $this->tokenSet($this->token([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]));
    }

    /**
     * Ask Xero whether it knows this instance's client id and secret, without involving a user.
     *
     * It requests an app-only token (the client credentials grant). Xero checks the id and
     * secret before anything else, so only `invalid_client` means they are wrong; any other
     * answer, such as a scope this kind of app may not have, still means Xero recognised them.
     *
     * @return array{ok: bool, message: string}
     */
    public function checkAppCredentials(): array
    {
        if (!$this->credentials->configured()) {
            return ['ok' => false, 'message' => 'Enter a client ID and a client secret first.'];
        }

        try {
            $this->token(['grant_type' => 'client_credentials', 'scope' => 'app.connections']);
        } catch (XeroRequestException $e) {
            if (($e->json()['error'] ?? null) === 'invalid_client') {
                return ['ok' => false, 'message' => 'Xero does not recognise this client ID and secret. Copy them again from your Xero app.'];
            }

            if ($e->status >= 500) {
                return ['ok' => false, 'message' => 'Xero is unavailable right now. Try again in a few minutes.'];
            }
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'Xero could not be reached from this server.'];
        }

        return ['ok' => true, 'message' => 'Xero accepted the client ID and secret.'];
    }

    /**
     * The organisations a token reaches.
     *
     * @param string|null $authEventId only those connected in the authorisation with this id
     *                                 (the access token's `authentication_event_id`)
     *
     * @return Tenant[] organisations only: a token can also reach practice tenants, which have no books
     */
    public function tenants(string $accessToken, ?string $authEventId = null): array
    {
        $url      = (string) config('xero.connections_url');
        $response = $this->request()->withToken($accessToken)->get($url, array_filter(['authEventId' => $authEventId]));
        $this->throwUnlessSuccessful('GET', $url, $response);

        $tenants = [];
        foreach ((array) $response->json() as $connection) {
            if (!is_array($connection) || ($connection['tenantType'] ?? null) !== 'ORGANISATION' || empty($connection['tenantId'])) {
                continue;
            }

            $tenants[] = new Tenant(
                id: (string) $connection['tenantId'],
                name: (string) ($connection['tenantName'] ?? '') ?: 'Xero organisation',
                attributes: [
                    // Disconnecting takes this id, not the tenant id.
                    'connection_id' => $connection['id'] ?? null,
                    'auth_event_id' => $connection['authEventId'] ?? null,
                ],
            );
        }

        return $tenants;
    }

    /**
     * Fill in an organisation's country, base currency and short code (used for links into
     * Xero). The connection works without them, so a failure here leaves the tenant as it was.
     */
    public function describeTenant(string $accessToken, Tenant $tenant): Tenant
    {
        try {
            $url      = rtrim((string) config('xero.api_url'), '/') . '/Organisation';
            $response = $this->request()->withToken($accessToken)->withHeaders(['xero-tenant-id' => $tenant->id])->get($url);
            $this->throwUnlessSuccessful('GET', $url, $response);
        } catch (\Throwable) {
            return $tenant;
        }

        $organisation = $response->json('Organisations.0');
        if (!is_array($organisation)) {
            return $tenant;
        }

        return new Tenant(
            id: $tenant->id,
            name: (string) ($organisation['Name'] ?? $tenant->name),
            country: $organisation['CountryCode'] ?? null,
            currency: $organisation['BaseCurrency'] ?? null,
            attributes: array_merge($tenant->attributes, array_filter([
                'short_code' => $organisation['ShortCode'] ?? null,
                'is_demo'    => $organisation['IsDemoCompany'] ?? null,
            ], fn ($value) => $value !== null)),
        );
    }

    /**
     * Remove one organisation's connection to the app. The tokens keep working for the user's
     * other organisations.
     *
     * @param string $connectionId the connection's own id from `tenants()`, not the tenant id
     *
     * @throws XeroRequestException
     */
    public function deleteConnection(string $accessToken, string $connectionId): void
    {
        $url      = rtrim((string) config('xero.connections_url'), '/') . '/' . rawurlencode($connectionId);
        $response = $this->request()->withToken($accessToken)->delete($url);
        $this->throwUnlessSuccessful('DELETE', $url, $response);
    }

    /**
     * The claims inside one of Xero's JSON Web Tokens, without checking its signature.
     *
     * The signature is not checked because of where the tokens come from and what the claims
     * are used for. They arrive straight from Xero's token endpoint, over TLS, in answer to a
     * request made with this app's client secret, so nobody else can have written them (OpenID
     * Connect allows relying on that in the code flow instead of validating the signature).
     * And the claims only label the token set: which Xero user connected, and which
     * authorisation to list organisations for. Nobody is signed in to Fleetbase with them.
     *
     * @return array<string, mixed> empty when the token is not a JWT
     */
    public function claims(?string $jwt): array
    {
        $parts = explode('.', (string) $jwt);
        if (count($parts) !== 3) {
            return [];
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims  = $payload === false ? null : json_decode($payload, true);

        return is_array($claims) ? $claims : [];
    }

    /**
     * Call Xero's token endpoint. The client id and secret go in a Basic authorization header.
     *
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     *
     * @throws XeroRequestException
     */
    protected function token(array $fields): array
    {
        $url      = (string) config('xero.token_url');
        $response = $this->request()
            ->asForm()
            ->withBasicAuth((string) $this->credentials->clientId(), (string) $this->credentials->clientSecret())
            ->post($url, $fields);

        $this->throwUnlessSuccessful('POST', $url, $response);

        return (array) $response->json();
    }

    /**
     * @param array<string, mixed> $payload the token endpoint's answer
     */
    protected function tokenSet(array $payload): TokenSet
    {
        if (empty($payload['access_token']) || !is_string($payload['access_token'])) {
            throw new \RuntimeException('Xero did not return an access token.');
        }

        $now     = CarbonImmutable::now();
        $access  = $this->claims($payload['access_token']);
        $id      = $this->claims($payload['id_token'] ?? null);
        $refresh = isset($payload['refresh_token']) && is_string($payload['refresh_token']) ? $payload['refresh_token'] : null;
        $scopes  = $payload['scope'] ?? $access['scope'] ?? [];

        return new TokenSet(
            accessToken: $payload['access_token'],
            refreshToken: $refresh,
            expiresAt: $now->addSeconds((int) ($payload['expires_in'] ?? 1800)),
            refreshExpiresAt: $refresh === null ? null : $now->addDays(self::REFRESH_TOKEN_DAYS),
            scopes: is_string($scopes) ? array_values(array_filter(explode(' ', $scopes))) : array_values((array) $scopes),
            // Xero's id for the user. The id token has it when the profile scope was granted,
            // the access token always does.
            subject: $id['xero_userid'] ?? $access['xero_userid'] ?? $id['sub'] ?? null,
            meta: array_filter([
                'authentication_event_id' => $access['authentication_event_id'] ?? null,
                'xero_user_name'          => $id['name'] ?? (trim(($id['given_name'] ?? '') . ' ' . ($id['family_name'] ?? '')) ?: null),
                'xero_user_email'         => $id['email'] ?? null,
            ]),
        );
    }

    protected function request(): PendingRequest
    {
        return $this->http->acceptJson()->timeout((int) config('xero.timeout', 30));
    }

    /**
     * @throws XeroRequestException
     */
    protected function throwUnlessSuccessful(string $method, string $url, Response $response): void
    {
        if (!$response->successful()) {
            throw new XeroRequestException($method, $url, $response->status(), $response->body(), $response->headers(), $response->header('Xero-Correlation-Id') ?: null);
        }
    }
}
