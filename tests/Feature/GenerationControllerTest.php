<?php

use App\Actions\EstimateGeneration;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Unit\PricingFixtures;

beforeEach(function () {
    config(['services.pixelforge.base_url' => 'https://pixelforge.test/v1']);

    // Only pricing is faked. Any other HTTP call fails the test (see Http::preventStrayRequests in TestCase).
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(PricingFixtures::pricing())]);
});

/** The docs' worked example: high quality, 1536x1024, 400 characters, 2 reference images. */
function docsExamplePayload(array $overrides = []): array
{
    return array_merge([
        'prompt' => str_repeat('a', 400),
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
    ], $overrides);
}

// ---- create page ---------------------------------------------------------------------------------

test('the create page renders with the form options', function () {
    $this->withoutExceptionHandling();
    $this->actingAs(User::factory()->create())
        ->get('/generations/create')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Generations/Create')
            ->has('sizes', 3)
            ->has('qualities', 3));
});

// ---- estimate action -----------------------------------------------------------------------------

test('the estimate endpoint returns the docs worked example plus markup', function () {
    Queue::fake();

    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', docsExamplePayload())
        ->assertOk()
        ->assertExactJson([
            'currency' => 'USD',
            'min' => '0.357781',      // 0.286225 * 1.25 = 0.35778125
            'expected' => '0.412563', // 0.330050 * 1.25 = 0.4125625 (rounded half-up for display)
            'max' => '0.467344',      // 0.373875 * 1.25 = 0.46734375
        ]);

    // Pricing a form must never create or queue anything.
    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('the estimate endpoint fills in pixelforge defaults for size and quality', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', ['prompt' => 'a cat'])
        ->assertOk()
        ->assertJsonStructure(['currency', 'min', 'expected', 'max']);
});

test('the estimate endpoint rejects input that cannot be priced', function (array $payload, string $field) {
    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', docsExamplePayload($payload))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'prompt too long' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
    'empty prompt' => [['prompt' => ''], 'prompt'],
    'bad size' => [['size' => '512x512'], 'size'],
    'bad quality' => [['quality' => 'ultra'], 'quality'],
    'too many images' => [['reference_images' => array_fill(0, 5, 'https://example.com/a.png')], 'reference_images'],
    'not a url' => [['reference_images' => ['not a url']], 'reference_images.0'],
]);

test('the estimate endpoint answers 503 when pricing cannot be fetched', function () {
    $this->mock(EstimateGeneration::class, fn ($mock) => $mock->shouldReceive('handle')->andThrow(new ConnectionException('down')));

    $this->actingAs(User::factory()->create())
        ->postJson('/generations/estimate', docsExamplePayload())
        ->assertStatus(503)
        ->assertJson(['message' => 'Pricing is temporarily unavailable.']);
});

test('the estimate endpoint requires login', function () {
    $this->postJson('/generations/estimate', docsExamplePayload())->assertUnauthorized();
});

// ---- store ---------------------------------------------------------------------------------------

test('store saves a pending generation, queues the submission and goes to the history page', function () {
    Queue::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->post('/generations', docsExamplePayload())->assertRedirect(route('generations.index'));

    $generation = Generation::sole();
    expect($generation->user_id)->toBe($user->id)
        ->and($generation->status)->toBe(GenerationStatus::Pending)
        ->and($generation->prompt)->toBe(str_repeat('a', 400))
        ->and($generation->size)->toBe('1536x1024')
        ->and($generation->quality)->toBe('high')
        ->and($generation->reference_images)->toBe(['https://example.com/a.png', 'https://example.com/b.png'])
        ->and($generation->estimated_min_pico)->toBe(357_781_250_000)
        ->and($generation->estimated_expected_pico)->toBe(412_562_500_000)
        ->and($generation->estimated_max_pico)->toBe(467_343_750_000)
        ->and($generation->provider_cost_nano)->toBeNull() // not known until it finishes
        ->and($generation->charged_pico)->toBeNull();

    Queue::assertPushed(SubmitGeneration::class, fn ($job) => $job->generationId === $generation->id);
});

test('defaults match pixelforge when size and quality are omitted', function () {
    Queue::fake();

    $this->actingAs(User::factory()->create())->post('/generations', ['prompt' => 'a cat'])->assertRedirect();

    expect(Generation::sole())
        ->size->toBe('1024x1024')
        ->quality->toBe('medium')
        ->reference_images->toBe([]);
});

test('store rejects input pixelforge would reject', function (array $payload, string $field) {
    Queue::fake();

    $this->actingAs(User::factory()->create())
        ->post('/generations', docsExamplePayload($payload))
        ->assertSessionHasErrors($field);

    Queue::assertNothingPushed();
    expect(Generation::count())->toBe(0);
})->with([
    'prompt too long' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
    'empty prompt' => [['prompt' => ''], 'prompt'],
    'too many images' => [['reference_images' => array_fill(0, 5, 'https://example.com/a.png')], 'reference_images'],
    'not a url' => [['reference_images' => ['not a url']], 'reference_images.0'],
    'bad size' => [['size' => '512x512'], 'size'],
    'bad quality' => [['quality' => 'ultra'], 'quality'],
]);

test('store reports a pricing outage on the prompt field and saves nothing', function () {
    Queue::fake();
    $this->mock(EstimateGeneration::class, fn ($mock) => $mock->shouldReceive('handle')->andThrow(new ConnectionException('down')));

    $this->actingAs(User::factory()->create())
        ->post('/generations', docsExamplePayload())
        ->assertSessionHasErrors('prompt');

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

// ---- history page --------------------------------------------------------------------------------

test('history shows only my generations, newest first, with exact and rounded money', function () {
    $me = User::factory()->create();

    $older = pfGeneration();
    $older->update(['user_id' => $me->id, 'created_at' => now()->subHour()]);

    $newer = pfGeneration();
    $newer->update([
        'user_id' => $me->id,
        'status' => GenerationStatus::Succeeded,
        'provider_cost_nano' => 373_875_000,
        'charged_pico' => 467_343_750_000,
        'image_url' => 'https://pixelforge.example/a.png',
        'image_url_expires_at' => now()->addHours(5),
    ]);

    pfGeneration(); // someone else's: pfGeneration() creates it under a different user

    $this->actingAs($me)
        ->get('/generations')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Generations/Index')
            ->has('generations.data', 2)
            ->where('generations.data.0.id', $newer->id)
            ->where('generations.data.0.charged', '0.467344')
            ->where('generations.data.0.charged_exact', '0.467343750000')
            ->where('generations.data.0.image_url', 'https://pixelforge.example/a.png')
            ->where('generations.data.1.id', $older->id)
            ->where('generations.data.1.charged', null));
});

test('a failed generation shows as free with its reason', function () {
    $me = User::factory()->create();
    $generation = pfGeneration();
    $generation->update([
        'user_id' => $me->id,
        'status' => GenerationStatus::Failed,
        'provider_cost_nano' => 0,
        'charged_pico' => 0,
        'error_message' => 'This prompt was rejected by the content policy.',
    ]);

    $this->actingAs($me)->get('/generations')->assertInertia(fn (Assert $page) => $page
        ->where('generations.data.0.status', 'failed')
        ->where('generations.data.0.charged', '0.000000')
        ->where('generations.data.0.error_message', 'This prompt was rejected by the content policy.'));
});

test('has_active tells the page whether to keep polling', function () {
    $me = User::factory()->create();
    $generation = pfGeneration();
    $generation->update(['user_id' => $me->id]); // pending

    $this->actingAs($me)->get('/generations')->assertInertia(fn (Assert $page) => $page->where('has_active', true));

    $generation->update(['status' => GenerationStatus::Failed, 'charged_pico' => 0]);

    $this->actingAs($me)->get('/generations')->assertInertia(fn (Assert $page) => $page->where('has_active', false));
});

test('an expired image link is not handed to the page', function () {
    $me = User::factory()->create();
    $generation = pfGeneration();
    $generation->update([
        'user_id' => $me->id,
        'status' => GenerationStatus::Succeeded,
        'image_url' => 'https://pixelforge.example/old.png',
        'image_url_expires_at' => now()->subMinute(),
    ]);

    $this->actingAs($me)->get('/generations')->assertInertia(fn (Assert $page) => $page
        ->where('generations.data.0.image_url', null)
        ->where('generations.data.0.image_expired', true));
});

// ---- access --------------------------------------------------------------------------------------

test('guests are sent to log in', function () {
    $this->get('/generations')->assertRedirect('/login');
    $this->get('/generations/create')->assertRedirect('/login');
    $this->post('/generations', docsExamplePayload())->assertRedirect('/login');
});
