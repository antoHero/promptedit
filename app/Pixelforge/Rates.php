<?php

declare(strict_types=1);

namespace App\Pixelforge;

use InvalidArgumentException;

/**
 * Pixelforge's per-token rates, as exact integers.
 *
 * The API quotes dollars per 1M tokens (e.g. "12.50"). One token at $R per 1M costs R/1e6 dollars,
 * which is R*1000 nanodollars, so a rate with up to 3 decimals is an exact integer number of
 * nanodollars per token. That makes `tokens * rate` exact integer arithmetic.
 */

final class Rates
{
    private function __construct(
        public readonly int $inputTextNanoPerToken,
        public readonly int $inputImageNanoPerToken,
        public readonly int $outputNanoPerToken,
        public readonly int $reasoningNanoPerToken,
    ) {}

    /** @param  array<string, mixed>  $rates  The `rates` object of a generation, or of GET /v1/pricing. */
    public static function fromArray(array $rates): self
    {
        return new self(
            self::parse($rates, 'input_text_tokens'),
            self::parse($rates, 'input_image_tokens'),
            self::parse($rates, 'output_tokens'),
            self::parse($rates, 'reasoning_tokens'),
        );
    }

    /** @param  array<string, mixed>  $rates */
    private static function parse(array $rates, string $key): int
    {
        $value = $rates[$key] ?? null;

        if (is_int($value)) {
            $value = (string) $value;
        }

        // Rates are decimal strings. A float here would mean precision is already lost.
        if (! is_string($value) || ! preg_match('/^(\d+)(?:\.(\d{1,3}))?$/', $value, $m)) {
            throw new InvalidArgumentException("Unusable rate for {$key}: ".json_encode($value));
        }

        return ((int) $m[1]) * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
    }
}
