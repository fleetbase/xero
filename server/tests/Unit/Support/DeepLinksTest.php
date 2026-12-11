<?php

use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Xero\Support\DeepLinks;

test('links open the record in the right organisation once its short code is known', function () {
    $links      = new DeepLinks();
    $connection = xeroConnection(['provider_state' => ['short_code' => '!23eYt']]);

    expect($links->invoice($connection, 'inv-1'))->toBe('https://go.xero.com/organisationlogin/default.aspx?shortcode=!23eYt&redirecturl=/AccountsReceivable/View.aspx?InvoiceID=inv-1')
        ->and($links->contact($connection, 'con-1'))->toBe('https://go.xero.com/organisationlogin/default.aspx?shortcode=!23eYt&redirecturl=/Contacts/View/con-1');
});

test('there is no link before the organisation has been read', function () {
    $links = new DeepLinks();

    expect($links->invoice(xeroConnection(), 'inv-1'))->toBeNull()
        ->and($links->contact(xeroConnection(['provider_state' => ['short_code' => '']]), 'con-1'))->toBeNull();
});

test('a link is built for the kind of record it points at', function () {
    $links      = new DeepLinks();
    $connection = xeroConnection(['provider_state' => ['short_code' => 'abc']]);

    expect($links->forLink($connection, xeroLink(['external_id' => 'inv-1'])))->toContain('InvoiceID=inv-1')
        ->and($links->forLink($connection, xeroLink(['local_type' => AccountingLink::TYPE_CUSTOMER, 'external_id' => 'con-1'])))->toContain('/Contacts/View/con-1')
        // Xero has no page for a payment, so whatever the link already holds is used.
        ->and($links->forLink($connection, xeroLink(['local_type' => AccountingLink::TYPE_PAYMENT, 'external_id' => 'pay-1', 'external_url' => 'https://stored.example'])))->toBe('https://stored.example')
        ->and($links->forLink($connection, xeroLink(['external_id' => null, 'external_url' => null])))->toBeNull()
        // Without a short code the stored URL is still better than nothing.
        ->and($links->forLink(xeroConnection(), xeroLink(['external_id' => 'inv-1', 'external_url' => 'https://stored.example'])))->toBe('https://stored.example');
});
