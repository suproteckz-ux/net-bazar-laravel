<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SeoPageService
{
    private function defaults(): array
    {
        $address = config('netbazar.contact.address', 'Алматы');
        return [
            'home' => [
                'seo_title'        => 'NetBazar — бытовая техника, кресла, кулеры, химия и автоаксессуары в Казахстане',
                'meta_description' => 'NetBazar — интернет-магазин бытовой техники, офисных кресел, кулеров для воды, автохимии и автоаксессуаров. Доставка по Алматы и Казахстану.',
                'h1'               => null,
                'intro_text'       => null,
            ],
            'catalog' => [
                'seo_title'        => 'Каталог — NetBazar',
                'meta_description' => 'Каталог товаров NetBazar — бытовая техника, офисные кресла, кулеры для воды, автохимия и автоаксессуары. Широкий выбор, доставка по Алматы и Казахстану.',
                'h1'               => null,
                'intro_text'       => null,
            ],
            'about' => [
                'seo_title'        => 'О компании NetBazar — бытовая техника, кресла и автотовары в Алматы',
                'meta_description' => 'NetBazar — интернет-магазин из Алматы. Более 2 000 товаров, доставка по Казахстану. Бытовая техника, офисные кресла, автохимия и автотовары.',
                'h1'               => null,
                'intro_text'       => null,
            ],
            'contacts' => [
                'seo_title'        => 'Контакты NetBazar — телефон, адрес, WhatsApp',
                'meta_description' => 'Контакты NetBazar в Алматы. Адрес: ' . $address . '. Телефон, WhatsApp и режим работы.',
                'h1'               => null,
                'intro_text'       => null,
            ],
            'delivery' => [
                'seo_title'        => 'Доставка и оплата — NetBazar',
                'meta_description' => 'Условия доставки и оплаты NetBazar. Доставка по Алматы и Казахстану. Оплата наличными, картой и через Kaspi.',
                'h1'               => null,
                'intro_text'       => null,
            ],
        ];
    }

    public function get(string $pageKey): array
    {
        $defaults = $this->defaults()[$pageKey] ?? [];

        try {
            $row = DB::table('seo_page_settings')->where('page_key', $pageKey)->first();
            if ($row) {
                return [
                    'seo_title'        => !empty($row->seo_title)        ? $row->seo_title        : ($defaults['seo_title'] ?? ''),
                    'meta_description' => !empty($row->meta_description) ? $row->meta_description : ($defaults['meta_description'] ?? ''),
                    'h1'               => !empty($row->h1)               ? $row->h1               : ($defaults['h1'] ?? null),
                    'intro_text'       => !empty($row->intro_text)       ? $row->intro_text       : ($defaults['intro_text'] ?? null),
                ];
            }
        } catch (\Throwable) {
            // Table may not exist yet (before migration); fall through to defaults
        }

        return $defaults;
    }
}
