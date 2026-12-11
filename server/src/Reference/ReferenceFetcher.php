<?php

namespace Fleetbase\Xero\Reference;

use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Xero\Client\XeroClient;
use Fleetbase\Xero\Support\DeepLinks;
use Fleetbase\Xero\Support\XeroDate;

/**
 * Reads the lists Ledger's mapping screens choose from: the organisation's accounts, tax rates
 * and currencies, and the organisation itself.
 *
 * Archived accounts and deleted tax rates are returned too, marked inactive, so a mapping that
 * still points at one can say so instead of going blank.
 */
class ReferenceFetcher
{
    public function __construct(protected XeroClient $client)
    {
    }

    /**
     * @param string $kind one of `ReferenceKind`
     *
     * @return ReferenceItem[] empty for a kind Xero has no list for
     */
    public function fetch(AccountingConnection $connection, string $kind): array
    {
        return match ($kind) {
            ReferenceKind::ACCOUNT      => $this->accounts($connection),
            ReferenceKind::TAX_RATE     => $this->taxRates($connection),
            ReferenceKind::CURRENCY     => $this->currencies($connection),
            ReferenceKind::ORGANISATION => $this->organisation($connection),
            default                     => [],
        };
    }

    /**
     * @return ReferenceItem[]
     */
    protected function accounts(AccountingConnection $connection): array
    {
        $items = [];
        foreach ($this->client->get($connection, 'Accounts')->all('Accounts') as $account) {
            if (empty($account['AccountID'])) {
                continue;
            }

            $type = $account['Type'] ?? null;

            $items[] = new ReferenceItem(
                externalId: (string) $account['AccountID'],
                name: $account['Name'] ?? null,
                // Bank accounts often have no code; everything an invoice line can use has one.
                code: isset($account['Code']) && $account['Code'] !== '' ? (string) $account['Code'] : null,
                type: $type,
                active: ($account['Status'] ?? 'ACTIVE') === 'ACTIVE',
                attributes: array_filter([
                    'class'    => $account['Class'] ?? null,
                    'tax_type' => $account['TaxType'] ?? null,
                    'currency' => $account['CurrencyCode'] ?? null,
                    // What the mapping screen may offer for each purpose. Xero takes a payment
                    // into a bank account, or an account with "enable payments" switched on.
                    'accepts_payments' => $type === 'BANK' || !empty($account['EnablePaymentsToAccount']),
                    'is_revenue'       => ($account['Class'] ?? null) === 'REVENUE',
                ], fn ($value) => $value !== null),
            );
        }

        return $items;
    }

    /**
     * @return ReferenceItem[]
     */
    protected function taxRates(AccountingConnection $connection): array
    {
        $items = [];
        foreach ($this->client->get($connection, 'TaxRates')->all('TaxRates') as $taxRate) {
            if (empty($taxRate['TaxType'])) {
                continue;
            }

            $items[] = new ReferenceItem(
                // A Xero tax rate has no id: its tax type identifies it and is what a line names.
                externalId: (string) $taxRate['TaxType'],
                name: $taxRate['Name'] ?? null,
                code: (string) $taxRate['TaxType'],
                type: $taxRate['ReportTaxType'] ?? null,
                active: ($taxRate['Status'] ?? 'ACTIVE') === 'ACTIVE',
                attributes: array_filter([
                    // The percentage actually charged, compound components included.
                    'rate'                 => isset($taxRate['EffectiveRate']) ? (float) $taxRate['EffectiveRate'] : (isset($taxRate['DisplayTaxRate']) ? (float) $taxRate['DisplayTaxRate'] : null),
                    'can_apply_to_revenue' => isset($taxRate['CanApplyToRevenue']) ? filter_var($taxRate['CanApplyToRevenue'], FILTER_VALIDATE_BOOLEAN) : null,
                ], fn ($value) => $value !== null),
            );
        }

        return $items;
    }

    /**
     * @return ReferenceItem[]
     */
    protected function currencies(AccountingConnection $connection): array
    {
        $items = [];
        foreach ($this->client->get($connection, 'Currencies')->all('Currencies') as $currency) {
            if (empty($currency['Code'])) {
                continue;
            }

            $items[] = new ReferenceItem(
                externalId: (string) $currency['Code'],
                name: $currency['Description'] ?? null,
                code: (string) $currency['Code'],
            );
        }

        return $items;
    }

    /**
     * @return ReferenceItem[] the one organisation the connection reaches
     */
    protected function organisation(AccountingConnection $connection): array
    {
        $organisation = $this->client->get($connection, 'Organisation')->first('Organisations');
        if ($organisation === null) {
            return [];
        }

        // Links into Xero are built from the short code; see `Support\DeepLinks`.
        if (!empty($organisation['ShortCode'])) {
            $connection->rememberState(DeepLinks::STATE_KEY, (string) $organisation['ShortCode']);
        }

        return [new ReferenceItem(
            // Ledger knows the organisation by the tenant id it connected with.
            externalId: (string) ($connection->external_id ?: ($organisation['OrganisationID'] ?? '')),
            name: $organisation['Name'] ?? null,
            code: $organisation['ShortCode'] ?? null,
            type: $organisation['OrganisationType'] ?? null,
            attributes: array_filter([
                'country'           => $organisation['CountryCode'] ?? null,
                'currency'          => $organisation['BaseCurrency'] ?? null,
                'organisation_id'   => $organisation['OrganisationID'] ?? null,
                'legal_name'        => $organisation['LegalName'] ?? null,
                'edition'           => $organisation['Version'] ?? null,
                'pays_tax'          => $organisation['PaysTax'] ?? null,
                'is_demo'           => $organisation['IsDemoCompany'] ?? null,
                'timezone'          => $organisation['Timezone'] ?? null,
                // Nothing dated on or before these can be created or changed in Xero.
                'period_lock_date'   => XeroDate::date($organisation['PeriodLockDate'] ?? null),
                'year_end_lock_date' => XeroDate::date($organisation['EndOfYearLockDate'] ?? null),
            ], fn ($value) => $value !== null),
        )];
    }
}
