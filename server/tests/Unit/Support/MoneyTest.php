<?php

use Fleetbase\Xero\Support\Money;

test('amounts convert between minor units and the decimals Xero takes', function () {
    expect(Money::toDecimal(1050, 'USD'))->toBe(10.5)
        ->and(Money::toDecimal('1050', 'usd'))->toBe(10.5)
        ->and(Money::toDecimal(null, 'USD'))->toBe(0.0)
        ->and(Money::toDecimal(1050, 'JPY'))->toBe(1050.0)
        ->and(Money::toDecimal(1050, null))->toBe(10.5)
        ->and(Money::toMinor(10.5, 'USD'))->toBe(1050)
        ->and(Money::toMinor('19.99', 'EUR'))->toBe(1999)
        ->and(Money::toMinor(0.29, 'USD'))->toBe(29)
        ->and(Money::toMinor(null, 'USD'))->toBe(0)
        ->and(Money::toMinor(1050, 'JPY'))->toBe(1050);
});

test('three decimal currencies are recognised as not fitting Xero', function () {
    expect(Money::exponent('KWD'))->toBe(3)
        ->and(Money::exponent('jpy'))->toBe(0)
        ->and(Money::exponent('USD'))->toBe(2)
        ->and(Money::exponent(null))->toBe(2)
        ->and(Money::fitsXero('KWD'))->toBeFalse()
        ->and(Money::fitsXero('BHD'))->toBeFalse()
        ->and(Money::fitsXero('JPY'))->toBeTrue()
        ->and(Money::fitsXero(null))->toBeTrue();
});

test('amounts are written for people with their currency', function () {
    expect(Money::format(1050, 'USD'))->toBe('10.50 USD')
        ->and(Money::format(1050, 'JPY'))->toBe('1050 JPY')
        ->and(Money::format(5, null))->toBe('0.05');
});
