@extends('layouts.app')

@section('title', 'ابحث بالصورة - تريندشام')

@section('content')
<div class="container ts-browse-page">
    <header class="ts-browse-heading">
        <div>
            <p class="ts-browse-kicker"><i class="bi bi-camera" aria-hidden="true"></i> ابحث بالصورة</p>
            <h1>{{ $products === null ? 'صوّر القطعة ونلاقيلك اللي بيشبهها' : 'منتجات بتشبه صورتك' }}</h1>
            @if ($products !== null)
                <p class="ts-browse-summary">{{ __(':count منتج', ['count' => number_format($products->count())]) }}</p>
            @endif
        </div>
        <a href="{{ route('home') }}" class="ts-browse-back">
            <i class="bi bi-arrow-return-right" aria-hidden="true"></i> إلى الرئيسية
        </a>
    </header>

    <form method="POST" action="{{ route('search.image.results') }}" enctype="multipart/form-data" class="ts-image-search" data-image-search>
        @csrf
        @if ($preview)
            <img src="{{ $preview }}" alt="{{ __('صورتك') }}" class="ts-image-search__preview">
        @endif
        <div class="ts-image-search__body">
            <p class="mb-2">صوّر قطعة شفتها عند حدا، أو اختار صورة من جهازك، وبنطلعلك المنتجات اللي بتشبهها.</p>
            <label class="btn btn-primary">
                <i class="bi bi-camera" aria-hidden="true"></i>
                {{ $preview ? 'جرّب صورة تانية' : 'صوّر أو اختار صورة' }}
                <input type="file" name="image" accept="image/jpeg,image/png,image/webp" capture="environment" class="visually-hidden" onchange="this.closest('label').classList.add('disabled'); this.form.querySelector('[data-image-search-loading]').classList.remove('d-none'); this.form.requestSubmit()">
            </label>
            <span class="d-none ms-2 text-muted small" data-image-search-loading><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> عم ندوّر على منتجات بتشبه صورتك...</span>
            <p class="ts-image-search__note"><i class="bi bi-shield-lock" aria-hidden="true"></i> صورتك ما بتنحفظ، بنستعملها للبحث بس.</p>
            @error('image') <div class="text-danger small mt-2">{{ $message }}</div> @enderror
            @if ($error) <div class="alert alert-warning mt-2 mb-0">{{ __($error) }}</div> @endif
        </div>
    </form>

    @if ($products !== null && ! $error)
        <div class="row g-3 g-lg-4 ts-product-grid mt-1">
            @forelse ($products as $product)
                <div class="col-6 col-md-4 col-xl-3" data-image-result="{{ $product->id }}">
                    @include('partials.product-card', ['product' => $product])
                </div>
            @empty
                <div class="col-12">
                    <div class="ts-browse-empty">
                        <span class="ts-browse-empty__icon"><i class="bi bi-camera" aria-hidden="true"></i></span>
                        <h2>ما لقينا منتجات بتشبه صورتك</h2>
                        <p>جرّب صورة أوضح للقطعة لحالها، أو ابحث بالكلمات.</p>
                    </div>
                </div>
            @endforelse
        </div>
    @endif
</div>
@endsection
