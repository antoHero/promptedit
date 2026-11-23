<?php

declare(strict_types=1);

namespace App\Actions;

use App\Pixelforge\CostEstimate;
use App\Pixelforge\PricingClient;

class EstimateGeneration
{
    public function __construct(private readonly PricingClient $pricing) {}

    /**
     * @param  array{prompt: string, size: string, quality: string, reference_images: array<int, string>}  $options  Validated, normalised input.
     *
     * @throws \Illuminate\Http\Client\HttpClientException When Pixelforge's pricing can't be fetched.
     */
    public function handle(array $options): CostEstimate
    {
        return $this->pricing->estimator()->estimate(
            $options['prompt'],
            $options['size'],
            $options['quality'],
            count($options['reference_images']),
        );
    }
}
