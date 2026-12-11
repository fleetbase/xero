<?php

namespace Fleetbase\Xero\Auth;

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;

/**
 * The Xero app this instance connects with: its client id and secret, and where they came from.
 *
 * The environment wins. Without it, the values an instance administrator saved in the console
 * are used; Ledger keeps those, encrypted, and hands them over as an array of field key to value.
 */
class AppCredentials
{
    public const SOURCE_ENV   = 'env';
    public const SOURCE_SAVED = 'saved';
    public const SOURCE_NONE  = 'none';

    public function clientId(): ?string
    {
        return $this->value('client_id');
    }

    public function clientSecret(): ?string
    {
        return $this->value('client_secret');
    }

    /**
     * Whether both the client id and the secret exist.
     */
    public function configured(): bool
    {
        return $this->clientId() !== null && $this->clientSecret() !== null;
    }

    /**
     * Where the credentials in use come from: `env`, `saved` or `none`.
     */
    public function source(): string
    {
        if ($this->fromConfig('client_id') !== null && $this->fromConfig('client_secret') !== null) {
            return self::SOURCE_ENV;
        }

        return $this->configured() ? self::SOURCE_SAVED : self::SOURCE_NONE;
    }

    /**
     * The redirect URI to register in the Xero app and to send with every authorisation.
     *
     * Ledger passes the one it built; `XERO_REDIRECT_URI` replaces it when set. Called with no
     * argument (the admin screen), Ledger is asked for the one it would pass.
     */
    public function redirectUri(?string $default = null): string
    {
        $override = config('xero.redirect_uri');

        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        return $default ?? app(ConnectionManager::class)->redirectUri('xero');
    }

    /**
     * Xero only redirects to https addresses, except http://localhost for testing.
     */
    public function redirectUriIsAllowed(string $uri): bool
    {
        $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));
        $host   = strtolower((string) parse_url($uri, PHP_URL_HOST));

        return $scheme === 'https' || ($scheme === 'http' && $host === 'localhost');
    }

    protected function value(string $key): ?string
    {
        // The id and the secret are taken from the same place, so a half-filled environment
        // never pairs with the other half from the admin screen.
        if ($this->fromConfig('client_id') !== null && $this->fromConfig('client_secret') !== null) {
            return $this->fromConfig($key);
        }

        $saved = $this->saved()[$key] ?? null;

        return is_string($saved) && trim($saved) !== '' ? trim($saved) : null;
    }

    protected function fromConfig(string $key): ?string
    {
        $value = config('xero.' . $key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * What the instance administrator saved, or nothing.
     *
     * @return array<string, mixed>
     */
    protected function saved(): array
    {
        try {
            return AccountingCredentials::app('xero') ?? [];
        } catch (\Throwable) {
            // No database yet (Ledger's tables are still to be migrated): same as nothing saved.
            return [];
        }
    }
}
