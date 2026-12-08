{{-- أول ما يفتح الموظف لوحته: آخر ملاحظة تسليم وردية من زميل (آخر 24 ساعة). --}}
@php
    $handover = \App\Models\ShiftNote::query()->with('user:id,first_name,last_name')
        ->where('user_id', '!=', auth()->id())
        ->where('created_at', '>=', now()->subHours(\App\Models\ShiftNote::SHOW_HOURS))
        ->latest()->latest('id')->first();
@endphp
@if ($handover)
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-start gap-2" data-handover-alert>
        <div>
            <div class="fw-bold mb-1"><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>{{ __('ملاحظة تسليم من') }} <span translate="no">{{ $handover->user?->first_name ?: $handover->user?->name }}</span></div>
            @if ($handover->pending)
                <div class="small"><strong>{{ __('لسا معلّق:') }}</strong> <span style="white-space: pre-line" translate="no">{{ $handover->pending }}</span></div>
            @endif
            @if ($handover->done)
                <div class="small"><strong>{{ __('خلّص:') }}</strong> <span style="white-space: pre-line" translate="no">{{ $handover->done }}</span></div>
            @endif
        </div>
        <a href="{{ route('staff.work') }}" class="btn btn-sm btn-outline-primary">{{ __('شغلي اليوم') }}</a>
    </div>
@endif
