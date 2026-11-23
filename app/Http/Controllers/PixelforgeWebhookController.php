<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Pixelforge\Webhooks\SignatureVerifier;
use App\Pixelforge\Webhooks\WebhookEventHandler;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PixelforgeWebhookController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, SignatureVerifier $verifier, WebhookEventHandler $handler): Response
    {
        // The signature covers the raw bytes, so verify before any JSON decoding.
        $payload = $request->getContent();

        if (! $verifier->verify($payload, $request->header('Pixelforge-Signature'), (string) config('services.pixelforge.webhook_secret'))) {
            abort(400, 'Invalid Pixelforge signature.');
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            abort(400, 'Malformed Pixelforge event.');
        }

        // Fast DB-only work, so it runs inline (well inside Pixelforge's 10s limit). Any exception becomes
        // a 500, which makes Pixelforge retry; every step is idempotent, so retries are safe.
        $handler->handle($event);

        return response()->noContent();
    }
}
