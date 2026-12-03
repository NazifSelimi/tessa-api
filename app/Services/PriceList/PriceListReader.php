<?php

namespace App\Services\PriceList;

use App\Services\ProductImport\SheetReader;
use RuntimeException;

/**
 * Turns a price list spreadsheet into rows of code, name, retail and salon price.
 * Finds the heading row by its words (Шифра / Опис / Малопродажна / Големопродажна,
 * or the English and Latin spellings), so a title and address above it are fine.
 */
class PriceListReader
{
    private const HEADINGS = [
        'code' => ['шифра', 'sifra', 'šifra', 'code', 'sku', 'код'],
        'name' => ['опис', 'назив', 'име', 'opis', 'naziv', 'name', 'product', 'производ'],
        'retail' => ['малопродажна', 'малопродажна цена', 'мпц', 'maloprodazna', 'retail', 'price', 'цена'],
        'salon' => ['големопродажна', 'големопродажна цена', 'салон', 'салонска', 'гпц', 'veleprodazna', 'golemoprodazna', 'salon', 'wholesale', 'stylist'],
    ];

    public function __construct(private SheetReader $reader) {}

    /** @return list<array{code: ?string, name: string, retail_price: ?float, salon_price: ?float}> */
    public function read(string $path, string $extension): array
    {
        $rows = $this->reader->read($path, $extension)['rows'];

        foreach (array_slice($rows, 0, 30, true) as $index => $row) {
            $columns = $this->columns($row);
            if (isset($columns['code'], $columns['name']) && (isset($columns['retail']) || isset($columns['salon']))) {
                return $this->items(array_slice($rows, $index + 1), $columns);
            }
        }

        throw new RuntimeException('No heading row found. The list needs columns for code (Шифра), name (Опис) and price (Малопродажна / Големопродажна).');
    }

    /** @return array<string, int> */
    private function columns(array $row): array
    {
        $found = [];
        // Most specific words first, so "Малопродажна цена" is retail and not a plain "цена".
        foreach (self::HEADINGS as $field => $words) {
            foreach ($row as $column => $cell) {
                $text = mb_strtolower(trim((string) $cell));
                if ($text === '' || in_array($column, $found, true)) {
                    continue;
                }
                foreach ($words as $word) {
                    if ($text === $word || str_starts_with($text, $word)) {
                        $found[$field] = $column;
                        continue 3;
                    }
                }
            }
        }

        return $found;
    }

    private function items(array $rows, array $columns): array
    {
        $items = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row[$columns['name']] ?? ''));
            $code = trim(preg_replace('/\.0+$/', '', (string) ($row[$columns['code']] ?? '')));
            $retail = $this->price($row[$columns['retail'] ?? -1] ?? null);
            $salon = $this->price($row[$columns['salon'] ?? -1] ?? null);
            if ($name === '' && $code === '') {
                continue;
            }
            if ($retail === null && $salon === null) {
                continue;
            }
            $items[] = ['code' => $code === '' ? null : $code, 'name' => $name !== '' ? $name : $code, 'retail_price' => $retail, 'salon_price' => $salon];
        }

        return $items;
    }

    private function price(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return round((float) $value, 2);
        }
        // "1.290,00" or "1 290" or "1290 ден"
        $text = preg_replace('/[^\d,.\-]/', '', (string) $value);
        if (str_contains($text, ',') && str_contains($text, '.')) {
            $text = str_replace('.', '', $text);
        }
        $text = str_replace(',', '.', $text);

        return is_numeric($text) ? round((float) $text, 2) : null;
    }
}
