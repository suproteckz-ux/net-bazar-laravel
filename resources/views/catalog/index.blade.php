@extends('layouts.app')

@php
    $catalogDescription = 'Каталог товаров NetBazar — бытовая техника, офисные кресла, кулеры для воды, автохимия и автоаксессуары. Широкий выбор, доставка по Алматы и Казахстану.';
    $siteUrl = rtrim(config('netbazar.contact.site_url'), '/');
@endphp

@section('title', $pageTitle . ' — NetBazar')
@section('meta_description', $catalogDescription)

@if(!empty($q) || (!empty($categoryId) && $selectedCategory !== null))
{{-- Search results and unresolved ?category=ID pages should not be indexed --}}
@section('meta_robots', '<meta name="robots" content="noindex, follow">')
@endif

@push('meta_head')
<meta property="og:type"        content="website">
<meta property="og:title"       content="{{ $pageTitle . ' — NetBazar' }}">
<meta property="og:description" content="{{ $catalogDescription }}">
<meta property="og:url"         content="{{ $siteUrl . '/catalog' }}">
<meta property="og:site_name"   content="NetBazar">
<meta property="og:locale"      content="ru_RU">
<meta name="twitter:card"        content="summary">
<meta name="twitter:title"       content="{{ $pageTitle . ' — NetBazar' }}">
<meta name="twitter:description" content="{{ $catalogDescription }}">
@endpush

@section('content')
<div class="nb-page">

    {{-- ── Breadcrumb ─────────────────────────────────────────────────────── --}}
    <nav class="nb-crumbs" aria-label="Путь">
        <a href="{{ route('home') }}">Главная</a>
        <span class="nb-sep" aria-hidden="true">›</span>
        @if($selectedCategory)
            <a href="{{ route('catalog.index') }}">Каталог</a>
            @php
                $flatById = [];
                foreach ($flatCategories as $fc) { $flatById[$fc->id] = $fc; }
                $ancestors = [];
                $cur = $selectedCategory;
                while ($cur !== null) {
                    array_unshift($ancestors, $cur);
                    $cur = $flatById[$cur->parent_id ?? null] ?? null;
                }
            @endphp
            @foreach($ancestors as $ancestor)
                <span class="nb-sep" aria-hidden="true">›</span>
                @if($ancestor->id === $selectedCategory->id)
                    <span aria-current="page">{{ $ancestor->name }}</span>
                @else
                    @php $ancHref = !empty($ancestor->url_slug) ? route('catalog.show', ['slug' => $ancestor->url_slug]) : route('catalog.index', ['category' => $ancestor->id]); @endphp
                    <a href="{{ $ancHref }}">{{ $ancestor->name }}</a>
                @endif
            @endforeach
        @elseif($q)
            <a href="{{ route('catalog.index') }}">Каталог</a>
            <span class="nb-sep" aria-hidden="true">›</span>
            <span aria-current="page">Поиск</span>
        @else
            <span aria-current="page">Каталог</span>
        @endif
    </nav>

    {{-- ── Catalog grid: sidebar + main ──────────────────────────────────── --}}
    <div class="nb-catalog">

        {{-- Desktop sidebar (hidden at ≤1279px — category tree moves to drawer) --}}
        <aside class="nb-aside" aria-label="Категории">
            <p class="nb-aside__title nb-overline">Категории</p>
            @include('catalog.tree-search')

            <a href="{{ route('catalog.index') }}"
               class="nb-tree__all{{ (!$categoryId && !$q) ? ' is-active' : '' }}">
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

            {{-- Heading --}}
            <h1 class="nb-h1">{{ $pageTitle }}</h1>
            @if($products->total() > 0)
                <p class="nb-count">{{ number_format($products->total(), 0, '.', ' ') }} товаров</p>
            @endif

            {{-- Filter / search bar --}}
            @include('catalog.branches')
            <div class="nb-filters">
                @if($categoryId)
                <form class="nb-search" action="{{ route('catalog.index') }}" method="GET" role="search">
                    <input type="hidden" name="category" value="{{ $categoryId }}">
                    @foreach($filters as $field=>$value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    <input type="search" name="q"  value="{{ $q }}"
                           placeholder="Поиск в категории" aria-label="Поиск">
                    <button type="submit" aria-label="Найти">
                        <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
                            <circle cx="7.5" cy="7.5" r="5.5" stroke="currentColor" stroke-width="1.6"/>
                            <path d="M12 12l3.5 3.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                        </svg>
                    </button>
                </form>
                @endif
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
                            {{-- Prev --}}
                            @if(!$products->onFirstPage())
                                <li>
                                    <a class="nb-pager__link"
                                       href="{{ request()->fullUrlWithQuery(['page' => $curPage - 1]) }}"
                                       aria-label="Предыдущая страница">‹</a>
                                </li>
                            @endif
                            {{-- First + ellipsis --}}
                            @if($rangeFrom > 1)
                                <li><a class="nb-pager__link" href="{{ request()->fullUrlWithQuery(['page' => 1]) }}">1</a></li>
                                @if($rangeFrom > 2)
                                    <li><span class="nb-pager__gap">…</span></li>
                                @endif
                            @endif
                            {{-- Page range --}}
                            @for($page = $rangeFrom; $page <= $rangeTo; $page++)
                                <li>
                                    @if($page === $curPage)
                                        <span class="nb-pager__link is-current" aria-current="page">{{ $page }}</span>
                                    @else
                                        <a class="nb-pager__link" href="{{ request()->fullUrlWithQuery(['page' => $page]) }}">{{ $page }}</a>
                                    @endif
                                </li>
                            @endfor
                            {{-- Ellipsis + last --}}
                            @if($rangeTo < $lastPage)
                                @if($rangeTo < $lastPage - 1)
                                    <li><span class="nb-pager__gap">…</span></li>
                                @endif
                                <li><a class="nb-pager__link" href="{{ request()->fullUrlWithQuery(['page' => $lastPage]) }}">{{ $lastPage }}</a></li>
                            @endif
                            {{-- Next --}}
                            @if($products->hasMorePages())
                                <li>
                                    <a class="nb-pager__link"
                                       href="{{ request()->fullUrlWithQuery(['page' => $curPage + 1]) }}"
                                       aria-label="Следующая страница">›</a>
                                </li>
                            @endif
                        </ul>
                    </nav>
                @endif

            @endif
        </section>
    </div>
</div>

@if($q)
@push('analytics')
<script>
if (typeof gtag === 'function') {
  gtag('event', 'search', { search_term: '{{ addslashes($q) }}' });
}
</script>
@endpush
@endif

@endsection
