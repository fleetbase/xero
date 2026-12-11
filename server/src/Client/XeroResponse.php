<?php

namespace Fleetbase\Xero\Client;

/**
 * A successful answer from Xero: the decoded body, and what the sync log wants to keep.
 */
final class XeroResponse
{
    /**
     * @param array<string, mixed>           $data          the decoded JSON body (empty when Xero sent none)
     * @param array<string, string[]|string> $headers
     * @param string|null                    $correlationId Xero's id for the request, which its support asks for
     */
    public function __construct(
        public int $status,
        public array $data = [],
        public array $headers = [],
        public ?string $correlationId = null,
    ) {
    }

    /**
     * The first record of a list Xero returned under a name (`Invoices`, `Contacts`, ...).
     *
     * @return array<string, mixed>|null
     */
    public function first(string $list): ?array
    {
        $record = $this->data[$list][0] ?? null;

        return is_array($record) ? $record : null;
    }

    /**
     * Every record of a list Xero returned under a name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(string $list): array
    {
        $records = $this->data[$list] ?? [];

        return is_array($records) ? array_values(array_filter($records, 'is_array')) : [];
    }
}
