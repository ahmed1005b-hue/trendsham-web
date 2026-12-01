@php
    $sortOptions = [
        'newest' => 'الأحدث',
        'price_asc' => 'السعر: من الأقل للأعلى',
        'price_desc' => 'السعر: من الأعلى للأقل',
        'rating' => 'الأعلى تقييماً',
    ];
    if (isset($query) && $query !== '') {
        $sortOptions = ['relevance' => 'الأكثر صلة'] + $sortOptions;
    }
    $searchFilters ??= null;
    $hasSearchFilters = $searchFilters && ($searchFilters['category'] !== '' || $searchFilters['store'] || $searchFilters['in_stock'] || $searchFilters['on_sale'] || $searchFilters['min_rating'] !== '');
@endphp

<form method="GET" class="ts-filter-bar mb-4 {{ ($searchFilters ?? null) ? 'ts-filter-bar--search' : '' }}" role="search" aria-label="تصفية المنتجات">
    @if (isset($query))
        <input type="hidden" name="q" value="{{ $query }}">
    @endif

    <div class="ts-filter-bar__field ts-filter-bar__sort">
        <label for="product-sort" class="form-label small mb-1">ترتيب حسب</label>
        <select id="product-sort" name="sort" class="form-select">
            @foreach ($sortOptions as $value => $label)
                <option value="{{ $value }}" @selected($sort === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>

    <div class="ts-filter-bar__field">
        <label for="min-price" class="form-label small mb-1">السعر من (ل.س)</label>
        <input id="min-price" type="number" name="min_price" class="form-control"
               value="{{ $minPrice }}" min="0" step="any" inputmode="decimal">
    </div>

    <div class="ts-filter-bar__field">
        <label for="max-price" class="form-label small mb-1">السعر إلى (ل.س)</label>
        <input id="max-price" type="number" name="max_price" class="form-control"
               value="{{ $maxPrice }}" min="0" step="any" inputmode="decimal">
    </div>

    @if ($searchFilters)
        @if ($searchFilters['store'])
            <input type="hidden" name="store" value="{{ $searchFilters['store']->id }}">
            <div class="ts-filter-bar__field">
                <span class="form-label small mb-1 d-block">المتجر</span>
                <span class="badge bg-light text-dark border" translate="no">{{ $searchFilters['store']->store_name }}</span>
            </div>
        @endif

        <div class="ts-filter-bar__field">
            <label for="filter-category" class="form-label small mb-1">القسم</label>
            <select id="filter-category" name="category" class="form-select">
                <option value="">كل الأقسام</option>
                @foreach ($searchFilters['categories'] as $rootCategory)
                    <option value="{{ $rootCategory->slug }}" @selected($searchFilters['category'] === $rootCategory->slug) translate="no">{{ $rootCategory->translatedName() }}</option>
                    @foreach ($rootCategory->children as $childCategory)
                        <option value="{{ $childCategory->slug }}" @selected($searchFilters['category'] === $childCategory->slug) translate="no">— {{ $childCategory->translatedName() }}</option>
                    @endforeach
                @endforeach
            </select>
        </div>

        <div class="ts-filter-bar__field">
            <label for="filter-rating" class="form-label small mb-1">التقييم</label>
            <select id="filter-rating" name="min_rating" class="form-select">
                <option value="">أي تقييم</option>
                @foreach ([4, 3] as $stars)
                    <option value="{{ $stars }}" @selected($searchFilters['min_rating'] === (string) $stars)>{{ __(':stars نجوم فأكثر', ['stars' => $stars]) }}</option>
                @endforeach
            </select>
        </div>

        <div class="ts-filter-bar__field d-flex flex-column justify-content-end gap-1">
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="in_stock" value="1" id="filter-in-stock" @checked($searchFilters['in_stock'])>
                <label class="form-check-label small" for="filter-in-stock">المتوفر فقط</label>
            </div>
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="on_sale" value="1" id="filter-on-sale" @checked($searchFilters['on_sale'])>
                <label class="form-check-label small" for="filter-on-sale">عليه خصم</label>
            </div>
        </div>
    @endif

    <button type="submit" class="btn btn-primary ts-filter-bar__submit">
        <i class="bi bi-sliders2" aria-hidden="true"></i> تطبيق
    </button>

    @if (! in_array($sort, ['newest', 'relevance'], true) || $minPrice || $maxPrice || $hasSearchFilters)
        <a href="{{ url()->current() }}{{ isset($query) && $query ? '?q='.urlencode($query) : '' }}"
           class="ts-filter-bar__reset">إزالة الفلاتر</a>
    @endif
</form>
