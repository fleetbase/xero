<?php

namespace Fleetbase\Xero\Push;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Xero\Client\XeroClient;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Client\XeroResponse;
use Fleetbase\Xero\Mappers\PaymentMapper;
use Fleetbase\Xero\Support\Money;
use Fleetbase\Xero\Support\XeroDate;

/**
 * Records a payment taken in Ledger against the invoice in Xero.
 */
class PaymentPusher
{
    public function __construct(protected XeroClient $client, protected PaymentMapper $mapper)
    {
    }

    public function push(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult
    {
        if (empty($invoiceLink->external_id)) {
            throw AccountingSyncException::fixRecord("The payment's invoice is not in Xero yet. Sync the invoice first, then retry.", 'invoice_not_linked');
        }

        $invoiceId = (string) $invoiceLink->external_id;

        // Built before anything is asked of Xero, so a missing mapping costs no calls.
        $payload  = $this->mapper->toXero($connection, $payment, $invoice, $invoiceId);
        $currency = $this->mapper->currency($connection, $payment, $invoice);

        $there  = $this->findInvoice($connection, $invoiceId);
        $status = $there['Status'] ?? null;

        if ($there === null || in_array($status, ['VOIDED', 'DELETED'], true)) {
            throw AccountingSyncException::giveUp('The invoice was voided or deleted in Xero, so its payment was not sent.', 'invoice_voided_there');
        }

        if (in_array($status, ['DRAFT', 'SUBMITTED'], true)) {
            return PushResult::skipped('The invoice is still a draft in Xero, and Xero only takes payments on approved invoices. Approve it in Xero, then retry this payment.');
        }

        // A payment already on the invoice may be this one, from an attempt whose answer
        // never arrived. Only then is it worth a call to look.
        if ((float) ($there['AmountPaid'] ?? 0) > 0 || !empty($there['Payments'])) {
            $earlier = $this->earlierAttempt($connection, $invoiceId, (string) $payload['Reference']);

            if ($earlier !== null) {
                return $this->result($earlier, (string) $payload['Reference'], null);
            }
        }

        // The same payment entered on both sides. Xero would refuse it as more than is owed;
        // saying so before sending saves the call, and it is never retried.
        $due = Money::toMinor($there['AmountDue'] ?? 0, $currency);
        if ($status === 'PAID' || (int) $payment->amount > $due) {
            throw AccountingSyncException::giveUp('Already paid in Xero: ' . Money::format($due, $currency) . ' is still owed on the invoice there and this payment is ' . Money::format((int) $payment->amount, $currency) . ', so it was not sent.', 'already_paid');
        }

        $response = $this->client->put($connection, 'Payments', $payload);
        $saved    = $response->first('Payments');

        if (empty($saved['PaymentID'])) {
            throw new \RuntimeException('Xero answered without the payment it saved.');
        }

        return $this->result($saved, (string) $payload['Reference'], $response);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function findInvoice(AccountingConnection $connection, string $invoiceId): ?array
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
     * A payment on the invoice that carries this transaction's id and was not deleted.
     *
     * @return array<string, mixed>|null
     */
    protected function earlierAttempt(AccountingConnection $connection, string $invoiceId, string $reference): ?array
    {
        $payments = $this->client->get($connection, 'Payments', [
            'where' => 'Invoice.InvoiceID=guid("' . $invoiceId . '") AND Reference="' . str_replace('"', '', $reference) . '"',
        ])->all('Payments');

        foreach ($payments as $payment) {
            if (($payment['Reference'] ?? null) === $reference && ($payment['Status'] ?? null) !== 'DELETED' && !empty($payment['PaymentID'])) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payment the payment as Xero returned it
     */
    protected function result(array $payment, string $reference, ?XeroResponse $response): PushResult
    {
        return new PushResult(
            externalId: (string) $payment['PaymentID'],
            externalType: 'Payment',
            externalNumber: $reference,
            externalUpdatedAt: XeroDate::parse($payment['UpdatedDateUTC'] ?? null),
            providerStatus: $response?->status,
            correlationId: $response?->correlationId,
        );
    }
}
