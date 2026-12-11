<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Mappers\ContactMapper;
use Fleetbase\Xero\Push\ContactPusher;
use Fleetbase\Xero\Support\DeepLinks;
use Illuminate\Http\Client\Factory as HttpFactory;

function xeroContactPusher(HttpFactory $http): ContactPusher
{
    return new ContactPusher(xeroClient($http), new ContactMapper(), new DeepLinks());
}

function xeroContactLink(array $attributes = []): AccountingLink
{
    return xeroLink(array_merge(['local_type' => AccountingLink::TYPE_CUSTOMER, 'local_uuid' => 'customer-1', 'external_id' => 'xero-contact-1'], $attributes));
}

const XERO_NO_CONTACT = ['Contacts' => []];

beforeEach(fn () => xeroDatabase());

test('a contact that already carries the customer\'s Fleetbase id is linked without creating anything', function () {
    $http = xeroApi(['GET Contacts/contact_abc123' => ['Contacts' => [['ContactID' => 'xero-contact-1', 'ContactNumber' => 'contact_abc123', 'Name' => 'Acme Freight Ltd', 'ContactStatus' => 'ACTIVE', 'UpdatedDateUTC' => '/Date(1765449000000+0000)/']]]]);

    $result = xeroContactPusher($http)->push(xeroConnection(['provider_state' => ['short_code' => 'abc']]), xeroCustomer());

    expect($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalId)->toBe('xero-contact-1')
        ->and($result->externalType)->toBe('Contact')
        ->and($result->externalNumber)->toBe('contact_abc123')
        ->and($result->externalUrl)->toContain('/Contacts/View/xero-contact-1')
        ->and($result->externalUpdatedAt->getTimestamp())->toBe(1765449000)
        ->and($result->attributes)->toBe(['matched_by' => 'id', 'name' => 'Acme Freight Ltd'])
        ->and(xeroCalls($http))->toBe(['GET Contacts/contact_abc123']);
});

test('an archived contact with the customer\'s id is not invoiced behind the accountant\'s back', function () {
    $http = xeroApi(['GET Contacts/contact_abc123' => ['Contacts' => [['ContactID' => 'xero-contact-1', 'ContactStatus' => 'ARCHIVED']]]]);

    expect(fn () => xeroContactPusher($http)->push(xeroConnection(), xeroCustomer()))->toThrow(function (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)->and($e->error->code)->toBe('contact_archived');
    });
});

test('one contact with the same email is linked', function () {
    $http = xeroApi([
        'GET Contacts/contact_abc123'                          => HttpFactory::response('', 404),
        'GET Contacts?where=EmailAddress="accounts@acme.test"' => ['Contacts' => [
            ['ContactID' => 'xero-contact-7', 'Name' => 'ACME Freight', 'EmailAddress' => 'Accounts@Acme.test', 'ContactStatus' => 'ACTIVE'],
            // Archived contacts and near misses do not count.
            ['ContactID' => 'xero-contact-8', 'Name' => 'Old Acme', 'EmailAddress' => 'accounts@acme.test', 'ContactStatus' => 'ARCHIVED'],
            ['ContactID' => 'xero-contact-9', 'Name' => 'Other', 'EmailAddress' => 'other-accounts@acme.test'],
        ]],
    ]);

    $result = xeroContactPusher($http)->push(xeroConnection(), xeroCustomer());

    expect($result->externalId)->toBe('xero-contact-7')
        ->and($result->attributes['matched_by'])->toBe('email')
        ->and($result->externalNumber)->toBeNull()
        ->and($result->externalUrl)->toBeNull()
        ->and($result->providerStatus)->toBeNull();
});

test('one contact with exactly the same name is linked', function () {
    $http = xeroApi([
        'GET Contacts/contact_abc123'                          => HttpFactory::response('', 404),
        'GET Contacts?where=EmailAddress="accounts@acme.test"' => XERO_NO_CONTACT,
        'GET Contacts?where=Name="Acme Freight Ltd"'           => ['Contacts' => [['ContactID' => 'xero-contact-3', 'Name' => 'acme freight ltd']]],
    ]);

    $result = xeroContactPusher($http)->push(xeroConnection(), xeroCustomer());

    expect($result->externalId)->toBe('xero-contact-3')->and($result->attributes['matched_by'])->toBe('name');
});

