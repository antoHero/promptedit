<?php

use App\Pixelforge\Money;
use App\Pixelforge\Rates;
use App\Pixelforge\Billing;
use Tests\Unit\PricingFixtures;

function billingRates(): Rates
{
    return Rates::fromArray(PricingFixtures::RATES);
}

test('rates are exact integers', function () {
    $r = billingRates();

    expect($r->inputTextNanoPerToken)->toBe(5000)
        ->and($r->inputImageNanoPerToken)->toBe(10000)
        ->and($r->outputNanoPerToken)->toBe(40000)
        ->and($r->reasoningNanoPerToken)->toBe(12500);
});

test('rates with sub-nanodollar precision are rejected, not rounded', function () {
    Rates::fromArray([...PricingFixtures::RATES, 'output_tokens' => '40.0005']);
})->throws(InvalidArgumentException::class);

test('float rates are rejected', function () {
    Rates::fromArray([...PricingFixtures::RATES, 'output_tokens' => 40.0]);
})->throws(InvalidArgumentException::class);

test('matches the docs worked example maximum', function () {
    $cost = (new Billing())->providerCostNano([
        'input_text_tokens' => 115, 'input_image_tokens' => 1530,
        'output_tokens' => 6450, 'reasoning_tokens' => 8000,
    ], billingRates());

    expect(Money::formatNano($cost))->toBe('0.373875000');
});

test('matches the docs succeeded generation example', function () {
    $cost = (new Billing)->providerCostNano([
        'input_text_tokens' => 12, 'input_image_tokens' => 765,
        'output_tokens' => 6450, 'reasoning_tokens' => 3184,
    ], billingRates());

    expect(Money::formatNano($cost))->toBe('0.305510000');
});

test('matches the docs usage report example', function () {
    $cost = (new Billing)->providerCostNano([
        'input_text_tokens' => 41, 'input_image_tokens' => 0,
        'output_tokens' => 3300, 'reasoning_tokens' => 2950,
    ], billingRates());

    expect(Money::formatNano($cost))->toBe('0.169080000');
});

test('charge is cost plus 25 percent exactly', function () {
    $charge = (new Billing(25))->chargePico(Money::parseNano('0.373875000'));

    expect(Money::formatPico($charge))->toBe('0.467343750000');
});

test('markup stays exact for awkward costs', function () {
    expect((new Billing(25))->chargePico(1))->toBe(1250)
        ->and((new Billing(25))->chargePico(0))->toBe(0);
});

test('missing usage fields are rejected', function () {
    (new Billing)->providerCostNano(['input_text_tokens' => 1], billingRates());
})->throws(InvalidArgumentException::class);

test('costs are integers, never floats', function () {
    $cost = (new Billing)->providerCostNano([
        'input_text_tokens' => 3, 'input_image_tokens' => 0,
        'output_tokens' => 1100, 'reasoning_tokens' => 777,
    ], billingRates());

    expect($cost)->toBeInt();
});
