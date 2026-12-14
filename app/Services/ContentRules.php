<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BlockType;
use App\Enums\ContentStatus;
use Closure;
use Illuminate\Validation\Rule;

final class ContentRules
{
    public const array TITLE = ['string', 'min:3', 'max:255'];

    public const array SLUG = ['string', 'min:3', 'max:255', 'regex:/^[a-z0-9-]+$/'];

    public const array DESCRIPTION = ['nullable', 'string', 'max:160'];

    public const array RESERVED_PAGE_SLUGS = [
        'admin', 'account', 'booking', 'build', 'cart', 'checkout', 'forgot-password', 'img', 'livewire', 'login',
        'logout', 'mcp', 'register', 'reset-password', 'storage', 'stripe', 'two-factor-challenge', 'verify-email',
    ];

    /**
     * @param  list<string>  $activeLocales
     * @return array<string, list<mixed>>
     */
    public static function publication(ContentStatus $status, array $activeLocales): array
    {
        return [
            'status' => ['required', Rule::enum(ContentStatus::class)],
            'published_at' => $status === ContentStatus::SCHEDULED ? ['required', 'date', 'after:now'] : ['nullable', 'date'],
            'publishedLocales' => ['array'],
            'publishedLocales.*' => ['string', Rule::in($activeLocales)],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function blocks(): array
    {
        return [
            'blocks' => ['array'],
            'blocks.*.type' => ['required', 'string', Rule::in(BlockType::values())],
            'blocks.*.content' => ['array'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function categories(): array
    {
        return [
            'categories' => ['array'],
            'categories.*' => ['integer', Rule::exists('categories', 'id')],
        ];
    }

    /**
     * @param  list<string>  $backgroundImage
     * @return array<string, list<string|Closure>>
     */
    public static function layout(array $backgroundImage): array
    {
        return [
            'layout' => ['sometimes', 'array'],
            'layout.hideHeader' => ['boolean'],
            'layout.hideFooter' => ['boolean'],
            'layout.backgroundFixed' => ['boolean'],
            'layout.backgroundColor' => ['nullable', 'string', 'max:30'],
            'layout.backgroundImage' => $backgroundImage,
            'layout.customCss' => ['nullable', 'string', 'max:50000'],
            'layout.structuredData' => ['nullable', 'string', 'max:'.StructuredData::MAX_LENGTH, self::structuredData(...)],
            'layout.sidebar' => ['sometimes', 'array'],
            'layout.sidebar.menus' => ['array'],
            'layout.sidebar.menus.*' => ['string', 'max:255'],
        ];
    }

    public static function structuredData(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && StructuredData::nodes($value) === null) {
            $fail(__('Enter JSON-LD: an object with an "@type", or a list of them.'));
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public static function mediaItems(string $field): array
    {
        return [
            $field => ['array'],
            "{$field}.*" => ['array'],
            "{$field}.*.*" => ['array'],
            "{$field}.*.*.id" => ['required', 'integer', 'exists:media,id'],
            "{$field}.*.*.metadata" => ['nullable', 'array'],
            "{$field}.*.*.metadata.caption" => ['nullable', 'string', 'max:500'],
            "{$field}.*.*.metadata.alt" => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function mediaItemMessages(string $field, string $label): array
    {
        return [
            "{$field}.*.*.id.required" => (string) __('Choose the :label again.', ['label' => $label]),
            "{$field}.*.*.id.exists" => (string) __('The selected :label is no longer available.', ['label' => $label]),
            "{$field}.*.*.metadata.caption.max" => (string) __('Keep the caption under :max characters.'),
            "{$field}.*.*.metadata.alt.max" => (string) __('Keep the alt text under :max characters.'),
        ];
    }
}