test('a contact is created when nothing matches, carrying the Fleetbase id', function () {
    $http = xeroApi([
        'GET Contacts/contact_abc123' => HttpFactory::response('', 404),
        'GET Contacts?where=*'        => XERO_NO_CONTACT,
        'PUT Contacts'                => HttpFactory::response(['Contacts' => [['ContactID' => 'xero-contact-new', 'ContactNumber' => 'contact_abc123', 'Name' => 'Acme Freight Ltd']]], 200, ['Xero-Correlation-Id' => 'corr-1']),
    ]);

    $result = xeroContactPusher($http)->push(xeroConnection(), xeroCustomer());

    expect($result->externalId)->toBe('xero-contact-new')
        ->and($result->attributes['matched_by'])->toBe('created')
        ->and($result->providerStatus)->toBe(200)
        ->and($result->correlationId)->toBe('corr-1')
        ->and(xeroCalls($http))->toBe([
            'GET Contacts/contact_abc123',
            'GET Contacts?where=EmailAddress="accounts@acme.test"',
            'GET Contacts?where=Name="Acme Freight Ltd"',
            'PUT Contacts',
        ])
        ->and(xeroSent($http, 3))->toBe(['Name' => 'Acme Freight Ltd', 'ContactNumber' => 'contact_abc123', 'EmailAddress' => 'accounts@acme.test', 'Phones' => [['PhoneType' => 'DEFAULT', 'PhoneNumber' => '+1 555 0100']]]);
});

test('matching by email or by name can be switched off', function () {
    $http = xeroApi([
        'GET Contacts/contact_abc123' => HttpFactory::response('', 404),
        'PUT Contacts'                => ['Contacts' => [['ContactID' => 'xero-contact-new']]],
    ]);

    xeroContactPusher($http)->push(xeroConnection(['provider_options' => ['match_contacts_by_email' => false, 'match_contacts_by_name' => false]]), xeroCustomer());

    expect(xeroCalls($http))->toBe(['GET Contacts/contact_abc123', 'PUT Contacts']);
});

test('a customer without an email or an id is matched by name only', function () {
    $http = xeroApi([
        'GET Contacts?where=Name="Acme Freight Ltd"' => XERO_NO_CONTACT,
        'PUT Contacts'                               => ['Contacts' => [['ContactID' => 'xero-contact-new']]],
    ]);

    xeroContactPusher($http)->push(xeroConnection(), xeroCustomer(['email' => null, 'public_id' => null, 'uuid' => null]));

    expect(xeroCalls($http))->toBe(['GET Contacts?where=Name="Acme Freight Ltd"', 'PUT Contacts']);
});

test('several contacts with the same email or name are left for a person', function (array $routes, string $what, string $listed) {
    $http = xeroApi(array_merge(['GET Contacts/contact_abc123' => HttpFactory::response('', 404)], $routes));

    expect(fn () => xeroContactPusher($http)->push(xeroConnection(), xeroCustomer()))->toThrow(function (AccountingSyncException $e) use ($what, $listed) {
        expect($e->error->class)->toBe(SyncError::FIX_RECORD)
            ->and($e->error->code)->toBe('several_contacts_match')
            ->and($e->error->message)->toContain("2 Xero contacts have {$what}: ")->toContain($listed)->toContain('then retry');
    });

    expect(xeroCalls($http))->not->toContain('PUT Contacts');
})->with([
    'by email' => [['GET Contacts?where=EmailAddress=*' => ['Contacts' => [
        ['ContactID' => 'a', 'Name' => 'Acme A', 'EmailAddress' => 'accounts@acme.test'],
        ['ContactID' => 'b', 'Name' => 'Acme B', 'EmailAddress' => 'accounts@acme.test'],
    ]]], 'the email accounts@acme.test', '"Acme A" (accounts@acme.test), "Acme B" (accounts@acme.test)'],
    'by name' => [[
        'GET Contacts?where=EmailAddress=*' => XERO_NO_CONTACT,
        'GET Contacts?where=Name=*'         => ['Contacts' => [
            ['ContactID' => 'a', 'Name' => 'Acme Freight Ltd', 'EmailAddress' => 'ap@acme.test'],
            ['ContactID' => 'b', 'Name' => 'Acme Freight Ltd'],
        ]],
    ], 'the name Acme Freight Ltd', '"Acme Freight Ltd" (ap@acme.test), "Acme Freight Ltd"'],
]);

