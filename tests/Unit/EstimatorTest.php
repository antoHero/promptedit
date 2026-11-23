<?php

use App\Pixelforge\Billing;
use App\Pixelforge\Estimator;
use App\Pixelforge\Money;
use App\Pixelforge\PricingSchedule;
use Tests\Unit\PricingFixtures;

function estimator(): Estimator
{
    return new Estimator(PricingSchedule::fromArray(PricingFixtures::pricing()), new Billing(25));
}

test('maximum matches the docs worked example', function () {
    $e = estimator()->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

    expect(Money::formatNano($e->providerMaxNano))->toBe('0.373875000')
        ->and(Money::formatPico($e->chargeMaxPico))->toBe('0.467343750000');
});

test('min and expected for the same request', function () {
    $e = estimator()->estimate(str_repeat('a', 400), '1536x1024', 'high', 2);

    expect(Money::formatNano($e->providerMinNano))->toBe('0.286225000')
        ->and(Money::formatNano($e->providerExpectedNano))->toBe('0.330050000');
});

test('the range is ordered and the charge is exactly cost plus markup', function () {
    $e = estimator()->estimate('hello world', '1024x1024', 'medium', 1);

    expect($e->providerMaxNano)->toBeGreaterThanOrEqual($e->providerExpectedNano)
        ->and($e->providerExpectedNano)->toBeGreaterThanOrEqual($e->providerMinNano)
        ->and($e->chargeMaxPico)->toBe($e->providerMaxNano * 1250);
});

test('text tokens count unicode characters, not bytes', function () {
    $unicode = estimator()->estimate('héllo wé', '1024x1024', 'low');
    $ascii = estimator()->estimate('hello we', '1024x1024', 'low');

    expect($unicode->providerExpectedNano)->toBe($ascii->providerExpectedNano);
});

test('text tokens round up', function () {
    $five = estimator()->estimate('abcde', '1024x1024', 'low');
    $four = estimator()->estimate('abcd', '1024x1024', 'low');

    expect($five->providerExpectedNano - $four->providerExpectedNano)->toBe(5000);
});

test('low quality with no prompt has a zero minimum reasoning', function () {
    expect(estimator()->estimate('', '1024x1024', 'low')->providerMinNano)->toBe(11_200_000);
});

test('unknown quality is rejected', function () {
    estimator()->estimate('x', '1024x1024', 'ultra');
})->throws(InvalidArgumentException::class);
