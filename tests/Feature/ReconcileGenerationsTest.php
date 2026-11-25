<?php

use App\Models\Generation;
use App\Pixelforge\GenerationReconciler;
use App\Pixelforge\GenerationStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.api_key' => 'pf_test_fake',
    ]);
});

function pfReconcile(): array
{
    return app(GenerationReconciler::class)->run();
}

/** A generation Pixelforge knows about that has had no update for a while. */
function pfStale(GenerationStatus $status = GenerationStatus::Processing, string $providerId = 'gen_test_1', int $minutesOld = 5): Generation
{
    $generation = pfGeneration();
    $generation->update(['status' => $status, 'provider_id' => $providerId, 'updated_at' => now()->subMinutes($minutesOld)]);

    return $generation;
}

/** A generation we gave up on after a submission timeout, with no Pixelforge id. */
function pfOrphan(int $minutesOld = 10): Generation
{
    $generation = pfGeneration();
    $generation->update([
        'status' => GenerationStatus::Failed,
        'error_code' => 'submission_timeout',
        'error_message' => 'We couldn’t reach the image service in time.',
        'provider_cost_nano' => 0,
        'charged_pico' => 0,
        'completed_at' => now(),
        'created_at' => now()->subMinutes($minutesOld),
    ]);

    return $generation;
}

function pfNotFound()
{
    return Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'not_found', 'message' => 'No such generation.']], 404);
}

function pfProcessing(Generation $generation, string $providerId): array
{
    return pfRemote($generation, ['id' => $providerId, 'status' => 'processing', 'usage' => null, 'image_url' => null, 'completed_at' => null]);
}

// ---- stuck generations ---------------------------------------------------------------------------

test('a generation stuck in processing is recovered from the retrieve endpoint', function () {
    $generation = pfStale();
    Http::fake(['pixelforge.test/v1/generations/gen_test_1' => Http::response(pfRemote($generation))]);

    $result = pfReconcile();

    Http::assertSent(fn (Request $r) => $r->method() === 'GET'
        && $r->url() === 'https://pixelforge.test/v1/generations/gen_test_1'
        && $r->hasHeader('Authorization', 'Bearer pf_test_fake'));

    expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()->provider_cost_nano)->toBe(305_510_000)
        ->and($generation->fresh()->charged_pico)->toBe(305_510_000 * 1250)
        ->and($result['updated'])->toBe(1)
        ->and($result['stopped'])->toBeNull();
});

test('a generation that failed on pixelforge is recorded as free', function () {
    $generation = pfStale(GenerationStatus::Queued);
    $failed = pfRemote($generation, [
        'status' => 'failed', 'usage' => null, 'image_url' => null,
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'],
    ]);
    Http::fake(['pixelforge.test/v1/generations/gen_test_1' => Http::response($failed)]);

    pfReconcile();

    expect($generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->fresh()->charged_pico)->toBe(0);
});

test('a generation that is genuinely still processing is left as it is', function () {
    $generation = pfStale();
    Http::fake(['pixelforge.test/v1/generations/gen_test_1' => Http::response(pfProcessing($generation, 'gen_test_1'))]);

    $result = pfReconcile();

    expect($generation->fresh()->status)->toBe(GenerationStatus::Processing)
        ->and($generation->fresh()->charged_pico)->toBeNull()
        ->and($result['updated'])->toBe(0);
});

test('recent, finished and unsubmitted generations are not polled', function () {
    pfStale(GenerationStatus::Processing, 'gen_recent', minutesOld: 1);   // may still get its webhook
    pfStale(GenerationStatus::Succeeded, 'gen_done');                       // already final
    pfStale(GenerationStatus::Failed, 'gen_failed');                        // already final
    pfGeneration();                                                         // pending, never reached Pixelforge
    Http::fake();

    pfReconcile();

    Http::assertNothingSent();
});

test('a generation that pixelforge does not know is skipped and the others still run', function () {
    $unknown = pfStale(GenerationStatus::Processing, 'gen_unknown', minutesOld: 10);
    $known = pfStale(GenerationStatus::Processing, 'gen_known', minutesOld: 5);

    Http::fake([
        'pixelforge.test/v1/generations/gen_unknown' => pfNotFound(),
        'pixelforge.test/v1/generations/gen_known' => Http::response(pfRemote($known, ['id' => 'gen_known'])),
    ]);

    pfReconcile();

    expect($unknown->fresh()->status)->toBe(GenerationStatus::Processing)
        ->and($known->fresh()->status)->toBe(GenerationStatus::Succeeded);
});

// ---- limits and failures -------------------------------------------------------------------------

test('a 429 stops the run so the next minute can continue', function () {
    $first = pfStale(GenerationStatus::Processing, 'gen_a', minutesOld: 10);
    $second = pfStale(GenerationStatus::Processing, 'gen_b', minutesOld: 5);

    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(
        ['error' => ['type' => 'rate_limit_error', 'code' => 'rate_limit_exceeded', 'message' => 'Slow down.']],
        429,
        ['Retry-After' => '10'],
    )]);

    $result = pfReconcile();

    Http::assertSentCount(1); // did not hammer the API after being told to wait
    expect($result['stopped'])->not->toBeNull()
        ->and($first->fresh()->status)->toBe(GenerationStatus::Processing)
        ->and($second->fresh()->status)->toBe(GenerationStatus::Processing);
});

