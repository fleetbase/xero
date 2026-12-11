<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Mappers\PaymentMapper;
use Fleetbase\Xero\Push\PaymentPusher;
use Illuminate\Http\Client\Factory as HttpFactory;

function xeroPaymentPusher(HttpFactory $http): PaymentPusher
{
    return new PaymentPusher(xeroClient($http), new PaymentMapper());
}

/** The invoice in Xero as the payment finds it. */
function xeroInvoiceThere(array $overrides = []): array
{
    return ['Invoices' => [array_merge(['InvoiceID' => 'xero-inv-1', 'Status' => 'AUTHORISED', 'AmountDue' => 110.0, 'AmountPaid' => 0.0], $overrides)]];
}

beforeEach(function () {
    xeroDatabase();
    $this->connection = xeroSavedConnection();
    xeroDefaultMappings($this->connection);
    $this->link = xeroLink(['external_id' => 'xero-inv-1']);
});

test('a payment is recorded against the invoice in Xero', function () {
    $http = xeroApi([
        'GET Invoices/xero-inv-1' => xeroInvoiceThere(),
        'PUT Payments'            => HttpFactory::response(['Payments' => [['PaymentID' => 'xero-pay-1', 'UpdatedDateUTC' => '/Date(1765449000000+0000)/']]], 200, ['Xero-Correlation-Id' => 'corr-1']),
    ]);

    $result = xeroPaymentPusher($http)->push($this->connection, xeroPayment(), xeroInvoice(), $this->link);

    expect($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalId)->toBe('xero-pay-1')
        ->and($result->externalType)->toBe('Payment')
        ->and($result->externalNumber)->toBe('transaction_abc123')
        ->and($result->externalUpdatedAt->getTimestamp())->toBe(1765449000)
        ->and($result->providerStatus)->toBe(200)
        ->and($result->correlationId)->toBe('corr-1')
        ->and(xeroCalls($http))->toBe(['GET Invoices/xero-inv-1', 'PUT Payments'])
        ->and(xeroSent($http, 1))->toBe(['Invoice' => ['InvoiceID' => 'xero-inv-1'], 'Account' => ['AccountID' => 'acc-bank'], 'Date' => '2026-12-05', 'Amount' => 110.0, 'Reference' => 'transaction_abc123']);
});

test('a part payment on a part-paid invoice is sent after checking it is not already there', function () {
    $http = xeroApi([
        'GET Invoices/xero-inv-1'                                                                    => xeroInvoiceThere(['AmountDue' => 60.0, 'AmountPaid' => 50.0]),
        'GET Payments?where=Invoice.InvoiceID=guid("xero-inv-1") AND Reference="transaction_abc123"' => ['Payments' => [
            ['PaymentID' => 'deleted-attempt', 'Reference' => 'transaction_abc123', 'Status' => 'DELETED'],
            ['PaymentID' => 'someone-elses', 'Reference' => 'other', 'Status' => 'AUTHORISED'],
        ]],
        'PUT Payments' => ['Payments' => [['PaymentID' => 'xero-pay-2']]],
    ]);

    $result = xeroPaymentPusher($http)->push($this->connection, xeroPayment(['amount' => 6000]), xeroInvoice(), $this->link);

    expect($result->externalId)->toBe('xero-pay-2')->and(xeroCalls($http))->toHaveCount(3);
});

test('a payment an earlier attempt already recorded is adopted instead of sent twice', function () {
    $http = xeroApi([
        'GET Invoices/xero-inv-1' => xeroInvoiceThere(['Status' => 'PAID', 'AmountDue' => 0.0, 'AmountPaid' => 110.0]),
        'GET Payments?where=*'    => ['Payments' => [['PaymentID' => 'xero-pay-1', 'Reference' => 'transaction_abc123', 'Status' => 'AUTHORISED']]],
    ]);

    $result = xeroPaymentPusher($http)->push($this->connection, xeroPayment(), xeroInvoice(), $this->link);

    expect($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalId)->toBe('xero-pay-1')
        ->and($result->providerStatus)->toBeNull()
        ->and(xeroCalls($http))->not->toContain('PUT Payments');
});

