<?php

declare(strict_types=1);

namespace App\Pixelforge\Webhooks;

/**
 * Verifies the `Pixelforge-Signature` header: `t=<unix timestamp>,v1=<hex hmac-sha256>`,
 * where the HMAC covers "<timestamp>.<raw body>" and is keyed with the API key's `whsec_` secret.
 */
final class SignatureVerifier
{
    public function __construct(private readonly int $toleranceSeconds = 300) {}

    public function verify(string $rawBody, ?string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || $header === null || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        // Reject replays of old (or far-future) deliveries.
        if (abs(($now ?? time()) - $timestamp) > $this->toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);

        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
