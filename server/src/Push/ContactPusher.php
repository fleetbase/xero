<?php

namespace Fleetbase\Xero\Push;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Xero\Client\XeroClient;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Client\XeroResponse;
use Fleetbase\Xero\Mappers\ContactMapper;
use Fleetbase\Xero\Support\DeepLinks;
use Fleetbase\Xero\Support\XeroDate;
use Illuminate\Database\Eloquent\Model;

/**
 * Finds the customer's contact in Xero, or creates it.
 *
 * Duplicate contacts are the complaint heard most about accounting integrations, so an existing
 * contact is always preferred. In order: the link Ledger already has; the contact whose Contact
 * Code is the customer's Fleetbase id; one contact with the same email; one contact with exactly
 * the same name. Only when none of those exists is a contact created. When several contacts
 * match, nothing is guessed and nothing is sent: a person decides.
 */
class ContactPusher
{
    public function __construct(protected XeroClient $client, protected ContactMapper $mapper, protected DeepLinks $links)
    {
    }

    public function push(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult
    {
        if ($link !== null && $link->existsThere()) {
            return $this->pushLinked($connection, $customer, $link);
        }

        $name   = $this->mapper->name($customer);
        $number = $this->mapper->number($customer);
        $email  = $this->mapper->email($customer);

        if ($number !== null && ($contact = $this->findByNumber($connection, $number)) !== null) {
            return $this->linked($connection, $contact, 'id');
        }

        if ($email !== null && $connection->option('match_contacts_by_email', true)) {
            $matches = $this->findExact($connection, 'EmailAddress', $email);

            if (count($matches) > 1) {
                throw $this->severalMatch($matches, "the email {$email}");
            }

            if ($matches !== []) {
                return $this->linked($connection, $matches[0], 'email');
            }
        }

        if ($connection->option('match_contacts_by_name', true)) {
            $matches = $this->findExact($connection, 'Name', $name);

            if (count($matches) > 1) {
                throw $this->severalMatch($matches, "the name {$name}");
            }

            if ($matches !== []) {
                return $this->linked($connection, $matches[0], 'name');
            }
        }

        $response = $this->client->put($connection, 'Contacts', $this->mapper->toXero($customer));

        return $this->result($connection, $this->firstContact($response), $response, 'created');
    }

    /**
     * The customer is already linked. The contact in Xero is the accountant's to maintain, so
     * it is only overwritten with Ledger's details when the user asked for that.
     */
    protected function pushLinked(AccountingConnection $connection, Model $customer, AccountingLink $link): PushResult
    {
        if (!$connection->setting('update_contacts')) {
            return new PushResult(
                externalId: (string) $link->external_id,
                externalType: 'Contact',
                externalNumber: $link->external_number,
                externalUrl: $this->links->contact($connection, (string) $link->external_id) ?? $link->external_url,
                externalUpdatedAt: $link->external_updated_at,
            );
        }

        // The Contact Code is left out: a contact linked by email or name may carry a code
        // from another system, and that is not Ledger's to replace.
        $payload              = $this->mapper->toXero($customer);
        $payload['ContactID'] = (string) $link->external_id;
        unset($payload['ContactNumber']);

        $response = $this->client->post($connection, 'Contacts/' . $link->external_id, $payload);

        return $this->result($connection, $this->firstContact($response), $response, 'updated');
    }

    /**
     * The contact whose Contact Code is this Fleetbase id. Xero answers 404 when there is none.
     *
     * @return array<string, mixed>|null
     */
    protected function findByNumber(AccountingConnection $connection, string $number): ?array
    {
        try {
            $contact = $this->client->get($connection, 'Contacts/' . rawurlencode($number))->first('Contacts');
        } catch (XeroRequestException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }

        if ($contact !== null && ($contact['ContactStatus'] ?? 'ACTIVE') !== 'ACTIVE') {
            throw AccountingSyncException::fixRecord("This customer's contact in Xero is archived, and an archived contact cannot be invoiced. Restore it in Xero, then retry.", 'contact_archived');
        }

        return $contact;
    }

    /**
     * Active contacts whose field equals the value, ignoring case.
     *
     * Xero's `where` filter takes the value inside double quotes and documents no way to
     * escape one, so a value with a quote or backslash in it is searched for with the plain
     * text search instead. Either way the answer is checked again here, because the search
     * also returns contacts that merely contain the text.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function findExact(AccountingConnection $connection, string $field, string $value): array
    {
        $query = preg_match('/["\\\\]/', $value) === 1 ? ['searchTerm' => $value] : ['where' => $field . '="' . $value . '"'];

        return array_values(array_filter(
            $this->client->get($connection, 'Contacts', $query)->all('Contacts'),
            fn (array $contact) => ($contact['ContactStatus'] ?? 'ACTIVE') === 'ACTIVE' && mb_strtolower(trim((string) ($contact[$field] ?? ''))) === mb_strtolower($value)
        ));
    }

    /**
     * @param array<string, mixed> $contact
     */
    protected function linked(AccountingConnection $connection, array $contact, string $matchedBy): PushResult
    {
        return $this->result($connection, $contact, null, $matchedBy);
    }

    /**
     * Several contacts match and none is obviously the one: leave them all alone and ask.
     * Nothing is linked, so the invoice waits with this message until a person has settled
     * it in Xero and clicks Retry.
     *
     * @param array<int, array<string, mixed>> $matches
     */
    protected function severalMatch(array $matches, string $what): AccountingSyncException
    {
        // Name and email together, because one of the two is what they have in common.
        $names = implode(', ', array_map(
            fn (array $contact) => '"' . ($contact['Name'] ?? '?') . '"' . (empty($contact['EmailAddress']) ? '' : ' (' . $contact['EmailAddress'] . ')'),
            array_slice($matches, 0, 5)
        ));

        return AccountingSyncException::fixRecord(count($matches) . " Xero contacts have {$what}: {$names}. Merge or archive the ones that are not this customer in Xero, then retry.", 'several_contacts_match');
    }

    /**
     * @return array<string, mixed>
     */
    protected function firstContact(XeroResponse $response): array
    {
        $contact = $response->first('Contacts');

        if (empty($contact['ContactID'])) {
            throw new \RuntimeException('Xero answered without the contact it saved.');
        }

        return $contact;
    }

    /**
     * @param array<string, mixed> $contact
     */
    protected function result(AccountingConnection $connection, array $contact, ?XeroResponse $response, string $matchedBy): PushResult
    {
        $id = (string) $contact['ContactID'];

        return new PushResult(
            externalId: $id,
            externalType: 'Contact',
            externalNumber: isset($contact['ContactNumber']) ? (string) $contact['ContactNumber'] : null,
            externalUrl: $this->links->contact($connection, $id),
            externalUpdatedAt: XeroDate::parse($contact['UpdatedDateUTC'] ?? null),
            attributes: ['matched_by' => $matchedBy, 'name' => $contact['Name'] ?? null],
            providerStatus: $response?->status,
            correlationId: $response?->correlationId,
        );
    }
}
