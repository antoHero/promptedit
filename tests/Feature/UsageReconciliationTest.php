<?php

use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\UsageReconciliation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.api_key' => 'pf_test_fake',
    ]);
});

/** The docs' GET /v1/usage example, verbatim. */
function pfDocsUsageReport(): array
{
    $zeros = ['generations' => 0, 'input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'cost_usd' => '0.000000000'];

    return [
        'object' => 'usage', 'start_date' => '2026-11-01', 'end_date' => '2026-11-02',
        'data' => [
            ['date' => '2026-11-01', 'generations' => 3, 'input_text_tokens' => 41, 'input_image_tokens' => 0,
                'output_tokens' => 3300, 'reasoning_tokens' => 2950, 'cost_usd' => '0.169080000'],
            ['date' => '2026-11-02', ...$zeros],
        ],
        'total' => [],
    ];
}

function pfCompareDocsRange(): array
{
    return app(UsageReconciliation::class)->compare(Carbon::parse('2026-11-01', 'UTC'), Carbon::parse('2026-11-02', 'UTC'));
}

test('our records match the docs usage example to the last digit', function () {
    pfSeedDocsUsageDay(User::factory()->create());
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(pfDocsUsageReport())]);

    $result = pfCompareDocsRange();

    Http::assertSent(fn (Request $r) => $r['start_date'] === '2026-11-01'
        && $r['end_date'] === '2026-11-02'
        && $r->hasHeader('Authorization', 'Bearer pf_test_fake'));

    expect($result['matches'])->toBeTrue()
        ->and($result['rows'])->toHaveCount(2)
        ->and($result['rows'][0])->toMatchArray(['date' => '2026-11-01', 'difference_nano' => 0, 'tokens_match' => true, 'match' => true])
        ->and($result['rows'][1]['match'])->toBeTrue(); // the empty day matches too
});

test('a generation we are missing shows up as a negative difference', function () {
    pfSeedDocsUsageDay(User::factory()->create());
    Generation::where('provider_id', 'gen_docs_2')->delete();
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(pfDocsUsageReport())]);

    $result = pfCompareDocsRange();

    expect($result['matches'])->toBeFalse()
        ->and($result['rows'][0]['match'])->toBeFalse()
        ->and($result['rows'][0]['difference_nano'])->toBeLessThan(0)
        ->and($result['rows'][0]['tokens_match'])->toBeFalse();
});

test('a day Pixelforge billed that we have nothing for is a mismatch', function () {
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(pfDocsUsageReport())]);

    $result = pfCompareDocsRange();

    expect($result['matches'])->toBeFalse()
        ->and($result['rows'][0]['our_cost_nano'])->toBe(0)
        ->and($result['rows'][0]['their_cost_nano'])->toBe(169_080_000);
});

test('an error from pixelforge is reported rather than treated as a match', function () {
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(['error' => ['code' => 'invalid_api_key']], 401)]);

    pfCompareDocsRange();
})->throws(RuntimeException::class);

test('the command exits 0 when everything matches and 1 when it does not', function () {
    Http::fake(['pixelforge.test/v1/usage*' => Http::response(pfDocsUsageReport())]);

    $this->artisan('pixelforge:usage-check', ['--from' => '2026-11-01', '--to' => '2026-11-02'])->assertExitCode(1); // nothing recorded yet

    pfSeedDocsUsageDay(User::factory()->create());

    $this->artisan('pixelforge:usage-check', ['--from' => '2026-11-01', '--to' => '2026-11-02'])
        ->expectsOutputToContain('All days match')
        ->assertExitCode(0);
});

test('the command refuses ranges longer than pixelforge allows', function () {
    Http::fake();

    $this->artisan('pixelforge:usage-check', ['--from' => '2026-01-01', '--to' => '2026-11-02'])->assertExitCode(2);

    Http::assertNothingSent();
});
