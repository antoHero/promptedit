<?php

declare(strict_types=1);

namespace App\Pixelforge;

/** A price shown before submitting. Provider cost in nanodollars, user charge in picodollars. */
final class CostEstimate
{
    public function __construct(
        public readonly int $providerMinNano,
        public readonly int $providerExpectedNano,
        public readonly int $providerMaxNano,
        public readonly int $chargeMinPico,
        public readonly int $chargeExpectedPico,
        public readonly int $chargeMaxPico,
    ) {}
}
