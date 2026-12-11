<?php

namespace Fleetbase\Xero\Mappers;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Support\Utils;
use Fleetbase\Xero\Support\Money;
use Fleetbase\Xero\Support\XeroDate;

/**
 * Turns a Ledger invoice into a Xero sales invoice (type ACCREC).
 *
 * Ledger owns the invoice: every line carries Ledger's own tax amount and the lines are sent
 * exclusive of tax, so Xero adds up what Ledger already worked out instead of calculating again.
 */
class InvoiceMapper
{
    public const STATUS_APPROVED = 'AUTHORISED';
    public const STATUS_DRAFT    = 'DRAFT';

    /**
     * The invoice as Xero's Invoices endpoint takes it.
     *
     * @param string              $contactId the customer's Xero ContactID
     * @param AccountingLink|null $link      the invoice's link when it is already in Xero: the payload
     *                                       then names the Xero invoice and reuses its line ids
     *
     * @return array<string, mixed>
     *
     * @throws AccountingSyncException when a mapping is missing, or the invoice cannot be sent as it is
     */
    public function toXero(AccountingConnection $connection, Invoice $invoice, string $contactId, ?AccountingLink $link = null): array
    {
        $currency = strtoupper((string) ($invoice->currency ?: $connection->currency)) ?: null;
        $this->refuseUnsupportedCurrency($currency);

        $payload = [
            'Type'            => 'ACCREC',
            // Only the id: any other contact detail sent here would overwrite the contact in Xero.
            'Contact'         => ['ContactID' => $contactId],
            'InvoiceNumber'   => (string) $invoice->number,
            'Date'            => XeroDate::date($invoice->date ?? $invoice->created_at) ?? date('Y-m-d'),
            'LineAmountTypes' => 'Exclusive',
            'LineItems'       => $this->lines($connection, $invoice, $currency, (array) $link?->stored('line_ids', [])),
        ];

        if (($dueDate = XeroDate::date($invoice->due_date)) !== null) {
            $payload['DueDate'] = $dueDate;
        }

        // Without a currency Xero uses the organisation's own.
        if ($currency !== null) {
            $payload['CurrencyCode'] = $currency;
        }

        if (($reference = $this->reference($invoice)) !== null) {
            $payload['Reference'] = $reference;
        }

        if (($url = $this->url($invoice)) !== null) {
            $payload['Url'] = $url;
        }

        if ($link !== null && $link->existsThere()) {
            // An update leaves the status alone: the user may have approved a draft in Xero,
            // and Xero does not allow an approved invoice to go back to draft.
            $payload['InvoiceID'] = (string) $link->external_id;
        } else {
            $payload['Status'] = $this->status($connection);
        }

        return $payload;
    }

    /**
     * The status new invoices arrive with: approved unless the user chose draft.
     */
    public function status(AccountingConnection $connection): string
    {
        return strtoupper((string) $connection->option('invoice_status', self::STATUS_APPROVED)) === self::STATUS_DRAFT ? self::STATUS_DRAFT : self::STATUS_APPROVED;
    }

    /**
     * Which Xero line is which Ledger line, to keep on the link: Ledger item uuid => LineItemID.
     * Xero returns the lines in the order they were sent, so they are paired by position.
     *
     * @param array<string, mixed> $xeroInvoice the invoice as Xero returned it
     *
     * @return array<string, string>
     */
    public function lineIds(Invoice $invoice, array $xeroInvoice): array
    {
        $returned = array_values((array) ($xeroInvoice['LineItems'] ?? []));
        $ids      = [];

        foreach ($invoice->items->values() as $index => $item) {
            $lineId = $returned[$index]['LineItemID'] ?? null;

            if (is_string($lineId) && $lineId !== '' && !empty($item->uuid)) {
                $ids[(string) $item->uuid] = $lineId;
            }
        }

        return $ids;
    }

    /**
     * The invoice's page in the Fleetbase console, which Xero shows on the invoice as a
     * "Go to [app]" button. Xero rejects a URL containing the word "xero", so such an address
     * is left out rather than failing the invoice.
     */
    public function url(Invoice $invoice): ?string
    {
        if (empty($invoice->public_id) || empty(config('fleetbase.console.host'))) {
            return null;
        }

        $url = Utils::consoleUrl('ledger/billing/invoices/' . $invoice->public_id);

        return stripos($url, 'xero') === false ? $url : null;
    }

    /**
     * @param array<string, string> $lineIds Ledger item uuid => Xero LineItemID, from the last push
     *
     * @return array<int, array<string, mixed>>
     */
    protected function lines(AccountingConnection $connection, Invoice $invoice, ?string $currency, array $lineIds): array
    {
        if ($invoice->items->isEmpty()) {
            throw AccountingSyncException::fixRecord('The invoice has no lines, and Xero needs at least one. Add a line, then retry.', 'invoice_without_lines');
        }

        $mappings    = AccountingMappings::for($connection);
        $accountCode = $mappings->salesAccount()?->external_code;

        // An invoice line names its account by code, and Xero lets a few accounts exist without one.
        if (empty($accountCode)) {
            throw AccountingSyncException::fixMapping('The Xero sales account that is mapped has no account code, so it cannot be used on invoices. Choose another sales account in Mapping.', 'sales_account_without_code');
        }

        $lines = [];
        foreach ($invoice->items->values() as $index => $item) {
            $taxRate  = $mappings->taxRate((float) $item->tax_rate);
            // A Xero tax rate has no id of its own: its tax type is both id and code.
            $taxType  = $taxRate?->external_code ?: $taxRate?->external_id;
            $quantity = (float) ($item->quantity ?? 1);
            $unit     = (int) $item->unit_price;
            $amount   = (int) $item->amount;

            // A line whose total is not quantity times unit price (a rate entered as one
            // amount) goes over as one unit of that amount, so the books get the right total.
            if ((int) round($quantity * $unit) !== $amount) {
                $quantity = 1.0;
                $unit     = $amount;
            }

            // Every Xero invoice line names a tax rate, even "no tax", so one must be mapped.
            if (empty($taxType)) {
                throw AccountingSyncException::fixMapping('Map tax ' . AccountingMappings::taxKey((float) $item->tax_rate) . '% to a Xero tax rate in Mapping.', 'unmapped_tax_rate');
            }

            $line = [
                'Description' => mb_substr(trim((string) $item->description), 0, 4000) ?: 'Line ' . ($index + 1),
                'Quantity'    => $quantity,
                'UnitAmount'  => Money::toDecimal($unit, $currency),
                'AccountCode' => (string) $accountCode,
                'TaxType'     => (string) $taxType,
                'TaxAmount'   => Money::toDecimal((int) $item->tax_amount, $currency),
            ];

            // With its id a line is updated in place; without, Xero deletes and recreates it.
            if (!empty($item->uuid) && !empty($lineIds[$item->uuid])) {
                $line['LineItemID'] = (string) $lineIds[$item->uuid];
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The order the invoice bills, as the accountant would look it up.
     */
    protected function reference(Invoice $invoice): ?string
    {
        $reference = trim((string) data_get($invoice, 'order.public_id'));

        return $reference === '' ? null : mb_substr($reference, 0, 255);
    }

    /**
     * @throws AccountingSyncException
     */
    protected function refuseUnsupportedCurrency(?string $currency): void
    {
        if (!Money::fitsXero($currency)) {
            throw AccountingSyncException::giveUp("Xero keeps amounts to two decimal places and {$currency} has three, so this invoice cannot be sent without changing its amounts. Enter it in Xero by hand.", 'unsupported_currency');
        }
    }
}
