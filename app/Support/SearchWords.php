<?php

namespace App\Support;

/**
 * Turns what a shopper types into words the catalogue uses.
 *
 * Product and category names are stored in English, but shoppers search in
 * Macedonian ("шампон", "sampon"), Albanian ("maskë") and with plurals
 * ("masks"). Each typed word becomes a list of texts, any of which may match.
 */
final class SearchWords
{
    private const MAX_WORDS = 6;

    /** Longest ending a stem may be followed by ("mask" + "ata"). */
    private const MAX_ENDING = 4;

    /** Only skipped when the search has other words. */
    private const FILLER_WORDS = ['za', 'vo', 'i', 'e', 'ne', 'od', 'so', 'na', 'per', 'me', 'nga', 'te', 'dhe', 'the', 'for', 'and', 'with', 'of'];

    private const HAIR_WORDS = ['hair', 'kosa', 'kosata', 'floke', 'flok', 'flokesh', 'flokeve', 'floket'];

    private const COLOUR = ['color', 'colour'];

    /**
     * Start of a folded word (see fold()) => catalogue words. The longest
     * matching start wins, so "rusilo" is bleach and "rusa" is blonde.
     */
    private const STEMS = [
        // Kinds of product
        'sampo' => ['shampoo'],
        'mask' => ['mask'],
        'boja' => self::COLOUR, 'boi' => self::COLOUR, 'farb' => self::COLOUR,
        'ngjyr' => self::COLOUR, 'colour' => self::COLOUR, 'color' => self::COLOUR,
        'balsam' => ['conditioner'], 'regenerator' => ['conditioner'], 'kondicioner' => ['conditioner'],
        'sprej' => ['spray'],
        'losion' => ['lotion'], 'locion' => ['lotion'],
        'ulje' => ['oil'], 'masl' => ['oil'], 'vaj' => ['oil'],
        'hidrogen' => ['peroxide', 'activator'], 'peroksid' => ['peroxide', 'activator'], 'oksid' => ['peroxide', 'activator'],
        'aktivator' => ['activator'], 'aktivizue' => ['activator'],
        'rusil' => ['bleach', 'lightener'], 'odbojuv' => ['bleach', 'lightener'], 'belil' => ['bleach', 'lightener'],
        'blans' => ['bleach', 'lightener'], 'zbardh' => ['bleach', 'lightener'],
        'stilizir' => ['styling'], 'stilim' => ['styling'],
        'pena' => ['foam', 'mousse'], 'skum' => ['foam', 'mousse'],
        'krem' => ['cream'],
        'komplet' => ['set'], 'setov' => ['set'], 'sete' => ['set'],
        'filer' => ['filler'],
        'heqes' => ['de color'],
        'drug' => ['other'], 'tjera' => ['other'],
        'tonir' => ['toner'],
        'cetk' => ['brush'], 'furc' => ['brush'],
        // Ingredients
        'makadami' => ['macadamia'], 'kolagen' => ['collagen'],
        // Hair needs
        'kadrav' => ['curl'], 'lokn' => ['curl'], 'kacurel' => ['curl'],
        'ostet' => ['restructuring', 'nutri', 'keratin'], 'demtuar' => ['restructuring', 'nutri', 'keratin'],
        'suva' => ['nutri', 'restructuring'], 'thate' => ['nutri', 'restructuring'],
        'opagan' => ['energising', 'energizing'], 'opagj' => ['energising', 'energizing'],
        'volumen' => ['volum'],
        // Shades
        'rusa' => ['blonde'], 'ruso' => ['blonde'], 'bjond' => ['blonde'],
        'kafen' => ['brown', 'chestnut'], 'kosten' => ['chestnut'], 'kesten' => ['chestnut'], 'gestenj' => ['chestnut'],
        'crna' => ['black'], 'crno' => ['black'], 'zeze' => ['black'],
        'crven' => ['red'], 'kuqe' => ['red'],
        'bakar' => ['copper'], 'baker' => ['copper'],
        'violetov' => ['violet'], 'ljubicast' => ['violet'], 'vjolc' => ['violet'],
        'srebr' => ['silver'], 'argjend' => ['silver'],
        'zlatn' => ['golden'],
        'pepel' => ['ash'],
        'cokolad' => ['chocolate'], 'cokolat' => ['chocolate'],
        'zolt' => ['yellow'], 'verdhe' => ['yellow'],
        'zelen' => ['green'], 'gjelber' => ['green'],
        'portokal' => ['orange'],
    ];

