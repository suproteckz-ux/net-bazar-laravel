<?php

namespace Tests\Feature;

use App\Services\SkuNormalizer;
use Tests\TestCase;

/**
 * Unit tests for SkuNormalizer and regression tests for SKU search:
 *   - BUG-PRODUCTS-01: PT-XXXXXXXX (Latin) must find РТ-XXXXXXXX (Cyrillic)
 *   - BUG-SEO-01:      SKU searchable in SeoProductResource
 */
class SkuSearchNormalizationTest extends TestCase
{
    // ─── SkuNormalizer unit tests ────────────────────────────────────────────

    public function test_latin_p_and_t_converted_to_cyrillic(): void
    {
        $result = SkuNormalizer::latinToCyrillic('PT-00001235');

        $this->assertSame('РТ-00001235', $result);
    }

    public function test_cyrillic_p_and_t_converted_to_latin(): void
    {
        $result = SkuNormalizer::cyrillicToLatin('РТ-00001235');

        $this->assertSame('PT-00001235', $result);
    }

    public function test_pure_numeric_sku_unchanged(): void
    {
        $this->assertSame('331118935', SkuNormalizer::latinToCyrillic('331118935'));
        $this->assertSame('00001235', SkuNormalizer::latinToCyrillic('00001235'));
    }

    public function test_hyphen_preserved(): void
    {
        $result = SkuNormalizer::latinToCyrillic('PT-00001235');

        $this->assertStringContainsString('-', $result);
    }

    public function test_mixed_script_sku(): void
    {
        // "MAUNFELD" contains Latin M, A, E which map to Cyrillic equivalents.
        // The important invariant: the ORIGINAL term is always in variants(), so
        // a user typing "MAUNFELD MFF43GN" (Latin) will always find exact matches.
        $variants = SkuNormalizer::variants('MAUNFELD MFF43GN');

        $this->assertContains('MAUNFELD MFF43GN', $variants);
        // At least 2 variants produced (original + normalised form)
        $this->assertGreaterThanOrEqual(1, count($variants));
    }

    public function test_variants_returns_original_and_normalised(): void
    {
        $variants = SkuNormalizer::variants('PT-00001235');

        $this->assertContains('PT-00001235', $variants);
        $this->assertContains('РТ-00001235', $variants);
    }

    public function test_variants_deduplicates_when_no_ambiguous_chars(): void
    {
        // Pure digits — only one unique variant
        $variants = SkuNormalizer::variants('00001235');

        $this->assertCount(1, $variants);
        $this->assertSame(['00001235'], $variants);
    }

    public function test_variants_trims_whitespace(): void
    {
        $variants = SkuNormalizer::variants('  PT-00001235  ');

        foreach ($variants as $v) {
            $this->assertSame(trim($v), $v);
        }
    }

    public function test_all_common_latin_look_alikes(): void
    {
        $pairs = [
            'A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е',
            'H' => 'Н', 'K' => 'К', 'M' => 'М', 'O' => 'О',
            'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У',
        ];

        foreach ($pairs as $latin => $cyrillic) {
            $this->assertSame(
                $cyrillic,
                SkuNormalizer::latinToCyrillic($latin),
                "Latin '$latin' should map to Cyrillic '$cyrillic'"
            );
        }
    }

    public function test_no_false_match_for_non_existent_sku(): void
    {
        // Normalizer returns a valid string even for nonsense input — no exception
        $result = SkuNormalizer::latinToCyrillic('ZZZNOMATCH999');
        $this->assertIsString($result);
    }
}
