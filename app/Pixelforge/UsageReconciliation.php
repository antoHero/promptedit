<?php

declare(strict_types=1);

namespace App\Pixelforge;

use App\Reports\SpendReport;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Compares our recorded provider costs and token counts, day by day, with Pixelforge's GET /v1/usage.
 * That report only covers generations created with the API key this environment uses, which matches
 * this environment's database (one key and one database per environment).
 */
class UsageReconciliation
{
    private const TOKEN_KEYS = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    public function __construct(private readonly PixelforgeClient $client) {}

    /**
     * @return array{rows: list<array<string, mixed>>, matches: bool}
     *
     * @throws RuntimeException When Pixelforge can't be asked.
     */
    public function compare(Carbon $from, Carbon $to): array
    {
        $response = $this->client->usage($from->toDateString(), $to->toDateString());

        if (! $response->successful()) {
            throw new RuntimeException("Pixelforge answered {$response->status()} for the usage report.");
        }

        $theirs = collect($response->json('data', []))->keyBy('date');
        $ours = (new SpendReport($from, $to))->byDay()->keyBy('day');

        $rows = $theirs->keys()->merge($ours->keys())->unique()->sort()->values()->map(function (string $date) use ($theirs, $ours) {
            $their = $theirs->get($date, []);
            $our = $ours->get($date, []);

            $ourCost = (int) ($our['provider_cost_nano'] ?? 0);
            $theirCost = Money::parseNano((string) ($their['cost_usd'] ?? '0'));
            $tokensMatch = collect(self::TOKEN_KEYS)->every(fn (string $key) => (int) ($our[$key] ?? 0) === (int) ($their[$key] ?? 0));

            return [
                'date' => $date,
                'our_cost_nano' => $ourCost,
                'their_cost_nano' => $theirCost,
                'difference_nano' => $ourCost - $theirCost,
                'tokens_match' => $tokensMatch,
                // Informational only: we don't know whether Pixelforge counts failed generations here.
                'our_generations' => (int) ($our['succeeded'] ?? 0),
                'their_generations' => (int) ($their['generations'] ?? 0),
                'match' => $ourCost === $theirCost && $tokensMatch,
            ];
        })->all();

        return ['rows' => $rows, 'matches' => collect($rows)->every(fn (array $row) => $row['match'])];
    }
}
