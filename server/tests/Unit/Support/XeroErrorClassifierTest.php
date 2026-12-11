<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Xero\Client\XeroRequestException;
use Fleetbase\Xero\Client\XeroThrottledException;
use Fleetbase\Xero\Support\XeroErrorClassifier;
use Illuminate\Http\Client\ConnectionException;

function xeroRefusal(int $status, array|string $body = '', array $headers = []): XeroRequestException
{
    return new XeroRequestException('POST', 'https://api.xero.com/api.xro/2.0/Invoices', $status, is_array($body) ? (string) json_encode($body) : $body, $headers, 'corr-1');
}

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-11 10:00:00');
    $this->classifier = new XeroErrorClassifier();
});

afterEach(fn () => CarbonImmutable::setTestNow());

test('an error Ledger or the extension already classified is passed through', function () {
    $error = $this->classifier->classify(AccountingSyncException::fixMapping('Choose a sales account', 'unmapped_sales_account'));

    expect($error->class)->toBe(SyncError::FIX_MAPPING)->and($error->code)->toBe('unmapped_sales_account');
});

test('a call held back for a limit waits until the limit resets', function (string $limit, string $words) {
    $retryAt = CarbonImmutable::parse('2026-12-11 10:01:00');
    $error   = $this->classifier->classify(new XeroThrottledException($limit, $retryAt));

    expect($error->class)->toBe(SyncError::WAIT)
        ->and($error->retryAt)->toBe($retryAt)
        ->and($error->code)->toBe($limit . '_limit')
        ->and($error->message)->toContain($words)->toContain('10:01 UTC');
})->with([
    ['minute', 'per-minute limit'],
    ['day', 'daily limit'],
]);

test('network trouble and anything unknown is retried', function () {
    expect($this->classifier->classify(new ConnectionException('timed out'))->class)->toBe(SyncError::RETRY)
        ->and($this->classifier->classify(new ConnectionException('timed out'))->code)->toBe('network')
        ->and($this->classifier->classify(new RuntimeException('Something odd'))->message)->toBe('Something odd')
        ->and($this->classifier->classify(new LogicException(''))->message)->toBe('LogicException');
});

test('a token Xero no longer accepts asks the user to reconnect', function () {
    $error = $this->classifier->classify(xeroRefusal(401, ['Title' => 'Unauthorized', 'Detail' => 'AuthenticationUnsuccessful']));

    expect($error->class)->toBe(SyncError::REAUTHORISE)
        ->and($error->code)->toBe('unauthorised')
        ->and($error->providerStatus)->toBe(401)
        ->and($error->correlationId)->toBe('corr-1')
        ->and($error->providerBody)->toContain('AuthenticationUnsuccessful');
});

test('a token without a permission the call needs says so', function () {
    $error = $this->classifier->classify(xeroRefusal(401, '', ['WWW-Authenticate' => ['Bearer error="insufficient_scope"']]));

    expect($error->class)->toBe(SyncError::REAUTHORISE)->and($error->code)->toBe('missing_scope')->and($error->message)->toContain('permission');
});

test('an organisation disconnected in Xero asks the user to reconnect', function () {
    $error = $this->classifier->classify(xeroRefusal(403, ['Detail' => 'AuthenticationUnsuccessful']));

    expect($error->class)->toBe(SyncError::REAUTHORISE)->and($error->code)->toBe('disconnected');
});

test('a rate limit waits for as long as Xero says', function () {
    $minute = $this->classifier->classify(xeroRefusal(429, '', ['Retry-After' => ['42'], 'X-Rate-Limit-Problem' => ['minute']]));
    $day    = $this->classifier->classify(xeroRefusal(429, '', ['retry-after' => '3600', 'x-rate-limit-problem' => 'day']));
    $silent = $this->classifier->classify(xeroRefusal(429));

    expect($minute->class)->toBe(SyncError::WAIT)
        ->and($minute->code)->toBe('minute_limit')
        ->and($minute->retryAt->format('H:i:s'))->toBe('10:00:42')
        ->and($day->code)->toBe('day_limit')
        ->and($day->retryAt->format('H:i:s'))->toBe('11:00:00')
        ->and($day->message)->toContain('daily limit')
        // The concurrent and whole-app limits come without a time: a minute is enough.
        ->and($silent->retryAt->format('H:i:s'))->toBe('10:01:00');
});

