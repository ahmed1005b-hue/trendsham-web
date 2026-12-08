@extends('layouts.app')

@section('title', __('دليل الموظف'))

@section('content')
@include('staff._nav', ['title' => __('دليل الموظف')])
<div class="container mb-5">
    <p class="text-muted">{{ __('خطوات كل حالة متكررة، كرمال الكل يشتغل بنفس الطريقة.') }}</p>
    <div class="row g-3">
        @forelse ($guides as $guide)
            <div class="col-md-6">
                <div class="card card-body h-100" data-guide="{{ $guide->id }}">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                        <h2 class="h6 mb-0" translate="no">{{ $guide->title }}</h2>
                        <span class="badge bg-secondary-subtle text-secondary">{{ $guide->section ? __($sections[$guide->section] ?? $guide->section) : __('عام') }}</span>
                    </div>
                    <ol class="mb-2 ps-3" translate="no">
                        @foreach ($guide->stepList() as $step)
                            <li>{{ $step }}</li>
                        @endforeach
                    </ol>
                    @if ($area === 'admin')
                        <details class="mt-auto">
                            <summary class="small text-primary">{{ __('تعديل') }}</summary>
                            <form method="POST" action="{{ route('staff.guide.update', $guide) }}" class="mt-2">
                                @csrf
                                @method('PUT')
                                @include('staff._guide-fields', ['guide' => $guide])
                                <div class="d-flex gap-2">
                                    <button class="btn btn-primary btn-sm">{{ __('احفظ') }}</button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('staff.guide.destroy', $guide) }}" class="mt-2" data-confirm="{{ __('حذف هالحالة من الدليل؟') }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-outline-danger btn-sm">{{ __('احذف') }}</button>
                            </form>
                        </details>
                    @endif
                </div>
            </div>
        @empty
            <div class="col-12"><div class="alert alert-secondary">{{ __('الدليل فاضي.') }}</div></div>
        @endforelse
    </div>

    @if ($area === 'admin')
        <form method="POST" action="{{ route('staff.guide.store') }}" class="card card-body mt-4" data-guide-create>
            @csrf
            <h2 class="h6">{{ __('ضيف حالة جديدة') }}</h2>
            @include('staff._guide-fields', ['guide' => null])
            <div><button class="btn btn-primary btn-sm">{{ __('ضيف') }}</button></div>
        </form>
    @endif
</div>
@endsection
