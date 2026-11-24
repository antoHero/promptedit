<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Models\Generation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for webhooks that never arrive. Everything it learns goes through GenerationUpdater::apply(),
 * the same code path as webhooks, so running it alongside them (or twice) cannot double-record anything.
 *
 * It is stateful per run (request counter, stop reason), so resolve a fresh instance for each run.
 */
class GenerationReconciler
{
    /** A generation untouched for this long is probably missing a webhook. */
    public const STALE_AFTER_MINUTES = 2;

    /** How long after a submission timeout we keep looking for a generation Pixelforge may have created anyway. */
    public const ORPHAN_WINDOW_HOURS = 2;

    // Pixelforge allows 60 requests a minute across the whole account, and submissions share that budget.
    private const MAX_REQUESTS_PER_RUN = 20;

    private const MIN_RATE_LIMIT_REMAINING = 10;

    private const LIST_PAGE_SIZE = 100;

    private const MAX_LIST_PAGES = 5;

    private int $requests = 0;

    private ?string $stoppedBecause = null;

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly GenerationUpdater $updater,
    ) {}

    /** @return array{updated: int, orphans_recovered: int, requests: int, stopped: string|null} */
    public function run(): array
    {
        $updated = $this->reconcileStuck();
        $recovered = $this->reconcileOrphans();

        return [
            'updated' => $updated,
            'orphans_recovered' => $recovered,
            'requests' => $this->requests,
            'stopped' => $this->stoppedBecause,
        ];
    }

    /** Generations Pixelforge knows about that have gone quiet: ask Pixelforge where they stand. */
    private function reconcileStuck(): int
    {
        $stuck = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued->value, GenerationStatus::Processing->value])
            ->whereNotNull('provider_id')
            ->where('updated_at', '<=', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->orderBy('updated_at') // longest-waiting first
            ->limit(self::MAX_REQUESTS_PER_RUN)
            ->get();

        $updated = 0;

        foreach ($stuck as $generation) {
            // No database lock is held during the HTTP call: fetch first, then apply (which locks briefly).
            $response = $this->request(fn () => $this->client->retrieve($generation->provider_id));

            if ($response === null) {
                break; // budget used up, or Pixelforge is rate limiting / unreachable
            }

            if ($response->successful()) {
                $after = $this->updater->apply($response->json());

                if ($after !== null && $after->status !== $generation->status) {
                    $updated++;
                }

                continue;
            }

            if ($response->status() === 404) {
                // Not ours (a row from another environment's key?). Skip it rather than blocking the others.
                Log::warning('Pixelforge does not know this generation', ['generation' => $generation->id, 'provider_id' => $generation->provider_id]);

                continue;
            }

            $this->stop("unexpected {$response->status()} from Pixelforge");

            break;
        }

        return $updated;
    }

    /**
     * Generations we failed locally on a timeout that Pixelforge may have created anyway. The list endpoint has
     * no metadata filter, so scan recent generations (newest first) for our `generation_id`.
     */
    private function reconcileOrphans(): int
    {
        if ($this->stoppedBecause !== null) {
            return 0;
        }

        $orphans = Generation::query()
            ->where('status', GenerationStatus::Failed->value)
            ->where('error_code', GenerationUpdater::SUBMISSION_TIMEOUT)
            ->whereNull('provider_id')
            ->where('created_at', '>=', now()->subHours(self::ORPHAN_WINDOW_HOURS))
            ->get()
            ->keyBy('id');

        if ($orphans->isEmpty()) {
            return 0;
        }

        // Pixelforge creates a generation after we do, so nothing we're looking for is older than our oldest row
        // (5 minutes of slack for clock differences).
        $cutoff = $orphans->sortBy('created_at')->first()->created_at->copy()->subMinutes(5);

        $recovered = 0;
        $cursor = null;

        for ($page = 0; $page < self::MAX_LIST_PAGES; $page++) {
            $response = $this->request(fn () => $this->client->list(['limit' => self::LIST_PAGE_SIZE, 'cursor' => $cursor]));

            if ($response === null) {
                break;
            }

            if (! $response->successful()) {
                $this->stop("unexpected {$response->status()} from Pixelforge");

                break;
            }

            $body = $response->json();
            $reachedCutoff = false;

            foreach ($body['data'] ?? [] as $remote) {
                $localId = $remote['metadata']['generation_id'] ?? null;

                if (is_string($localId) && $orphans->has($localId)) {
                    $this->updater->apply($remote);
                    $recovered++;
                }

                if (isset($remote['created_at']) && Carbon::parse($remote['created_at'])->lt($cutoff)) {
                    $reachedCutoff = true;
                }
            }

            $cursor = $body['next_cursor'] ?? null;

            if ($reachedCutoff || ! ($body['has_more'] ?? false) || ! is_string($cursor)) {
                break;
            }
        }

        return $recovered;
    }

    /** Every Pixelforge call goes through here, so the budget and the stop rules apply to all of them. */
    private function request(callable $call): ?Response
    {
        if ($this->stoppedBecause !== null) {
            return null;
        }

        if ($this->requests >= self::MAX_REQUESTS_PER_RUN) {
            $this->stop('request budget for this run used up');

            return null;
        }

        $this->requests++;

        try {
            $response = $call();
        } catch (ConnectionException) {
            $this->stop('could not reach Pixelforge');

            return null;
        }

        if ($response->status() === 429 || $response->status() >= 500) {
            $this->stop("Pixelforge answered {$response->status()}");

            return null;
        }

        $remaining = $response->header('X-RateLimit-Remaining');

        if ($remaining !== '' && (int) $remaining < self::MIN_RATE_LIMIT_REMAINING) {
            $this->stop('few requests left this minute'); // this response is still used; the next call isn't made
        }

        return $response;
    }

    private function stop(string $reason): void
    {
        $this->stoppedBecause ??= $reason;
    }
}
