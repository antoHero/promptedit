<?php

use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationStatus;
use App\Pixelforge\GenerationUpdater;
use Illuminate\Testing\TestResponse;

const PF_COST_NANO = 305_510_000; // docs' succeeded example: 0.305510000 USD

beforeEach(function () {
    config(['services.pixelforge.webhook_secret' => 'whsec_test_secret']);
});

function pfGeneration(): Generation
{
    return Generation::create([
        'user_id' => User::factory()->create()->id,
        'prompt' => 'a lighthouse', 'size' => '1536x1024', 'quality' => 'high',
        'reference_images' => ['https://example.com/style.png'],
        'status' => GenerationStatus::Pending,
        'estimated_min_pico' => 0, 'estimated_expected_pico' => 0, 'estimated_max_pico' => 0,
    ]);
}

function pfRates(): array
{
    return ['input_text_tokens' => '5.00', 'input_image_tokens' => '10.00', 'output_tokens' => '40.00', 'reasoning_tokens' => '12.50'];
}

function pfUsage(): array
{
    return ['input_text_tokens' => 12, 'input_image_tokens' => 765, 'output_tokens' => 6450, 'reasoning_tokens' => 3184, 'total_tokens' => 10411];
}

/** A Pixelforge generation object (succeeded by default) for the given local generation. */
function pfRemote(Generation $generation, array $overrides = []): array
{
    return array_merge([
        'id' => 'gen_test_1', 'object' => 'generation', 'status' => 'succeeded',
        'metadata' => ['generation_id' => $generation->id],
        'image_url' => 'https://pixelforge.example/images/gen_test_1.png',
        'image_url_expires_at' => '2026-11-23T10:00:00Z',
        'usage' => pfUsage(), 'rates' => pfRates(), 'error' => null,
        'created_at' => '2026-11-22T10:00:00Z', 'started_at' => '2026-11-22T10:00:02Z', 'completed_at' => '2026-11-22T10:00:20Z',
    ], $overrides);
}

function pfEvent(string $type, array $object, string $id = 'evt_1'): array
{
    return ['id' => $id, 'object' => 'event', 'type' => $type, 'created_at' => '2026-11-22T10:00:20Z', 'data' => ['object' => $object]];
}

function pfPost(array $event, string $secret = 'whsec_test_secret'): TestResponse
{
    $body = json_encode($event);
    $t = time();

    return test()->call('POST', '/webhooks/pixelforge', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", $secret),
    ], $body);
}

test('rejects an invalid signature and records nothing', function () {
    $generation = pfGeneration();

    pfPost(pfEvent('generation.succeeded', pfRemote($generation)), secret: 'whsec_wrong')->assertStatus(400);

    $this->assertDatabaseCount('webhook_events', 0);
    expect($generation->fresh()->status)->toBe(GenerationStatus::Pending);
});

test('success records the exact cost and the marked-up charge', function () {
    $generation = pfGeneration();

    pfPost(pfEvent('generation.succeeded', pfRemote($generation)))->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_cost_nano)->toBe(PF_COST_NANO)
        ->and($generation->charged_pico)->toBe(PF_COST_NANO * 1250) // cost + 25%
        ->and($generation->image_url)->not->toBeNull()
        ->and($generation->completed_at)->not->toBeNull();
});

test('the same event delivered twice is recorded once', function () {
    $generation = pfGeneration();
    $event = pfEvent('generation.succeeded', pfRemote($generation));

    pfPost($event)->assertNoContent();
    pfPost($event)->assertNoContent(); // retry / the [duplicate] prompt

    $this->assertDatabaseCount('webhook_events', 1);
    expect($generation->fresh()->charged_pico)->toBe(PF_COST_NANO * 1250);
});

test('a second success event with a new id cannot charge again', function () {
    $generation = pfGeneration();

    pfPost(pfEvent('generation.succeeded', pfRemote($generation), 'evt_a'))->assertNoContent();

    $inflated = pfRemote($generation, ['usage' => [...pfUsage(), 'output_tokens' => 99_999]]);
    pfPost(pfEvent('generation.succeeded', $inflated, 'evt_b'))->assertNoContent();

    expect($generation->fresh()->provider_cost_nano)->toBe(PF_COST_NANO)
        ->and($generation->fresh()->charged_pico)->toBe(PF_COST_NANO * 1250);
});