    private const CYRILLIC = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'ѓ' => 'gj', 'е' => 'e', 'ж' => 'z',
        'з' => 'z', 'ѕ' => 'dz', 'и' => 'i', 'ј' => 'j', 'к' => 'k', 'л' => 'l', 'љ' => 'lj', 'м' => 'm',
        'н' => 'n', 'њ' => 'nj', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'ќ' => 'kj',
        'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'c', 'џ' => 'dz', 'ш' => 's',
        'ѐ' => 'e', 'ѝ' => 'i',
    ];

    private const ACCENTS = ['ë' => 'e', 'ç' => 'c', 'š' => 's', 'č' => 'c', 'ć' => 'c', 'ž' => 'z', 'đ' => 'gj'];

    /**
     * One entry per word that must match; each entry lists the texts that count
     * as a match for it, the typed word first.
     *
     * @return list<list<string>>
     */
    public static function parse(string $text): array
    {
        $words = array_values(array_unique(
            preg_split('/\s+/u', mb_strtolower(trim($text)), -1, PREG_SPLIT_NO_EMPTY) ?: []
        ));

        $useful = array_values(array_filter($words, fn (string $word) => ! in_array(self::fold($word), self::FILLER_WORDS, true)));
        $words = $useful ?: $words;

        // "Shampoo for hair" means shampoo: product names rarely say "hair".
        // Next to a colour word it stays, because "Hair Color" is a category.
        $rest = array_values(array_filter($words, fn (string $word) => ! self::isHair($word)));
        $aboutColour = array_filter($rest, fn (string $word) => array_intersect(self::COLOUR, self::alternatives($word)));
        if ($rest !== [] && ! $aboutColour) {
            $words = $rest;
        }

        return array_map(self::alternatives(...), array_slice($words, 0, self::MAX_WORDS));
    }

    /** @return list<string> */
    private static function alternatives(string $word): array
    {
        $folded = self::fold($word);
        $found = [$word, $folded];

        if (self::isHair($word)) {
            $found[] = 'hair';
        }

        // "masks" -> "mask"; "glass" and shade codes stay as typed.
        if (preg_match('/^[a-z]{3,}[^s\W\d]s$/', $folded)) {
            $found[] = substr($folded, 0, -1);
        }

        // "fanolla" -> "fanola"
        if (strlen($folded) >= 5) {
            $found[] = preg_replace('/([bcdfghj-np-tv-z])\1+/', '$1', $folded);
        }

        // "šampon" and "shampon" are the same word.
        $plain = str_replace(['sh', 'ch', 'zh'], ['s', 'c', 'z'], $folded);
        $best = '';
        foreach (array_keys(self::STEMS) as $stem) {
            if (str_starts_with($plain, $stem)
                && strlen($plain) - strlen($stem) <= self::MAX_ENDING
                && strlen($stem) > strlen($best)) {
                $best = $stem;
            }
        }
        if ($best !== '') {
            array_push($found, ...self::STEMS[$best]);
        }

        return array_values(array_unique($found));
    }

    private static function isHair(string $word): bool
    {
        return in_array(self::fold($word), self::HAIR_WORDS, true);
    }

    /** Lower-case Latin letters without accents: "Шампон" -> "sampon", "Maskë" -> "maske". */
    private static function fold(string $word): string
    {
        return strtr(mb_strtolower($word), self::CYRILLIC + self::ACCENTS);
    }
}
