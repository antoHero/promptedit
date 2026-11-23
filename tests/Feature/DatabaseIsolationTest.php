<?php

use Illuminate\Support\Facades\Http;

test('tests use the in-memory sqlite database', function () {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:')
        ->and(app()->environment())->toBe('testing');
});

test('stray http requests fail instead of reaching pixelforge', function () {
    expect(fn () => Http::get('https://pixelforge.promptedit.dev/v1/pricing'))
        ->toThrow(RuntimeException::class);
});
