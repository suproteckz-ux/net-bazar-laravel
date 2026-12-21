{{-- The active path is ordered from the selection to the root. --}}
@if(!empty($activeBranchIds))
    @php
        $branches = $categoryTree;
        foreach (array_reverse($activeBranchIds) as $key) {
            $branches = collect($branches)->firstWhere('node_key', $key)->children ?? [];
        }
    @endphp
    @if($branches)
        <details class="nb-branches" {{ count($branches) <= 6 ? 'open' : '' }}>
            <summary>Подкатегории ({{ count($branches) }})</summary>
            <nav aria-label="Подкатегории">
                @foreach($branches as $branch)
                    @php
                        $destination = $branch->node_type === 'manual'
                            ? route('manual-category.show', $branch->url_slug)
                            : ($branch->url_slug ? route('catalog.show', $branch->url_slug) : route('catalog.index', ['category' => $branch->id]));
                    @endphp
                    <a href="{{ $destination }}">{{ $branch->name }}</a>
                @endforeach
            </nav>
        </details>
    @endif
@endif
