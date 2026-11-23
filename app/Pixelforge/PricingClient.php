<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Pixelforge\Billing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Fetches GET /v1/pricing (no auth needed) and caches it briefly. Used for ESTIMATES only.
 * Final costs use the rates stored on each generation, because rates can change after creation.
 */
final class PricingClient
{
    public function schedule(): PricingSchedule
    {
        $data = Cache::remember('pixelforge.pricing', 300, fn () => Http::baseUrl((string) config('services.pixelforge.base_url'))
            ->timeout(5)
            ->retry(2, 200)
            ->acceptJson()
            ->get('/pricing')
            ->throw()
            ->json());

        return PricingSchedule::fromArray($data);
    }

    public function estimator(): Estimator
    {
        return new Estimator($this->schedule(), new Billing((int) config('services.pixelforge.markup_percent', 25)));
    }
}
