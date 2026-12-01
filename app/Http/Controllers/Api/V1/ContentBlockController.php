<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ContentBlock;
use App\Support\ApiResponse;
use App\Support\TranslatedText;
use Illuminate\Http\Request;

class ContentBlockController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['page' => ['nullable', 'string', 'max:80']]);

        $blocks = ContentBlock::query()
            ->where('is_published', true)
            ->when($data['page'] ?? null, fn ($query, string $page) => $query->where('page', $page))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (ContentBlock $block) => $this->payload($block));

        return ApiResponse::ok($blocks);
    }

    /** @return array<string, mixed> */
    protected function payload(ContentBlock $block, bool $localize = true): array
    {
        // Admin gets the text as saved (to edit it); the shop gets the shopper's language.
        $t = fn (string $field, ?string $plain) => $localize ? TranslatedText::pick($block->translations, $field, $plain) : $plain;

        return [
            'id' => (string) $block->id,
            'key' => $block->key,
            'page' => $block->page,
            'section' => $block->section,
            'kind' => $block->kind,
            // Text in the shopper's language (empty -> English -> any written one).
            'eyebrow' => $t('eyebrow', $block->eyebrow),
            'title' => $t('title', $block->title),
            'body' => $t('body', $block->body),
            'imageUrl' => $block->image_url,
            'actionLabel' => $t('action_label', $block->action_label),
            'actionUrl' => $block->action_url,
            'items' => $localize ? array_map(fn ($item) => is_array($item) ? self::localItem($item) : $item, $block->items ?? []) : ($block->items ?? []),
            'translations' => $block->translations ?: null,
            'isPublished' => $block->is_published,
            'sortOrder' => $block->sort_order,
            'updatedAt' => $block->updated_at?->toISOString(),
        ];
    }

    /** A card keeps its "translations" (for the admin editor) and shows title/body/button in the shopper's language. */
    private static function localItem(array $item): array
    {
        $translations = is_array($item['translations'] ?? null) ? $item['translations'] : null;
        foreach (['title', 'body', 'actionLabel'] as $field) {
            $value = TranslatedText::pick($translations, $field, $item[$field] ?? null);
            if ($value !== null) {
                $item[$field] = $value;
            }
        }

        return $item;
    }
}