test('a late processing event does not move a finished generation back', function () {
    $generation = pfGeneration();

    pfPost(pfEvent('generation.succeeded', pfRemote($generation), 'evt_done'))->assertNoContent();
    pfPost(pfEvent('generation.processing', pfRemote($generation, ['status' => 'processing', 'usage' => null, 'image_url' => null]), 'evt_late'))->assertNoContent();

    expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->fresh()->charged_pico)->toBe(PF_COST_NANO * 1250);
});

test('failed generations are recorded as free', function () {
    $generation = pfGeneration();
    $failed = pfRemote($generation, [
        'status' => 'failed', 'usage' => null, 'image_url' => null,
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'],
    ]);

    pfPost(pfEvent('generation.failed', $failed))->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->provider_cost_nano)->toBe(0)
        ->and($generation->charged_pico)->toBe(0)
        ->and($generation->error_code)->toBe('internal_error');
});

test('a webhook that beats the create response still matches and is not downgraded', function () {
    $generation = pfGeneration(); // pending: the create response hasn't been handled yet

    pfPost(pfEvent('generation.processing', pfRemote($generation, ['status' => 'processing', 'usage' => null, 'image_url' => null])))->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Processing)
        ->and($generation->provider_id)->toBe('gen_test_1');

    // The create response finally returns "queued". It must not undo "processing".
    app(GenerationUpdater::class)->apply(pfRemote($generation, ['status' => 'queued', 'usage' => null, 'image_url' => null]));

    expect($generation->fresh()->status)->toBe(GenerationStatus::Processing);
});

test('costs use the rates stored on the generation', function () {
    $generation = pfGeneration();
    $rates = [...pfRates(), 'output_tokens' => '50.00'];

    pfPost(pfEvent('generation.succeeded', pfRemote($generation, ['rates' => $rates])))->assertNoContent();

    // 6450 output tokens at $50.00 instead of $40.00 per 1M => +64_500_000 nano.
    expect($generation->fresh()->provider_cost_nano)->toBe(PF_COST_NANO + 64_500_000);
});

test('an event for an unknown generation is acknowledged, not retried forever', function () {
    $unknown = new Generation(['id' => '00000000-0000-4000-8000-000000000000']);

    pfPost(pfEvent('generation.succeeded', pfRemote($unknown)))->assertNoContent();
});

test('ping events are acknowledged', function () {
    pfPost(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []])->assertNoContent();
});

test('a failure while applying rolls back so the retry is processed', function () {
    $generation = pfGeneration();

    pfPost(pfEvent('generation.succeeded', pfRemote($generation, ['usage' => null]), 'evt_retry'))->assertStatus(500);
    $this->assertDatabaseCount('webhook_events', 0); // not remembered as "seen"

    pfPost(pfEvent('generation.succeeded', pfRemote($generation), 'evt_retry'))->assertNoContent();
    expect($generation->fresh()->charged_pico)->toBe(PF_COST_NANO * 1250);
});

test('a submission timeout failure is reopened when pixelforge reports the generation after all', function () {
    $generation = pfGeneration();
    $generation->update([
        'status' => GenerationStatus::Failed, 'error_code' => 'submission_timeout',
        'provider_cost_nano' => 0, 'charged_pico' => 0, 'completed_at' => now(),
    ]);

    pfPost(pfEvent('generation.succeeded', pfRemote($generation)))->assertNoContent();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_id)->toBe('gen_test_1')
        ->and($generation->error_code)->toBeNull()
        ->and($generation->charged_pico)->toBe(PF_COST_NANO * 1250);
});

test('failures that pixelforge reported, or that were definite rejections, are never reopened', function (array $state) {
    $generation = pfGeneration();
    $generation->update(['status' => GenerationStatus::Failed, 'provider_cost_nano' => 0, 'charged_pico' => 0, ...$state]);

    pfPost(pfEvent('generation.succeeded', pfRemote($generation)))->assertNoContent();

    expect($generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($generation->fresh()->charged_pico)->toBe(0);
})->with([
    'rejected by content policy' => [['error_code' => 'content_policy_violation']],
    'failed on pixelforge' => [['error_code' => 'internal_error', 'provider_id' => 'gen_test_1']],
]);