test('a payment the invoice no longer has room for is given up as already paid', function (array $there) {
    $http = xeroApi([
        'GET Invoices/xero-inv-1' => xeroInvoiceThere($there),
        'GET Payments?where=*'    => ['Payments' => []],
    ]);

    expect(fn () => xeroPaymentPusher($http)->push($this->connection, xeroPayment(), xeroInvoice(), $this->link))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::GIVE_UP)
            ->and($e->error->code)->toBe('already_paid')
            ->and($e->error->message)->toStartWith('Already paid in Xero:')->toContain('this payment is 110.00 USD');
    });

    expect(xeroCalls($http))->not->toContain('PUT Payments');
})->with([
    'paid in full there' => [['Status' => 'PAID', 'AmountDue' => 0.0, 'AmountPaid' => 110.0]],
    'less is owed there' => [['AmountDue' => 60.0, 'AmountPaid' => 50.0]],
    'payments listed'    => [['AmountDue' => 60.0, 'Payments' => [['PaymentID' => 'p']]]],
]);

test('a payment on an invoice that is still a draft in Xero is skipped with what to do', function (string $status) {
    $http = xeroApi(['GET Invoices/xero-inv-1' => xeroInvoiceThere(['Status' => $status])]);

    $result = xeroPaymentPusher($http)->push($this->connection, xeroPayment(), xeroInvoice(), $this->link);

    expect($result->state)->toBe(PushResult::SKIPPED)
        ->and($result->externalId)->toBeNull()
        ->and($result->message)->toContain('still a draft in Xero')->toContain('Approve it in Xero');
})->with(['DRAFT', 'SUBMITTED']);

test('a payment on an invoice that is gone in Xero is given up', function (mixed $there) {
    $http = xeroApi(['GET Invoices/xero-inv-1' => $there]);

    expect(fn () => xeroPaymentPusher($http)->push($this->connection, xeroPayment(), xeroInvoice(), $this->link))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::GIVE_UP)->and($e->error->code)->toBe('invoice_voided_there');
    });
})->with([
    'voided'    => [xeroInvoiceThere(['Status' => 'VOIDED'])],
    'deleted'   => [xeroInvoiceThere(['Status' => 'DELETED'])],
    'not found' => [fn () => HttpFactory::response('', 404)],
]);

test('a payment whose invoice is not linked, or is in another currency, makes no call', function () {
    $pusher = xeroPaymentPusher(xeroApi([]));

    expect(fn () => $pusher->push($this->connection, xeroPayment(), xeroInvoice(), xeroLink(['external_id' => null])))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe('invoice_not_linked');
    })->and(fn () => $pusher->push($this->connection, xeroPayment(['currency' => 'EUR']), xeroInvoice(), $this->link))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->code)->toBe('payment_currency_mismatch');
    });
});

test('trouble reading the invoice, a refusal and an empty answer are not hidden', function () {
    $down    = xeroApi(['GET Invoices/xero-inv-1' => HttpFactory::response('', 500)]);
    $refused = xeroApi(['GET Invoices/xero-inv-1' => xeroInvoiceThere(), 'PUT Payments' => HttpFactory::response(xeroValidationError('Account could not be found'), 400)]);
    $empty   = xeroApi(['GET Invoices/xero-inv-1' => xeroInvoiceThere(), 'PUT Payments' => ['Payments' => []]]);
    $push    = fn (HttpFactory $http) => fn () => xeroPaymentPusher($http)->push($this->connection, xeroPayment(), xeroInvoice(), $this->link);

    expect($push($down))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(500))
        ->and($push($refused))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(400))
        ->and($push($empty))->toThrow(RuntimeException::class, 'Xero answered without the payment it saved.');
});
