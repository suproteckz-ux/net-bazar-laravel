<div class="nb-tools">
    <button type="button" class="nb-sections" data-drawer-open>Категории</button>
    <button type="button" class="nb-open-filter" aria-haspopup="dialog" aria-controls="nb-facet-panel">Фильтры и сортировка @if($filters)({{ count($filters) }})@endif</button>
    <dialog id="nb-facet-panel" aria-label="Фильтры и сортировка">
        <div class="nb-panel-head">
            <span class="nb-panel-title">Фильтры</span>
            <button type="button" class="nb-close-filter" aria-label="Закрыть">×</button>
        </div>
        @if(isset($products) && method_exists($products, 'total') && $products->total() > 0)
            <p class="nb-panel-count">{{ number_format($products->total(), 0, '.', ' ') }} товаров</p>
        @endif
        <form class="nb-facets" method="get" action="{{ request()->url() }}">
            @foreach(['category','q'] as $param)
                @if(is_string(request($param)) && request($param) !== '')
                    <input type="hidden" name="{{ $param }}" value="{{ request($param) }}">
                @endif
            @endforeach
            <label>Бренд
                <select name="brand">
                    <option value="">Все бренды</option>
                    @foreach($brands as $brand)
                        <option @selected(($filters['brand'] ?? '') === $brand)>{{ $brand }}</option>
                    @endforeach
                </select>
            </label>
            <label>Цена от, ₸<input type="number" min="0" max="999999999999" inputmode="numeric" name="min_price" placeholder="От" value="{{ $filters['min_price'] ?? '' }}"></label>
            <label>До, ₸<input type="number" min="0" max="999999999999" inputmode="numeric" name="max_price" placeholder="До" value="{{ $filters['max_price'] ?? '' }}"></label>
            <label>Сортировка
                <select name="sort">
                    @foreach([''=>'По умолчанию','cheap'=>'Сначала дешевле','expensive'=>'Сначала дороже','name'=>'По названию','stock'=>'Сначала в наличии'] as $value=>$text)
                        <option value="{{ $value }}" @selected(($filters['sort'] ?? '') === $value)>{{ $text }}</option>
                    @endforeach
                </select>
            </label>
            <label class="nb-only-stock"><input type="checkbox" name="stock" value="1" @checked(($filters['stock'] ?? '') === '1')> В наличии</label>
            <button type="submit" class="nb-apply">Применить</button>
            <a class="nb-reset{{ $filters ? '' : ' nb-reset--inactive' }}" href="{{ request()->fullUrlWithoutQuery([...\App\Services\CatalogFilters::KEYS, 'page']) }}">Сбросить</a>
        </form>
    </dialog>
</div>
