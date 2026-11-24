<?php

use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/** Finishes a new generation for $owner through the real updater, the same path webhooks use. */
function pfFinish(User $owner, string $providerId, string $completedAt, ?array $usage = null): Generation
{
    $generation = pfGeneration();
    $generation->update(['user_id' => $owner->id]);

    app(GenerationUpdater::class)->apply(pfRemote($generation, [
        'id' => $providerId, 'completed_at' => $completedAt, 'usage' => $usage ?? pfUsage(),
    ]));

    return $generation->fresh();
}

function pfFail(User $owner, string $providerId, string $completedAt): Generation
{
    $generation = pfGeneration();
    $generation->update(['user_id' => $owner->id]);

    app(GenerationUpdater::class)->apply(pfRemote($generation, [
        'id' => $providerId, 'status' => 'failed', 'usage' => null, 'image_url' => null, 'completed_at' => $completedAt,
        'error' => ['code' => 'internal_error', 'message' => 'Something went wrong on our side.'],
    ]));

    return $generation->fresh();
}

/** Three generations on 2026-11-01 whose tokens add up to the docs' /v1/usage example day (cost 0.169080000). */
function pfSeedDocsUsageDay(User $owner): void
{
    $usages = [
        ['input_text_tokens' => 10, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 1000, 'total_tokens' => 2110],
        ['input_text_tokens' => 15, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 950, 'total_tokens' => 2065],
        ['input_text_tokens' => 16, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 1000, 'total_tokens' => 2116],
    ];

    foreach ($usages as $i => $usage) {
        pfFinish($owner, "gen_docs_{$i}", '2026-11-01T1'.$i.':00:00Z', $usage);
    }
}
