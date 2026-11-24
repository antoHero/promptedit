<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Pixelforge\GenerationStatus;
use App\Pixelforge\GenerationUpdater;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Throwable;

class SubmitGeneration implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue, Queueable;

    public function __construct(public readonly string $generationId) {}

    /**
     * Retry on a deadline, not a fixed count. Waiting for a free slot (429) is normal and can take a
     * while, but we still give up eventually rather than retrying forever.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /**
     * Execute the job.
     */
    public function handle(GenerationUpdater $updater): void
    {
        $generation = Generation::find($this->generationId);

        // Deleted, or already moved on (a webhook beat us, or this is a duplicate run): nothing to submit.
        if ($generation === null || $generation->status !== GenerationStatus::Pending) {
            return;
        }

        try {
            $response = $this->send($generation);
        } catch (ConnectionException) {
            // Ambiguous: the request may or may not have arrived. Retrying with the same
            // Idempotency-Key is safe either way (a replay returns the existing generation).
            $this->release($this->retryDelay());

            return;
        }

        if ($response->successful()) {
            // 202, or 202 + Idempotent-Replayed. Always via the updater, so a late "queued" response
            // can never undo a "processing"/"succeeded" webhook that arrived first.
            $updater->apply($response->json());

            return;
        }

        $this->handleRejection($response, $generation, $updater);
    }

    /** Called when the retry deadline passes or an unexpected exception escapes. */
    public function failed(?Throwable $exception): void
    {
        // The last attempt may have reached Pixelforge anyway. If so, the webhook or the reconciler will
        // reopen this row and it will be billed (see GenerationUpdater::isUnconfirmedLocalFailure).
        app(GenerationUpdater::class)->failBeforeSubmission(
            $this->generationId,
            GenerationUpdater::SUBMISSION_TIMEOUT,
            'We couldn’t reach the image service in time. Please try again. If the image was created after all, it will appear here and you’ll be charged for it.',
        );
    }

    private function send(Generation $generation): Response
    {
        $body = [
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'metadata' => ['generation_id' => $generation->id],
        ];

        if ($generation->reference_images !== []) {
            $body['reference_images'] = $generation->reference_images;
        }

        return Http::baseUrl((string) config('services.pixelforge.base_url'))
            ->withToken((string) config('services.pixelforge.key'))
            ->withHeaders(['Idempotency-Key' => $generation->id])
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->post('/generations', $body);
    }

    private function handleRejection(Response $response, Generation $generation, GenerationUpdater $updater): void
    {
        $status = $response->status();
        $code = (string) $response->json('error.code', '');
        $retryAfter = (int) $response->header('Retry-After');

        // Capacity limits: nothing was created. Wait as told and try again.
        if ($status === 429 && $code !== 'daily_limit_exceeded') {
            $this->release(max($retryAfter, 1));

            return;
        }

        // Pixelforge-side trouble (503 overloaded: nothing created). Back off progressively.
        if ($status >= 500) {
            $this->release(max($retryAfter, $this->retryDelay()));

            return;
        }

        // Everything else is a definite "no": retrying can't help. Fail it, free of charge.
        [$errorCode, $message] = match ($code) {
            'content_policy_violation' => [
                'content_policy_violation',
                'This prompt was rejected by the content policy. Try rewording it. You were not charged.',
            ],
            'daily_limit_exceeded' => [
                'daily_limit_exceeded',
                'The daily generation limit has been reached. It resets at midnight UTC. You were not charged.',
            ],
            default => [
                'submission_rejected',
                'We couldn’t submit this generation. Please try again. You were not charged.',
            ],
        };

        if ($errorCode === 'submission_rejected') {
            logger()->error('Pixelforge rejected a submission', ['status' => $status, 'code' => $code, 'generation' => $generation->id]);
        }

        $updater->failBeforeSubmission($generation->id, $errorCode, $message);
    }

    /** 2s, 4s, 8s ... capped at 60s. */
    private function retryDelay(): int
    {
        return min(60, 2 ** min($this->attempts(), 6));
    }
}
