<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGenerationRequest extends FormRequest
{
    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::baseRules();
    }

    /** Mirrors Pixelforge's limits, so users get an instant error instead of a failed generation. */
    public static function baseRules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['nullable', Rule::in(self::SIZES)],
            'quality' => ['nullable', Rule::in(self::QUALITIES)],
            'reference_images' => ['nullable', 'array', 'max:4'],
            'reference_images.*' => ['required', 'string', 'url:http,https', 'max:2048'],
        ];
    }

    /** Validated input with Pixelforge's defaults filled in. */
    public static function normalize(array $validated): array
    {
        return [
            'prompt' => $validated['prompt'],
            'size' => $validated['size'] ?? '1024x1024',
            'quality' => $validated['quality'] ?? 'medium',
            'reference_images' => array_values($validated['reference_images'] ?? []),
        ];
    }

    public function options(): array
    {
        return self::normalize($this->validated());
    }
}
