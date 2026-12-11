<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Mappers\InvoiceMapper;
use Fleetbase\Xero\Push\InvoicePusher;
use Fleetbase\Xero\Support\DeepLinks;
use Illuminate\Http\Client\Factory as HttpFactory;

function xeroInvoicePusher(HttpFactory $http): InvoicePusher
{
    return new InvoicePusher(xeroClient($http), new InvoiceMapper(), new DeepLinks());
}

/** The customer's link, which Ledger always has before it sends an invoice. */
function xeroCustomerLink(?string $contactId = 'xero-contact-1'): AccountingLink
{
    return xeroLink(['local_type' => AccountingLink::TYPE_CUSTOMER, 'local_uuid' => 'customer-1', 'external_id' => $contactId]);
}

/** The invoice as Xero returns it after saving the default test invoice. */
function xeroSavedInvoice(array $overrides = []): array
{
    return array_merge([
        'InvoiceID'      => 'xero-inv-1',
        'InvoiceNumber'  => 'INV-0001',
        'Type'           => 'ACCREC',
        'Status'         => 'AUTHORISED',
        'Total'          => 110.0,
        'AmountDue'      => 110.0,
        'AmountPaid'     => 0.0,
        'UpdatedDateUTC' => '/Date(1765449000000+0000)/',
        'Contact'        => ['ContactID' => 'xero-contact-1'],
        'LineItems'      => [['LineItemID' => 'line-a']],
    ], $overrides);
}

beforeEach(function () {
    xeroDatabase();
    $this->connection = xeroSavedConnection(['provider_state' => ['short_code' => 'abc']]);
    xeroDefaultMappings($this->connection);
});

// -- Create ---------------------------------------------------------------------------------

test('a new invoice is created with PUT and its Xero id, line ids and link are returned', function () {
    $http = xeroApi(['PUT Invoices' => HttpFactory::response(['Invoices' => [xeroSavedInvoice()]], 200, ['Xero-Correlation-Id' => 'corr-1'])]);

    $result = xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink());

    expect($result->state)->toBe(PushResult::SYNCED)
        ->and($result->message)->toBeNull()
        ->and($result->externalId)->toBe('xero-inv-1')
        ->and($result->externalType)->toBe('Invoice')
        ->and($result->externalNumber)->toBe('INV-0001')
        ->and($result->externalUrl)->toBe('https://go.xero.com/organisationlogin/default.aspx?shortcode=abc&redirecturl=/AccountsReceivable/View.aspx?InvoiceID=xero-inv-1')
        ->and($result->externalUpdatedAt->getTimestamp())->toBe(1765449000)
        ->and($result->attributes)->toBe(['line_ids' => ['item-1' => 'line-a'], 'status' => 'AUTHORISED'])
        ->and($result->providerStatus)->toBe(200)
        ->and($result->correlationId)->toBe('corr-1')
        ->and(xeroCalls($http))->toBe(['PUT Invoices'])
        ->and(xeroSent($http, 0)['Contact'])->toBe(['ContactID' => 'xero-contact-1'])
        ->and(xeroSent($http, 0)['Status'])->toBe('AUTHORISED');
});

test('a customer that is not linked yet stops the invoice before anything is sent', function () {
    $http = xeroApi([]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(null)))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe('customer_not_linked');
    });
});

test('a total that differs from Ledger\'s is flagged with both totals and the difference', function () {
    $http = xeroApi(['PUT Invoices' => ['Invoices' => [xeroSavedInvoice(['Total' => 110.02, 'InvoiceNumber' => null])]]]);

    $result = xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink());

    expect($result->state)->toBe(PushResult::NEEDS_ATTENTION)
        ->and($result->externalId)->toBe('xero-inv-1')
        // Xero did not echo the number, so Ledger's own is kept.
        ->and($result->externalNumber)->toBe('INV-0001')
        ->and($result->message)->toBe("Xero's total is 110.02 USD and Ledger's is 110.00 USD, a difference of 0.02 USD. Check the tax rates mapped for the lines of this invoice.");
});

