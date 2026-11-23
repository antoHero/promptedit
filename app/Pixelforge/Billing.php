<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Pixelforge\Rates;
use InvalidArgumentException;

/**
 * Turns token usage into money. Pure and framework-free so it is easy to test.
 */
final class Billing
{
    public function __construct(private readonly int $markupPercent = 25)
    {
        if ($markupPercent < 0) {
            throw new InvalidArgumentException('Markup cannot be negative.');
        }
    }

    /**
     * What Pixelforge bills us, in nanodollars, for a finished generation.
     * Pass the `rates` stored on that generation, not today's pricing: they are fixed at creation.
     *
     * @param array<string, mixed>  $usage  The `usage` object of a succeeded generation.
     */
    public function providerCostNano(array $usage, Rates $rates): int
    {
        return $this->tokens($usage, 'input_text_tokens') * $rates->inputTextNanoPerToken
            + $this->tokens($usage, 'input_image_tokens') * $rates->inputImageNanoPerToken
            + $this->tokens($usage, 'output_tokens') * $rates->outputNanoPerToken
            + $this->tokens($usage, 'reasoning_tokens') * $rates->reasoningNanoPerToken;
    }

    /**
     * What we charge the user, in picodollars: provider cost plus markup, exactly.
     * nano * 1000 = pico, and * (100 + markup) / 100 is always whole because 1000 is divisible by 100.
     */
    public function chargePico(int $providerCostNano): int
    {
        return $providerCostNano * 10 * (100 + $this->markupPercent);
    }

    /** @param  array<string, mixed>  $usage */
    private function tokens(array $usage, string $key): int
    {
        $value = $usage[$key] ?? null;

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Usage is missing a valid {$key}: ".json_encode($value));
        }

        return $value;
    }
}
