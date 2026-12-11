<?php

use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Xero\Reference\ReferenceFetcher;

test('accounts are listed with what the mapping screen needs to offer the right ones', function () {
    $http = xeroApi(['GET Accounts' => ['Accounts' => [
        ['AccountID' => 'acc-1', 'Code' => '200', 'Name' => 'Sales', 'Type' => 'REVENUE', 'Class' => 'REVENUE', 'Status' => 'ACTIVE', 'TaxType' => 'OUTPUT'],
        ['AccountID' => 'acc-2', 'Name' => 'Business Bank Account', 'Type' => 'BANK', 'Class' => 'ASSET', 'Status' => 'ACTIVE', 'CurrencyCode' => 'USD'],
        ['AccountID' => 'acc-3', 'Code' => '610', 'Name' => 'Undeposited funds', 'Type' => 'CURRENT', 'Class' => 'ASSET', 'EnablePaymentsToAccount' => true],
        ['AccountID' => 'acc-4', 'Code' => '260', 'Name' => 'Old sales', 'Type' => 'REVENUE', 'Class' => 'REVENUE', 'Status' => 'ARCHIVED'],
        ['Code' => '999', 'Name' => 'No id'],
    ]]]);

    $items = (new ReferenceFetcher(xeroClient($http)))->fetch(xeroConnection(), ReferenceKind::ACCOUNT);

    expect($items)->toHaveCount(4)
        ->and($items[0])->toBeInstanceOf(ReferenceItem::class)
        ->and($items[0]->externalId)->toBe('acc-1')
        ->and($items[0]->code)->toBe('200')
        ->and($items[0]->name)->toBe('Sales')
        ->and($items[0]->type)->toBe('REVENUE')
        ->and($items[0]->active)->toBeTrue()
        ->and($items[0]->attributes)->toBe(['class' => 'REVENUE', 'tax_type' => 'OUTPUT', 'accepts_payments' => false, 'is_revenue' => true])
        // A bank account has no code, and takes payments.
        ->and($items[1]->code)->toBeNull()
        ->and($items[1]->attributes)->toBe(['class' => 'ASSET', 'currency' => 'USD', 'accepts_payments' => true, 'is_revenue' => false])
        ->and($items[2]->attributes['accepts_payments'])->toBeTrue()
        ->and($items[3]->active)->toBeFalse();
});

test('tax rates are identified by their tax type and carry their percentage', function () {
    $http = xeroApi(['GET TaxRates' => ['TaxRates' => [
        ['Name' => '15% GST on Income', 'TaxType' => 'OUTPUT2', 'ReportTaxType' => 'OUTPUT', 'Status' => 'ACTIVE', 'EffectiveRate' => '15.0000', 'DisplayTaxRate' => '15.0000', 'CanApplyToRevenue' => 'true'],
        ['Name' => 'No GST', 'TaxType' => 'NONE', 'Status' => 'ACTIVE', 'DisplayTaxRate' => 0, 'CanApplyToRevenue' => false],
        ['Name' => 'Old rate', 'TaxType' => 'TAX001', 'Status' => 'DELETED'],
        ['Name' => 'No type'],
    ]]]);

    $items = (new ReferenceFetcher(xeroClient($http)))->fetch(xeroConnection(), ReferenceKind::TAX_RATE);

    expect($items)->toHaveCount(3)
        ->and($items[0]->externalId)->toBe('OUTPUT2')
        ->and($items[0]->code)->toBe('OUTPUT2')
        ->and($items[0]->name)->toBe('15% GST on Income')
        ->and($items[0]->type)->toBe('OUTPUT')
        ->and($items[0]->attributes)->toBe(['rate' => 15.0, 'can_apply_to_revenue' => true])
        ->and($items[1]->attributes)->toBe(['rate' => 0.0, 'can_apply_to_revenue' => false])
        ->and($items[2]->active)->toBeFalse()
        ->and($items[2]->attributes)->toBe([]);
});

test('currencies are the ones the organisation has enabled', function () {
    $http = xeroApi(['GET Currencies' => ['Currencies' => [['Code' => 'USD', 'Description' => 'United States Dollar'], ['Code' => 'NZD'], ['Description' => 'No code']]]]);

    $items = (new ReferenceFetcher(xeroClient($http)))->fetch(xeroConnection(), ReferenceKind::CURRENCY);

    expect($items)->toHaveCount(2)
        ->and($items[0]->externalId)->toBe('USD')
        ->and($items[0]->code)->toBe('USD')
        ->and($items[0]->name)->toBe('United States Dollar')
        ->and($items[1]->name)->toBeNull();
});

test('the organisation is described and its short code kept for links into Xero', function () {
    $http = xeroApi(['GET Organisation' => ['Organisations' => [[
        'OrganisationID' => 'org-1', 'Name' => 'Acme Limited', 'LegalName' => 'Acme Limited NZ', 'ShortCode' => '!23eYt', 'OrganisationType' => 'COMPANY',
        'CountryCode'    => 'NZ', 'BaseCurrency' => 'NZD', 'Version' => 'NZ', 'PaysTax' => true, 'IsDemoCompany' => false, 'Timezone' => 'NEWZEALANDSTANDARDTIME',
        'PeriodLockDate' => '/Date(1764460800000+0000)/', 'EndOfYearLockDate' => null,
    ]]]]);
    $connection = xeroConnection();

    $items = (new ReferenceFetcher(xeroClient($http)))->fetch($connection, ReferenceKind::ORGANISATION);

    expect($items)->toHaveCount(1)
        // Ledger knows the organisation by the tenant id it connected with.
        ->and($items[0]->externalId)->toBe(XERO_TEST_TENANT)
        ->and($items[0]->name)->toBe('Acme Limited')
        ->and($items[0]->code)->toBe('!23eYt')
        ->and($items[0]->type)->toBe('COMPANY')
        ->and($items[0]->attributes)->toBe([
            'country'          => 'NZ',
            'currency'         => 'NZD',
            'organisation_id'  => 'org-1',
            'legal_name'       => 'Acme Limited NZ',
            'edition'          => 'NZ',
            'pays_tax'         => true,
            'is_demo'          => false,
            'timezone'         => 'NEWZEALANDSTANDARDTIME',
            'period_lock_date' => '2025-11-30',
        ])
        ->and($connection->state('short_code'))->toBe('!23eYt');
});

test('an organisation without a short code, or none at all, is handled', function () {
    $connection = xeroConnection(['external_id' => XERO_TEST_TENANT]);
    $bare       = (new ReferenceFetcher(xeroClient(xeroApi(['GET Organisation' => ['Organisations' => [['OrganisationID' => 'org-1', 'Name' => 'Acme']]]]))))->fetch($connection, ReferenceKind::ORGANISATION);
    $none       = (new ReferenceFetcher(xeroClient(xeroApi(['GET Organisation' => ['Organisations' => []]]))))->fetch($connection, ReferenceKind::ORGANISATION);

    expect($bare[0]->code)->toBeNull()
        ->and($bare[0]->attributes)->toBe(['organisation_id' => 'org-1'])
        ->and($connection->state('short_code'))->toBeNull()
        ->and($none)->toBe([]);
});

test('a kind Xero has no list for is empty', function () {
    expect((new ReferenceFetcher(xeroClient(xeroApi([]))))->fetch(xeroConnection(), 'tracking_category'))->toBe([]);
});
