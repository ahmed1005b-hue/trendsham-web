@php $fieldId = 'guide-'.($guide?->id ?? 'new'); @endphp
<label class="form-label small mb-1" for="{{ $fieldId }}-title">{{ __('العنوان') }}</label>
<input name="title" id="{{ $fieldId }}-title" value="{{ $guide?->title }}" maxlength="120" required class="form-control form-control-sm mb-2">
<label class="form-label small mb-1" for="{{ $fieldId }}-section">{{ __('القسم') }}</label>
<select name="section" id="{{ $fieldId }}-section" class="form-select form-select-sm mb-2">
    <option value="">{{ __('عام') }}</option>
    @foreach ($sections as $value => $label)
        <option value="{{ $value }}" @selected($guide?->section === $value)>{{ __($label) }}</option>
    @endforeach
</select>
<label class="form-label small mb-1" for="{{ $fieldId }}-steps">{{ __('الخطوات (سطر لكل خطوة)') }}</label>
<textarea name="steps" id="{{ $fieldId }}-steps" rows="5" maxlength="5000" required class="form-control form-control-sm mb-2">{{ $guide?->steps }}</textarea>
