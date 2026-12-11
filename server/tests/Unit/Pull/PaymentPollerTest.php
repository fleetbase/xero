<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Xero\Pull\PaymentPoller;
use Illuminate\Http\Client\Request;

beforeEach(function () {
    xeroDatabase();
    CarbonImmutable::setTestNow('2026-12-11 10:00:00');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function xeroPaymentThere(array $overrides = []): array
{
    return array_merge([
        'PaymentID'      => 'xero-pay-1',
        'Date'           => '/Date(1765411200000+0000)/',
        'Amount'         => 110.0,
        'BankAmount'     => 82.5,
        'CurrencyRate'   => 0.75,
        'Reference'      => 'Bank ref 42',
        'PaymentType'    => 'ACCRECPAYMENT',
        'Status'         => 'AUTHORISED',
        'IsReconciled'   => true,
        'UpdatedDateUTC' => '/Date(1765449000000+0000)/',
        'Account'        => ['AccountID' => 'acc-bank', 'Code' => '090'],
        'Invoice'        => ['Type' => 'ACCREC', 'InvoiceID' => 'xero-inv-1', 'InvoiceNumber' => 'INV-0001', 'CurrencyCode' => 'USD'],
    ], $overrides);
}

test('payments on sales invoices changed since a time are reported in minor units', function () {
    $http = xeroApi(['GET Payments?*' => ['Payments' => [
        xeroPaymentThere(),
        xeroPaymentThere(['PaymentID' => 'xero-pay-2', 'Status' => 'DELETED', 'Reference' => '', 'IsReconciled' => null, 'BankAmount' => null, 'CurrencyRate' => null, 'Account' => null]),
        // Not Ledger's business: a bill payment, and records missing their ids.
        xeroPaymentThere(['PaymentID' => 'xero-pay-3', 'Invoice' => ['Type' => 'ACCPAY', 'InvoiceID' => 'bill-1']]),
        xeroPaymentThere(['PaymentID' => null]),
        xeroPaymentThere(['Invoice' => null]),
    ]]]);

    $payments = (new PaymentPoller(xeroClient($http)))->poll(xeroConnection(), new DateTimeImmutable('2026-12-11 09:45:00', new DateTimeZone('UTC')));

    expect($payments)->toHaveCount(2)
        ->and($payments[0])->toBeInstanceOf(PulledPayment::class)
        ->and($payments[0]->externalId)->toBe('xero-pay-1')
        ->and($payments[0]->invoiceExternalId)->toBe('xero-inv-1')
        ->and($payments[0]->amount)->toBe(11000)
        ->and($payments[0]->currency)->toBe('USD')
        ->and($payments[0]->paidAt->format('Y-m-d'))->toBe('2025-12-11')
        ->and($payments[0]->reference)->toBe('Bank ref 42')
        ->and($payments[0]->status)->toBe('active')
        ->and($payments[0]->updatedAt->getTimestamp())->toBe(1765449000)
        ->and($payments[0]->attributes)->toBe(['invoice_number' => 'INV-0001', 'account_code' => '090', 'account_id' => 'acc-bank', 'is_reconciled' => true, 'bank_amount' => 82.5, 'currency_rate' => 0.75])
        ->and($payments[1]->status)->toBe('deleted')
        ->and($payments[1]->reference)->toBeNull()
        ->and($payments[1]->attributes)->toBe(['invoice_number' => 'INV-0001']);

    $http->assertSent(function (Request $request) {
        return xeroCall($request) === 'GET Payments?where=PaymentType="ACCRECPAYMENT"&page=1&pageSize=1000'
            && $request->hasHeader('If-Modified-Since', '2026-12-11T09:45:00');
    });
});

test('the first poll starts from when the connection was made, or a day back', function () {
    $http = xeroApi(['GET Payments?*' => ['Payments' => []]]);

    (new PaymentPoller(xeroClient($http)))->poll(xeroConnection(['connected_at' => '2026-12-10 08:00:00']));
    (new PaymentPoller(xeroClient($http)))->poll(xeroConnection());

    $since = $http->recorded()->map(fn (array $pair) => $pair[0]->header('If-Modified-Since')[0])->all();

    expect($since)->toBe(['2026-12-10T08:00:00', '2026-12-10T10:00:00']);
});

test('a payment in a currency without decimals, and one that names no currency', function () {
    $http = xeroApi(['GET Payments?*' => ['Payments' => [
        xeroPaymentThere(['Amount' => 5000, 'Invoice' => ['InvoiceID' => 'xero-inv-1', 'CurrencyCode' => 'JPY']]),
        xeroPaymentThere(['PaymentID' => 'xero-pay-2', 'Amount' => 12.5, 'Invoice' => ['InvoiceID' => 'xero-inv-2']]),
    ]]]);

    $payments = (new PaymentPoller(xeroClient($http)))->poll(xeroConnection(['currency' => 'EUR']));

    expect($payments[0]->amount)->toBe(5000)
        ->and($payments[0]->currency)->toBe('JPY')
        // Xero left the currency out: the organisation's own is assumed.
        ->and($payments[1]->amount)->toBe(1250)
        ->and($payments[1]->currency)->toBe('EUR');
});

test('every page Xero says there is gets read', function () {
    $http = xeroApi([
        'GET Payments?*page=1&*' => ['Payments' => [xeroPaymentThere()], 'pagination' => ['page' => 1, 'pageCount' => 2]],
        'GET Payments?*page=2&*' => ['Payments' => [xeroPaymentThere(['PaymentID' => 'xero-pay-2'])], 'pagination' => ['page' => 2, 'pageCount' => 2]],
    ]);

    $payments = (new PaymentPoller(xeroClient($http)))->poll(xeroConnection());

    expect($payments)->toHaveCount(2)->and(xeroCalls($http))->toHaveCount(2);
});

test('without page counts, a full page means there may be another', function () {
    $full = array_map(fn (int $n) => xeroPaymentThere(['PaymentID' => 'pay-' . $n]), range(1, PaymentPoller::PAGE_SIZE));
    $http = xeroApi([
        'GET Payments?*page=1&*' => ['Payments' => $full],
        'GET Payments?*page=2&*' => ['Payments' => [xeroPaymentThere(['PaymentID' => 'last'])]],
    ]);

    $payments = (new PaymentPoller(xeroClient($http)))->poll(xeroConnection());

    expect($payments)->toHaveCount(PaymentPoller::PAGE_SIZE + 1)->and(xeroCalls($http))->toHaveCount(2);
});

test('a poll stops after a fixed number of pages however many Xero has', function () {
    $http = xeroApi(['GET Payments?*' => ['Payments' => [xeroPaymentThere()], 'pagination' => ['pageCount' => 500]]]);

    (new PaymentPoller(xeroClient($http)))->poll(xeroConnection());

    expect(xeroCalls($http))->toHaveCount(PaymentPoller::MAX_PAGES);
});
