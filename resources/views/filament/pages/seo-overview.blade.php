<x-filament-panels::page>
    @php
        $stats = $this->getViewData()['stats'];
        $pct = fn($n, $t) => $t > 0 ? round($n / $t * 100) : 0;
        // Static class map — dynamic "text-{{ $color }}-600" is not picked up by Tailwind JIT
        $textColorMap = [
            'success' => 'text-success-600 dark:text-success-400',
            'warning'  => 'text-warning-600 dark:text-warning-400',
            'danger'   => 'text-danger-600 dark:text-danger-400',
            'gray'     => 'text-gray-600 dark:text-gray-400',
            'info'     => 'text-info-600 dark:text-info-400',
        ];
    @endphp

    {{-- ── Товары ───────────────────────────────────────────────────────────── --}}
    <section>
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Товары</h2>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-6">
            @foreach ([
                ['Активные товары',       $stats['total_active'],       'gray'],
                ['SEO заполнено',          $stats['seo_complete'],       'success'],
                ['SEO частично',           $stats['seo_partial'],        'warning'],
                ['Только авто-SEO',        $stats['no_seo'],             'danger'],
                ['AI черновики',           $stats['ai_drafts'],          'info'],
                ['Редакц. описание',       $stats['with_editorial_desc'],'info'],
            ] as [$label, $value, $color])
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 shadow-sm">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</p>
                <p class="text-2xl font-bold {{ $textColorMap[$color] ?? 'text-gray-600 dark:text-gray-400' }} mt-1">{{ number_format($value) }}</p>
            </div>
            @endforeach
        </div>
    </section>

    {{-- ── Метатеги товаров ─────────────────────────────────────────────────── --}}
    <section class="mt-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Заполненность метатегов (активные товары)</h2>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            @foreach ([
                ['Meta Title',       $stats['with_title'],       $stats['total_active']],
                ['Meta Description', $stats['with_description'], $stats['total_active']],
                ['SEO H1',           $stats['with_h1'],          $stats['total_active']],
            ] as [$label, $value, $total])
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 shadow-sm">
                <div class="flex items-center justify-between mb-2">
                    <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ $label }}</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $pct($value, $total) }}%</p>
                </div>
                <div class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-2">
                    <div class="bg-primary-600 h-2 rounded-full" style="width: {{ $pct($value, $total) }}%"></div>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">{{ number_format($value) }} из {{ number_format($total) }}</p>
            </div>
            @endforeach
        </div>
    </section>

    {{-- ── Категории ────────────────────────────────────────────────────────── --}}
    <section class="mt-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Категории</h2>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            @foreach ([
                ['Kaspi-категории',         $stats['kaspi_cat_total'],    'gray'],
                ['Kaspi-категории с SEO',   $stats['kaspi_cat_with_seo'], 'success'],
                ['Ручные категории',         $stats['manual_cat_total'],  'gray'],
                ['Ручные с SEO',             $stats['manual_cat_with_seo'],'success'],
            ] as [$label, $value, $color])
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 shadow-sm">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</p>
                <p class="text-2xl font-bold {{ $textColorMap[$color] ?? 'text-gray-600 dark:text-gray-400' }} mt-1">{{ number_format($value) }}</p>
            </div>
            @endforeach
        </div>
    </section>

    {{-- ── Sitemap и URL ────────────────────────────────────────────────────── --}}
    <section class="mt-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Sitemap и URL</h2>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 shadow-sm">
                <p class="text-sm text-gray-500 dark:text-gray-400">Товаров в Sitemap (есть slug)</p>
                <p class="text-2xl font-bold text-gray-900 dark:text-white mt-1">{{ number_format($stats['sitemap_product_count']) }}</p>
            </div>
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 shadow-sm">
                <p class="text-sm text-gray-500 dark:text-gray-400">Активных без slug</p>
                <p class="text-2xl font-bold {{ $stats['no_slug'] > 0 ? 'text-danger-600 dark:text-danger-400' : 'text-success-600 dark:text-success-400' }} mt-1">{{ number_format($stats['no_slug']) }}</p>
            </div>
        </div>
    </section>

    {{-- ── Быстрые ссылки ────────────────────────────────────────────────────── --}}
    <section class="mt-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">Управление</h2>
        <div class="flex flex-wrap gap-3">
            @foreach ([
                [route('filament.admin.resources.seo-products.index'),     'SEO товаров',    'primary'],
                [route('filament.admin.resources.seo-page-settings.index'),'SEO страниц',    'secondary'],
            ] as [$url, $label, $variant])
            <a href="{{ $url }}"
               class="inline-flex items-center gap-2 rounded-lg {{ $variant === 'primary' ? 'bg-primary-600 text-white hover:bg-primary-700' : 'border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700' }} px-4 py-2 text-sm font-medium">
                {{ $label }}
            </a>
            @endforeach
        </div>
    </section>
</x-filament-panels::page>
