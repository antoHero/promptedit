<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Models\Generation;
use App\Pixelforge\Billing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * The ONE place a local generation's state is changed from Pixelforge data.
 * Webhooks, the create-request response and the polling fallback all go through apply(), so they
 * share the same rules:
 *
 *  - Row is locked, so two events for one generation are applied one after the other.
 *  - Status only moves forward (see GenerationStatus::rank). Stale/duplicate events are no-ops.
 *  - Money is written exactly once, in the same step that moves the row into a final state.
 */

final class GenerationUpdater
{
    public const SUBMISSION_TIMEOUT = 'submission_timeout';

    public function __construct(private readonly Billing $billing) {}

    /**
     * @param  array<string, mixed>  $remote  A Pixelforge generation object.
     * @return Generation|null The local row, or null if no local generation matches.
     */
    public function apply(array $remote): ?Generation
    {
        return DB::transaction(function () use ($remote): ?Generation {
            $generation = $this->lockMatching($remote);

            if ($generation === null) {
                Log::warning('Pixelforge update for an unknown generation', ['id' => $remote['id'] ?? null]);

                return null;
            }

            if ($this->isUnconfirmedLocalFailure($generation)) {
                $this->reopen($generation);
            }

            $incoming = GenerationStatus::tryFrom((string) ($remote['status'] ?? ''));

            if ($incoming === null) {
                throw new UnexpectedValueException('Unknown generation status: '.json_encode($remote['status'] ?? null));
            }

            // A webhook can beat the create-request response, so learn the provider id from whichever arrives first.
            if ($generation->provider_id === null && is_string($remote['id'] ?? null)) {
                $generation->provider_id = $remote['id'];
            }

            // Forward-only: duplicates and out-of-order events have a lower or equal rank and change nothing.
            if ($incoming->rank() > $generation->status->rank()) {
                $generation->status = $incoming;
                $generation->started_at ??= $this->time($remote['started_at'] ?? null);

                match ($incoming) {
                    GenerationStatus::Succeeded => $this->recordSuccess($generation, $remote),
                    GenerationStatus::Failed => $this->recordFailure($generation, $remote),
                    default => null,
                };
            }

            $generation->save();

            return $generation;
        });
    }

    /** @param  array<string, mixed>  $remote */
    private function recordSuccess(Generation $generation, array $remote): void
    {
        $usage = $remote['usage'] ?? null;

        if (! is_array($usage) || ! is_array($remote['rates'] ?? null)) {
            // Throwing rolls the transaction back, so nothing is half-recorded and the provider will retry.
            throw new UnexpectedValueException('A succeeded generation arrived without usage or rates.');
        }

        // Bill at the rates Pixelforge fixed for THIS generation, not today's pricing.
        $costNano = $this->billing->providerCostNano($usage, Rates::fromArray($remote['rates']));

        $generation->fill([
            'input_text_tokens' => $usage['input_text_tokens'],
            'input_image_tokens' => $usage['input_image_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'reasoning_tokens' => $usage['reasoning_tokens'],
            'rates' => $remote['rates'],
            'provider_cost_nano' => $costNano,
            'charged_pico' => $this->billing->chargePico($costNano),
            'image_url' => $remote['image_url'] ?? null,
            'image_url_expires_at' => $this->time($remote['image_url_expires_at'] ?? null),
            'completed_at' => $this->time($remote['completed_at'] ?? null) ?? now(),
        ]);
    }

    /** @param  array<string, mixed>  $remote */
    private function recordFailure(Generation $generation, array $remote): void
    {
        $generation->fill([
            // Failed generations are never billed. Zero is recorded explicitly, so "free" is distinguishable from "not finished".
            'provider_cost_nano' => 0,
            'charged_pico' => 0,
            'error_code' => $remote['error']['code'] ?? 'generation_failed',
            'error_message' => $remote['error']['message'] ?? null,
            'completed_at' => $this->time($remote['completed_at'] ?? null) ?? now(),
        ]);
    }

    /**
     * Fail a generation that never reached Pixelforge (rejected, or retries exhausted).
     * Does nothing if it has already moved on, e.g. a webhook arrived first.
     */
    public function failBeforeSubmission(string $generationId, string $code, string $message): void
    {
        DB::transaction(function () use ($generationId, $code, $message): void {
            $generation = Generation::query()->whereKey($generationId)->lockForUpdate()->first();

            if ($generation === null || $generation->status !== GenerationStatus::Pending) {
                return;
            }

            $generation->fill([
                'status' => GenerationStatus::Failed,
                'provider_cost_nano' => 0,
                'charged_pico' => 0,
                'error_code' => $code,
                'error_message' => $message,
                'completed_at' => now(),
            ])->save();
        });
    }

    /** @param  array<string, mixed>  $remote */
    private function lockMatching(array $remote): ?Generation
    {
        $generation = null;
        $localId = $remote['metadata']['generation_id'] ?? null;

        if (is_string($localId) && Str::isUlid($localId)) {
            $generation = Generation::query()->whereKey($localId)->lockForUpdate()->first();
        }

        if ($generation === null && is_string($remote['id'] ?? null)) {
            $generation = Generation::query()->where('provider_id', $remote['id'])->lockForUpdate()->first();
        }

        // Defensive: never apply one provider generation's data to a row already linked to a different one.
        if ($generation?->provider_id !== null && isset($remote['id']) && $generation->provider_id !== $remote['id']) {
            Log::warning('Pixelforge id does not match the linked generation', ['local' => $generation->id]);

            return null;
        }

        return $generation;
    }

    private function time(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->utc() : null;
    }

    /**
     * "submission_timeout" is the one local failure that was a guess: we gave up retrying, but the last attempt
     * may have reached Pixelforge anyway. Every other local failure is a definite rejection (nothing was created).
     */
    private function isUnconfirmedLocalFailure(Generation $generation): bool
    {
        return $generation->status === GenerationStatus::Failed
            && $generation->error_code === self::SUBMISSION_TIMEOUT
            && $generation->provider_id === null;
    }

    /** Pixelforge has now reported a real state, so the guess was wrong: go back and apply what it says. */
    private function reopen(Generation $generation): void
    {
        $generation->fill([
            'status' => GenerationStatus::Pending,
            'provider_cost_nano' => null,
            'charged_pico' => null,
            'error_code' => null,
            'error_message' => null,
            'completed_at' => null,
        ]);
    }
}
