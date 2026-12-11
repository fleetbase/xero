<?php

namespace Fleetbase\Xero\Client;

/**
 * A call was not sent because Xero's limit for the organisation is used up, or nearly. The
 * queue waits until `retryAt` instead of spending a call on an answer it already knows.
 */
class XeroThrottledException extends \RuntimeException
{
    public const MINUTE = 'minute';
    public const DAY    = 'day';

    public function __construct(public string $limit, public \DateTimeInterface $retryAt)
    {
        parent::__construct("Xero's {$limit} limit for this organisation is reached.");
    }
}
