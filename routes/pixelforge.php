<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\PixelforgeWebhookController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/generations', [GenerationController::class, 'index'])->name('generations.index');
    Route::get('/generations/create', [GenerationController::class, 'create'])->name('generations.create');
    Route::post('/generations/estimate', [GenerationController::class, 'estimate'])
        ->middleware('throttle:120,1')
        ->name('generations.estimate');
    Route::post('/generations', [GenerationController::class, 'store'])->name('generations.store');
});

Route::middleware(['auth', 'verified', 'can:view-admin-report'])->group(function () {
    Route::get('/admin/report', [AdminReportController::class, 'index'])->name('admin.report');
});

Route::post('webhooks/pixelforge', PixelforgeWebhookController::class);
