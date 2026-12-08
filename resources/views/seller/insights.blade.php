@extends('layouts.app')

@section('title', __('فرص البيع').' - تريندشام')

@section('content')
<div class="container py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h1 class="h4 fw-bold mb-1"><i class="bi bi-lightbulb" aria-hidden="true"></i> {{ __('فرص البيع') }}</h1>
            <p class="text-muted small mb-0">{{ __('شو عم يدوّروا الزبائن، شو رح يخلص عندك، ومين مهتم بمنتجاتك.') }}</p>
        </div>
        <a href="{{ route('seller.dashboard') }}" class="btn btn-outline-secondary btn-sm">{{ __('لوحة البائع') }}</a>
    </div>

    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <div class="row g-3 mb-3">
        {{-- شو عم يدوّروا --}}
        <div class="col-lg-6">
            <section class="card h-100" data-insights-popular>
                <div class="card-body">
                    <h2 class="h6 fw-bold"><i class="bi bi-search" aria-hidden="true"></i> {{ __('شو عم يدوّروا الزبائن') }}</h2>
                    <p class="text-muted small">{{ __('أكتر كلمات انكتبت بالبحث آخر 30 يوم، وقديش عندك منتجات فيها.') }}</p>
                    @forelse ($searches['popular'] as $row)
                        <div class="d-flex justify-content-between align-items-center border-bottom py-2 small">
                            <span class="fw-semibold">{{ $row['term'] }}</span>
                            <span class="text-nowrap">
                                <span class="text-muted">{{ __(':n بحث', ['n' => number_format($row['searches'])]) }}</span>
                                @if ($row['mine'] > 0)
                                    <span class="badge text-bg-success ms-1">{{ __('عندك :n', ['n' => $row['mine']]) }}</span>
                                @else
                                    <span class="badge text-bg-warning ms-1">{{ __('ما عندك') }}</span>
                                @endif
                            </span>
                        </div>
                    @empty
                        <p class="text-muted small mb-0">{{ __('لسا ما في بحث كافي.') }}</p>
                    @endforelse
                </div>
            </section>
        </div>

        {{-- دوّروا وما لقوا --}}
        <div class="col-lg-6">
            <section class="card h-100" data-insights-missing>
                <div class="card-body">
                    <h2 class="h6 fw-bold"><i class="bi bi-question-circle" aria-hidden="true"></i> {{ __('دوّروا عليه وما لقوه') }}</h2>
                    <p class="text-muted small">{{ __('الزبائن دوّروا على هالأشياء وما طلعلهن ولا منتج. إذا بتقدر تجيبها، إلك الزبون.') }}</p>
                    @forelse ($searches['missing'] as $row)
                        <div class="d-flex justify-content-between align-items-center border-bottom py-2 small">
                            <span class="fw-semibold">{{ $row['term'] }}</span>
                            <span class="text-muted text-nowrap">{{ __(':n مرة', ['n' => number_format($row['searches'])]) }}</span>
                        </div>
                    @empty
                        <p class="text-muted small mb-0">{{ __('كل شي دوّروا عليه الزبائن لقوه.') }}</p>
                    @endforelse
                </div>
            </section>
        </div>
    </div>

    {{-- رح يخلص قريباً --}}
    <section class="card mb-3" data-insights-running-out>
        <div class="card-body">
            <h2 class="h6 fw-bold"><i class="bi bi-hourglass-split" aria-hidden="true"></i> {{ __('بضاعة رح تخلص قريباً') }}</h2>
            <p class="text-muted small">{{ __('حسبناها من سرعة البيع آخر 30 يوم. جيب بضاعة قبل ما تخلص وتخسر بيعات.') }}</p>
            @forelse ($runningOut as $row)
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom py-2 small">
                    <span class="fw-semibold">{{ $row['name'] }}</span>
                    <span class="text-nowrap">
                        <span class="text-muted">{{ __('باقي :stock · انباع :sold بشهر', ['stock' => $row['stock'], 'sold' => $row['sold']]) }}</span>
                        @if ($row['days_left'] === 0)
                            <span class="badge text-bg-danger ms-1">{{ __('خلصت') }}</span>
                        @else
                            <span class="badge text-bg-warning ms-1">{{ __('بتخلص بعد :n يوم تقريباً', ['n' => $row['days_left']]) }}</span>
                        @endif
                        <a href="{{ route('seller.products.edit', $row['id']) }}" class="btn btn-outline-secondary btn-sm py-0 ms-1">{{ __('زيد الكمية') }}</a>
                    </span>
                </div>
            @empty
                <p class="text-muted small mb-0">{{ __('ما في منتج رح يخلص قريباً.') }}</p>
            @endforelse
        </div>
    </section>

    {{-- المهتمين --}}
    <section class="card" data-insights-interested>
        <div class="card-body">
            <h2 class="h6 fw-bold"><i class="bi bi-heart" aria-hidden="true"></i> {{ __('المهتمين بمنتجاتك') }}</h2>
            <p class="text-muted small">{{ __('ناس حطّوا المنتج بالمفضلة أو بالسلة وما اشتروه. ابعتلهن خصم بكبسة، والخصم عليك متل باقي كوبوناتك.') }}</p>
            @forelse ($interested as $row)
                <div class="border-bottom py-2">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small">
                        <span class="fw-semibold">{{ $row['name'] }}</span>
                        <span class="text-muted">
                            {{ __(':n شخص مهتم', ['n' => $row['people']]) }}
                            · <i class="bi bi-heart" aria-hidden="true"></i> {{ $row['favorites'] }}
                            · <i class="bi bi-cart" aria-hidden="true"></i> {{ $row['carts'] }}
                        </span>
                    </div>
                    <form method="POST" action="{{ route('seller.insights.discount', $row['id']) }}" class="d-flex flex-wrap gap-2 mt-2">
                        @csrf
                        <select name="percent" class="form-select form-select-sm w-auto" aria-label="{{ __('نسبة الخصم') }}">
                            @foreach ($percents as $p)
                                <option value="{{ $p }}" @selected($p === 10)>{{ __('خصم :n%', ['n' => $p]) }}</option>
                            @endforeach
                        </select>
                        <select name="days" class="form-select form-select-sm w-auto" aria-label="{{ __('مدة الخصم') }}">
                            @foreach ([1, 3, 7] as $d)
                                <option value="{{ $d }}" @selected($d === 3)>{{ __('لمدة :n يوم', ['n' => $d]) }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-success btn-sm">{{ __('ابعتلهن الخصم') }}</button>
                    </form>
                </div>
            @empty
                <p class="text-muted small mb-0">{{ __('لسا ما حدا حط منتجاتك بالمفضلة أو بالسلة.') }}</p>
            @endforelse
        </div>
    </section>
</div>
@endsection
