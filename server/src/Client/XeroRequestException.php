<?php

namespace Fleetbase\Xero\Client;

/**
 * Xero answered a call with an error status. It carries everything needed to say what kind
 * of failure it was (see `Support\XeroErrorClassifier`) and to show it in the sync log.
 */
class XeroRequestException extends \RuntimeException
{
    /**
     * @param array<string, string[]|string> $headers
     */
    public function __construct(
        public string $method,
        public string $url,
        public int $status,
        public string $body = '',
        public array $headers = [],
        public ?string $correlationId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("Xero answered {$method} {$url} with HTTP {$status}.", $status, $previous);
    }

    /**
     * One response header, whatever its case. Null when Xero did not send it.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return $value === null ? null : (string) $value;
            }
        }

        return null;
    }

    /**
     * The body as JSON. Xero sends plain text for some errors (a 503, an idempotency clash),
     * which gives an empty array here.
     *
     * @return array<int|string, mixed>
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
