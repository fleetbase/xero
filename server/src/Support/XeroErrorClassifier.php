<?php

namespace Fleetbase\Xero\Support;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Client\XeroThrottledException;
use Illuminate\Http\Client\ConnectionException;

/**
 * Says what kind of failure an exception from Xero is, and puts it in words a person who has
 * never seen Xero's API can act on.
 *
 * The class of the error decides what Ledger's queue does: try again later, wait for a limit to
 * reset, hold everything until the user reconnects, wait for a mapping to be fixed, fail the one
 * record, or give up on it.
 */
class XeroErrorClassifier
{
    /**
     * Xero's validation messages, matched loosely, and what each one means for the user.
     * The first match wins. Each row: pattern, error class, code, message.
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    protected const VALIDATION_RULES = [
        ['/payment.*exceed|exceeds? the (amount )?(outstanding|due|owing)|greater than the (amount|outstanding)|overpa(y|id)/i', SyncError::GIVE_UP, 'already_paid', 'Already paid in Xero: the payment is more than what is still owed on the invoice there, so it was not sent.'],
        ['/invoice\s*(#|number)?\s*must be unique|number.*already (exists|been used)/i', SyncError::FIX_RECORD, 'duplicate_number', 'Xero already has an invoice with this number. Change the invoice number in Ledger, or remove the other invoice in Xero, then retry.'],
        ['/cannot be used with account code/i', SyncError::FIX_MAPPING, 'tax_not_allowed_on_account', 'Xero does not allow the mapped tax rate on the mapped account. Choose a different tax rate or account in Mapping.'],
        ['/account code .*(not valid|not a valid|archived)|account .*(archived|does not exist|could not be found)/i', SyncError::FIX_MAPPING, 'account_archived', 'A mapped Xero account is archived or no longer exists. Choose another account in Mapping.'],
        ['/tax\s?type .*(not valid|invalid|does not exist|archived|deleted|not exist)/i', SyncError::FIX_MAPPING, 'tax_rate_invalid', 'A mapped Xero tax rate is no longer available. Choose another tax rate in Mapping.'],
        ['/lock date|locked period|period (is )?lock/i', SyncError::FIX_RECORD, 'period_locked', "The invoice's date is in a period that is locked in Xero. Move the lock date in Xero, or change the date in Ledger, then retry."],
        ['/not subscribed to currency|currency .*(not (valid|enabled|set up|supported|available)|invalid)|multi-?currency/i', SyncError::FIX_RECORD, 'currency_not_enabled', "The Xero organisation has not enabled this invoice's currency. Add the currency in Xero (Settings, Currencies), then retry."],
        ['/contact name|name .*(invalid|not allowed|must not|cannot contain|already exists)/i', SyncError::FIX_RECORD, 'invalid_contact_name', "Xero does not accept this customer's name. Remove angle brackets and extra spaces, or use a name no archived Xero contact has, then retry."],
        ['/limit of invoices you can approve/i', SyncError::FIX_RECORD, 'plan_limit', "The Xero organisation's plan does not allow more approved invoices this month. Upgrade the plan in Xero, or send invoices as drafts (Options)."],
        ['/not of valid status for modification|cannot be (edited|modified)/i', SyncError::FIX_RECORD, 'not_editable', 'Xero no longer allows changes to this record: it is paid, voided or deleted there.'],
        ['/payments? can only be made against authorised/i', SyncError::FIX_RECORD, 'invoice_not_approved', 'The invoice is not approved in Xero, so it cannot take a payment. Approve it in Xero, then retry.'],
    ];

    public function classify(\Throwable $exception): SyncError
    {
        if ($exception instanceof AccountingSyncException) {
            return $exception->error;
        }

        if ($exception instanceof XeroThrottledException) {
            return new SyncError(SyncError::WAIT, $this->limitMessage($exception->limit, $exception->retryAt), $exception->limit . '_limit', $exception->retryAt);
        }

        if ($exception instanceof ConnectionException) {
            return SyncError::retry('Xero could not be reached. Ledger will try again by itself.', 'network');
        }

        if ($exception instanceof XeroRequestException) {
            return $this->classifyResponse($exception);
        }

        return SyncError::retry($exception->getMessage() ?: class_basename($exception), 'unexpected');
    }

    protected function classifyResponse(XeroRequestException $exception): SyncError
    {
        $status = $exception->status;

        [$class, $code, $message, $retryAt] = match (true) {
            $status === 401 => $this->unauthorised($exception),
            // Xero answers 403 once the organisation is no longer connected to the app: it was
            // disconnected in Xero, or the user who connected it lost access.
            $status === 403 => [SyncError::REAUTHORISE, 'disconnected', 'The organisation was disconnected in Xero, or the person who connected it no longer has access. Reconnect Xero to carry on; held records resume by themselves.', null],
            $status === 429 => $this->rateLimited($exception),
            $status === 404 => [SyncError::FIX_RECORD, 'not_found', 'Xero could not find this record. It may have been deleted there.', null],
            $status === 400 => $this->rejected($exception),
            default         => [SyncError::RETRY, $status >= 500 ? 'unavailable' : 'unexpected', $status >= 500 ? 'Xero is unavailable right now. Ledger will try again by itself.' : "Xero answered with an unexpected error (HTTP {$status}). Ledger will try again by itself.", null],
        };

        return new SyncError($class, $message, $code, $retryAt, $status, $exception->body, $exception->correlationId);
    }

    /**
     * 401: the token is no longer accepted, or it lacks a permission the call needs. Xero says
     * which in the `WWW-Authenticate` header.
     *
     * @return array{0: string, 1: string, 2: string, 3: null}
     */
    protected function unauthorised(XeroRequestException $exception): array
    {
        if (str_contains(strtolower($exception->header('WWW-Authenticate') . ' ' . $exception->body), 'insufficient_scope')) {
            return [SyncError::REAUTHORISE, 'missing_scope', 'The Xero connection is missing a permission it needs. Reconnect Xero and allow everything it asks for.', null];
        }

        return [SyncError::REAUTHORISE, 'unauthorised', "Xero no longer accepts this connection's access: it expired or was revoked. Reconnect Xero to carry on; held records resume by themselves.", null];
    }

