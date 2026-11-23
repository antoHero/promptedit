<?php

declare(strict_types=1);

namespace App\Pixelforge;

use InvalidArgumentException;

/** The parsed response of GET /v1/pricing: rates plus the token-count rules. */
final class PricingSchedule
{
    /**
     * @param  array<string, array<string, int>>  $outputTokens  [quality][size] => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  [quality] => range
     */
    public function __construct(
        public readonly Rates $rates,
        public readonly int $charsPerTextToken,
        public readonly int $textVariancePercent,
        public readonly int $tokensPerReferenceImage,
        public readonly array $outputTokens,
        public readonly array $reasoningTokens,
    ) {}

    /** @param  array<string, mixed>  $pricing  Decoded JSON of GET /v1/pricing. */
    public static function fromArray(array $pricing): self
    {
        $tokens = $pricing['tokens'] ?? null;

        if (! is_array($tokens) || ! is_array($pricing['rates'] ?? null)) {
            throw new InvalidArgumentException('Unexpected shape of the pricing response.');
        }

        return new self(
            rates: Rates::fromArray($pricing['rates']),
            charsPerTextToken: (int) $tokens['characters_per_text_token'],
            // 0.15 -> 15. Done once at the edge so everything after is integer maths.
            textVariancePercent: (int) round(((float) $tokens['text_token_variance']) * 100),
            tokensPerReferenceImage: (int) $tokens['per_reference_image'],
            outputTokens: $tokens['output'],
            reasoningTokens: $tokens['reasoning'],
        );
    }
}
