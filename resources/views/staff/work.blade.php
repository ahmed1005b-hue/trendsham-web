@extends('layouts.app')

@section('title', __('شغلي اليوم'))

@section('content')
@include('staff._nav', ['title' => __('شغلي اليوم')])
<div class="container mb-5">
    <div class="row g-4">
        <div class="col-lg-8">
            <p class="text-muted">{{ __('كل شي ناطرك، الأعجل فوق. اكبس «أنا بستلمها» كرمال ما يشتغل غيرك على نفس الشغلة.') }}</p>
            @forelse ($items as $item)
                <div class="card card-body mb-2" data-work-item="{{ $item['type'] }}-{{ $item['id'] }}">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <div class="fw-bold">{{ $item['title'] }}</div>
                            <div class="small text-muted" translate="no">{{ $item['subtitle'] }}</div>
                            @if ($item['since'])
                                <div class="small text-muted">{{ __('من :time', ['time' => \Illuminate\Support\Carbon::parse($item['since'])->format('Y-m-d H:i')]) }}</div>
                            @endif
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            @if ($item['claim'] && $item['claim']['mine'])
                                <span class="badge bg-success">{{ __('معك') }}</span>
                            @elseif ($item['claim'])
                                <span class="badge bg-secondary" data-claimed-by>{{ __('مع') }} <span translate="no">{{ $item['claim']['name'] }}</span></span>
                            @endif
                            <a href="{{ $item['url'] }}" class="btn btn-outline-primary btn-sm">{{ __('افتح') }}</a>
                            @if (! $item['claim'])
                                <form method="POST" action="{{ route('staff.work.claim') }}" class="m-0">
                                    @csrf
                                    <input type="hidden" name="type" value="{{ $item['type'] }}">
                                    <input type="hidden" name="id" value="{{ $item['id'] }}">
                                    <button class="btn btn-primary btn-sm" data-claim>{{ __('أنا بستلمها') }}</button>
                                </form>
                            @elseif ($item['claim']['mine'] || $area === 'admin')
                                <form method="POST" action="{{ route('staff.work.release') }}" class="m-0">
                                    @csrf
                                    <input type="hidden" name="type" value="{{ $item['type'] }}">
                                    <input type="hidden" name="id" value="{{ $item['id'] }}">
                                    <button class="btn btn-outline-secondary btn-sm" data-release>{{ __('اتركها') }}</button>
                                </form>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="alert alert-success">{{ __('ما في شي ناطرك هلق.') }}</div>
            @endforelse
        </div>

        <div class="col-lg-4">
            <div class="card card-body mb-3" data-shift-notes>
                <h2 class="h6"><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>{{ __('تسليم الوردية') }}</h2>
                @forelse ($notes as $note)
                    <div class="border-top pt-2 mt-2 small">
                        <div class="text-muted">@if ($note['mine']){{ __('أنت') }}@else<span translate="no">{{ $note['name'] }}</span>@endif · {{ \Illuminate\Support\Carbon::parse($note['at'])->format('Y-m-d H:i') }}</div>
                        @if ($note['done'])
                            <div><strong>{{ __('خلّص:') }}</strong> <span style="white-space: pre-line" translate="no">{{ $note['done'] }}</span></div>
                        @endif
                        @if ($note['pending'])
                            <div><strong>{{ __('لسا معلّق:') }}</strong> <span style="white-space: pre-line" translate="no">{{ $note['pending'] }}</span></div>
                        @endif
                    </div>
                @empty
                    <p class="small text-muted mb-0">{{ __('ما في ملاحظات تسليم آخر 24 ساعة.') }}</p>
                @endforelse
            </div>

            <form method="POST" action="{{ route('staff.shift-notes.store') }}" class="card card-body">
                @csrf
                <h2 class="h6">{{ __('اكتب ملاحظة لآخر دوامك') }}</h2>
                <label class="form-label small mb-1" for="note-done">{{ __('شو خلّصت') }}</label>
                <textarea name="done" id="note-done" rows="2" maxlength="2000" class="form-control form-control-sm mb-2">{{ old('done') }}</textarea>
                <label class="form-label small mb-1" for="note-pending">{{ __('شو لسا معلّق') }}</label>
                <textarea name="pending" id="note-pending" rows="2" maxlength="2000" class="form-control form-control-sm mb-2">{{ old('pending') }}</textarea>
                <button class="btn btn-primary btn-sm">{{ __('احفظ الملاحظة') }}</button>
            </form>
        </div>
    </div>
</div>
@endsection
