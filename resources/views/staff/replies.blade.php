@extends('layouts.app')

@section('title', __('ردود جاهزة'))

@section('content')
@include('staff._nav', ['title' => __('ردود جاهزة')])
<div class="container mb-5">
    <div class="row g-4">
        <div class="col-lg-7">
            <p class="text-muted">{{ __('بتلاقي هالردود تحت خانة الكتابة بمحادثات الزبائن ودعم البائعين. :name بيتبدل باسم الشخص لحاله.', ['name' => \App\Models\StaffReply::placeholder()]) }}</p>
            @forelse ($replies as $reply)
                <div class="card card-body mb-2" data-staff-reply="{{ $reply['id'] }}">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="fw-bold" translate="no">{{ $reply['title'] }}</div>
                            <div class="small text-muted" style="white-space: pre-line" translate="no">{{ $reply['body'] }}</div>
                        </div>
                        @if ($reply['can_delete'])
                            <form method="POST" action="{{ route('staff.replies.destroy', $reply['id']) }}" class="m-0" data-confirm="{{ __('حذف هالرد؟') }}">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-outline-danger btn-sm">{{ __('احذف') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            @empty
                <div class="alert alert-secondary">{{ __('لسا ما في ردود جاهزة. ضيف أول واحد.') }}</div>
            @endforelse
        </div>
        <div class="col-lg-5">
            <form method="POST" action="{{ route('staff.replies.store') }}" class="card card-body">
                @csrf
                <h2 class="h6">{{ __('رد جديد') }}</h2>
                <label class="form-label small mb-1" for="reply-title">{{ __('العنوان') }}</label>
                <input name="title" id="reply-title" value="{{ old('title') }}" maxlength="80" required class="form-control form-control-sm mb-2" placeholder="{{ __('مثلاً: مدة التوصيل') }}">
                <label class="form-label small mb-1" for="reply-body">{{ __('نص الرد') }}</label>
                <textarea name="body" id="reply-body" rows="4" maxlength="2000" required class="form-control form-control-sm mb-2">{{ old('body', __('أهلاً :name، ', ['name' => \App\Models\StaffReply::placeholder()])) }}</textarea>
                <button class="btn btn-primary btn-sm">{{ __('احفظ الرد') }}</button>
            </form>
        </div>
    </div>
</div>
@endsection
