<?php

use App\Pixelforge\Webhooks\SignatureVerifier;

function sigHeader(string $body, int $t, string $secret): string
{
    return "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", $secret);
}

function sigVerify(?string $header, string $body = '{"id":"evt_1"}', string $secret = 'whsec_test'): bool
{
    return (new SignatureVerifier)->verify($body, $header, $secret, 1_762_265_009);
}

test('accepts a valid signature', function () {
    expect(sigVerify(sigHeader('{"id":"evt_1"}', 1_762_265_009, 'whsec_test')))->toBeTrue();
});

test('rejects a tampered body', function () {
    $header = sigHeader('{"id":"evt_1"}', 1_762_265_009, 'whsec_test');

    expect(sigVerify($header, '{"id":"evt_2"}'))->toBeFalse();
});

test('rejects the wrong secret', function () {
    expect(sigVerify(sigHeader('{"id":"evt_1"}', 1_762_265_009, 'whsec_other')))->toBeFalse();
});

test('fails closed when the configured secret is empty', function () {
    expect(sigVerify(sigHeader('{"id":"evt_1"}', 1_762_265_009, ''), secret: ''))->toBeFalse();
});

test('enforces the 300 second tolerance window', function (int $offset, bool $valid) {
    $header = sigHeader('{"id":"evt_1"}', 1_762_265_009 + $offset, 'whsec_test');

    expect(sigVerify($header))->toBe($valid);
})->with([
    'exactly at the edge' => [-300, true],
    'too old' => [-301, false],
    'too far in the future' => [301, false],
]);

test('rejects a timestamp swapped after signing', function () {
    $forged = preg_replace('/t=\d+/', 't=1762265009', sigHeader('{"id":"evt_1"}', 1_762_265_000, 'whsec_test'));

    expect(sigVerify($forged))->toBeFalse();
});

test('rejects missing or malformed headers', function (?string $header) {
    expect(sigVerify($header))->toBeFalse();
})->with([null, '', 'garbage', 't=abc,v1=deadbeef', 't=1762265009', 'v1=deadbeef']);

test('accepts when any one of several v1 signatures matches', function () {
    $valid = hash_hmac('sha256', '1762265009.{"id":"evt_1"}', 'whsec_test');

    expect(sigVerify("t=1762265009,v1=0000,v1={$valid}"))->toBeTrue();
});