test('a name with a quote in it is searched for as plain text and compared here', function () {
    $http = xeroApi([
        'GET Contacts/contact_abc123'                          => HttpFactory::response('', 404),
        'GET Contacts?where=EmailAddress="accounts@acme.test"' => XERO_NO_CONTACT,
        'GET Contacts?searchTerm=Acme "Fast" Freight'          => ['Contacts' => [
            ['ContactID' => 'near', 'Name' => 'Acme "Fast" Freight Holdings'],
            ['ContactID' => 'exact', 'Name' => 'Acme "Fast" Freight'],
        ]],
    ]);

    $result = xeroContactPusher($http)->push(xeroConnection(), xeroCustomer(['name' => 'Acme "Fast" Freight']));

    expect($result->externalId)->toBe('exact');
});

test('trouble looking a contact up is not mistaken for no contact', function () {
    $http = xeroApi(['GET Contacts/contact_abc123' => HttpFactory::response('', 500)]);

    expect(fn () => xeroContactPusher($http)->push(xeroConnection(), xeroCustomer()))->toThrow(fn (XeroRequestException $e) => expect($e->status)->toBe(500));
});

test('a linked contact is left alone unless the user asked for updates', function () {
    $http = xeroApi([]);
    $link = xeroContactLink(['external_number' => 'contact_abc123', 'external_url' => 'https://stored.example', 'external_updated_at' => '2026-12-01 00:00:00']);

    $result = xeroContactPusher($http)->push(xeroConnection(), xeroCustomer(), $link);

    expect($result->externalId)->toBe('xero-contact-1')
        ->and($result->externalNumber)->toBe('contact_abc123')
        ->and($result->externalUrl)->toBe('https://stored.example')
        ->and($result->externalUpdatedAt->format('Y-m-d'))->toBe('2026-12-01')
        ->and(xeroCalls($http))->toBe([]);
});

test('a linked contact is updated with Ledger\'s details when the user asked for that', function () {
    $http = xeroApi(['POST Contacts/xero-contact-1' => ['Contacts' => [['ContactID' => 'xero-contact-1', 'Name' => 'Acme Freight Ltd']]]]);

    $result = xeroContactPusher($http)->push(xeroConnection(['settings' => ['update_contacts' => true]]), xeroCustomer(), xeroContactLink());

    expect($result->attributes['matched_by'])->toBe('updated')
        // The contact's code is not Ledger's to replace: it may come from another system.
        ->and(xeroSent($http, 0))->toBe(['Name' => 'Acme Freight Ltd', 'EmailAddress' => 'accounts@acme.test', 'Phones' => [['PhoneType' => 'DEFAULT', 'PhoneNumber' => '+1 555 0100']], 'ContactID' => 'xero-contact-1']);
});

test('a link to a contact that was deleted there starts the matching over', function () {
    $http = xeroApi(['GET Contacts/contact_abc123' => ['Contacts' => [['ContactID' => 'xero-contact-2']]]]);

    $result = xeroContactPusher($http)->push(xeroConnection(), xeroCustomer(), xeroContactLink(['state' => AccountingLink::STATE_DELETED_THERE]));

    expect($result->externalId)->toBe('xero-contact-2');
});

test('an answer without the saved contact is an error, not a link to nothing', function () {
    $http = xeroApi([
        'GET Contacts/contact_abc123' => HttpFactory::response('', 404),
        'GET Contacts?where=*'        => XERO_NO_CONTACT,
        'PUT Contacts'                => ['Contacts' => []],
    ]);

    expect(fn () => xeroContactPusher($http)->push(xeroConnection(), xeroCustomer()))->toThrow(RuntimeException::class, 'Xero answered without the contact it saved.');
});
