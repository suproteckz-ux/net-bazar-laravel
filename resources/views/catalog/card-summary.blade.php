@if($product->brand && strcasecmp(trim($product->brand), 'no brand') !== 0)
    <span class="nb-card__brand">{{ mb_strtoupper($product->brand) }}</span>
@endif
<h2 class="nb-card__title">{{ $product->name }}</h2>
@if(isset($product->article))
    <span class="nb-status {{ $product->quantity > 0 ? 'is-ready' : '' }}">{{ $product->quantity > 0 ? 'В наличии · Поставка 1–2 дня' : 'Нет в наличии' }}</span>
@elseif(($product->supplier_code ?? '') === 'chairs')
    <span class="nb-status {{ $product->quantity > 0 ? 'is-ready' : '' }}">{{ $product->quantity > 0 ? 'В наличии' : 'Нет в наличии' }}</span>
@elseif($product->available ?? false)
    <span class="nb-status is-ready">В наличии</span>
@elseif($product->stock_state === 'preorder')
    <span class="nb-status">Предзаказ</span>
@else
    <span class="nb-status">Нет в наличии</span>
@endif
