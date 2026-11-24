<?php

declare(strict_types=1);

namespace App\Pixelforge;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Read-only calls the reconciler needs. Returns raw responses so callers can inspect status and headers. */
class PixelforgeClient
{
    public function retrieve(string $providerId): Response
    {
        return $this->http()->get('/generations/'.rawurlencode($providerId));
    }

    /** @param  array{limit?: int, cursor?: string|null, status?: string|null}  $query */
    public function list(array $query = []): Response
    {
        return $this->http()->get('/generations', array_filter($query, fn ($value) => $value !== null));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) config('services.pixelforge.base_url'))
            ->withToken((string) config('services.pixelforge.key'))
            ->acceptJson()
            ->timeout(10);
    }

    public function usage(string $startDate, string $endDate): Response
    {
        return $this->http()->get('/usage', ['start_date' => $startDate, 'end_date' => $endDate]);
    }
}
