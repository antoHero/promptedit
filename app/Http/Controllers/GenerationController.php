<?php

namespace App\Http\Controllers;

use App\Actions\EstimateGeneration;
use App\Http\Requests\StoreGenerationRequest;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\GenerationStatus;
use App\Pixelforge\Money;
use App\Pixelforge\PricingClient;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    public function index(Request $request): Response
    {
        $userId = $request->user()->id;

        return Inertia::render('Generations/Index', [
            'generations' => Generation::query()
                ->where('user_id', $userId)
                ->latest()
                ->paginate(15)
                ->through(fn (Generation $generation) => $this->present($generation)),

            // Tells the page whether to keep polling. Checked across ALL pages, not just the visible one.
            'has_active' => Generation::query()
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'queued', 'processing'])
                ->exists(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Generations/Create', [
            'sizes' => StoreGenerationRequest::SIZES,
            'qualities' => StoreGenerationRequest::QUALITIES,
        ]);
    }

    public function store(StoreGenerationRequest $request, EstimateGeneration $estimateGeneration): RedirectResponse
    {
        $options = $request->options();

        try {
            $estimate = $estimateGeneration->handle($options);
        } catch (HttpClientException) {
            return back()->withErrors(['prompt' => 'Pricing is temporarily unavailable. Please try again.']);
        }

        // Save first, submit later: the user gets an instant response and the row exists before
        // Pixelforge can send any webhook for it.
        $generation = Generation::create([
            ...$options,
            'user_id' => $request->user()->id,
            'status' => GenerationStatus::Pending,
            'estimated_min_pico' => $estimate->chargeMinPico,
            'estimated_expected_pico' => $estimate->chargeExpectedPico,
            'estimated_max_pico' => $estimate->chargeMaxPico,
        ]);

        SubmitGeneration::dispatch($generation->id);

        return to_route('generations.index');
    }

    /** Live price for the form. Validates like `store` but saves nothing. */
    public function estimate(StoreGenerationRequest $request, EstimateGeneration $estimateGeneration): JsonResponse
    {
        try {
            $estimate = $estimateGeneration->handle($request->options());
        } catch (HttpClientException) {
            return response()->json(['message' => 'Pricing is temporarily unavailable.'], 503);
        }

        // Display strings only, so the frontend does no money maths.
        return response()->json([
            'currency' => 'USD',
            'min' => Money::formatPicoRounded($estimate->chargeMinPico),
            'expected' => Money::formatPicoRounded($estimate->chargeExpectedPico),
            'max' => Money::formatPicoRounded($estimate->chargeMaxPico),
        ]);
    }

    private function present(Generation $generation): array
    {
        $imageExpired = $generation->image_url !== null && $generation->image_url_expires_at?->isPast() === true;

        return [
            'id' => $generation->id,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_count' => count($generation->reference_images),
            'status' => $generation->status->value,
            'estimate' => [
                'min' => Money::formatPicoRounded((int) $generation->estimated_min_pico),
                'expected' => Money::formatPicoRounded((int) $generation->estimated_expected_pico),
                'max' => Money::formatPicoRounded((int) $generation->estimated_max_pico),
            ],
            // Null until finished; "0" for failed. `charged_exact` is the unrounded value, for a tooltip.
            'charged' => $generation->charged_pico === null ? null : Money::formatPicoRounded((int) $generation->charged_pico),
            'charged_exact' => $generation->charged_pico === null ? null : Money::formatPico((int) $generation->charged_pico),
            'image_url' => $imageExpired ? null : $generation->image_url,
            'image_expired' => $imageExpired,
            'error_message' => $generation->error_message,
            'created_at' => $generation->created_at->toIso8601String(),
        ];
    }
}
