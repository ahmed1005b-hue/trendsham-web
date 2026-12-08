<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="UTF-8">
    <style>
        body { font-size: 12px; color: #1f2937; direction: {{ $direction }}; text-align: center; }
        .frame { border: 2px solid #0B5F4A; padding: 10px 8px; }
        .store { font-size: 20px; font-weight: bold; color: #0B5F4A; margin-bottom: 6px; }
        .thanks { font-size: 22px; font-weight: bold; color: #C9962C; margin: 8px 0 4px; }
        .msg { font-size: 12px; line-height: 1.7; margin-bottom: 8px; }
        .coupon { border: 2px dashed #C9962C; padding: 8px; margin: 8px 0; }
        .coupon .value { font-size: 20px; font-weight: bold; color: #0B5F4A; }
        .muted { color: #6b7280; font-size: 9px; }
        .brand { font-size: 11px; font-weight: bold; color: #0B5F4A; margin-top: 6px; }
        .brand span { color: #C9962C; }
    </style>
</head>
<body>
<div class="frame">
    <div class="store">{{ $vendor->store_name }}</div>
    <div class="thanks">{{ $customerName !== '' ? __('شكراً :name', ['name' => $customerName]) : __('شكراً لإلك') }}</div>
    <div class="msg">{{ __('سعدنا كتير إنك اشتريت منا. نتمنى يعجبك طلبك، ونستناك ترجع تزورنا.') }}</div>

    @if ($coupon)
        <div class="coupon">
            <div>{{ __('هدية لطلبك الجاي') }}</div>
            <div class="value">{{ $coupon->campaign->valueLabel() }}</div>
            <div class="muted">
                {{ __('الكوبون صار بمحفظتك بتريندشام، وبيشتغل على منتجات متجرنا.') }}
                @if ($coupon->expires_at)
                    {{ __('صالح لحد :date', ['date' => $coupon->expires_at->format('Y-m-d')]) }}
                @endif
            </div>
        </div>
    @endif

    <barcode code="{{ $storeUrl }}" type="QR" size="0.8" error="M" disableborder="1" />
    <div class="muted">{{ __('امسح الرمز لتزور متجرنا') }}</div>
    <div class="brand">تريند<span>شام</span></div>
</div>
</body>
</html>
