<?php

namespace Fleetbase\Xero\Push;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Xero\Client\XeroClient;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Client\XeroResponse;
use Fleetbase\Xero\Mappers\InvoiceMapper;
use Fleetbase\Xero\Support\DeepLinks;
use Fleetbase\Xero\Support\Money;
use Fleetbase\Xero\Support\XeroDate;

/**
 * Creates, updates and voids a Ledger invoice in Xero.
 */
class InvoicePusher
{
    public function __construct(protected XeroClient $client, protected InvoiceMapper $mapper, protected DeepLinks $links)
    {
    }

    /**
     * Create the invoice in Xero, or update it when the link says it is already there.
     *
     * @param AccountingLink      $contact the customer's link to its Xero contact
     * @param AccountingLink|null $link    the invoice's own link, when it was sent before
     */
    public function push(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult
    {
        if (empty($contact->external_id)) {
            throw AccountingSyncException::fixRecord("The invoice's customer is not linked to a Xero contact yet. Sort out the customer in the sync log, then retry.", 'customer_not_linked');
        }

        $existing = $link !== null && $link->existsThere() ? $link : null;

        // Built before anything is asked of Xero, so a missing mapping costs no calls.
        $payload = $this->mapper->toXero($connection, $invoice, (string) $contact->external_id, $existing);

        return $existing === null
            ? $this->create($connection, $invoice, $payload)
            : $this->update($connection, $invoice, $existing, $payload);
    }

    /**
     * Void the invoice in Xero, or delete it when it is still a draft there. An invoice with a
     * payment cannot be voided, and is left for a person.
     */
    public function void(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult
    {
        if (empty($link->external_id)) {
            return PushResult::skipped('The invoice was never sent to Xero, so there is nothing to void there.');
        }

        $current = $this->find($connection, (string) $link->external_id);
        $status  = $current['Status'] ?? null;

        if ($current === null || in_array($status, ['VOIDED', 'DELETED'], true)) {
            return $this->result($connection, $invoice, $current ?? ['InvoiceID' => $link->external_id, 'InvoiceNumber' => $link->external_number], null, PushResult::VOIDED);
        }

        if ($this->hasPayments($current)) {
            return $this->result($connection, $invoice, $current, null, PushResult::NEEDS_ATTENTION, 'The invoice has a payment or credit in Xero, and Xero does not void such an invoice. Remove the payment in Xero and retry, or raise a credit note there.');
        }

        // Xero deletes what was never approved and voids what was.
        $response = $this->client->post($connection, 'Invoices/' . $link->external_id, [
            'InvoiceID' => (string) $link->external_id,
            'Status'    => in_array($status, ['DRAFT', 'SUBMITTED'], true) ? 'DELETED' : 'VOIDED',
        ]);

        return $this->result($connection, $invoice, $this->firstInvoice($response), $response, PushResult::VOIDED);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function create(AccountingConnection $connection, Invoice $invoice, array $payload): PushResult
    {
        try {
            // PUT, not POST: a POST with a number Xero already has would overwrite that invoice.
            $response = $this->client->put($connection, 'Invoices', $payload);
        } catch (XeroRequestException $e) {
            $earlier = $this->earlierAttempt($connection, $payload, $e);

            if ($earlier === null) {
                throw $e;
            }

            return $this->result($connection, $invoice, $earlier, null);
        }

        return $this->result($connection, $invoice, $this->firstInvoice($response), $response);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function update(AccountingConnection $connection, Invoice $invoice, AccountingLink $link, array $payload): PushResult
    {
        $current = $this->find($connection, (string) $link->external_id);
        $status  = $current['Status'] ?? null;

        if ($current === null || in_array($status, ['VOIDED', 'DELETED'], true)) {
            throw AccountingSyncException::fixRecord('The invoice was deleted or voided in Xero. Choose Recreate or Stop syncing for it in the sync log.', SyncError::CODE_DELETED_THERE);
        }

        // Once paid, in part or in full, Xero only lets a few cosmetic fields change. Sending
        // new amounts would be refused, so the change stays in Ledger and a person is told.
        if ($this->hasPayments($current)) {
            throw AccountingSyncException::fixRecord("The invoice has a payment in Xero, so Xero no longer accepts changes to it. Ledger's changes were not sent.", SyncError::CODE_LOCKED_THERE);
        }

        // Someone edited the invoice in Xero after Ledger last wrote it. Nothing is
        // overwritten until the user says so; "Overwrite" clears the stored time, which
        // skips this check on the next attempt.
        $updatedThere = XeroDate::parse($current['UpdatedDateUTC'] ?? null);
        if ($link->external_updated_at !== null && $updatedThere !== null && $updatedThere->getTimestamp() > $link->external_updated_at->getTimestamp()) {
            throw AccountingSyncException::fixRecord('The invoice was changed in Xero after Ledger last sent it. Choose Overwrite or Stop syncing for it in the sync log.', SyncError::CODE_CHANGED_THERE);
        }

        try {
            $response = $this->client->post($connection, 'Invoices/' . $link->external_id, $payload);
        } catch (XeroRequestException $e) {
            // On an invoice that is already in Xero, a locked period means the same as a
            // payment: it can no longer be changed there.
            if ($e->status === 400 && preg_match('/lock date|locked period|period (is )?lock/i', $e->body) === 1) {
                throw AccountingSyncException::fixRecord("The invoice is in a period that is locked in Xero, so Xero no longer accepts changes to it. Ledger's changes were not sent.", SyncError::CODE_LOCKED_THERE);
            }

            throw $e;
        }

        return $this->result($connection, $invoice, $this->firstInvoice($response), $response);
    }

    /**
     * The invoice as Xero has it now, or null when Xero no longer knows it.
     *
     * @return array<string, mixed>|null
     */
    protected function find(AccountingConnection $connection, string $invoiceId): ?array
    {
        try {
            return $this->client->get($connection, 'Invoices/' . rawurlencode($invoiceId))->first('Invoices');
        } catch (XeroRequestException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * When Xero refuses a new invoice because its number is taken, check whether the invoice
     * holding the number is this very one, created by an earlier attempt whose answer never
     * arrived. Xero's idempotency key only covers six minutes; this covers any later retry.
     *
     * It is ours when it points back at this invoice's page in the console. Without that
     * link (the console address could not be sent), the same contact and total are accepted.
     *
     * @param array<string, mixed> $payload what was sent
     *
     * @return array<string, mixed>|null the invoice in Xero, or null when the number belongs to another invoice
     */
    protected function earlierAttempt(AccountingConnection $connection, array $payload, XeroRequestException $refusal): ?array
    {
        if ($refusal->status !== 400 || stripos($refusal->body, 'must be unique') === false) {
            return null;
        }

        $candidates = $this->client->get($connection, 'Invoices', ['InvoiceNumbers' => $payload['InvoiceNumber'], 'Statuses' => 'DRAFT,SUBMITTED,AUTHORISED,PAID'])->all('Invoices');

        foreach ($candidates as $candidate) {
            if (($candidate['Type'] ?? null) !== 'ACCREC' || (string) ($candidate['InvoiceNumber'] ?? '') !== (string) $payload['InvoiceNumber']) {
                continue;
            }

            $sameUrl     = isset($payload['Url']) && ($candidate['Url'] ?? null) === $payload['Url'];
            $sameContact = ($candidate['Contact']['ContactID'] ?? null) === $payload['Contact']['ContactID'];
            $sameTotal   = isset($candidate['Total']) && abs((float) $candidate['Total'] - $this->payloadTotal($payload)) < 0.005;

            if ($sameUrl || (!isset($payload['Url']) && $sameContact && $sameTotal)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What the lines of a payload add up to, tax included.
     *
     * @param array<string, mixed> $payload
     */
    protected function payloadTotal(array $payload): float
    {
        $total = 0.0;
        foreach ($payload['LineItems'] as $line) {
            $total += $line['Quantity'] * $line['UnitAmount'] + $line['TaxAmount'];
        }

        return $total;
    }

    /**
     * @param array<string, mixed> $invoice the invoice as Xero has it
     */
    protected function hasPayments(array $invoice): bool
    {
        return ($invoice['Status'] ?? null) === 'PAID' || (float) ($invoice['AmountPaid'] ?? 0) > 0 || (float) ($invoice['AmountCredited'] ?? 0) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    protected function firstInvoice(XeroResponse $response): array
    {
        $invoice = $response->first('Invoices');

        if (empty($invoice['InvoiceID'])) {
            throw new \RuntimeException('Xero answered without the invoice it saved.');
        }

        return $invoice;
    }

    /**
     * What Ledger keeps about the invoice in Xero. Unless a state is given, the totals of the
     * two systems are compared and any difference, or any warning from Xero, is flagged for a
     * person: the invoice is in Xero either way.
     *
     * @param array<string, mixed> $xero the invoice as Xero returned it
     */
    protected function result(AccountingConnection $connection, Invoice $invoice, array $xero, ?XeroResponse $response, ?string $state = null, ?string $message = null): PushResult
    {
        $id       = (string) $xero['InvoiceID'];
        $currency = $invoice->currency ?: $connection->currency;

        if ($state === null) {
            $state    = PushResult::SYNCED;
            $concerns = [];

            if (isset($xero['Total'])) {
                $there = Money::toMinor($xero['Total'], $currency);
                $here  = (int) $invoice->total_amount;

                if ($there !== $here) {
                    $concerns[] = "Xero's total is " . Money::format($there, $currency) . " and Ledger's is " . Money::format($here, $currency) . ', a difference of ' . Money::format(abs($there - $here), $currency) . '. Check the tax rates mapped for the lines of this invoice.';
                }
            }

            foreach ((array) ($xero['Warnings'] ?? []) as $warning) {
                if (!empty($warning['Message'])) {
                    $concerns[] = 'Xero warned: ' . $warning['Message'];
                }
            }

            if ($concerns !== []) {
                $state   = PushResult::NEEDS_ATTENTION;
                $message = implode(' ', $concerns);
            }
        }

        return new PushResult(
            externalId: $id,
            externalType: 'Invoice',
            externalNumber: isset($xero['InvoiceNumber']) ? (string) $xero['InvoiceNumber'] : (string) $invoice->number,
            externalUrl: $this->links->invoice($connection, $id),
            externalUpdatedAt: XeroDate::parse($xero['UpdatedDateUTC'] ?? null),
            state: $state,
            message: $message,
            attributes: array_filter([
                // Sent back on the next update so Xero edits the lines instead of replacing them.
                'line_ids' => $this->mapper->lineIds($invoice, $xero),
                'status'   => $xero['Status'] ?? null,
            ]),
            providerStatus: $response?->status,
            correlationId: $response?->correlationId,
        );
    }
}
