@extends('layouts.app')

@section('title', __('استوديو الصور').' - '.$product->name)

@section('content')
<nav class="navbar ts-header mb-4">
    <div class="container">
        <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - {{ __('استوديو الصور') }}</span>
        <a href="{{ route('seller.products.edit', $product) }}" class="btn btn-outline-secondary btn-sm">{{ __('رجوع للمنتج') }}</a>
    </div>
</nav>

<div class="container mb-5" style="max-width: 900px;">
    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <p class="text-muted">{{ __('شلنا خلفية الصورة. اختر الخلفية اللي بتعجبك، وبتنحفظ مكان الصورة الحالية. الصورة الأصلية بتضل محفوظة وبتقدر ترجع لها.') }}</p>

    <form action="{{ route('seller.products.images.studio.apply', [$product, $image]) }}" method="POST" data-ts-studio-form>
        @csrf
        <div class="row row-cols-2 row-cols-md-4 g-3 mb-3">
            @foreach ($scenes as $scene)
                <div class="col">
                    <label class="d-block border rounded p-1 text-center h-100" style="cursor: pointer;">
                        <input type="radio" name="scene" value="{{ $scene['key'] }}" class="form-check-input d-block mx-auto mb-1" @checked($loop->first) required>
                        <img src="{{ $scene['preview'] }}" alt="{{ $scene['label'] }}" class="img-fluid rounded" width="360" height="360">
                        <span class="small d-block mt-1">{{ $scene['label'] }}</span>
                    </label>
                </div>
            @endforeach
        </div>
        @error('scene') <div class="text-danger small mb-3">{{ $message }}</div> @enderror
        <button type="submit" class="btn btn-primary w-100">
            <i class="bi bi-magic" aria-hidden="true"></i> {{ __('استخدم هذه الخلفية') }}
        </button>
    </form>

    @if ($image->original_path)
        <form action="{{ route('seller.products.images.studio.restore', [$product, $image]) }}" method="POST" class="mt-3">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-outline-secondary w-100">{{ __('رجوع للصورة الأصلية') }}</button>
        </form>
    @endif
</div>
@endsection
