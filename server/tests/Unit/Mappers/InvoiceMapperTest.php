<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Xero\Mappers\InvoiceMapper;

beforeEach(function () {
    xeroDatabase();
    $this->connection = xeroSavedConnection();
    $this->mapper     = new InvoiceMapper();
});

test('an invoice becomes an approved Xero sales invoice with Ledger\'s own tax amounts', function () {
    xeroDefaultMappings($this->connection);
    $invoice = xeroInvoice();
    $invoice->setRelation('order', (object) ['public_id' => 'order_xyz789']);

    expect($this->mapper->toXero($this->connection, $invoice, 'contact-1'))->toBe([
        'Type'            => 'ACCREC',
        'Contact'         => ['ContactID' => 'contact-1'],
        'InvoiceNumber'   => 'INV-0001',
        'Date'            => '2026-12-01',
        'LineAmountTypes' => 'Exclusive',
        'LineItems'       => [[
            'Description' => 'Delivery',
            'Quantity'    => 2.0,
            'UnitAmount'  => 50.0,
            'AccountCode' => '200',
            'TaxType'     => 'OUTPUT',
            'TaxAmount'   => 10.0,
        ]],
        'DueDate'      => '2026-12-31',
        'CurrencyCode' => 'USD',
        'Reference'    => 'order_xyz789',
        'Url'          => 'https://console.example.test/ledger/billing/invoices/invoice_abc123',
        'Status'       => 'AUTHORISED',
    ]);
});

test('the user can have invoices arrive as drafts', function () {
    xeroDefaultMappings($this->connection);
    $this->connection->provider_options = ['invoice_status' => 'draft'];

    expect($this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1')['Status'])->toBe('DRAFT')
        ->and($this->mapper->status(xeroConnection(['provider_options' => ['invoice_status' => 'nonsense']])))->toBe('AUTHORISED');
});

test('an update names the Xero invoice, reuses its line ids and leaves the status alone', function () {
    xeroDefaultMappings($this->connection);
    $invoice = xeroInvoice([], [
        ['uuid' => 'item-1', 'description' => 'Delivery', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000, 'tax_rate' => 10, 'tax_amount' => 1000],
        ['uuid' => 'item-2', 'description' => 'New line', 'quantity' => 1, 'unit_price' => 500, 'amount' => 500, 'tax_rate' => 0, 'tax_amount' => 0],
    ]);
    $link = xeroLink(['external_id' => 'xero-inv-1', 'data' => ['line_ids' => ['item-1' => 'line-a', 'gone' => 'line-z']]]);

    $payload = $this->mapper->toXero($this->connection, $invoice, 'contact-1', $link);

    expect($payload['InvoiceID'])->toBe('xero-inv-1')
        ->and($payload)->not->toHaveKey('Status')
        ->and($payload['LineItems'][0]['LineItemID'])->toBe('line-a')
        ->and($payload['LineItems'][1])->not->toHaveKey('LineItemID')
        ->and($payload['LineItems'][1]['TaxType'])->toBe('NONE');
});

test('a link to a voided invoice is not an update', function () {
    xeroDefaultMappings($this->connection);
    $payload = $this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1', xeroLink(['state' => 'voided']));

    expect($payload)->not->toHaveKey('InvoiceID')->and($payload['Status'])->toBe('AUTHORISED');
});

test('optional parts are left out when the invoice does not have them', function () {
    xeroDefaultMappings($this->connection);
    config()->set('fleetbase.console.host', null);
    $invoice                    = xeroInvoice(['due_date' => null, 'currency' => null, 'date' => null, 'created_at' => '2026-11-20 08:00:00']);
    $this->connection->currency = null;

    $payload = $this->mapper->toXero($this->connection, $invoice, 'contact-1');
    config()->set('fleetbase.console.host', 'console.example.test');

    expect($payload)->not->toHaveKeys(['DueDate', 'CurrencyCode', 'Reference', 'Url'])
        ->and($payload['Date'])->toBe('2026-11-20');
});

test('an invoice with no dates at all is dated today', function () {
    xeroDefaultMappings($this->connection);

    expect($this->mapper->toXero($this->connection, xeroInvoice(['date' => null]), 'contact-1')['Date'])->toBe(date('Y-m-d'));
});

test('a console address containing the word xero is not sent, because Xero rejects it', function () {
    config()->set('fleetbase.console.host', 'xero-demo.example.test');
    $url = $this->mapper->url(xeroInvoice());
    config()->set('fleetbase.console.host', 'console.example.test');

    expect($url)->toBeNull()
        ->and($this->mapper->url(xeroInvoice(['public_id' => null])))->toBeNull()
        ->and($this->mapper->url(xeroInvoice()))->toBe('https://console.example.test/ledger/billing/invoices/invoice_abc123');
});

test('a line whose total is not quantity times price goes over as one unit of its total', function () {
    xeroDefaultMappings($this->connection);
    $invoice = xeroInvoice([], [
        ['uuid' => 'item-1', 'description' => '', 'quantity' => 3, 'unit_price' => 3333, 'amount' => 10000, 'tax_rate' => 0, 'tax_amount' => 0],
        ['uuid' => null, 'description' => str_repeat('d', 4100), 'quantity' => null, 'unit_price' => 250, 'amount' => 250, 'tax_rate' => null, 'tax_amount' => null],
    ]);

    $lines = $this->mapper->toXero($this->connection, $invoice, 'contact-1')['LineItems'];

    expect($lines[0]['Quantity'])->toBe(1.0)
        ->and($lines[0]['UnitAmount'])->toBe(100.0)
        // Xero needs a description on every line.
        ->and($lines[0]['Description'])->toBe('Line 1')
        ->and(mb_strlen($lines[1]['Description']))->toBe(4000)
        ->and($lines[1]['Quantity'])->toBe(1.0)
        ->and($lines[1]['UnitAmount'])->toBe(2.5)
        ->and($lines[1]['TaxType'])->toBe('NONE')
        ->and($lines[1]['TaxAmount'])->toBe(0.0);
});

test('amounts follow the currency\'s decimals', function () {
    xeroDefaultMappings($this->connection);
    $invoice = xeroInvoice(['currency' => 'jpy'], [['uuid' => 'item-1', 'description' => 'Delivery', 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000, 'tax_rate' => 10, 'tax_amount' => 500]]);

    $payload = $this->mapper->toXero($this->connection, $invoice, 'contact-1');

    expect($payload['CurrencyCode'])->toBe('JPY')
        ->and($payload['LineItems'][0]['UnitAmount'])->toBe(5000.0)
        ->and($payload['LineItems'][0]['TaxAmount'])->toBe(500.0);
});

test('a tax rate mapped without a code uses its id', function () {
    xeroMap($this->connection, MappingKind::SALES_ACCOUNT, '', 'acc-sales', '200');
    xeroMap($this->connection, MappingKind::TAX_RATE, '10', 'TAX001');

    expect($this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1')['LineItems'][0]['TaxType'])->toBe('TAX001');
});

test('a three decimal currency is refused before anything is sent', function () {
    expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice(['currency' => 'KWD']), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::GIVE_UP)
            ->and($e->error->code)->toBe('unsupported_currency')
            ->and($e->error->message)->toContain('KWD has three');
    });
});

