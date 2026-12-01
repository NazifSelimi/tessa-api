<?php

namespace App\Support;

/**
 * Admin-written shop text in MK, SQ and EN, stored as {"mk": {...}, "shq": {...}, "en": {...}}.
 * A missing translation falls back to English, then to any language that has the text,
 * then to the plain column (texts written before translations existed).
 */
final class TranslatedText
{
    public const LOCALES = ['mk', 'shq', 'en'];

    private const ORDER = ['en', 'mk', 'shq'];

    public static function pick(?array $translations, string $field, ?string $plain = null, ?string $locale = null): ?string
    {
        $locale ??= ContentLocale::current();
        $locale = $locale === 'sq' ? 'shq' : $locale;
        foreach (array_unique([$locale, ...self::ORDER]) as $code) {
            $value = trim((string) ($translations[$code][$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return $plain;
    }

    /** Validation rules for a "translations" input carrying the given text fields (field => max length). */
    public static function rules(array $fields): array
    {
        $rules = ['translations' => ['nullable', 'array']];
        foreach (self::LOCALES as $locale) {
            $rules["translations.$locale"] = ['nullable', 'array'];
            foreach ($fields as $field => $max) {
                $rules["translations.$locale.$field"] = ['nullable', 'string', "max:$max"];
            }
        }

        return $rules;
    }

    /**
     * Keep only the known languages/fields with text, and fill the plain columns with the
     * English (or first filled) text so carts, invoices and admin lists still have one.
     *
     * @return array<string, mixed> $data with clean translations and plain columns
     */
    public static function apply(array $data, array $fields): array
    {
        if (! array_key_exists('translations', $data)) {
            return $data;
        }
        $clean = [];
        foreach (self::LOCALES as $locale) {
            foreach ($fields as $field) {
                $value = trim((string) ($data['translations'][$locale][$field] ?? ''));
                if ($value !== '') {
                    $clean[$locale][$field] = $value;
                }
            }
        }
        $data['translations'] = $clean ?: null;
        foreach ($fields as $field) {
            $data[$field] = self::pick($clean, $field, $data[$field] ?? null, 'en');
        }

        return $data;
    }
}
