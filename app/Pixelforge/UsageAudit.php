<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Models\Generation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Explains a mismatch in `pixelforge:usage-check`: lists, generation by generation, what Pixelforge billed
 * on a UTC day that we have no correct record of.
 */
class UsageAudit
{
    public const MISSING_LOCALLY = 'missing_locally';

    public const NOT_RECORDED = 'not_recorded';

    public const COST_DIFFERS = 'cost_differs';

    private const PAGE_SIZE = 100;

    public function __construct(private readonly PixelforgeClient $client, private readonly Billing $billing) {}

    /**
     * @return array{findings: list<array<string, mixed>>, billed: int, expected_total_nano: int, scan_complete: bool}
     */
    public function audit(Carbon $day, int $maxPages = 20): array
    {
        $start = $day->copy()->utc()->startOfDay();
        $end = $start->copy()->addDay();

        // A generation can complete on this day after being created shortly before it began.
        [$remotes, $scanComplete] = $this->scan($start->copy()->subHour(), $maxPages);

        // Only succeeded generations are billed, and they are billed on the UTC day they completed.
        $billed = collect($remotes)->filter(function (array $remote) use ($start, $end): bool {
            if (($remote['status'] ?? null) !== 'succeeded' || ! is_array($remote['usage'] ?? null) || empty($remote['completed_at'])) {
                return false;
            }

            $completed = Carbon::parse($remote['completed_at'])->utc();

            return $completed->gte($start) && $completed->lt($end);
        })->values();

        // $byProviderId = Generation::query()->whereIn('provider_id', $billed->pluck('id')->all())->get()->keyBy('provider_id');

        // $metadataIds = $billed
        //     ->map(fn (array $remote) => $remote['metadata']['generation_id'] ?? null)
        //     ->filter(fn ($id) => is_string($id) && Str::isUuid($id))
        //     ->values()
        //     ->all();
        // $byLocalId = Generation::query()->whereIn('id', $metadataIds)->get()->keyBy('id');

        $findings = [];
        $expectedTotal = 0;

        foreach ($billed as $remote) {
            $expected = $this->billing->providerCostNano($remote['usage'], Rates::fromArray($remote['rates']));
            $expectedTotal += $expected;

            $local = $this->findLocal($remote);

            $type = match (true) {
                $local === null => self::MISSING_LOCALLY,
                $local->status !== GenerationStatus::Succeeded => self::NOT_RECORDED,
                $local->provider_cost_nano !== $expected => self::COST_DIFFERS,
                default => null,
            };

            if ($type !== null) {
                $findings[] = [
                    'type' => $type,
                    'provider_id' => $remote['id'],
                    'local_id' => $local?->id,
                    'local_status' => $local?->status->value,
                    'created_at' => $remote['created_at'] ?? null,
                    'expected_cost_nano' => $expected,
                    'local_cost_nano' => $local?->provider_cost_nano,
                    'prompt' => Str::limit((string) ($remote['prompt'] ?? ''), 40),
                ];
            }
        }

        return [
            'findings' => $findings,
            'billed' => $billed->count(),
            'expected_total_nano' => $expectedTotal,
            'scan_complete' => $scanComplete,
        ];
    }

    /**
     * The local row for a Pixelforge generation: by Pixelforge's id once we know it, otherwise through the
     * `generation_id` we sent as metadata (a row failed on a submission timeout never learned the id).
     */
    private function findLocal(array $remote): ?Generation
    {
        $local = Generation::query()->where('provider_id', $remote['id'])->first();

        if ($local !== null) {
            return $local;
        }

        $localId = $remote['metadata']['generation_id'] ?? null;

        // The uuid check keeps a malformed id from reaching the query (Postgres rejects it outright).
        return is_string($localId) && Str::isUlid($localId)
            ? Generation::query()->whereKey($localId)->first()
            : null;
    }

    /** @return array{0: list<array<string, mixed>>, 1: bool} Remote generations (newest first) and whether the scan reached far enough back. */
    private function scan(Carbon $cutoff, int $maxPages): array
    {
        $remotes = [];
        $cursor = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $response = $this->client->list(['limit' => self::PAGE_SIZE, 'cursor' => $cursor]);

            if (! $response->successful()) {
                throw new RuntimeException("Pixelforge answered {$response->status()} while listing generations.");
            }

            $body = $response->json();
            $reachedCutoff = false;

            foreach ($body['data'] ?? [] as $remote) {
                $remotes[] = $remote;

                if (isset($remote['created_at']) && Carbon::parse($remote['created_at'])->lt($cutoff)) {
                    $reachedCutoff = true;
                }
            }

            $cursor = $body['next_cursor'] ?? null;

            if ($reachedCutoff || ! ($body['has_more'] ?? false) || ! is_string($cursor)) {
                return [$remotes, true];
            }
        }

        return [$remotes, false];
    }
}
