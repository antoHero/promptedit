<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\Money;
use App\Reports\SpendReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class AdminReportController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $to = isset($filters['to']) ? Carbon::createFromFormat('Y-m-d', $filters['to'], 'UTC') : Carbon::now('UTC');
        $from = isset($filters['from']) ? Carbon::createFromFormat('Y-m-d', $filters['from'], 'UTC') : $to->copy()->subDays(29);
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;

        $report = new SpendReport($from, $to, $userId);

        return Inertia::render('Admin/Report', [
            'filters' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'user_id' => $userId,
            ],
            'days' => $report->byDay()->map(fn (array $row) => ['day' => $row['day'], ...$this->present($row)])->values()->all(),
            'users' => $report->byUser()->map(fn (array $row) => [
                'user_id' => $row['user_id'], 'name' => $row['name'], 'email' => $row['email'], ...$this->present($row),
            ])->values()->all(),
            'totals' => $this->present($report->totals()),
            'user_options' => User::query()
                ->whereIn('id', Generation::query()->select('user_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'email'])
                ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
                ->all(),
        ]);
    }

    /** Provider cost is exact (matches Pixelforge's cost_usd); the other two are rounded, with exact values for a tooltip. */
    private function present(array $row): array
    {
        return [
            'succeeded' => $row['succeeded'],
            'failed' => $row['failed'],
            'credit_spend' => Money::formatPicoRounded($row['charged_pico']),
            'credit_spend_exact' => Money::formatPico($row['charged_pico']),
            'provider_cost' => Money::formatNano($row['provider_cost_nano']),
            'profit' => Money::formatPicoRounded($row['profit_pico']),
            'profit_exact' => Money::formatPico($row['profit_pico']),
        ];
    }
}
