<?php

use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\GenerationStatus;
use App\Pixelforge\UsageAudit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const AUDIT_DAY = '2026-11-23';

beforeEach(function () {
    config([
        'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
        'services.pixelforge.api_key' => 'pf_test_fake',
    ]);
});

function pfAudit(array $remotes, int $maxPages = 20): array
{
    Http::fake(['pixelforge.test/v1/generations*' => Http::response([
        'object' => 'list', 'data' => $remotes, 'has_more' => false, 'next_cursor' => null,
    ])]);

    return app(UsageAudit::class)->audit(Carbon::parse(AUDIT_DAY, 'UTC'), $maxPages);
}

/** A succeeded Pixelforge generation completed on the audited day (costs 0.305510000 USD). */
function pfBilledRemote($generation, array $overrides = []): array
{
    return pfRemote($generation, array_merge([
        'created_at' => '2026-11-23T09:59:00Z',
        'completed_at' => '2026-11-23T10:00:00Z',
    ], $overrides));
}

test('a day where everything is recorded correctly has no findings', function () {
    $generation = pfFinish(User::factory()->create(), 'gen_ok', '2026-11-23T10:00:00Z');

    $result = pfAudit([pfBilledRemote($generation, ['id' => 'gen_ok'])]);

    expect($result['findings'])->toBe([])
        ->and($result['billed'])->toBe(1)
        ->and($result['expected_total_nano'])->toBe(305_510_000)
        ->and($result['scan_complete'])->toBeTrue();
});

test('a generation we have no row for is reported as missing locally', function () {
    $unrelated = pfGeneration(); // exists locally, but is not linked to the remote one below

    $result = pfAudit([pfBilledRemote($unrelated, ['id' => 'gen_ghost', 'metadata' => []])]);

    expect($result['findings'])->toHaveCount(1)
        ->and($result['findings'][0])->toMatchArray([
            'type' => UsageAudit::MISSING_LOCALLY,
            'provider_id' => 'gen_ghost',
            'local_id' => null,
            'expected_cost_nano' => 305_510_000,
        ]);
});

test('a generation stuck before finishing is reported as not recorded', function () {
    $generation = pfGeneration();
    $generation->update(['status' => GenerationStatus::Processing, 'provider_id' => 'gen_stuck']);

    $result = pfAudit([pfBilledRemote($generation, ['id' => 'gen_stuck'])]);

    expect($result['findings'][0])->toMatchArray([
        'type' => UsageAudit::NOT_RECORDED,
        'local_id' => $generation->id,
        'local_status' => 'processing',
    ]);
});

test('a generation failed locally on a timeout is found through its metadata', function () {
    $generation = pfGeneration();
    $generation->update(['status' => GenerationStatus::Failed, 'error_code' => 'submission_timeout']); // no provider id

    $result = pfAudit([pfBilledRemote($generation, ['id' => 'gen_orphan'])]);

    expect($result['findings'][0])->toMatchArray(['type' => UsageAudit::NOT_RECORDED, 'local_status' => 'failed']);
});

test('a generation recorded at the wrong cost is reported', function () {
    $generation = pfFinish(User::factory()->create(), 'gen_wrong', '2026-11-23T10:00:00Z');
    $generation->update(['provider_cost_nano' => 1]);

    $result = pfAudit([pfBilledRemote($generation, ['id' => 'gen_wrong'])]);

    expect($result['findings'][0])->toMatchArray([
        'type' => UsageAudit::COST_DIFFERS,
        'expected_cost_nano' => 305_510_000,
        'local_cost_nano' => 1,
    ]);
});

test('only generations billed on that UTC day are audited', function () {
    $generation = pfGeneration();

    $result = pfAudit([
        pfBilledRemote($generation, ['id' => 'gen_early', 'metadata' => [], 'completed_at' => '2026-11-22T23:59:59Z']),
        pfBilledRemote($generation, ['id' => 'gen_late', 'metadata' => [], 'completed_at' => '2026-11-24T00:00:00Z']),
        pfBilledRemote($generation, ['id' => 'gen_failed', 'metadata' => [], 'status' => 'failed', 'usage' => null]), // free
    ]);

    expect($result['billed'])->toBe(0)
        ->and($result['findings'])->toBe([]);
});

test('a scan cut short by the page limit says so', function () {
    $generation = pfGeneration();
    Http::fake(['pixelforge.test/v1/generations*' => Http::response([
        'object' => 'list', 'data' => [pfBilledRemote($generation, ['metadata' => []])], 'has_more' => true, 'next_cursor' => 'more',
    ])]);

    $result = app(UsageAudit::class)->audit(Carbon::parse(AUDIT_DAY, 'UTC'), maxPages: 1);

    expect($result['scan_complete'])->toBeFalse();
});

test('the command exits 1 and explains when something is missing', function () {
    $generation = pfGeneration();
    Http::fake(['pixelforge.test/v1/generations*' => Http::response([
        'object' => 'list', 'data' => [pfBilledRemote($generation, ['id' => 'gen_ghost', 'metadata' => []])], 'has_more' => false, 'next_cursor' => null,
    ])]);

    $this->artisan('pixelforge:audit', ['date' => AUDIT_DAY])
        ->expectsOutputToContain('missing_locally')
        ->assertExitCode(1);
});
