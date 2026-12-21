@extends('layouts.app')

@php
    // ── SEO values with fallbacks ─────────────────────────────────────────────
    $seoH1   = !empty($product->seo_h1) ? $product->seo_h1 : $product->name;
    $seoTitle = !empty($product->seo_title) ? $product->seo_title : ($product->name . ' — NetBazar');

    $brand = (!empty($product->brand) && $product->brand !== 'No brand') ? $product->brand : null;

    // Last crumb name as category hint
    $categoryHint = '';
    if (!empty($kaspiCrumbs)) {
        $lastCrumb = end($kaspiCrumbs);
        $categoryHint = $lastCrumb->name ?? '';
    } elseif (!empty($product->category_name)) {
        $categoryHint = $product->category_name;
    }

    // Auto meta_description: editorial > seo_override > fallback
    if (!empty($product->seo_meta_description)) {
        $metaDescription = $product->seo_meta_description;
    } else {
        $descParts = array_filter([$brand, $product->name]);
        $metaDescription = implode(' ', $descParts) . ' — купить в NetBazar.';
        if ($categoryHint) {
            $metaDescription .= ' ' . $categoryHint . '.';
        }
        $metaDescription .= ' Доставка по Алматы и Казахстану.';
    }

    // OG image — absolute URL
    $siteUrl = rtrim(config('netbazar.contact.site_url'), '/');
    $ogImage = '';
    if (!empty($photos)) {
        $p = $photos[0];
        $ogImage = str_starts_with($p, 'http') ? $p : $siteUrl . $p;
    }

    $canonicalUrl = $siteUrl . '/product/' . ($product->url_slug ?? rawurlencode($product->sku));

    // ── Schema.org ───────────────────────────────────────────────────────────
    $availability = 'https://schema.org/OutOfStock';
    if ($product->present) {
        $availability = match($product->stock_state ?? '') {
            'in_stock'     => 'https://schema.org/InStock',
            'preorder'     => 'https://schema.org/PreOrder',
            'out_of_stock' => 'https://schema.org/OutOfStock',
            default        => ($product->available ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock'),
        };
    }

    $productSchema = [
        '@context' => 'https://schema.org/',
        '@type'    => 'Product',
        'name'     => $product->name,
        'description' => $metaDescription,
        'sku'      => $product->sku,
        'url'      => $canonicalUrl,
    ];
    if (!empty($photos)) {
        $productSchema['image'] = array_map(
            fn($ph) => str_starts_with($ph, 'http') ? $ph : $siteUrl . $ph,
            $photos
        );
    }
    if ($brand) {
        $productSchema['brand'] = ['@type' => 'Brand', 'name' => $brand];
    }
    if ($product->present || in_array($product->stock_state ?? '', ['in_stock', 'preorder'])) {
        $productSchema['offers'] = [
            '@type'         => 'Offer',
            'url'           => $canonicalUrl,
            'priceCurrency' => 'KZT',
            'price'         => (float) $product->price_kzt,
            'availability'  => $availability,
            'itemCondition' => 'https://schema.org/NewCondition',
            'seller'        => ['@type' => 'Organization', 'name' => 'NetBazar'],
        ];
    }

    // BreadcrumbList
    $bcItems = [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная',  'item' => $siteUrl . '/'],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Каталог',  'item' => $siteUrl . '/catalog'],
    ];
    $pos = 3;
    foreach ($kaspiCrumbs as $crumb) {
        // Only canonical /catalog/{slug} URLs belong in structured data.
        // Non-canonical /catalog?category=ID URLs are kept in HTML nav only.
        if (empty($crumb->url_slug)) {
            continue;
        }
        $bcItems[] = [
            '@type'    => 'ListItem',
            'position' => $pos++,
            'name'     => $crumb->name,
            'item'     => $siteUrl . (isset($product->article) ? '/category/' : '/catalog/') . $crumb->url_slug,
        ];
    }
    $bcItems[] = ['@type' => 'ListItem', 'position' => $pos, 'name' => $product->name, 'item' => $canonicalUrl];

    $breadcrumbSchema = [
        '@context'        => 'https://schema.org/',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $bcItems,
    ];

    $jsonLdOutput = json_encode([$productSchema, $breadcrumbSchema], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
@endphp

@if(!empty($product->pilot))
@section('meta_robots')<meta name="robots" content="noindex,nofollow">@endsection
@endif
@section('title', $seoTitle)
@section('meta_description', $metaDescription)

@push('meta_head')
<meta property="og:type"        content="product">
<meta property="og:title"       content="{{ $seoTitle }}">
<meta property="og:description" content="{{ $metaDescription }}">
<meta property="og:url"         content="{{ $canonicalUrl }}">
<meta property="og:site_name"   content="NetBazar">
<meta property="og:locale"      content="ru_RU">
@if($ogImage)
<meta property="og:image"       content="{{ $ogImage }}">
<meta property="og:image:alt"   content="{{ $product->name }}">
@endif
<meta name="twitter:card"        content="summary_large_image">
<meta name="twitter:title"       content="{{ $seoTitle }}">
<meta name="twitter:description" content="{{ $metaDescription }}">
@if($ogImage)
<meta name="twitter:image"       content="{{ $ogImage }}">
@endif
@endpush

@push('json_ld')
<script type="application/ld+json">{!! $jsonLdOutput !!}</script>
@endpush

@section('content')
<div class="nb-page">

    {{-- Breadcrumb --}}
    <nav class="nb-crumbs" aria-label="Путь">
        <a href="{{ route('home') }}">Главная</a>
        <span class="nb-sep" aria-hidden="true">›</span>
        <a href="{{ route('catalog.index') }}">Каталог</a>
        @if(!empty($kaspiCrumbs))
            @foreach($kaspiCrumbs as $crumb)
                <span class="nb-sep" aria-hidden="true">›</span>
                <a href="{{ !empty($crumb->url_slug) ? route(isset($product->article) ? 'manual-category.show' : 'catalog.show', ['slug' => $crumb->url_slug]) : route('catalog.index', ['category' => $crumb->id]) }}">{{ $crumb->name }}</a>
            @endforeach
        @elseif(!empty($product->category_name))
            <span class="nb-sep" aria-hidden="true">›</span>
            <span>{{ $product->category_name }}</span>
        @endif
        <span class="nb-sep" aria-hidden="true">›</span>
        <span aria-current="page">{{ $product->name }}</span>
    </nav>

    {{-- ═══ Product grid: gallery left / info right ═══ --}}
    <div class="nb-product">

        {{-- ── Gallery ──────────────────────────────────────────── --}}
        <div>
            <div class="nb-gallery__main">


                @if(count($photos) > 0)
                    <button type="button" class="nb-zoom" aria-label="Увеличить фото">⤢</button>
                    <dialog class="nb-lightbox"><button type="button" aria-label="Закрыть">×</button><img src="{{ $photos[0] }}" alt="{{ $product->name }}"></dialog>
                    <img id="nb-main-photo" src="{{ $photos[0] }}" alt="{{ $product->name }}">
                @else
                    <span style="font-size:13px;font-weight:700;letter-spacing:.14em;color:var(--nb-ghost);">НЕТ ФОТО</span>
                @endif
            </div>

            @if(count($photos) > 1)
                <div class="nb-gallery__thumbs">
                    @foreach($photos as $i => $photo)
                        <button class="nb-thumb{{ $i === 0 ? ' is-active' : '' }}"
                                data-photo="{{ $photo }}"
                                aria-label="Фото {{ $i + 1 }}">
                            <img src="{{ $photo }}" alt="{{ $product->name }} {{ $i + 1 }}" loading="lazy">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- ── Product info ──────────────────────────────────────── --}}
        <div>
            @if($product->brand && strcasecmp(trim($product->brand), 'no brand') !== 0)
                <p class="nb-pdp__brand">{{ mb_strtoupper($product->brand) }}</p>
            @endif

            <h1 class="nb-pdp__title">{{ $seoH1 }}</h1>

            <div class="nb-pdp__meta">
                <span>Арт.: <b>{{ $product->article ?? $product->sku }}</b></span>
            </div>

            @if($stockLabel)
                @php
                    $stockStyle = match($product->stock_state ?? '') {
                        'in_stock'     => '',
                        'preorder'     => 'color: var(--nb-accent)',
                        'out_of_stock' => 'color: var(--nb-dim)',
                        default        => 'color: var(--nb-dim)',
                    };
                @endphp
                <p class="nb-pdp__stock" style="{{ $stockStyle }}">{{ $stockLabel }}</p>
            @elseif($product->available && $product->present)
                <p class="nb-pdp__stock">В наличии</p>
            @endif

            <div class="nb-rule"></div>

            <p class="nb-pdp__price nb-price">
                {{ number_format((float)$product->price_kzt, 0, '.', ' ') }}
                <span class="nb-cur">₸</span>
            </p>

            @php
                $pdpSlug   = $product->url_slug ?? rawurlencode($product->sku);
                $pdpWaText = 'Здравствуйте! Меня интересует товар: ' . $product->name . '. Ссылка: ' . config('netbazar.contact.site_url') . '/product/' . $pdpSlug;
                $pdpWaUrl  = 'https://wa.me/' . config('netbazar.contact.whatsapp') . '?text=' . rawurlencode($pdpWaText);
            @endphp

            {{-- Flash fallback for no-JS (AJAX path shows OOS dialog instead) --}}
            @if(session('error'))
                <p class="nb-pdp__flash nb-pdp__flash--error" role="alert">{{ session('error') }}</p>
            @endif
            @if(session('success'))
                <p class="nb-pdp__flash nb-pdp__flash--success" role="status">{{ session('success') }}</p>
            @endif

            <div class="nb-pdp__actions">
                <form method="POST" action="{{ route('cart.items.store') }}" id="nb-add-product" class="nb-cart-form"
                      data-product-name="{{ $product->name }}"
                      data-sku="{{ $product->sku }}">
                    @csrf
                    <input type="hidden" name="sku" value="{{ $product->sku }}">
                    <input type="hidden" name="qty" value="1">
                    <button class="nb-btn nb-btn--primary" type="submit" @disabled(!$isOrderable)>
                        В корзину
                    </button>
                </form>
                @if($product->kaspi_confirmed_url && $isOrderable)
                    <a href="{{ $product->kaspi_confirmed_url }}?m={{ config('netbazar.kaspi_partner_id') }}"
                       class="nb-btn nb-btn--secondary"
                       target="_blank" rel="noopener noreferrer"
                       data-ym-goal="kaspi_redirect">
                        Купить на Kaspi
                        <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden="true">
                            <path d="M2 7h10M7 2l5 5-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </a>
                @endif

                <a href="{{ $pdpWaUrl }}"
                   class="nb-btn nb-btn--whatsapp"
                   target="_blank" rel="noopener noreferrer"
                   data-ga4-placement="product_page"
                   data-ga4-item-id="{{ $product->sku }}">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>
                    WhatsApp
                </a>
            </div>

            @php
                $displayName = static function (array $attr): string {
                    $name = $attr['name'];
                    if (preg_match('/,\s*([\p{L}%²³]+)$/u', $name, $unit)
                        && preg_match('/\d\s*'.preg_quote($unit[1], '/').'$/iu', trim((string) $attr['value']))) {
                        return substr($name, 0, -strlen($unit[0]));
                    }
                    return $name;
                };
            @endphp

            {{-- Key attributes (first 6) --}}
            <p class="nb-shipping">Доставка по Казахстану · Самовывоз в Алматы · Официальная гарантия</p>
            <a class="nb-terms" href="{{ route('info.delivery') }}">Доставка и оплата →</a>

            @if(count($attributes) > 0)
                <dl class="nb-attrs">
                    @foreach(array_slice($attributes, 0, 6) as $attr)
                        <div class="nb-attrs__row">
                            <dt>{{ $displayName($attr) }}</dt>
                            <dd>{{ match ($attr['value']) { 'true' => 'Да', 'false' => 'Нет', default => $attr['value'] } }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif
        </div>
    </div>

    {{-- ═══ Lower section: description + full specs ═══ --}}
    @php
        // editorial_description (AI-authored, published via SEO module) takes priority
        // over kaspi_description (raw feed text). Falls back to kaspi_description when
        // no editorial content has been published yet.
        $visibleDescription = !empty($product->editorial_description)
            ? $product->editorial_description
            : $product->kaspi_description;
    @endphp
    @if($visibleDescription || count($attributes) > 0)
        <div class="nb-pdp__lower">

            {{-- Description --}}
            <div>
                @if($visibleDescription)
                    <h2 class="nb-h2" id="description">Описание</h2>
                    <div class="nb-h2-rule"></div>
                    <p class="nb-body">{{ $visibleDescription }}</p>
                @endif

                {{-- Full specifications --}}
                @if(count($attributes) > 0)
                    <h2 class="nb-h2" id="specifications" style="margin-top: 48px;">Характеристики</h2>
                    <div class="nb-h2-rule"></div>
                    <dl class="nb-specs">
                        @foreach($attributes as $attr)
                            <div class="nb-specs__row">
                                <dt>{{ $displayName($attr) }}</dt>
                                <dd>{{ match ($attr['value']) { 'true' => 'Да', 'false' => 'Нет', default => $attr['value'] } }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>

            {{-- Reserved slot (future: delivery/warranty info) --}}
            <div class="nb-reserved" aria-hidden="true" style="display:none;"></div>

        </div>
    @endif

</div>

{{-- ═══ Mobile sticky buy bar ═══ --}}
<div class="nb-pdp__buybar" role="complementary" aria-label="Купить">
    <span class="nb-price" style="font-size: 20px; font-weight: 800;">
        {{ number_format((float)$product->price_kzt, 0, '.', ' ') }} <span class="nb-cur">₸</span>
    </span>
    @if($isOrderable)
        <button form="nb-add-product" type="submit" class="nb-btn nb-btn--primary">В корзину</button>
    @endif
</div>

@push('analytics')
<script>
if (typeof gtag === 'function') {
  gtag('event', 'view_item', {
    currency: 'KZT',
    value: {{ (float) $product->price_kzt }},
    items: [{
      item_id:   '{{ addslashes($product->sku) }}',
      item_name: '{{ addslashes($product->name) }}',
      item_brand:'{{ addslashes($product->brand ?? '') }}',
      price:     {{ (float) $product->price_kzt }},
      quantity:  1,
    }],
  });
}
if (typeof ym === 'function') { ym({{ (int) config('analytics.ym_counter_id', 0) }}, 'reachGoal', 'product_view'); }
</script>
@endpush

@endsection
