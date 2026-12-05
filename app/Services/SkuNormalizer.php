<?php

namespace App\Services;

/**
 * Handles Cyrillic ↔ Latin look-alike substitution for SKU search.
 *
 * Many Russian SKUs use Cyrillic characters that are visually identical to
 * their Latin counterparts (e.g. "Р" U+0420 ≡ "P" U+0050).  When a user
 * types a Latin "P" into the search box but the database contains Cyrillic
 * "Р", a plain LIKE query returns zero results.
 *
 * Usage: search for BOTH the original term AND the normalised variant so
 * that "PT-00001235" and "РТ-00001235" always return the same rows.
 */
class SkuNormalizer
{
    // Latin → Cyrillic (most common ambiguous pairs in Russian product SKUs)
    private const LATIN_TO_CYR = [
        'A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е',
        'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О',
        'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У',
        'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о',
        'p' => 'р', 'x' => 'х', 'y' => 'у',
    ];

    // Cyrillic → Latin (reverse map)
    private const CYR_TO_LATIN = [
        'А' => 'A', 'В' => 'B', 'С' => 'C', 'Е' => 'E',
        'Н' => 'H', 'К' => 'K', 'М' => 'M', 'О' => 'O',
        'Р' => 'P', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y',
        'а' => 'a', 'с' => 'c', 'е' => 'e', 'о' => 'o',
        'р' => 'p', 'х' => 'x', 'у' => 'y',
    ];

    public static function latinToCyrillic(string $sku): string
    {
        return strtr(trim($sku), self::LATIN_TO_CYR);
    }

    public static function cyrillicToLatin(string $sku): string
    {
        return strtr(trim($sku), self::CYR_TO_LATIN);
    }

    /**
     * Returns all unique search variants: original, Latin→Cyr, Cyr→Latin.
     * Deduplication ensures no extra DB round-trips when the term is already
     * pure ASCII or pure Cyrillic.
     */
    public static function variants(string $sku): array
    {
        $sku  = trim($sku);
        return array_values(array_unique([
            $sku,
            self::latinToCyrillic($sku),
            self::cyrillicToLatin($sku),
        ]));
    }
}
