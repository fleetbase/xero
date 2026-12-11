<?php

namespace Fleetbase\Xero\Support;

use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;

/**
 * Links that open a record in Xero, in the right organisation.
 *
 * Xero's deep links need the organisation's "short code". `Reference\ReferenceFetcher` keeps
 * it on the connection whenever it reads the organisation, which Ledger asks for right after
 * connecting and daily from then on; until the first time, there is no link.
 */
class DeepLinks
{
    /** The key the short code is kept under in the connection's provider state. */
    public const STATE_KEY = 'short_code';

    protected const BASE = 'https://go.xero.com/organisationlogin/default.aspx';

    public function invoice(AccountingConnection $connection, string $invoiceId): ?string
    {
        return $this->link($connection, '/AccountsReceivable/View.aspx?InvoiceID=' . $invoiceId);
    }

    public function contact(AccountingConnection $connection, string $contactId): ?string
    {
        return $this->link($connection, '/Contacts/View/' . $contactId);
    }

    /**
     * The page for a linked record, or the URL already stored on the link when there is no
     * better one. Xero has no page for a payment: it is shown on its invoice.
     */
    public function forLink(AccountingConnection $connection, AccountingLink $link): ?string
    {
        if (empty($link->external_id)) {
            return $link->external_url;
        }

        $url = match ($link->local_type) {
            AccountingLink::TYPE_INVOICE  => $this->invoice($connection, (string) $link->external_id),
            AccountingLink::TYPE_CUSTOMER => $this->contact($connection, (string) $link->external_id),
            default                       => null,
        };

        return $url ?? $link->external_url;
    }

    protected function link(AccountingConnection $connection, string $path): ?string
    {
        $shortCode = $connection->state(self::STATE_KEY);

        // Written the way Xero documents it, with the path left unencoded.
        return is_string($shortCode) && $shortCode !== '' ? self::BASE . '?shortcode=' . $shortCode . '&redirecturl=' . $path : null;
    }
}
