<?php

namespace Fleetbase\Xero;

use Fleetbase\Ledger\Accounting\AbstractAccountingProvider;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\DescribesCredentialSource;
use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Xero\Auth\AppCredentials;
use Fleetbase\Xero\Auth\XeroOAuth;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Pull\PaymentPoller;
use Fleetbase\Xero\Push\ContactPusher;
use Fleetbase\Xero\Push\InvoicePusher;
use Fleetbase\Xero\Push\PaymentPusher;
use Fleetbase\Xero\Reference\ReferenceFetcher;
use Fleetbase\Xero\Support\DeepLinks;
use Fleetbase\Xero\Support\XeroErrorClassifier;
use Illuminate\Database\Eloquent\Model;

/**
 * Xero, as Ledger's accounting sync sees it.
 *
 * Ledger owns the connection, the queue, the mapping and the log. This class is the list of
 * things Ledger may ask of Xero, and each one is handed to the class that knows how:
 * `Auth\XeroOAuth` to connect, `Push\*` to send, `Pull\PaymentPoller` and
 * `Reference\ReferenceFetcher` to read, `Support\XeroErrorClassifier` to explain a failure.
 */
class XeroProvider extends AbstractAccountingProvider implements DescribesCredentialSource
{
    public const KEY = 'xero';

    public function __construct(
        protected AppCredentials $credentials,
        protected XeroOAuth $oauth,
        protected ContactPusher $contacts,
        protected InvoicePusher $invoices,
        protected PaymentPusher $payments,
        protected PaymentPoller $poller,
        protected ReferenceFetcher $reference,
        protected XeroErrorClassifier $classifier,
        protected DeepLinks $links,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Xero';
    }

