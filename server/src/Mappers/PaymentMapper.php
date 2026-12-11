<?php

namespace Fleetbase\Xero\Mappers;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Xero\Support\Money;
use Fleetbase\Xero\Support\XeroDate;

/**
 * Turns a payment recorded in Ledger into a Xero payment against the invoice.
 */
class PaymentMapper
{
    /**
     * The payment as Xero's Payments endpoint takes it.
     *
     * @param string $invoiceId the invoice's Xero InvoiceID
     *
     * @return array<string, mixed>
     *
     * @throws AccountingSyncException when no account is mapped for the payment method, or the payment cannot be sent as it is
     */
    public function toXero(AccountingConnection $connection, Transaction $payment, Invoice $invoice, string $invoiceId): array
    {
        $currency = $this->currency($connection, $payment, $invoice);
        $account  = AccountingMappings::for($connection)->paymentAccount((string) $payment->payment_method);

        // Xero cannot take a payment without the account it lands in.
        if ($account === null || (empty($account->external_id) && empty($account->external_code))) {
            throw AccountingSyncException::fixMapping('Choose the Xero account payments are received into, in Mapping.', 'unmapped_payment_account');
        }

        return [
            'Invoice' => ['InvoiceID' => $invoiceId],
            // By id when there is one: a bank account in Xero need not have a code.
            'Account' => !empty($account->external_id) ? ['AccountID' => (string) $account->external_id] : ['Code' => (string) $account->external_code],
            'Date'    => XeroDate::date($payment->settled_at ?? $payment->created_at) ?? date('Y-m-d'),
            // Xero takes the amount in the invoice's currency.
            'Amount'    => Money::toDecimal((int) $payment->amount, $currency),
            'Reference' => $this->reference($payment),
        ];
    }

    /**
     * What identifies the payment in Xero: the Fleetbase transaction id. A retry looks for a
     * payment with this reference on the invoice before sending another.
     */
    public function reference(Transaction $payment): string
    {
        return mb_substr((string) ($payment->public_id ?: $payment->uuid), 0, 255);
    }

    /**
     * The currency the payment is sent in, which has to be the invoice's.
     *
     * @throws AccountingSyncException
     */
    public function currency(AccountingConnection $connection, Transaction $payment, Invoice $invoice): ?string
    {
        $invoiceCurrency = strtoupper((string) ($invoice->currency ?: $connection->currency)) ?: null;
        $paymentCurrency = strtoupper((string) $payment->currency) ?: $invoiceCurrency;

        if ($paymentCurrency !== $invoiceCurrency) {
            throw AccountingSyncException::fixRecord("The payment is in {$paymentCurrency} and its invoice is in {$invoiceCurrency}. Xero takes a payment in the invoice's currency, so record this one in Xero by hand.", 'payment_currency_mismatch');
        }

        if (!Money::fitsXero($invoiceCurrency)) {
            throw AccountingSyncException::giveUp("Xero keeps amounts to two decimal places and {$invoiceCurrency} has three, so this payment cannot be sent without changing its amount. Enter it in Xero by hand.", 'unsupported_currency');
        }

        return $invoiceCurrency;
    }
}
