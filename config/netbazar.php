<?php

return [

    // ── Domain redirect ──────────────────────────────────────────────────────
    // Hosts listed here are permanently 301-redirected to the canonical domain
    // (config('netbazar.contact.site_url')). Only these explicit values are ever
    // redirected; arbitrary Host headers are ignored (no open redirect).
    // Override via env: NETBAZAR_TECH_DOMAINS=netbazar.kz,www.netbazar.kz
    'tech_domains' => array_values(array_filter(
        array_map('trim', explode(',', env('NETBAZAR_TECH_DOMAINS', 'netbazar.kz,www.netbazar.kz')))
    )),

    // ── Contact data (single source of truth for header, footer, info pages) ─
    'contact' => [
        'phone'          => '+7 (778) 492-11-13',
        'phone_href'     => 'tel:+77784921113',
        'whatsapp'       => '77784921113',
        'whatsapp_url'   => 'https://wa.me/77784921113',
        'address'        => 'г. Алматы, ул. Муратбаева, 134, офис 211, 2 этаж',
        'address_full'   => 'Казахстан, г. Алматы, ул. Муратбаева, 134, офис 211, 2 этаж',
        'instagram'      => '@netbazar_kresla',
        'instagram_url'  => 'https://www.instagram.com/netbazar_kresla/',
        'company'        => 'ТОО «NetBazar»',
        'bin'            => '210240001553',
        'site_url'       => env('NETBAZAR_SITE_URL', env('APP_URL', 'https://netbazar.kz')),
        'hours' => [
            ['day' => 'Понедельник', 'time' => '09:00–18:00', 'off' => false],
            ['day' => 'Вторник',     'time' => '09:00–18:00', 'off' => false],
            ['day' => 'Среда',       'time' => '09:00–18:00', 'off' => false],
            ['day' => 'Четверг',     'time' => '09:00–18:00', 'off' => false],
            ['day' => 'Пятница',     'time' => '09:00–18:00', 'off' => false],
            ['day' => 'Суббота',     'time' => '11:00–16:00', 'off' => false],
            ['day' => 'Воскресенье', 'time' => 'Выходной',    'off' => true],
        ],
    ],

    // ── Kaspi integration ────────────────────────────────────────────────────
    // Original Python: kaspi.PARTNER_ID = 'Avtoximiya'
    // Used to construct merchant-specific URL: {kaspi_lookup.url}?m=Avtoximiya
    'kaspi_partner_id' => env('KASPI_PARTNER_ID', 'Avtoximiya'),

    // Feed URL for netbazar:catalog-import (the hourly MarketRadar Kaspi XML)
    'market_radar_feed_url' => env('MARKET_RADAR_FEED_URL', ''),

    // Minimum offer count baseline for catalog-import feed validation.
    // Overridable in tests via Config::set('netbazar.catalog_baseline_offers', N).
    'catalog_baseline_offers' => (int) env('CATALOG_IMPORT_BASELINE', 3069),

    // ── Home page category tiles ─────────────────────────────────────────────
    // category_id values are kaspi_categories.id from the live DB.
    // label and image are editorial (not from DB).
    'home_tiles' => [
        [
            'category_id' => '6bede016037a3d7e79338836',
            'label'       => 'Автотовары',
            'image'       => '/images/categories/auto.png',
        ],
        [
            'category_id' => '8d536ca215bb111d3f040ae0',
            'label'       => 'Кресла',
            'image'       => '/images/categories/chairs.png',
        ],
        [
            'category_id' => 'd71c72bf8bd183bc8aca5a01',
            'label'       => 'Товары для дома',
            'image'       => '/images/categories/coolers.png',
        ],
        [
            'category_id' => '978f1bd96be215ea108babf8',
            'label'       => 'Красота и здоровье',
            'image'       => '/images/categories/chem.png',
        ],
        [
            'category_id' => '34e9b5d0f75a8dd2a4437425',
            'label'       => 'Бытовая техника',
            'image'       => '/images/categories/tech.png',
        ],
    ],

    // ── Home page product blocks ─────────────────────────────────────────────────
    // home_featured_category_id: manual_categories.id → shown as "Рекомендуемые товары".
    // Set via env HOME_FEATURED_CATEGORY_ID, or leave null to hide the featured block.
    'home_featured_category_id' => env('HOME_FEATURED_CATEGORY_ID'),

    // home_product_block_category_ids: manual_categories.id integers for category blocks.
    // If empty → show blocks for ALL active HomeTiles with link_type=manual_category.
    // If set → only tiles whose manual_category_id is in this list get a product block.
    'home_product_block_category_ids' => [],

    // ── Home page benefit strip ──────────────────────────────────────────────
    // Allowed icons: truck, map-pin, shield-check, briefcase, file-text, credit-card
    'benefits' => [
        [
            'icon' => 'truck',
            'text' => "Доставка\nпо Алматы",
        ],
        [
            'icon' => 'map-pin',
            'text' => "Самовывоз\nв Алматы",
        ],
        [
            'icon' => 'shield-check',
            'text' => "Официальная\nгарантия",
        ],
        [
            'icon' => 'briefcase',
            'text' => "Работаем\nс юр. лицами",
        ],
        [
            'icon' => 'file-text',
            'text' => "Документы\nи НДС",
        ],
    ],

];
