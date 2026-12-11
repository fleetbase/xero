<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Xero\Mappers\ContactMapper;

test('a customer becomes a Xero contact carrying its Fleetbase id', function () {
    $customer = xeroCustomer(['name' => "  Acme   Freight\tLtd "]);
    $customer->setRelation('place', (object) ['street1' => '1 Harbour Road', 'street2' => '', 'city' => 'Auckland', 'province' => 'Auckland', 'postal_code' => '1010', 'country' => 'NZ']);

    expect((new ContactMapper())->toXero($customer))->toBe([
        'Name'          => 'Acme Freight Ltd',
        'ContactNumber' => 'contact_abc123',
        'EmailAddress'  => 'accounts@acme.test',
        'Phones'        => [['PhoneType' => 'DEFAULT', 'PhoneNumber' => '+1 555 0100']],
        'Addresses'     => [['AddressType' => 'POBOX', 'AddressLine1' => '1 Harbour Road', 'City' => 'Auckland', 'Region' => 'Auckland', 'PostalCode' => '1010', 'Country' => 'NZ']],
    ]);
});

test('what a customer does not have is left out', function () {
    $customer = xeroCustomer(['email' => ' ', 'phone' => null, 'public_id' => null]);

    expect((new ContactMapper())->toXero($customer))->toBe(['Name' => 'Acme Freight Ltd', 'ContactNumber' => 'customer-1'])
        ->and((new ContactMapper())->email($customer))->toBeNull();
});

test('a customer with no id at all has no contact number', function () {
    expect((new ContactMapper())->number(xeroCustomer(['public_id' => null, 'uuid' => null])))->toBeNull();
});

test('long values are cut to what Xero holds', function () {
    $mapper   = new ContactMapper();
    $customer = xeroCustomer(['name' => str_repeat('n', 300), 'public_id' => str_repeat('p', 80), 'email' => str_repeat('e', 300), 'phone' => str_repeat('1', 80)]);

    expect(mb_strlen($mapper->name($customer)))->toBe(255)
        ->and(mb_strlen($mapper->number($customer)))->toBe(50)
        ->and(mb_strlen($mapper->email($customer)))->toBe(255)
        ->and(mb_strlen($mapper->toXero($customer)['Phones'][0]['PhoneNumber']))->toBe(50);
});

test('a customer without a name cannot be sent', function () {
    expect(fn () => (new ContactMapper())->name(xeroCustomer(['name' => '   '])))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe('contact_without_name');
    });
});