    /**
     * 429: one of Xero's limits is used up. `X-Rate-Limit-Problem` names the limit, and for the
     * minute and daily limits `Retry-After` gives the seconds until it resets.
     *
     * @return array{0: string, 1: string, 2: string, 3: \DateTimeInterface}
     */
    protected function rateLimited(XeroRequestException $exception): array
    {
        $problem = strtolower((string) $exception->header('X-Rate-Limit-Problem'));
        $limit   = str_contains($problem, 'day') ? XeroThrottledException::DAY : XeroThrottledException::MINUTE;

        // Without Retry-After (the concurrent and whole-app limits) a minute is long enough.
        $seconds = max(1, (int) ($exception->header('Retry-After') ?: 60));
        $retryAt = CarbonImmutable::now()->addSeconds($seconds);

        return [SyncError::WAIT, $limit . '_limit', $this->limitMessage($limit, $retryAt), $retryAt];
    }

    /**
     * 400: Xero refused the record. Its reasons are in `Elements[].ValidationErrors[].Message`.
     *
     * @return array{0: string, 1: string, 2: string, 3: null}
     */
    protected function rejected(XeroRequestException $exception): array
    {
        $reasons = $this->reasons($exception);
        $text    = implode(' ', $reasons) ?: $exception->body;

        // The same idempotency key with a different body: the record changed between two
        // attempts of one job. The next attempt carries the new body under a new key.
        if (stripos($text, 'is used with a different request') !== false) {
            return [SyncError::RETRY, 'idempotency_conflict', 'Xero was still handling an earlier attempt for this record. Ledger will try again by itself.', null];
        }

        foreach (self::VALIDATION_RULES as [$pattern, $class, $code, $message]) {
            if (preg_match($pattern, $text) === 1) {
                // Xero's own words follow ours: they name the account, rate or date involved.
                return [$class, $code, $reasons === [] ? $message : $message . ' Xero said: ' . implode(' ', $reasons), null];
            }
        }

        return [SyncError::FIX_RECORD, 'rejected', $reasons === [] ? 'Xero rejected this record without giving a reason.' : 'Xero rejected this record: ' . implode(' ', $reasons), null];
    }

    /**
     * Every reason Xero gave for a 400, without repeats.
     *
     * @return string[]
     */
    protected function reasons(XeroRequestException $exception): array
    {
        $body    = $exception->json();
        $reasons = [];

        foreach ((array) ($body['Elements'] ?? []) as $element) {
            foreach ((array) ($element['ValidationErrors'] ?? []) as $error) {
                $reasons[] = $error['Message'] ?? null;
            }
        }

        // A body that is a bare list of messages (stock checks), or one with no elements.
        foreach ($body as $entry) {
            if (is_array($entry) && isset($entry['Message']) && is_string($entry['Message'])) {
                $reasons[] = $entry['Message'];
            }
        }

        if ($reasons === [] && isset($body['Message']) && is_string($body['Message']) && $body['Message'] !== 'A validation exception occurred') {
            $reasons[] = $body['Message'];
        }

        if ($reasons === [] && isset($body['Detail']) && is_string($body['Detail'])) {
            $reasons[] = $body['Detail'];
        }

        return array_values(array_unique(array_filter(array_map(fn ($reason) => is_string($reason) ? trim($reason) : null, $reasons))));
    }

    protected function limitMessage(string $limit, \DateTimeInterface $retryAt): string
    {
        $time = CarbonImmutable::instance($retryAt)->utc()->format('H:i') . ' UTC';

        return $limit === XeroThrottledException::DAY
            ? "Xero's daily limit of calls for this organisation is reached. Sync is paused until {$time} and resumes by itself."
            : "Xero's per-minute limit of calls for this organisation is reached. Sync is paused until {$time} and resumes by itself.";
    }
}
