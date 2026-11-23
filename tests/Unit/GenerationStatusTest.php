<?php

use App\Pixelforge\GenerationStatus as S;

test('only succeeded and failed are final', function () {
    expect(S::Pending->isFinal())->toBeFalse()
        ->and(S::Queued->isFinal())->toBeFalse()
        ->and(S::Processing->isFinal())->toBeFalse()
        ->and(S::Succeeded->isFinal())->toBeTrue()
        ->and(S::Failed->isFinal())->toBeTrue();
});

test('ranks only move forward, and the final states tie', function () {
    expect(S::Pending->rank())->toBeLessThan(S::Queued->rank())
        ->and(S::Queued->rank())->toBeLessThan(S::Processing->rank())
        ->and(S::Processing->rank())->toBeLessThan(S::Succeeded->rank())
        ->and(S::Failed->rank())->toBe(S::Succeeded->rank()); // neither can overwrite the other
});