test('a record Xero cannot find, and Xero being down', function () {
    expect($this->classifier->classify(xeroRefusal(404))->class)->toBe(SyncError::FIX_RECORD)
        ->and($this->classifier->classify(xeroRefusal(404))->code)->toBe('not_found')
        ->and($this->classifier->classify(xeroRefusal(503, 'The Xero API is currently offline for maintenance'))->class)->toBe(SyncError::RETRY)
        ->and($this->classifier->classify(xeroRefusal(503))->code)->toBe('unavailable')
        ->and($this->classifier->classify(xeroRefusal(500))->message)->toContain('unavailable')
        ->and($this->classifier->classify(xeroRefusal(412))->class)->toBe(SyncError::RETRY)
        ->and($this->classifier->classify(xeroRefusal(412))->message)->toContain('HTTP 412');
});

test('each thing Xero refuses a record for is explained and classified', function (string $xeroSays, string $class, string $code, string $weSay) {
    $error = $this->classifier->classify(xeroRefusal(400, xeroValidationError($xeroSays)));

    expect($error->class)->toBe($class)
        ->and($error->code)->toBe($code)
        ->and($error->message)->toContain($weSay)
        // Xero's own words follow ours: they name the account, rate or date.
        ->and($error->message)->toContain('Xero said: ' . $xeroSays)
        ->and($error->providerStatus)->toBe(400);
})->with([
    'duplicate number'        => ['Invoice # must be unique.', SyncError::FIX_RECORD, 'duplicate_number', 'already has an invoice with this number'],
    'archived account'        => ["Account code '200' is not valid, or has been archived.", SyncError::FIX_MAPPING, 'account_archived', 'Choose another account in Mapping'],
    'tax not allowed'         => ["The TaxType code 'OUTPUT2' cannot be used with account code '300'.", SyncError::FIX_MAPPING, 'tax_not_allowed_on_account', 'does not allow the mapped tax rate'],
    'tax rate gone'           => ["The TaxType code 'OLD' does not exist or cannot be used for this type of transaction", SyncError::FIX_MAPPING, 'tax_rate_invalid', 'Choose another tax rate'],
    'locked period'           => ['The document date cannot be before the period lock date, currently set at 30 Nov 2026', SyncError::FIX_RECORD, 'period_locked', 'period that is locked in Xero'],
    'currency not enabled'    => ['Organisation is not subscribed to currency EUR', SyncError::FIX_RECORD, 'currency_not_enabled', 'has not enabled'],
    'contact name'            => ['The contact name Acme Freight Ltd is already assigned to another contact. The contact name must be unique across all active contacts.', SyncError::FIX_RECORD, 'invalid_contact_name', "does not accept this customer's name"],
    'approval limit'          => ['You have reached the limit of invoices you can approve.', SyncError::FIX_RECORD, 'plan_limit', 'plan does not allow'],
    'not editable'            => ['Document not of valid status for modification', SyncError::FIX_RECORD, 'not_editable', 'no longer allows changes'],
    'payment over the amount' => ['Payment amount exceeds the amount outstanding on this document', SyncError::GIVE_UP, 'already_paid', 'Already paid in Xero'],
    'draft cannot be paid'    => ['Payments can only be made against Authorised documents', SyncError::FIX_RECORD, 'invoice_not_approved', 'not approved in Xero'],
]);

test('a refusal with no known reason shows what Xero said', function () {
    $error = $this->classifier->classify(xeroRefusal(400, xeroValidationError('Email address must be valid', 'Email address must be valid', 'Something else')));

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('rejected')
        ->and($error->message)->toBe('Xero rejected this record: Email address must be valid Something else');
});

test('reasons are found wherever Xero puts them', function () {
    $topLevel = $this->classifier->classify(xeroRefusal(400, ['Type' => 'QueryParseException', 'Message' => 'No property or field exists']));
    $detail   = $this->classifier->classify(xeroRefusal(400, ['Title' => 'Bad Request', 'Detail' => 'TenantId is missing']));
    $list     = $this->classifier->classify(xeroRefusal(400, [['Message' => 'First problem'], ['Message' => 'Second problem']]));
    $nothing  = $this->classifier->classify(xeroRefusal(400, xeroValidationError()));
    $text     = $this->classifier->classify(xeroRefusal(400, 'The document date cannot be before the period lock date'));

    expect($topLevel->message)->toBe('Xero rejected this record: No property or field exists')
        ->and($detail->message)->toBe('Xero rejected this record: TenantId is missing')
        ->and($list->message)->toBe('Xero rejected this record: First problem Second problem')
        ->and($nothing->message)->toBe('Xero rejected this record without giving a reason.')
        // A plain-text body is still matched, and nothing is appended to our own words.
        ->and($text->code)->toBe('period_locked')
        ->and($text->message)->not->toContain('Xero said');
});

test('a clash of idempotency keys is retried', function () {
    $error = $this->classifier->classify(xeroRefusal(400, 'Idempotency Key: abc is used with a different request.'));

    expect($error->class)->toBe(SyncError::RETRY)->and($error->code)->toBe('idempotency_conflict');
});
