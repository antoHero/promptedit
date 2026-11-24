<?php

use App\Models\User;
use App\Reports\SpendReport;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

const REPORT_RANGE = ['from' => '2026-10-30', 'to' => '2026-11-03'];

function pfAdmin(): User
{
    return User::factory()->create(['is_admin' => true]);
}

function pfReportUrl(array $extra = []): string
{
    return '/admin/report?'.http_build_query([...REPORT_RANGE, ...$extra]);
}

test('only admins can open the report', function () {
    $this->get('/admin/report')->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertOk()->assertInertia(fn (Assert $page) => $page->component('Admin/Report'));
});

test('one generation is reported with exact cost, charge and profit', function () {
    pfFinish(User::factory()->create(), 'gen_1', '2026-11-01T10:00:00Z');

    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('days', 1)
        ->where('days.0.day', '2026-11-01')
        ->where('days.0.succeeded', 1)
        ->where('days.0.provider_cost', '0.305510000')
        ->where('days.0.credit_spend_exact', '0.381887500000') // cost * 1.25
        ->where('days.0.profit_exact', '0.076377500000')
        ->where('days.0.profit', '0.076378')
        ->where('totals.provider_cost', '0.305510000'));
});

test('three generations reproduce the docs usage report day exactly', function () {
    pfSeedDocsUsageDay(User::factory()->create());

    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('days', 1)
        ->where('days.0.day', '2026-11-01')
        ->where('days.0.succeeded', 3)
        ->where('days.0.provider_cost', '0.169080000')
        ->where('totals.provider_cost', '0.169080000'));
});

test('a generation belongs to the UTC day it completed, down to the second', function () {
    $user = User::factory()->create();
    pfFinish($user, 'gen_a', '2026-11-01T23:59:59Z');
    pfFinish($user, 'gen_b', '2026-11-02T00:00:00Z');

    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('days', 2)
        ->where('days.0.day', '2026-11-02') // newest first
        ->where('days.1.day', '2026-11-01'));
});

test('failures are counted but cost nothing, and unfinished generations are left out', function () {
    $user = User::factory()->create();
    pfFail($user, 'gen_f', '2026-11-01T10:00:00Z');
    pfGeneration(); // still pending: no completion date

    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('days', 1)
        ->where('days.0.succeeded', 0)
        ->where('days.0.failed', 1)
        ->where('days.0.credit_spend_exact', '0.000000000000')
        ->where('days.0.provider_cost', '0.000000000'));
});

test('the date range is inclusive and excludes everything outside it', function () {
    $user = User::factory()->create();
    pfFinish($user, 'gen_in_first', '2026-10-30T00:00:00Z');
    pfFinish($user, 'gen_in_last', '2026-11-03T23:59:59Z');
    pfFinish($user, 'gen_before', '2026-10-29T23:59:59Z');
    pfFinish($user, 'gen_after', '2026-11-04T00:00:00Z');

    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('days', 2)
        ->where('totals.succeeded', 2));
});

test('users are listed by spend and the user filter narrows both tables', function () {
    $big = User::factory()->create(['email' => 'big@example.com']);
    $small = User::factory()->create(['email' => 'small@example.com']);
    pfFinish($big, 'gen_1', '2026-11-01T10:00:00Z');
    pfFinish($big, 'gen_2', '2026-11-02T10:00:00Z');
    pfFinish($small, 'gen_3', '2026-11-02T11:00:00Z');

    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('users', 2)
        ->where('users.0.email', 'big@example.com')
        ->where('users.0.succeeded', 2)
        ->where('users.1.email', 'small@example.com')
        ->where('totals.succeeded', 3));

    $this->actingAs(pfAdmin())->get(pfReportUrl(['user_id' => $small->id]))->assertInertia(fn (Assert $page) => $page
        ->has('users', 1)
        ->where('users.0.email', 'small@example.com')
        ->has('days', 1)
        ->where('totals.succeeded', 1));
});

test('an empty range reports zeros instead of failing', function () {
    $this->actingAs(pfAdmin())->get(pfReportUrl())->assertInertia(fn (Assert $page) => $page
        ->has('days', 0)
        ->has('users', 0)
        ->where('totals.provider_cost', '0.000000000')
        ->where('totals.succeeded', 0));
});

test('bad filters are rejected', function (array $query, string $field) {
    $this->actingAs(pfAdmin())->get('/admin/report?'.http_build_query($query))->assertSessionHasErrors($field);
})->with([
    'not a date' => [['from' => 'yesterday'], 'from'],
    'end before start' => [['from' => '2026-11-03', 'to' => '2026-11-01'], 'to'],
    'unknown user' => [['user_id' => 999999], 'user_id'],
]);

test('the report refuses to group days if the app is not on UTC', function () {
    config(['app.timezone' => 'America/New_York']);

    new SpendReport(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-02'));
})->throws(RuntimeException::class);
