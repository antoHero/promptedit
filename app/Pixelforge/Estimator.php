<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Pixelforge\Billing;
use InvalidArgumentException;

/**
 * Estimates what a generation will cost before it is submitted.
 *
 * Exact parts: output tokens (by size and quality) and reference-image tokens.
 * Unknown parts, bounded by the docs: text tokens (about chars/4, within +-15%) and reasoning
 * tokens (a range per quality). We report min, expected (text estimate, reasoning midpoint) and max.
 */

final class Estimator
{
    public function __construct(
        private readonly PricingSchedule $schedule,
        private readonly Billing $billing,
    ) {}

    public function estimate(string $prompt, string $size, string $quality, int $referenceImages = 0): CostEstimate
    {
        $s = $this->schedule;

        $output = $s->outputTokens[$quality][$size] ?? null;
        $reasoning = $s->reasoningTokens[$quality] ?? null;

        if ($output === null || $reasoning === null) {
            throw new InvalidArgumentException("Unknown size/quality combination: {$size} / {$quality}");
        }

        // Unicode characters, not bytes. ceil(chars / charsPerToken) in integer maths.
        $chars = mb_strlen($prompt);
        $textExpected = intdiv($chars + $s->charsPerTextToken - 1, $s->charsPerTextToken);
        $textMin = intdiv($textExpected * (100 - $s->textVariancePercent), 100);
        $textMax = intdiv($textExpected * (100 + $s->textVariancePercent) + 99, 100); // ceil

        $reasoningMin = $reasoning['min'];
        $reasoningMax = $reasoning['max'];
        $reasoningExpected = intdiv($reasoningMin + $reasoningMax, 2);

        $imageTokens = $referenceImages * $s->tokensPerReferenceImage;

        $cost = fn (int $text, int $reason): int => $this->billing->providerCostNano([
            'input_text_tokens' => $text,
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $output,
            'reasoning_tokens' => $reason,
        ], $s->rates);

        $min = $cost($textMin, $reasoningMin);
        $expected = $cost($textExpected, $reasoningExpected);
        $max = $cost($textMax, $reasoningMax);

        return new CostEstimate(
            $min,
            $expected,
            $max,
            $this->billing->chargePico($min),
            $this->billing->chargePico($expected),
            $this->billing->chargePico($max),
        );
    }
}
