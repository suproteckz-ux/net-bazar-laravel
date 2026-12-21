@extends('layouts.app')

@php
    $siteUrl = rtrim(config('netbazar.contact.site_url'), '/');
    $manCatCanonical = $siteUrl . '/category/' . $category->slug;
@endphp

@if(!empty($category->pilot))
@section('meta_robots')<meta name="robots" content="noindex,nofollow">@endsection
@endif
@section('title', $seoTitle)
@section('meta_description', $metaDescription)

@push('meta_head')
<meta property="og:type"        content="website">
<meta property="og:title"       content="{{ $seoTitle }}">
<meta property="og:description" content="{{ $metaDescription }}">
<meta property="og:url"         content="{{ $manCatCanonical }}">
<meta property="og:site_name"   content="NetBazar">
<meta property="og:locale"      content="ru_RU">
<meta name="twitter:card"        content="summary">
<meta name="twitter:title"       content="{{ $seoTitle }}">
<meta name="twitter:description" content="{{ $metaDescription }}">
@endpush

@section('content')
<div class="nb-page">

    {{-- ── BreadcrumbList (JSON-LD) ─────────────────────────────────────────── --}}
    @php
        $breadcrumbItems = [
            ['name' => 'Главная', 'url' => route('home')],
            ['name' => 'Каталог', 'url' => route('catalog.index')],
            ['name' => $pageTitle, 'url' => route('manual-category.show', ['slug' => $category->slug])],
        ];
        $breadcrumbJson = json_encode([
            '@context' => 'https://schema.org',
            '@type'    => 'BreadcrumbList',
            'itemListElement' => array_map(
                fn($i, $item) => ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $item['name'], 'item' => $item['url']],
                array_keys($breadcrumbItems),
                array_values($breadcrumbItems)
            ),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    @endphp
    <script type="application/ld+json">{!! $breadcrumbJson !!}</script>

    {{-- ── Breadcrumb nav ─────────────────────────────────────────────────── --}}
    <nav class="nb-crumbs" aria-label="Путь">
        <a href="{{ route('home') }}">Главная</a>
        <span class="nb-sep" aria-hidden="true">›</span>
        <a href="{{ route('catalog.index') }}">Каталог</a>
        <span class="nb-sep" aria-hidden="true">›</span>
        @if($category->parent?->is_active)
            <a href="{{ route('manual-category.show', $category->parent->slug) }}">{{ $category->parent->name }}</a>
            <span class="nb-sep" aria-hidden="true">›</span>
        @endif
        <span aria-current="page">{{ $pageTitle }}</span>
    </nav>

    {{-- ── Catalog grid: sidebar + main ──────────────────────────────────── --}}
    <div class="nb-catalog">

        {{-- Desktop sidebar --}}
        <aside class="nb-aside" aria-label="Категории">
            <p class="nb-aside__title nb-overline">Категории</p>
            @include('catalog.tree-search')

            <a href="{{ route('catalog.index') }}" class="nb-tree__all">
                Все товары
            </a>

            @if($categoryTree)
                <x-category-tree
                    :nodes="$categoryTree"
                    :active-path="$activeBranchIds ?? []"
                    :depth="1"
                />
            @endif
        </aside>

        {{-- Main content --}}
        <section aria-label="Товары">

            <h1 class="nb-h1">{{ $pageTitle }}</h1>
            @if($products->total() > 0)
                <p class="nb-count">{{ number_format($products->total(), 0, '.', ' ') }} товаров</p>
            @endif

            {{-- Search within category --}}
            @include('catalog.branches')
            <div class="nb-filters">
                <form class="nb-search" action="{{ route('manual-category.show', ['slug' => $category->slug]) }}" method="GET" role="search">
                    @foreach($filters as $field=>$value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    <input type="search" name="q"  value="{{ $q }}"
                           placeholder="Поиск по категории..." aria-label="Поиск">
                    <button type="submit" aria-label="Найти">
                        <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
                            <circle cx="7.5" cy="7.5" r="5.5" stroke="currentColor" stroke-width="1.6"/>
                            <path d="M12 12l3.5 3.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                        </svg>
                    </button>
                </form>
                @if($q !== '')
                    <a class="nb-reset" href="{{ request()->fullUrlWithoutQuery(['q','page']) }}">Сбросить поиск</a>
                @endif
            </div>

            {{-- Product grid --}}
            @include('catalog.controls')
            @if($products->isEmpty())
                <p class="nb-body" style="margin-top: 32px;">{{ $filters ? 'Нет подходящих товаров. Измените фильтры.' : ($q !== '' ? 'По вашему запросу ничего не найдено. Проверьте артикул или сократите запрос.' : 'Здесь пока ничего не найдено. Выберите другой раздел каталога.') }}</p>
            @else
                <div class="nb-grid">
                    @foreach($products as $product)
                        @include('catalog.item')
                    @endforeach
                </div>

                {{-- Pagination --}}
                @if($products->hasPages())
                    @php
                        $curPage   = $products->currentPage();
                        $lastPage  = $products->lastPage();
                        $rangeFrom = max(1, $curPage - 2);
                        $rangeTo   = min($lastPage, $curPage + 2);
                    @endphp
                    <nav class="nb-pager" aria-label="Страницы">
                        <span class="nb-pager__meta">
                            {{ number_format($products->firstItem(), 0, '.', ' ') }}–{{ number_format($products->lastItem(), 0, '.', ' ') }}
                            из {{ number_format($products->total(), 0, '.', ' ') }}
                        </span>
                        <ul class="nb-pager__list">
                            @if(!$products->onFirstPage())
                                <li>
                                    <a class="nb-pager__link"
                                       href="{{ $products->previousPageUrl() }}"
                                       aria-label="Предыдущая страница">‹</a>
                                </li>
                            @endif
                            @if($rangeFrom > 1)
                                <li><a class="nb-pager__link" href="{{ $products->url(1) }}">1</a></li>
                                @if($rangeFrom > 2)
                                    <li><span class="nb-pager__gap">…</span></li>
                                @endif
                            @endif
                            @for($page = $rangeFrom; $page <= $rangeTo; $page++)
                                <li>
                                    @if($page === $curPage)
                                        <span class="nb-pager__link is-current" aria-current="page">{{ $page }}</span>
                                    @else
                                        <a class="nb-pager__link" href="{{ $products->url($page) }}">{{ $page }}</a>
                                    @endif
                                </li>
                            @endfor
                            @if($rangeTo < $lastPage)
                                @if($rangeTo < $lastPage - 1)
                                    <li><span class="nb-pager__gap">…</span></li>
                                @endif
                                <li><a class="nb-pager__link" href="{{ $products->url($lastPage) }}">{{ $lastPage }}</a></li>
                            @endif
                            @if($products->hasMorePages())
                                <li>
                                    <a class="nb-pager__link"
                                       href="{{ $products->nextPageUrl() }}"
                                       aria-label="Следующая страница">›</a>
                                </li>
                            @endif
                        </ul>
                    </nav>
                @endif
            @endif

            {{-- Category description (SEO text) --}}
            @if($category->description)
                <div class="nb-seo-text" style="margin-top:40px; padding-top:24px; border-top:1px solid var(--nb-border); font-size:16px; color:inherit; line-height:1.75;">
                    {!! nl2br(e($category->description)) !!}
                </div>
            @endif

        </section>
    </div>
</div>
@endsection
