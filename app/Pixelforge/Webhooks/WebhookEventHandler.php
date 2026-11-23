<?php

declare(strict_types=1);

namespace App\Pixelforge\Webhooks;

use App\Pixelforge\GenerationUpdater;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Records each event once and applies it. Delivery is at-least-once, so the same event id can
 * arrive any number of times, concurrently or not.
 */
class WebhookEventHandler
{
    public const STATUS_EVENTS = ['generation.processing', 'generation.succeeded', 'generation.failed'];

    public function __construct(private readonly GenerationUpdater $updater) {}

    /**
     * @param  array<string, mixed>  $event
     * @return 'processed'|'duplicate'|'ignored'
     */
    public function handle(array $event): string
    {
        // Recording the event and applying it share ONE transaction. If applying fails, the event row
        // rolls back too, so Pixelforge's retry is processed instead of being dropped as a "duplicate".
        return DB::transaction(function () use ($event): string {
            $inserted = DB::table('webhook_events')->insertOrIgnore([
                'event_id' => $event['id'],
                'type' => $event['type'],
                'payload' => json_encode($event),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // 0 rows: that event id is already recorded (a concurrent duplicate waits on the unique index, then lands here).
            if ($inserted === 0) {
                return 'duplicate';
            }

            $result = 'ignored'; // e.g. `ping`, or an event type we don't know yet

            if (in_array($event['type'], self::STATUS_EVENTS, true)) {
                $generation = $event['data']['object'] ?? null;

                if (! is_array($generation)) {
                    throw new InvalidArgumentException('Event has no data.object generation.');
                }

                $this->updater->apply($generation);
                $result = 'processed';
            }

            DB::table('webhook_events')->where('event_id', $event['id'])->update(['processed_at' => now()]);

            return $result;
        });
    }
}
