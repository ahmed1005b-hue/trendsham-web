{{-- إثبات التسليم لطرد مُسلَّم: الرمز أو صورة الطرد أو تسجيل فريق المنصة. يحتاج $parcel. --}}
@if ($deliveryProof = app(\App\Shipping\DeliveryProof::class)->summary($parcel))
    <div class="small mb-1" data-delivery-proof>
        <i class="bi bi-patch-check-fill text-success" aria-hidden="true"></i>
        {{ __('إثبات التسليم:') }} {{ $deliveryProof['label'] }}
        @if ($parcel->delivered_at)
            <span class="text-muted">— {{ $parcel->delivered_at->format('Y-m-d H:i') }}</span>
        @endif
        @if ($deliveryProof['photo_url'])
            <a href="{{ $deliveryProof['photo_url'] }}" target="_blank" rel="noopener" class="d-block mt-1">
                <img src="{{ $deliveryProof['photo_url'] }}" alt="{{ __('صورة الطرد عند التسليم') }}" class="rounded border" style="max-width: 160px; max-height: 160px; object-fit: cover;">
            </a>
        @endif
    </div>
@endif
