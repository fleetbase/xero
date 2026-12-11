<?php

namespace Fleetbase\Xero\Mappers;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Illuminate\Database\Eloquent\Model;

/**
 * Turns an invoice's customer (a Fleet-Ops contact or vendor) into a Xero contact.
 */
class ContactMapper
{
    /**
     * The name Xero will hold. Xero refuses leading, trailing and repeated spaces, so those are
     * tidied here; anything else it refuses (angle brackets) is left for it to say, because
     * quietly renaming a customer would make the two systems disagree.
     *
     * @throws AccountingSyncException when the customer has no name at all
     */
    public function name(Model $customer): string
    {
        $name = trim((string) preg_replace('/\s+/', ' ', (string) $customer->getAttribute('name')));

        if ($name === '') {
            throw AccountingSyncException::fixRecord('The customer has no name, and Xero needs one. Give the customer a name, then retry.', 'contact_without_name');
        }

        return mb_substr($name, 0, 255);
    }

    public function email(Model $customer): ?string
    {
        $email = trim((string) $customer->getAttribute('email'));

        return $email === '' ? null : mb_substr($email, 0, 255);
    }

    /**
     * The customer's Fleetbase id, which Xero shows as the contact's "Contact Code". Only the
     * API can set it, so it reliably says which Xero contact is this customer.
     */
    public function number(Model $customer): ?string
    {
        $number = trim((string) ($customer->getAttribute('public_id') ?: $customer->getKey()));

        return $number === '' ? null : mb_substr($number, 0, 50);
    }

    /**
     * The contact as Xero's Contacts endpoint takes it.
     *
     * @return array<string, mixed>
     */
    public function toXero(Model $customer): array
    {
        $contact = array_filter([
            'Name'          => $this->name($customer),
            'ContactNumber' => $this->number($customer),
            'EmailAddress'  => $this->email($customer),
        ]);

        $phone = trim((string) $customer->getAttribute('phone'));
        if ($phone !== '') {
            $contact['Phones'] = [['PhoneType' => 'DEFAULT', 'PhoneNumber' => mb_substr($phone, 0, 50)]];
        }

        $address = $this->address($customer);
        if ($address !== null) {
            $contact['Addresses'] = [$address];
        }

        return $contact;
    }

    /**
     * The customer's place as the address Xero prints on invoices (its "POBOX" type is the
     * postal address, whatever the name suggests).
     *
     * @return array<string, string>|null
     */
    protected function address(Model $customer): ?array
    {
        $place = data_get($customer, 'place');

        $address = array_filter([
            'AddressLine1' => trim((string) data_get($place, 'street1')),
            'AddressLine2' => trim((string) data_get($place, 'street2')),
            'City'         => trim((string) data_get($place, 'city')),
            'Region'       => trim((string) data_get($place, 'province')),
            'PostalCode'   => trim((string) data_get($place, 'postal_code')),
            'Country'      => trim((string) data_get($place, 'country')),
        ]);

        return $address === [] ? null : array_merge(['AddressType' => 'POBOX'], $address);
    }
}
