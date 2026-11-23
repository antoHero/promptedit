<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        $isSafe = $connection === 'sqlite' && $database === ':memory:'
            || str_ends_with($database, '_testing'); // allows an optional dedicated test DB, see below

        if (! $this->app->environment('testing') || ! $isSafe) {
            throw new RuntimeException(
                "Refusing to run tests against [{$connection}:{$database}] in [{$this->app->environment()}]. "
                .'Run `php artisan config:clear` and check phpunit.xml.'
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Any HTTP call that isn't explicitly faked fails the test instead of reaching Pixelforge.
        Http::preventStrayRequests();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
