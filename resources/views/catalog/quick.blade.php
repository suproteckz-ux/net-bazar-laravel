@if($links)
    <div class="nb-quick">
        @foreach($links as $child)
            @php
                $url = $child->node_type === 'manual'
                    ? route('manual-category.show', $child->url_slug)
                    : ($child->url_slug ? route('catalog.show', $child->url_slug) : route('catalog.index', ['category'=>$child->id]));
            @endphp
            <a href="{{ $url }}">{{ $child->name }}</a>
        @endforeach
    </div>
@endif