test('an unreachable pixelforge stops the run without an error', function () {
    $first = pfStale(GenerationStatus::Processing, 'gen_a', minutesOld: 10);
    $second = pfStale(GenerationStatus::Processing, 'gen_b', minutesOld: 5);

    $attempts = 0;
    Http::fake(function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('timeout');
    });

    $result = pfReconcile();

    // A request that throws never gets a response, so Laravel doesn't record it. Count attempts ourselves.
    expect($attempts)->toBe(1)
        ->and($result['requests'])->toBe(1)
        ->and($result['stopped'])->not->toBeNull()
        ->and($first->fresh()->status)->toBe(GenerationStatus::Processing)
        ->and($second->fresh()->status)->toBe(GenerationStatus::Processing);
});

test('a nearly empty rate limit stops the run after using the response it already has', function () {
    $first = pfStale(GenerationStatus::Processing, 'gen_a', minutesOld: 10);
    pfStale(GenerationStatus::Processing, 'gen_b', minutesOld: 5);

    Http::fake(['pixelforge.test/v1/generations/*' => Http::response(
        pfRemote($first, ['id' => 'gen_a']),
        200,
        ['X-RateLimit-Remaining' => '3'],
    )]);

    $result = pfReconcile();

    Http::assertSentCount(1);
    expect($first->fresh()->status)->toBe(GenerationStatus::Succeeded) // the response we got was still used
        ->and($result['stopped'])->not->toBeNull();
});

test('one run never makes more than 20 requests', function () {
    foreach (range(1, 25) as $i) {
        pfStale(GenerationStatus::Processing, "gen_{$i}", minutesOld: 5);
    }

    Http::fake(['pixelforge.test/v1/generations/*' => fn (Request $request) => Http::response([
        'id' => basename($request->url()), 'object' => 'generation', 'status' => 'processing',
    ])]);

    $result = pfReconcile();

    Http::assertSentCount(20);
    expect($result['requests'])->toBe(20);
});

// ---- orphans from submission timeouts ------------------------------------------------------------

test('a generation we failed on a timeout is found by its metadata and billed', function () {
    $orphan = pfOrphan();
    $remote = pfRemote($orphan, ['id' => 'gen_orphan', 'created_at' => now()->toIso8601String()]);

    Http::fake(['pixelforge.test/v1/generations*' => Http::response([
        'object' => 'list', 'data' => [$remote], 'has_more' => false, 'next_cursor' => null,
    ])]);

    $result = pfReconcile();

    Http::assertSentCount(1); // one list request was enough: the scan found the orphan on the first page

    $orphan->refresh();
    expect($orphan->status)->toBe(GenerationStatus::Succeeded)
        ->and($orphan->provider_id)->toBe('gen_orphan')
        ->and($orphan->error_code)->toBeNull()
        ->and($orphan->charged_pico)->toBe(305_510_000 * 1250)
        ->and($result['orphans_recovered'])->toBe(1);
});

test('the scan follows the cursor to later pages', function () {
    $orphan = pfOrphan();
    $unrelated = pfRemote($orphan, ['id' => 'gen_other', 'metadata' => ['generation_id' => 'not-ours'], 'created_at' => now()->toIso8601String()]);
    $match = pfRemote($orphan, ['id' => 'gen_orphan', 'created_at' => now()->subMinutes(8)->toIso8601String()]);

    Http::fake(['pixelforge.test/v1/generations*' => Http::sequence()
        ->push(['object' => 'list', 'data' => [$unrelated], 'has_more' => true, 'next_cursor' => 'abc'])
        ->push(['object' => 'list', 'data' => [$match], 'has_more' => false, 'next_cursor' => null]),
    ]);

    pfReconcile();

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'cursor=abc'));
    expect($orphan->fresh()->status)->toBe(GenerationStatus::Succeeded);
});

test('the scan stops once it is past anything that could be ours', function () {
    $orphan = pfOrphan(minutesOld: 10);
    $ancient = pfRemote($orphan, ['id' => 'gen_old', 'metadata' => ['generation_id' => 'not-ours'], 'created_at' => now()->subHours(5)->toIso8601String()]);

    Http::fake(['pixelforge.test/v1/generations*' => Http::response([
        'object' => 'list', 'data' => [$ancient], 'has_more' => true, 'next_cursor' => 'more',
    ])]);

    pfReconcile();

    Http::assertSentCount(1); // has_more is true, but nothing older than the cutoff can match
    expect($orphan->fresh()->status)->toBe(GenerationStatus::Failed);
});

test('definite rejections and old timeouts are not looked for', function () {
    $rejected = pfOrphan();
    $rejected->update(['error_code' => 'content_policy_violation']);

    pfOrphan(minutesOld: 60 * (GenerationReconciler::ORPHAN_WINDOW_HOURS + 1)); // outside the window

    Http::fake();

    pfReconcile();

    Http::assertNothingSent();
});

// ---- the command ---------------------------------------------------------------------------------

test('the command runs and reports', function () {
    $generation = pfStale();
    Http::fake(['pixelforge.test/v1/generations/gen_test_1' => Http::response(pfRemote($generation))]);

    $this->artisan('pixelforge:reconcile')
        ->expectsOutputToContain('Updated 1 generation(s)')
        ->assertSuccessful();
});
