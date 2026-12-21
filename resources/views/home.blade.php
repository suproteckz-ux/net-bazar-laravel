@extends('layouts.app')

@php
    $homeTitle       = $seo['seo_title']        ?? 'NetBazar — бытовая техника, кресла, кулеры, химия и автоаксессуары в Казахстане';
    $homeDescription = $seo['meta_description'] ?? 'NetBazar — интернет-магазин бытовой техники, офисных кресел, кулеров для воды, автохимии и автоаксессуаров. Доставка по Алматы и Казахстану.';
    $siteUrl         = rtrim(config('netbazar.contact.site_url'), '/');

    $orgSchema = [
        '@context' => 'https://schema.org',
        '@type'    => 'Organization',
        'name'     => 'NetBazar',
        'url'      => $siteUrl . '/',
        'logo'     => $siteUrl . '/images/logo.png',
        'contactPoint' => [[
            '@type'       => 'ContactPoint',
            'telephone'   => config('netbazar.contact.phone'),
            'contactType' => 'customer service',
            'areaServed'  => 'KZ',
            'availableLanguage' => 'Russian',
        ]],
        'address' => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => 'ул. Муратбаева, 134, офис 211',
            'addressLocality' => 'Алматы',
            'addressCountry'  => 'KZ',
        ],
        'sameAs' => [
            config('netbazar.contact.instagram_url'),
        ],
    ];

    $webSiteSchema = [
        '@context'        => 'https://schema.org',
        '@type'           => 'WebSite',
        'name'            => 'NetBazar',
        'url'             => $siteUrl . '/',
        'potentialAction' => [
            '@type'       => 'SearchAction',
            'target'      => [
                '@type'       => 'EntryPoint',
                'urlTemplate' => $siteUrl . '/catalog?q={search_term_string}',
            ],
            'query-input' => 'required name=search_term_string',
        ],
    ];

    $homeJsonLd = json_encode([$orgSchema, $webSiteSchema], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
@endphp

@section('title', $homeTitle)
@section('meta_description', $homeDescription)

@push('meta_head')
<meta property="og:type"        content="website">
<meta property="og:title"       content="{{ $homeTitle }}">
<meta property="og:description" content="{{ $homeDescription }}">
<meta property="og:url"         content="{{ $siteUrl . '/' }}">
<meta property="og:site_name"   content="NetBazar">
<meta property="og:locale"      content="ru_RU">
<meta name="twitter:card"        content="summary">
<meta name="twitter:title"       content="{{ $homeTitle }}">
<meta name="twitter:description" content="{{ $homeDescription }}">
@endpush

@push('json_ld')
<script type="application/ld+json">{!! $homeJsonLd !!}</script>
@endpush

@section('content')
<section class="nb-intro">
    <h1>Бытовая техника, кресла, кулеры, химия и автоаксессуары</h1>
    <a href="{{ route('catalog.index') }}" class="nb-btn nb-btn--primary">Весь каталог <span aria-hidden="true">→</span></a>
</section>

@if($tiles->isNotEmpty() || !empty($supplierRoot))
@php $fast = collect(); @endphp
<nav class="nb-tiles" aria-label="Категории товаров">
    @if(!empty($supplierRoot))
        <div class="nb-tile-wrap">
        <a class="nb-tile" href="{{ route('manual-category.show', $supplierRoot->slug) }}">
            <img class="nb-tile__art" src="{{ $supplierRoot->image_path ? Storage::disk('public')->url($supplierRoot->image_path) : '/images/categories/fluids.jpg' }}" alt="">
            <div class="nb-tile__foot">
                <span class="nb-tile__label">{{ $supplierRoot->name }}</span>
                <span class="nb-tile__go" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none">
                        <path d="M3 8h10M8 3l5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
            </div>
        </a>
        @php $fast = collect($shortcuts['manual:'.$supplierRoot->id] ?? [])->reject(fn($node) => mb_strtolower($node->name) === mb_strtolower($supplierRoot->name)); @endphp
        </div>
    @endif
    @foreach($tiles as $tile)
        @php $tileUrl = $tile->resolveUrl(); @endphp
        @if($tileUrl)
        @php
            $image = $tile->imageUrl();
            $photo = match (true) {
                $image === '/images/categories/chem.png' => 'beauty',
                $image === '/images/categories/chairs.png' && str_contains(mb_strtolower($tile->label), 'подголов') => 'head',
                $image === '/images/categories/chairs.png' => 'chairs',
                $image === '/images/categories/tech.png' => 'tech',
                $image === '/images/categories/coolers.png' && str_contains(mb_strtolower($tile->label), 'кулер') => 'home',
                // coolers.png with "дом" in label → bathroom scale (not range hood)
                $image === '/images/categories/coolers.png' && str_contains(mb_strtolower($tile->label), 'дом') => 'beauty',
                $image === '/images/categories/coolers.png' => 'tech',
                $image === '/images/categories/auto.png' => 'auto',
                default => null,
            };
            $key = match ($tile->link_type) {
                'manual_category' => 'manual:'.$tile->manual_category_id,
                'kaspi_category' => 'kaspi:'.$tile->kaspi_category_id,
                default => '',
            };
        @endphp
        <div class="nb-tile-wrap">
        <a href="{{ $tileUrl }}"
           class="nb-tile" aria-label="{{ e($tile->label) }}"
           data-ga4-placement="home_tile">
            @if($tile->imageUrl())
                <img class="nb-tile__art"
                     src="{{ $photo ? '/images/categories/'.$photo.'.jpg' : $image }}"
                     alt="{{ e($tile->image_alt ?: $tile->label) }}"
                     loading="{{ $loop->index < 3 ? 'eager' : 'lazy' }}">
            @endif
            <div class="nb-tile__foot">
                <span class="nb-tile__label">{{ $tile->label }}</span>
                <span class="nb-tile__go" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none">
                        <path d="M3 8h10M8 3l5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
            </div>
        </a>
        @php $fast = $fast->concat(array_slice($shortcuts[$key] ?? [], 0, 2)); @endphp
        </div>
        @endif
    @endforeach
</nav>
@include('catalog.quick', ['links' => $fast->unique('node_key')->take(8)->all()])
@endif

{{-- ════════════════════════ BENEFITS STRIP ══════════════════════════════════ --}}
<section class="nb-benefits" aria-label="Преимущества">
    @foreach($benefits as $benefit)
        <div class="nb-benefit">
            <svg width="26" height="26" viewBox="0 0 36 36" fill="none" stroke="currentColor" aria-hidden="true">
                @switch($benefit['icon'])
                    @case('truck')
                        <path d="M3 24h22V10H3v14z" stroke-width="1.6" stroke-linejoin="round"/>
                        <path d="M25 15h4l4 5v4h-8V15z" stroke-width="1.6" stroke-linejoin="round"/>
                        <circle cx="9" cy="27" r="2.5" stroke-width="1.4"/>
                        <circle cx="28" cy="27" r="2.5" stroke-width="1.4"/>
                        @break
                    @case('map-pin')
                        <path d="M18 4C12.477 4 8 8.477 8 14c0 8 10 18 10 18s10-10 10-18c0-5.523-4.477-10-10-10z" stroke-width="1.6"/>
                        <circle cx="18" cy="14" r="3.5" stroke-width="1.4"/>
                        @break
                    @case('shield-check')
                        <path d="M18 4L6 9v10c0 7.18 5.28 12.89 12 14 6.72-1.11 12-6.82 12-14V9L18 4z" stroke-width="1.6" stroke-linejoin="round"/>
                        <path d="M12 18l4 4 8-8" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>
                        @break
                    @case('briefcase')
                        <rect x="6" y="13" width="24" height="17" rx="2" stroke-width="1.6"/>
                        <path d="M13 13V9a2 2 0 012-2h6a2 2 0 012 2v4" stroke-width="1.6"/>
                        <path d="M6 21h24" stroke-width="1.4" stroke-linecap="round"/>
                        @break
                    @case('file-text')
                        <rect x="8" y="5" width="20" height="26" rx="2" stroke-width="1.6"/>
                        <path d="M13 12h10M13 17h10M13 22h6" stroke-width="1.4" stroke-linecap="round"/>
                        @break
                    @case('credit-card')
                        <rect x="4" y="9" width="28" height="18" rx="3" stroke-width="1.6"/>
                        <path d="M4 15h28" stroke-width="1.4"/>
                        <path d="M10 22h4" stroke-width="1.4" stroke-linecap="round"/>
                        @break
                @endswitch
            </svg>
            <span>{!! nl2br(e($benefit['text'])) !!}</span>
        </div>
    @endforeach
</section>

{{-- ════════════════════════ PRODUCT BLOCKS ══════════════════════════════════ --}}
@foreach($productBlocks as $block)
<section class="nb-home-block">
    <div class="nb-home-block__head">
        <h2 class="nb-home-block__title">{{ $block['title'] }}</h2>
        <a href="{{ $block['link'] }}" class="nb-home-block__more">Смотреть все <span aria-hidden="true">→</span></a>
    </div>
    <div class="nb-grid">
        @foreach($block['products'] as $product)
            @include('catalog.item', ['product' => $product])
        @endforeach
    </div>
</section>
@endforeach

{{-- ════════════════════════ BRANDS BLOCK ════════════════════════════════════ --}}
@if(!empty($brandBlock))
<section class="nb-brands" aria-label="Популярные бренды">
    <div class="nb-brands__inner">
        <h2 class="nb-brands__title">Наши бренды</h2>
        <div class="nb-brands__list">
            @foreach($brandBlock as $brand => $cnt)
            <a href="{{ route('catalog.index', ['q' => $brand]) }}"
               class="nb-brand-chip">{{ e($brand) }}</a>
            @endforeach
        </div>
    </div>
</section>
@endif

@endsection
