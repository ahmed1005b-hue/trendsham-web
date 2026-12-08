{{-- قائمة «رد جاهز» فوق خانة الرد: تختار رداً فيُكتب في الخانة والاسم في مكانه. --}}
@php $cannedReplies = app(\App\Services\StaffReplyBook::class)->list(auth()->user(), $name); @endphp
<div class="d-flex flex-wrap gap-2 align-items-center mb-2">
    @if ($cannedReplies !== [])
        <label class="small text-muted" for="canned-{{ $target }}">{{ __('رد جاهز') }}</label>
        <select id="canned-{{ $target }}" class="form-select form-select-sm w-auto" data-canned-reply="{{ $target }}">
            <option value="">{{ __('اختار رد...') }}</option>
            @foreach ($cannedReplies as $reply)
                <option value="{{ $reply['body'] }}" translate="no">{{ $reply['title'] }}</option>
            @endforeach
        </select>
    @endif
    <a href="{{ route('staff.replies.index') }}" class="small">{{ $cannedReplies === [] ? __('ضيف ردود جاهزة') : __('إدارة الردود') }}</a>
</div>
@once
    @push('scripts')
    <script>
        document.querySelectorAll('[data-canned-reply]').forEach(function (select) {
            select.addEventListener('change', function () {
                const input = document.getElementById(select.dataset.cannedReply);
                if (input && select.value) {
                    input.value = select.value;
                    input.focus();
                }
                select.value = '';
            });
        });
    </script>
    @endpush
@endonce
