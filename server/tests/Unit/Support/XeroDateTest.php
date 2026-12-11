<?php

use Carbon\CarbonImmutable;
use Fleetbase\Xero\Support\XeroDate;

test('Xero times are read from both of its formats as UTC', function () {
    expect(XeroDate::parse('/Date(1765449000000+0000)/')?->toIso8601String())->toBe('2025-12-11T10:30:00+00:00')
        // The offset is decoration: the number is already UTC.
        ->and(XeroDate::parse('/Date(1765449000000+1300)/')?->toIso8601String())->toBe('2025-12-11T10:30:00+00:00')
        ->and(XeroDate::parse('/Date(1765449000000)/')?->getTimestamp())->toBe(1765449000)
        ->and(XeroDate::parse('2025-12-11T10:30:00')?->toIso8601String())->toBe('2025-12-11T10:30:00+00:00')
        ->and(XeroDate::parse(new DateTimeImmutable('2025-12-11 12:30:00', new DateTimeZone('Europe/Kyiv')))?->toIso8601String())->toBe('2025-12-11T10:30:00+00:00');
});

test('anything that is not a time reads as nothing', function () {
    expect(XeroDate::parse(null))->toBeNull()
        ->and(XeroDate::parse(''))->toBeNull()
        ->and(XeroDate::parse(12345))->toBeNull()
        ->and(XeroDate::parse('not a date at all'))->toBeNull()
        ->and(XeroDate::date(null))->toBeNull()
        ->and(XeroDate::date('nonsense'))->toBeNull();
});

test('dates for request bodies are plain calendar dates', function () {
    expect(XeroDate::date('2026-12-01'))->toBe('2026-12-01')
        ->and(XeroDate::date(CarbonImmutable::parse('2026-12-01 23:30:00', 'America/New_York')))->toBe('2026-12-01')
        ->and(XeroDate::date('/Date(1765449000000+0000)/'))->toBe('2025-12-11');
});

test('the If-Modified-Since value is a UTC time without a zone', function () {
    expect(XeroDate::modifiedSince(new DateTimeImmutable('2026-12-11 12:30:00', new DateTimeZone('Europe/Kyiv'))))->toBe('2026-12-11T10:30:00');
});
