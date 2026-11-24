<?php

declare(strict_types=1);

namespace App\Reports;

use App\Models\Generation;
use App\Pixelforge\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Credit spend, provider cost and profit for completed generations, by UTC day and by user.
 *
 * Days follow Pixelforge's own rule for GET /v1/usage: a generation belongs to the UTC day it COMPLETED.
 * All sums are integers (provider cost in nanodollars, charges in picodollars), so nothing is rounded here.
 */
class SpendReport
{
    private const INTEGER_COLUMNS = [
        'succeeded', 'failed', 'charged_pico', 'provider_cost_nano',
        'input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens',
    ];

    private readonly Carbon $start;

    private readonly Carbon $endExclusive;

    public function __construct(Carbon $from, Carbon $to, private readonly ?int $userId = null)
    {
        // DATE(completed_at) is only a UTC day if timestamps are stored in UTC. Fail loudly rather than
        // put a cost on the wrong day.
        if (config('app.timezone') !== 'UTC') {
            throw new RuntimeException('The spend report groups by UTC day and needs app.timezone to be UTC.');
        }

        $this->start = $from->copy()->utc()->startOfDay();
        $this->endExclusive = $to->copy()->utc()->addDay()->startOfDay();
    }

    /** One row per UTC day that had completed generations, newest first. @return Collection<int, array<string, mixed>> */
    public function byDay(): Collection
    {
        return $this->base()
            ->selectRaw('DATE(generations.completed_at) AS day, '.self::sums())
            ->groupByRaw('DATE(generations.completed_at)')
            ->orderByRaw('DATE(generations.completed_at) DESC')
            ->get()
            ->map(fn (object $row) => $this->normalise($row));
    }

    /** One row per user, highest spend first. @return Collection<int, array<string, mixed>> */
    public function byUser(): Collection
    {
        return $this->base()
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->selectRaw('users.id AS user_id, users.name AS name, users.email AS email, '.self::sums())
            ->groupBy('users.id', 'users.name', 'users.email')
            ->orderByRaw('SUM(generations.charged_pico) DESC')
            ->orderBy('users.name')
            ->get()
            ->map(fn (object $row) => $this->normalise($row));
    }

    /** @return array<string, mixed> */
    public function totals(): array
    {
        return $this->normalise($this->base()->selectRaw(self::sums())->first() ?? (object) []);
    }

    private function base()
    {
        return Generation::query()
            ->whereIn('generations.status', ['succeeded', 'failed'])
            ->where('generations.completed_at', '>=', $this->start)
            ->where('generations.completed_at', '<', $this->endExclusive)
            ->when($this->userId, fn (Builder $query, int $id) => $query->where('generations.user_id', $id))
            ->toBase();
    }

    private static function sums(): string
    {
        return implode(', ', [
            "SUM(CASE WHEN generations.status = 'succeeded' THEN 1 ELSE 0 END) AS succeeded",
            "SUM(CASE WHEN generations.status = 'failed' THEN 1 ELSE 0 END) AS failed",
            'COALESCE(SUM(generations.charged_pico), 0) AS charged_pico',
            'COALESCE(SUM(generations.provider_cost_nano), 0) AS provider_cost_nano',
            'COALESCE(SUM(generations.input_text_tokens), 0) AS input_text_tokens',
            'COALESCE(SUM(generations.input_image_tokens), 0) AS input_image_tokens',
            'COALESCE(SUM(generations.output_tokens), 0) AS output_tokens',
            'COALESCE(SUM(generations.reasoning_tokens), 0) AS reasoning_tokens',
        ]);
    }

    /** SUM() comes back as a string on some databases; make every figure an int and derive profit exactly. */
    private function normalise(object $row): array
    {
        $data = (array) $row;

        foreach (self::INTEGER_COLUMNS as $column) {
            $data[$column] = (int) ($data[$column] ?? 0);
        }

        // charge (picodollars) minus cost (nanodollars converted to picodollars): exact integer maths.
        $data['profit_pico'] = $data['charged_pico'] - $data['provider_cost_nano'] * Money::PICO_PER_NANO;

        return $data;
    }
}
