<?php

namespace Fleetbase\Xero\Pull;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Xero\Client\XeroClient;
use Fleetbase\Xero\Support\Money;
use Fleetbase\Xero\Support\XeroDate;

/**
 * Reads the payments recorded in Xero since the last look.
 *
 * It only reports them. Ledger matches each one to a linked invoice, skips the ones it sent
 * itself, and records the rest, so nothing here needs to know what is linked.
 */
class PaymentPoller
{
    /** Payments asked for per page: the most Xero allows, so a poll is nearly always one call. */
    public const PAGE_SIZE = 1000;

    /**
     * Pages read in one poll, so one very busy organisation cannot use up the day's calls.
     * Xero returns the oldest changes first, so what is cut off is the newest.
     */
    public const MAX_PAGES = 10;

    public function __construct(protected XeroClient $client)
    {
    }

    /**
     * @param \DateTimeInterface|null $since payments created or changed after this; the first poll
     *                                       of a connection starts from when it was connected
     *
     * @return PulledPayment[]
     */
    public function poll(AccountingConnection $connection, ?\DateTimeInterface $since = null): array
    {
        $since ??= $connection->connected_at ?? CarbonImmutable::now()->subDay();

        $payments = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->client->get($connection, 'Payments', [
                // Payments received on sales invoices only: not bills, credit notes or prepayments.
                'where'    => 'PaymentType="ACCRECPAYMENT"',
                'page'     => $page,
                'pageSize' => self::PAGE_SIZE,
            ], ['If-Modified-Since' => XeroDate::modifiedSince($since)]);

            $records = $response->all('Payments');
            foreach ($records as $record) {
                if (($payment = $this->toPulledPayment($record, $connection)) !== null) {
                    $payments[] = $payment;
                }
            }

            $pageCount = $response->data['pagination']['pageCount'] ?? null;
            if ($records === [] || ($pageCount !== null ? $page >= (int) $pageCount : count($records) < self::PAGE_SIZE)) {
                break;
            }
        }

        return $payments;
    }

    /**
     * @param array<string, mixed> $record a payment as Xero returns it
     */
    protected function toPulledPayment(array $record, AccountingConnection $connection): ?PulledPayment
    {
        $invoice = $record['Invoice'] ?? null;

        if (empty($record['PaymentID']) || empty($invoice['InvoiceID']) || ($invoice['Type'] ?? 'ACCREC') !== 'ACCREC') {
            return null;
        }

        $currency = $invoice['CurrencyCode'] ?? $connection->currency;

        return new PulledPayment(
            externalId: (string) $record['PaymentID'],
            invoiceExternalId: (string) $invoice['InvoiceID'],
            // In the invoice's currency, which is what reduces the amount owed.
            amount: Money::toMinor($record['Amount'] ?? 0, $currency),
            currency: $currency,
            paidAt: XeroDate::parse($record['Date'] ?? null),
            reference: isset($record['Reference']) && $record['Reference'] !== '' ? (string) $record['Reference'] : null,
            // A payment removed in Xero stays in the list with this status.
            status: ($record['Status'] ?? 'AUTHORISED') === 'DELETED' ? 'deleted' : 'active',
            updatedAt: XeroDate::parse($record['UpdatedDateUTC'] ?? null),
            attributes: array_filter([
                'invoice_number' => $invoice['InvoiceNumber'] ?? null,
                'account_code'   => $record['Account']['Code'] ?? null,
                'account_id'     => $record['Account']['AccountID'] ?? null,
                'is_reconciled'  => $record['IsReconciled'] ?? null,
                'bank_amount'    => $record['BankAmount'] ?? null,
                'currency_rate'  => $record['CurrencyRate'] ?? null,
            ], fn ($value) => $value !== null),
        );
    }
}
