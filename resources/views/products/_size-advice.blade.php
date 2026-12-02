{{-- مساعد المقاسات: المقاس المقترح للزبون من طوله ووزنه ومرتجعات المقاس. --}}
@php $user = auth()->user(); @endphp
<div class="border rounded p-2 mb-3 small" id="size-advice" style="background: var(--ts-surface-2, #f6f7f9);">
    @if ($sizeAdvice['status'] === 'ok')
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <i class="bi bi-rulers text-primary" aria-hidden="true"></i>
            <span>{{ __('المقاس المقترح إلك:') }}</span>
            <strong class="fs-6" translate="no" data-ts-suggested-size>{{ $sizeAdvice['size'] }}</strong>
            <button class="btn btn-link btn-sm p-0 ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#size-advice-form" aria-expanded="false" aria-controls="size-advice-form">{{ __('تعديل طولك ووزنك') }}</button>
        </div>
        @foreach ($sizeAdvice['notes'] as $note)
            <div class="text-muted mt-1">{{ $note }}</div>
        @endforeach
    @elseif ($sizeAdvice['status'] === 'needs_measurements')
        <div><i class="bi bi-rulers text-primary" aria-hidden="true"></i> {{ __('اعرف مقاسك: اكتب طولك ووزنك مرة وحدة، ونقترح عليك المقاس على كل قطعة لبس.') }}</div>
    @else
        <div>
            <i class="bi bi-rulers text-primary" aria-hidden="true"></i>
            <a href="{{ route('login') }}">{{ __('سجّل دخولك') }}</a> {{ __('لنقترح عليك مقاسك على هذه القطعة.') }}
        </div>
    @endif

    @if ($user)
        <form action="{{ route('profile.measurements.update') }}" method="POST" id="size-advice-form"
              class="mt-2 {{ $sizeAdvice['status'] === 'ok' && ! $errors->hasAny(['height_cm', 'weight_kg']) ? 'collapse' : '' }}">
            @csrf
            @method('PUT')
            <div class="row g-2 align-items-end">
                <div class="col-6 col-sm-3">
                    <label class="form-label small mb-1" for="height_cm">{{ __('الطول (سم)') }}</label>
                    <input type="number" name="height_cm" id="height_cm" class="form-control form-control-sm" min="100" max="230" required
                           value="{{ old('height_cm', $user->height_cm) }}" placeholder="170">
                </div>
                <div class="col-6 col-sm-3">
                    <label class="form-label small mb-1" for="weight_kg">{{ __('الوزن (كغ)') }}</label>
                    <input type="number" name="weight_kg" id="weight_kg" class="form-control form-control-sm" min="25" max="250" required
                           value="{{ old('weight_kg', $user->weight_kg) }}" placeholder="70">
                </div>
                @unless ($user->gender)
                    <div class="col-12 col-sm-3">
                        <select name="gender" class="form-select form-select-sm" aria-label="{{ __('الجنس') }}">
                            <option value="">{{ __('الجنس (اختياري)') }}</option>
                            <option value="male">{{ __('ذكر') }}</option>
                            <option value="female">{{ __('أنثى') }}</option>
                        </select>
                    </div>
                @endunless
                <div class="col-12 col-sm-3">
                    <button type="submit" class="btn btn-primary btn-sm w-100">{{ __('اقترح مقاسي') }}</button>
                </div>
            </div>
            @error('height_cm') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
            @error('weight_kg') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
        </form>
    @endif
</div>