test('missing mappings block the invoice with what to choose', function () {
    expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_MAPPING)->and($e->error->code)->toBe('unmapped_sales_account');
    });

    xeroMap($this->connection, MappingKind::SALES_ACCOUNT, '', 'acc-sales', '200');

    expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_MAPPING)->and($e->error->code)->toBe('unmapped_tax_rate')->and($e->error->message)->toContain('10%');
    });
});

test('a sales account without a code cannot be used on an invoice line', function () {
    xeroMap($this->connection, MappingKind::SALES_ACCOUNT, '', 'acc-sales', null);

    expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_MAPPING)->and($e->error->code)->toBe('sales_account_without_code');
    });
});

test('an invoice without lines cannot be sent', function () {
    expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice([], []), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe('invoice_without_lines');
    });
});

test('Xero\'s line ids are paired with Ledger\'s lines by position', function () {
    $invoice = xeroInvoice([], [
        ['uuid' => 'item-1', 'description' => 'A', 'quantity' => 1, 'unit_price' => 1, 'amount' => 1],
        ['uuid' => 'item-2', 'description' => 'B', 'quantity' => 1, 'unit_price' => 1, 'amount' => 1],
        ['uuid' => null, 'description' => 'C', 'quantity' => 1, 'unit_price' => 1, 'amount' => 1],
        ['uuid' => 'item-4', 'description' => 'D', 'quantity' => 1, 'unit_price' => 1, 'amount' => 1],
    ]);

    expect($this->mapper->lineIds($invoice, ['LineItems' => [['LineItemID' => 'line-a'], ['LineItemID' => ''], ['LineItemID' => 'line-c']]]))->toBe(['item-1' => 'line-a'])
        ->and($this->mapper->lineIds($invoice, []))->toBe([]);
});

test('a mapping Ledger returns nothing for still blocks the invoice', function () {
    $restore = xeroWithoutMappingNeeds();

    try {
        expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::FIX_MAPPING)->and($e->error->code)->toBe('sales_account_without_code');
        });

        xeroMap($this->connection, MappingKind::SALES_ACCOUNT, '', 'acc-sales', '200');

        expect(fn () => $this->mapper->toXero($this->connection, xeroInvoice(), 'contact-1'))->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::FIX_MAPPING)
                ->and($e->error->code)->toBe('unmapped_tax_rate')
                ->and($e->error->message)->toBe('Map tax 10% to a Xero tax rate in Mapping.');
        });
    } finally {
        $restore();
    }
});
