<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Xero\Mappers\PaymentMapper;

beforeEach(function () {
    xeroDatabase();
    $this->connection = xeroSavedConnection();
    $this->mapper     = new PaymentMapper();
});

test('a payment becomes a Xero payment against the invoice, into the mapped account', function () {
    xeroDefaultMappings($this->connection);

    expect($this->mapper->toXero($this->connection, xeroPayment(), xeroInvoice(), 'xero-inv-1'))->toBe([
        'Invoice'   => ['InvoiceID' => 'xero-inv-1'],
        'Account'   => ['AccountID' => 'acc-bank'],
        'Date'      => '2026-12-05',
        'Amount'    => 110.0,
        'Reference' => 'transaction_abc123',
    ]);
});

test('the account chosen for the payment method is used over the default', function () {
    xeroDefaultMappings($this->connection);
    xeroMap($this->connection, MappingKind::PAYMENT_ACCOUNT, 'cash', 'acc-cash', '091');

    expect($this->mapper->toXero($this->connection, xeroPayment(['payment_method' => 'cash']), xeroInvoice(), 'xero-inv-1')['Account'])->toBe(['AccountID' => 'acc-cash']);
});

test('a payment without a settled time is dated when it was recorded, or today', function () {
    xeroDefaultMappings($this->connection);

    expect($this->mapper->toXero($this->connection, xeroPayment(['settled_at' => null, 'created_at' => '2026-12-03 09:00:00']), xeroInvoice(), 'x')['Date'])->toBe('2026-12-03')
        ->and($this->mapper->toXero($this->connection, xeroPayment(['settled_at' => null]), xeroInvoice(), 'x')['Date'])->toBe(date('Y-m-d'));
});

test('the reference is the Fleetbase transaction id', function () {
    expect($this->mapper->reference(xeroPayment()))->toBe('transaction_abc123')
        ->and($this->mapper->reference(xeroPayment(['public_id' => null])))->toBe('transaction-1');
});

test('no account mapped for payments blocks the payment', function () {
    expect(fn () => $this->mapper->toXero($this->connection, xeroPayment(), xeroInvoice(), 'x'))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_MAPPING);
    });
});

test('a payment takes its invoice\'s currency when it has none of its own', function () {
    expect($this->mapper->currency($this->connection, xeroPayment(['currency' => null]), xeroInvoice(['currency' => 'eur'])))->toBe('EUR')
        ->and($this->mapper->currency($this->connection, xeroPayment(['currency' => 'usd']), xeroInvoice(['currency' => null])))->toBe('USD');
});

test('a payment in another currency than its invoice is left for a person', function () {
    expect(fn () => $this->mapper->currency($this->connection, xeroPayment(['currency' => 'EUR']), xeroInvoice()))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)
            ->and($e->error->code)->toBe('payment_currency_mismatch')
            ->and($e->error->message)->toContain('in EUR')->toContain('in USD');
    });
});

test('a payment in a three decimal currency is refused', function () {
    expect(fn () => $this->mapper->currency($this->connection, xeroPayment(['currency' => 'KWD']), xeroInvoice(['currency' => 'KWD'])))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::GIVE_UP)->and($e->error->code)->toBe('unsupported_currency');
    });
});

test('an account Ledger returns nothing for still blocks the payment', function () {
    $restore = xeroWithoutMappingNeeds();

    try {
        expect(fn () => $this->mapper->toXero($this->connection, xeroPayment(), xeroInvoice(), 'x'))->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::FIX_MAPPING)->and($e->error->code)->toBe('unmapped_payment_account');
        });
    } finally {
        $restore();
    }
});
