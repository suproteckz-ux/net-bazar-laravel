<?php

namespace App\Services\Seo;

// Used when SEO_AI_PROVIDER=mock (no real API key required).
// Produces deterministic placeholder output so the full generation pipeline
// can be exercised without real API calls or cost.
class MockSeoAiProvider implements SeoAiProvider
{
    public function generateProductSeo(array $productData): array
    {
        $name     = $productData['name'] ?? 'Товар';
        $brand    = ($productData['brand'] ?? null) && ($productData['brand'] !== 'No brand')
                        ? $productData['brand']
                        : null;
        $category = $productData['category'] ?? '';
        $sku      = $productData['sku'] ?? '';

        $brandPrefix = $brand ? $brand . ' ' : '';

        return [
            'seo_title'             => $brandPrefix . $name . ' — купить в Алматы | NetBazar',
            'meta_description'      => $brandPrefix . $name . ' по лучшей цене в Алматы и с доставкой по Казахстану. '
                                     . ($category ? $category . '. ' : '')
                                     . 'Заказывайте онлайн на NetBazar.',
            'h1'                    => $brandPrefix . $name,
            'editorial_description' => '[MOCK] Описание сгенерировано mock-провайдером для тестирования. '
                                     . 'Артикул: ' . $sku . '. '
                                     . 'Замените на реальный контент после подключения OpenAI.',
            'primary_keyword'       => mb_strtolower($brandPrefix . $name),
            'secondary_keywords'    => array_filter([$category ? 'купить ' . mb_strtolower($name) : null]),
            'warnings'              => ['Содержимое сгенерировано mock-провайдером, не для публикации.'],
        ];
    }
}