test('a warning from Xero is flagged too', function () {
    $http = xeroApi(['PUT Invoices' => ['Invoices' => [xeroSavedInvoice(['Warnings' => [['Message' => 'Account code 200 is archived'], ['Other' => 'ignored']]])]]]);

    $result = xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink());

    expect($result->state)->toBe(PushResult::NEEDS_ATTENTION)->and($result->message)->toBe('Xero warned: Account code 200 is archived');
});

test('an answer without the saved invoice is an error, not a link to nothing', function () {
    $http = xeroApi(['PUT Invoices' => ['Invoices' => []]]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink()))->toThrow(RuntimeException::class, 'Xero answered without the invoice it saved.');
});

test('a taken number that turns out to be this invoice from an earlier attempt is adopted', function () {
    $http = xeroApi([
        'PUT Invoices'                                                                  => HttpFactory::response(xeroValidationError('Invoice # must be unique.'), 400),
        'GET Invoices?InvoiceNumbers=INV-0001&Statuses=DRAFT,SUBMITTED,AUTHORISED,PAID' => ['Invoices' => [
            xeroSavedInvoice(['InvoiceID' => 'someone-elses', 'Type' => 'ACCPAY']),
            xeroSavedInvoice(['InvoiceID' => 'another-number', 'InvoiceNumber' => 'INV-00010']),
            xeroSavedInvoice(['InvoiceID' => 'ours', 'Url' => 'https://console.example.test/ledger/billing/invoices/invoice_abc123']),
        ]],
    ]);

    $result = xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink());

    expect($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalId)->toBe('ours')
        ->and($result->providerStatus)->toBeNull();
});

test('a taken number that belongs to another invoice is the user\'s to sort out', function () {
    $http = xeroApi([
        'PUT Invoices'   => HttpFactory::response(xeroValidationError('Invoice # must be unique.'), 400),
        'GET Invoices?*' => ['Invoices' => [xeroSavedInvoice(['Url' => 'https://another.example/invoice'])]],
    ]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink()))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(400));
});

test('without a console address to compare, the same contact and total identify an earlier attempt', function () {
    config()->set('fleetbase.console.host', null);
    $routes = fn (array $there) => xeroApi([
        'PUT Invoices'   => HttpFactory::response(xeroValidationError('Invoice # must be unique.'), 400),
        'GET Invoices?*' => ['Invoices' => [$there]],
    ]);

    $adopted = xeroInvoicePusher($routes(xeroSavedInvoice()))->push($this->connection, xeroInvoice(), xeroCustomerLink());
    $refuse  = fn (array $there) => fn () => xeroInvoicePusher($routes($there))->push($this->connection, xeroInvoice(), xeroCustomerLink());

    try {
        expect($adopted->externalId)->toBe('xero-inv-1')
            ->and($refuse(xeroSavedInvoice(['Total' => 99.0])))->toThrow(XeroRequestException::class)
            ->and($refuse(xeroSavedInvoice(['Contact' => ['ContactID' => 'someone-else']])))->toThrow(XeroRequestException::class);
    } finally {
        config()->set('fleetbase.console.host', 'console.example.test');
    }
});

test('any other refusal of a new invoice is thrown as it is', function () {
    $http = xeroApi(['PUT Invoices' => HttpFactory::response(xeroValidationError("Account code '200' is not valid, or has been archived."), 400)]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink()))->toThrow(XeroRequestException::class);
    expect(xeroCalls($http))->toBe(['PUT Invoices']);
});

// -- Update ---------------------------------------------------------------------------------