    public function capabilities(): array
    {
        return [
            Capability::PUSH_CONTACTS     => true,
            Capability::PUSH_INVOICES     => true,
            Capability::UPDATE_INVOICES   => true,
            Capability::VOID_INVOICES     => true,
            Capability::PUSH_PAYMENTS     => true,
            Capability::PULL_PAYMENTS     => true,
            // One sign-in to Xero can reach several organisations; the user picks one.
            Capability::MULTIPLE_TENANTS  => true,
            // A self-hosted instance registers its own Xero app and enters it in the console.
            Capability::ADMIN_CREDENTIALS => true,
        ];
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'Client ID', 'secret' => false, 'help' => 'From your app in the Xero developer portal, under Configuration.'],
            ['key' => 'client_secret', 'label' => 'Client secret', 'secret' => true, 'help' => 'Generate one in the same place. Xero shows it only once.'],
        ];
    }

    public function isConfigured(): bool
    {
        return $this->credentials->configured();
    }

    /**
     * The environment's credentials win over saved ones; Ledger's admin screen is told which.
     */
    public function credentialSource(): string
    {
        return $this->credentials->source();
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return $this->oauth->authorizeUrl($state, $redirectUri);
    }

    /**
     * Xero sends the browser back with a code, or with an error when the user said no.
     *
     * @param array<string, mixed> $query
     *
     * @throws \RuntimeException with a message for the user
     */
    public function handleCallback(array $query, string $redirectUri): AuthorizationResult
    {
        if (!empty($query['error'])) {
            throw new \RuntimeException($query['error'] === 'access_denied' ? 'Xero was not connected because access was not allowed. Connect again and choose "Allow access".' : 'Xero did not complete the connection (' . $query['error'] . '). Try again.');
        }

        if (empty($query['code']) || !is_string($query['code'])) {
            throw new \RuntimeException('Xero came back without an authorisation code. Try connecting again.');
        }

        $tokens = $this->oauth->exchangeCode($query['code'], $redirectUri);

        // Only the organisations ticked in this authorisation, not every one the same Xero
        // user connected before (for another company on this instance, say). If Xero lists
        // none for it, the full list is the better answer than "nothing to connect".
        $event   = $tokens->meta['authentication_event_id'] ?? null;
        $tenants = $this->oauth->tenants($tokens->accessToken, $event);
        if ($tenants === [] && $event !== null) {
            $tenants = $this->oauth->tenants($tokens->accessToken);
        }

        // Country and currency help the user tell organisations apart, at one call each.
        if (count($tenants) <= XeroOAuth::DESCRIBE_LIMIT) {
            $tenants = array_map(fn ($tenant) => $this->oauth->describeTenant($tokens->accessToken, $tenant), $tenants);
        }

        return new AuthorizationResult($tokens, $tenants);
    }

    /**
     * @throws AccountingSyncException when the refresh token is no longer good (the connection
     *                                 needs reconnecting) or the instance's app is not accepted
     */
    public function refresh(AccountingCredential $credential): TokenSet
    {
        if (empty($credential->refresh_token)) {
            throw AccountingSyncException::reauthorise('The Xero connection cannot renew itself. Reconnect Xero to carry on.', 'no_refresh_token');
        }

        try {
            return $this->oauth->refresh($credential->refresh_token);
        } catch (XeroRequestException $e) {
            if ($e->status < 400 || $e->status >= 500) {
                throw $e;
            }

            // The app's own credentials were refused: reconnecting would not help, fixing
            // them does, and sync carries on by itself once they are right.
            if (($e->json()['error'] ?? null) === 'invalid_client') {
                throw new AccountingSyncException(new SyncError(SyncError::RETRY, "Xero did not accept this instance's Xero app credentials. An administrator has to check the client ID and secret.", 'invalid_client', null, $e->status, $e->body), $e);
            }

            // Anything else Xero refuses here is about the refresh token: unused for 60
            // days, or the user removed the app's access in Xero.
            throw new AccountingSyncException(new SyncError(SyncError::REAUTHORISE, 'Xero no longer accepts this connection: it was not used for 60 days, or access was removed in Xero. Reconnect Xero to carry on; held records resume by themselves.', 'refresh_refused', null, $e->status, $e->body), $e);
        }
    }

    /**
     * Remove the organisation's connection to this app in Xero.
     *
     * The tokens are not revoked: they belong to the Xero user, and revoking them would cut
     * off every organisation that user connected, not only this one. For the same reason the
     * organisation stays connected in Xero while another company on this instance still
     * uses it. Ledger deletes its copy of the tokens either way.
     */
    public function disconnect(AccountingConnection $connection): void
    {
        $token  = $connection->credential?->access_token;
        $tenant = $connection->external_id;

        if (empty($token) || empty($tenant) || $this->usedElsewhere($connection)) {
            return;
        }

        foreach ($this->oauth->tenants($token) as $candidate) {
            if ($candidate->id === $tenant && !empty($candidate->attributes['connection_id'])) {
                $this->oauth->deleteConnection($token, (string) $candidate->attributes['connection_id']);

                return;
            }
        }
    }

    public function fetchReferenceData(AccountingConnection $connection, string $kind): array
    {
        return $this->reference->fetch($connection, $kind);
    }

    public function pushContact(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult
    {
        return $this->contacts->push($connection, $customer, $link);
    }

    public function pushInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult
    {
        return $this->invoices->push($connection, $invoice, $contact, $link);
    }

    public function voidInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult
    {
        return $this->invoices->void($connection, $invoice, $link);
    }

    public function pushPayment(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult
    {
        return $this->payments->push($connection, $payment, $invoice, $invoiceLink);
    }

    public function pullPayments(AccountingConnection $connection, ?\DateTimeInterface $since = null): array
    {
        return $this->poller->poll($connection, $since);
    }

    public function classify(\Throwable $exception): SyncError
    {
        return $this->classifier->classify($exception);
    }

    public function deepLink(AccountingConnection $connection, AccountingLink $link): ?string
    {
        return $this->links->forLink($connection, $link);
    }

    /**
     * Whether another company on this instance is connected to the same Xero organisation.
     */
    protected function usedElsewhere(AccountingConnection $connection): bool
    {
        return AccountingConnection::query()
            ->where('provider', self::KEY)
            ->where('external_id', $connection->external_id)
            ->where('uuid', '!=', $connection->uuid)
            ->where('status', '!=', AccountingConnection::STATUS_DISCONNECTED)
            ->exists();
    }
}