test('a linked invoice is updated in place when nothing stands in the way', function () {
    $http = xeroApi([
        'GET Invoices/xero-inv-1'  => ['Invoices' => [xeroSavedInvoice()]],
        'POST Invoices/xero-inv-1' => ['Invoices' => [xeroSavedInvoice(['UpdatedDateUTC' => '/Date(1765452600000+0000)/'])]],
    ]);
    $link = xeroLink(['external_id' => 'xero-inv-1', 'external_updated_at' => '2025-12-11 10:30:00', 'data' => ['line_ids' => ['item-1' => 'line-a']]]);

    $result = xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(), $link);

    expect($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalUpdatedAt->getTimestamp())->toBe(1765452600)
        ->and(xeroCalls($http))->toBe(['GET Invoices/xero-inv-1', 'POST Invoices/xero-inv-1'])
        ->and(xeroSent($http, 1)['InvoiceID'])->toBe('xero-inv-1')
        ->and(xeroSent($http, 1)['LineItems'][0]['LineItemID'])->toBe('line-a')
        ->and(xeroSent($http, 1))->not->toHaveKey('Status');
});

test('an invoice deleted or voided in Xero is reported as deleted there', function (mixed $there) {
    $http = xeroApi(['GET Invoices/xero-inv-1' => $there]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(), xeroLink(['external_id' => 'xero-inv-1'])))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe(SyncError::CODE_DELETED_THERE);
    });
})->with([
    'voided'    => [['Invoices' => [['InvoiceID' => 'xero-inv-1', 'Status' => 'VOIDED']]]],
    'deleted'   => [['Invoices' => [['InvoiceID' => 'xero-inv-1', 'Status' => 'DELETED']]]],
    'not found' => [fn () => HttpFactory::response('', 404)],
]);

test('an invoice with a payment in Xero is no longer changed', function (array $there) {
    $http = xeroApi(['GET Invoices/xero-inv-1' => ['Invoices' => [xeroSavedInvoice($there)]]]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(), xeroLink(['external_id' => 'xero-inv-1'])))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe(SyncError::CODE_LOCKED_THERE);
    });

    expect(xeroCalls($http))->toBe(['GET Invoices/xero-inv-1']);
})->with([
    'paid in full' => [['Status' => 'PAID']],
    'part paid'    => [['AmountPaid' => 10.0]],
    'credited'     => [['AmountCredited' => 5.0]],
]);

test('an invoice edited in Xero since Ledger last wrote it is not overwritten', function () {
    $http = xeroApi(['GET Invoices/xero-inv-1' => ['Invoices' => [xeroSavedInvoice(['UpdatedDateUTC' => '/Date(1765452600000+0000)/'])]]]);
    $link = xeroLink(['external_id' => 'xero-inv-1', 'external_updated_at' => '2025-12-11 10:30:00']);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(), $link))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe(SyncError::CODE_CHANGED_THERE);
    });
});

test('with no record of when Ledger last wrote it, the invoice is overwritten', function () {
    $http = xeroApi([
        'GET Invoices/xero-inv-1'  => ['Invoices' => [xeroSavedInvoice(['UpdatedDateUTC' => '/Date(1765452600000+0000)/'])]],
        'POST Invoices/xero-inv-1' => ['Invoices' => [xeroSavedInvoice()]],
    ]);

    $result = xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(), xeroLink(['external_id' => 'xero-inv-1', 'external_updated_at' => null]));

    expect($result->state)->toBe(PushResult::SYNCED);
});

test('an update refused for a locked period leaves the invoice out of sync', function () {
    $http = xeroApi([
        'GET Invoices/xero-inv-1'  => ['Invoices' => [xeroSavedInvoice()]],
        'POST Invoices/xero-inv-1' => HttpFactory::response(xeroValidationError('The document date cannot be before the period lock date, currently set at 30 Nov 2026'), 400),
    ]);

    expect(fn () => xeroInvoicePusher($http)->push($this->connection, xeroInvoice(), xeroCustomerLink(), xeroLink(['external_id' => 'xero-inv-1'])))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe(SyncError::CODE_LOCKED_THERE);
    });
});

test('any other refusal of an update, and trouble reading the invoice, are thrown as they are', function () {
    $refused = xeroApi([
        'GET Invoices/xero-inv-1'  => ['Invoices' => [xeroSavedInvoice()]],
        'POST Invoices/xero-inv-1' => HttpFactory::response(xeroValidationError('Email address must be valid'), 400),
    ]);
    $down = xeroApi(['GET Invoices/xero-inv-1' => HttpFactory::response('', 503)]);
    $link = xeroLink(['external_id' => 'xero-inv-1']);

    expect(fn () => xeroInvoicePusher($refused)->push($this->connection, xeroInvoice(), xeroCustomerLink(), $link))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(400))
        ->and(fn () => xeroInvoicePusher($down)->push($this->connection, xeroInvoice(), xeroCustomerLink(), $link))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(503));
});

// -- Void -----------------------------------------------------------------------------------

test('an approved invoice is voided and a draft is deleted', function (string $statusThere, string $statusSent) {
    $http = xeroApi([
        'GET Invoices/xero-inv-1'  => ['Invoices' => [xeroSavedInvoice(['Status' => $statusThere])]],
        'POST Invoices/xero-inv-1' => ['Invoices' => [xeroSavedInvoice(['Status' => $statusSent])]],
    ]);

    $result = xeroInvoicePusher($http)->void($this->connection, xeroInvoice(['status' => 'void']), xeroLink(['external_id' => 'xero-inv-1']));

    expect($result->state)->toBe(PushResult::VOIDED)
        ->and($result->externalId)->toBe('xero-inv-1')
        ->and($result->attributes['status'])->toBe($statusSent)
        ->and(xeroSent($http, 1))->toBe(['InvoiceID' => 'xero-inv-1', 'Status' => $statusSent]);
})->with([
    ['AUTHORISED', 'VOIDED'],
    ['DRAFT', 'DELETED'],
    ['SUBMITTED', 'DELETED'],
]);

test('an invoice that is already gone in Xero counts as voided', function (mixed $there) {
    $http = xeroApi(['GET Invoices/xero-inv-1' => $there]);

    $result = xeroInvoicePusher($http)->void($this->connection, xeroInvoice(), xeroLink(['external_id' => 'xero-inv-1', 'external_number' => 'INV-0001']));

    expect($result->state)->toBe(PushResult::VOIDED)
        ->and($result->externalId)->toBe('xero-inv-1')
        ->and($result->externalNumber)->toBe('INV-0001')
        ->and(xeroCalls($http))->toBe(['GET Invoices/xero-inv-1']);
})->with([
    'voided'    => [['Invoices' => [['InvoiceID' => 'xero-inv-1', 'InvoiceNumber' => 'INV-0001', 'Status' => 'VOIDED']]]],
    'not found' => [fn () => HttpFactory::response('', 404)],
]);

test('an invoice with a payment cannot be voided and is left for a person', function () {
    $http = xeroApi(['GET Invoices/xero-inv-1' => ['Invoices' => [xeroSavedInvoice(['Status' => 'PAID', 'AmountPaid' => 110.0])]]]);

    $result = xeroInvoicePusher($http)->void($this->connection, xeroInvoice(), xeroLink(['external_id' => 'xero-inv-1']));

    expect($result->state)->toBe(PushResult::NEEDS_ATTENTION)
        ->and($result->externalId)->toBe('xero-inv-1')
        ->and($result->message)->toContain('has a payment or credit in Xero')
        ->and(xeroCalls($http))->toBe(['GET Invoices/xero-inv-1']);
});

test('an invoice that never reached Xero has nothing to void', function () {
    $result = xeroInvoicePusher(xeroApi([]))->void($this->connection, xeroInvoice(), xeroLink(['external_id' => null]));

    expect($result->state)->toBe(PushResult::SKIPPED)->and($result->message)->toContain('never sent to Xero');
});
