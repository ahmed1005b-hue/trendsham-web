@extends('layouts.app')

@section('title', 'طلب #{{ $order->order_number }} - تريندشام')

@section('styles')
<style>
    .ts-order-header-card {
        background: #fff;
        border: 1px solid #ECE4D3;
        border-radius: 14px;
        padding: 1.5rem;
        margin-bottom: 1.5rem;
    }
    .ts-order-item-card {
        background: #fff;
        border: 1px solid #ECE4D3;
        border-radius: 12px;
        padding: 1rem;
        margin-bottom: 1rem;
        display: flex;
        align-items: center;
        gap: 1rem;
    }
    .ts-order-thumb {
        width: 70px;
        height: 70px;
        border-radius: 10px;
        background: linear-gradient(160deg, #F3EEE1, #E9E1CC);
        display: flex;
        align-items: center;
        justify-content: center;
        overflow: hidden;
        flex-shrink: 0;
    }
    .ts-order-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .ts-order-item-card img { max-width: 100%; height: auto; display: block; }
    .ts-order-item-card .flex-grow-1 { min-width: 0; flex: 1 1 auto; }
    .ts-order-item-card > div { min-width: 0; }
    .ts-shipping-card {
        background: #FBF7F0;
        border: 1px solid #ECE4D3;
        border-radius: 14px;
        padding: 1.5rem;
    }
    .ts-status-select {
        background: #fff;
        border: 1px solid #ECE4D3;
        border-radius: 10px;
        padding: .5rem 1rem;
        font-family: 'Tajawal', sans-serif;
    }
    .ts-status-label {
        font-weight: 700;
        font-family: 'Reem Kufi', sans-serif;
        text-transform: uppercase;
        letter-spacing: .03em;
        font-size: .8rem;
    }
</style>
@endsection

@section('content')
<div class="container-fluid px-4">
    @if (session('success'))
        <div class="alert alert-success mt-3">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger mt-3">{{ session('error') }}</div>
    @endif

    <nav class="navbar ts-header mb-4">
        <div class="container">
            <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - الطلب</span>
            <div class="d-flex gap-2">
                @unless (in_array($parcel->status, App\Models\Shipment::CLOSED, true))
                    <a href="{{ route('seller.orders.label', $order) }}" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
                        <i class="bi bi-printer" aria-hidden="true"></i> {{ __('طباعة ملصق الشحنة') }}
                    </a>
                @endunless
                @unless (in_array($parcel->status, App\Models\Shipment::CLOSED, true))
                    <form method="POST" action="{{ route('seller.orders.thank-you-card.store', $order) }}" target="_blank" class="d-flex gap-1" data-thank-you-card>
                        @csrf
                        <select name="percent" class="form-select form-select-sm w-auto" aria-label="{{ __('خصم للطلب الجاي') }}">
                            <option value="0">{{ __('بلا خصم') }}</option>
                            @foreach (App\Coupons\SellerTargetedCoupons::THANK_YOU_PERCENTS as $p)
                                <option value="{{ $p }}" @selected($p === 10)>{{ __('خصم :n% للطلب الجاي', ['n' => $p]) }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-outline-success btn-sm text-nowrap">
                            <i class="bi bi-heart" aria-hidden="true"></i> {{ __('بطاقة شكر') }}
                        </button>
                    </form>
                @endunless
                <a href="{{ route('seller.orders.index') }}" class="btn btn-outline-secondary btn-sm">كل الطلبات</a>
            </div>
        </div>
    </nav>

    <!-- معلومات الطلب -->
    <div class="row mb-4">
        <div class="col-lg-4">
            <div class="ts-order-header-card">
                <h6 class="text-muted small mb-2">رقم الطلب</h6>
                <h3 class="mb-2 fw-bold">{{ $order->order_number }}</h3>
                <p class="mb-2"><span class="ts-status-label ts-status-{{ $parcel->status }}">{{ __($parcel->statusLabel()) }}</span></p>
                <p class="small mb-2"><i class="bi {{ $parcel->delivery_mode === 'pickup' ? 'bi-shop' : ($parcel->delivery_mode === 'self' ? 'bi-scooter' : 'bi-truck') }}" aria-hidden="true"></i> {{ $parcel->deliveryModeLabel() }}</p>
                @if ($parcel->isSellerDelivered())
                    @if ($parcel->cod_amount > 0)
                        <div class="ts-cod-box mb-2">
                            {{ $parcel->delivery_mode === 'pickup' ? __('حصّل من الزبون عند استلامه من محلك:') : __('حصّل من الزبون عند التسليم:') }}
                            <strong>{{ number_format($parcel->cod_amount / 100) }} ل.س</strong>
                        </div>
                    @elseif ($order->payment_status === 'paid')
                        <p class="small text-success mb-2"><i class="bi bi-check2-circle" aria-hidden="true"></i> {{ __('الطلب مدفوع مسبقاً، لا تحصّل شيئاً من الزبون.') }}</p>
                    @endif
                @endif
                @if ($isShared)
                    <p class="small text-muted mb-2">{{ __('في الطلب منتجات من متاجر أخرى؛ أنت تدير طردك فقط.') }}</p>
                @endif
                <p class="mb-0 small text-muted">
                    <i class="bi bi-calendar me-1"></i>
                    {{ $order->created_at->format('d M Y, h:i A') }}
                </p>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="ts-order-header-card">
                {{-- مبلغ طرد هذا المتجر وحده: لا يرى البائع مبالغ المتاجر الأخرى في الطلب --}}
                <h6 class="text-muted small mb-2">{{ __('قيمة طردك') }}</h6>
                <h3 class="mb-0 fw-bold">{{ number_format($parcelTotals['total'] / 100) }} ل.س</h3>
                @if ($parcelTotals['discount'] > 0)
                    <p class="mb-0 small text-muted">{{ __('الخصم:') }} {{ number_format($parcelTotals['discount'] / 100) }} ل.س</p>
                @endif
                @if ($parcelTotals['shipping_fee'] > 0)
                    <p class="mb-0 small text-muted">{{ __('أجرة شحن طردك:') }} {{ number_format($parcelTotals['shipping_fee'] / 100) }} ل.س</p>
                @endif
            </div>
        </div>
        <div class="col-lg-4">
            <div class="ts-order-header-card">
                <h6 class="text-muted small mb-2">{{ __('حالة طردك') }}</h6>
                @if ($nextStatuses)
                    <form action="{{ route('seller.orders.updateStatus', $order) }}" method="POST" enctype="multipart/form-data"
                          data-confirm-when="status=cancelled" data-confirm="{{ __('إلغاء طردك نهائي ولا يمكن التراجع عنه، وسيُبلَّغ العميل. متأكد؟') }}">
                        @csrf
                        <div class="d-flex gap-2 mb-2">
                            <select name="status" class="ts-status-select">
                                @foreach ($nextStatuses as $key)
                                    <option value="{{ $key }}">{{ __(App\Models\Shipment::labelFor($key, $parcel->delivery_mode)) }}</option>
                                @endforeach
                            </select>
                            <button class="btn btn-primary btn-sm px-3">تحديث</button>
                        </div>
                        <input type="text" name="tracking_number" class="form-control form-control-sm" maxlength="255" dir="ltr"
                               value="{{ old('tracking_number', $parcel->tracking_number) }}" placeholder="{{ __('رقم التتبع من شركة الشحن (عند الشحن)') }}">
                        @if (in_array('delivered', $nextStatuses, true))
                            {{-- إثبات التسليم: رمز الزبون أو صورة الطرد (واحد منهما يكفي) --}}
                            <div class="border rounded p-2 mt-2 small d-none" data-delivery-proof-fields>
                                <div class="fw-bold mb-1"><i class="bi bi-shield-check" aria-hidden="true"></i> {{ __('إثبات التسليم') }}</div>
                                <label class="form-label small mb-1" for="delivery_code">{{ __('رمز الاستلام من الزبون') }}</label>
                                <input type="text" name="delivery_code" id="delivery_code" class="form-control form-control-sm mb-2" inputmode="numeric" maxlength="4" dir="ltr" autocomplete="off" placeholder="1234">
                                <label class="form-label small mb-1" for="delivery_photo">{{ __('أو صوّر الطرد عند التسليم') }}</label>
                                <input type="file" name="delivery_photo" id="delivery_photo" class="form-control form-control-sm" accept="image/*" capture="environment">
                                @error('delivery_photo') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                            </div>
                        @endif
                        @if (in_array('cancelled', $nextStatuses, true))
                            <textarea name="reason" class="form-control form-control-sm mt-2 d-none" rows="2" maxlength="500" data-cancel-reason
                                      placeholder="{{ __('سبب الإلغاء (يصل للزبون)') }}">{{ old('reason') }}</textarea>
                        @endif
                    </form>
                    @if (in_array('delivered', $nextStatuses, true))
                        <script>
                            (() => {
                                const box = document.querySelector('[data-delivery-proof-fields]');
                                const select = box.closest('form').querySelector('select[name=status]');
                                const sync = () => box.classList.toggle('d-none', select.value !== 'delivered');
                                select.addEventListener('change', sync);
                                sync();
                            })();
                        </script>
                    @endif
                    @if (in_array('cancelled', $nextStatuses, true))
                        <script>
                            (() => {
                                const reason = document.querySelector('[data-cancel-reason]');
                                const select = reason.form.querySelector('select[name=status]');
                                const sync = () => {
                                    const cancelling = select.value === 'cancelled';
                                    reason.classList.toggle('d-none', ! cancelling);
                                    reason.required = cancelling;
                                };
                                select.addEventListener('change', sync);
                                sync();
                            })();
                        </script>
                    @endif
                @else
                    <p class="small text-muted mb-0">{{ __('لا توجد خطوة تالية لطردك.') }}</p>
                @endif
                @include('shipments._delivery-proof', ['parcel' => $parcel])
                @if ($canRecordRefusal)
                    <form action="{{ route('seller.orders.refused', $order) }}" method="POST" class="mt-2"
                          data-confirm="{{ $parcel->delivery_mode === 'pickup' ? __('الزبون لم يحضر لاستلام طردك؟ سيُلغى الطرد وتعود كمياته للمخزون، ويُمنع الزبون من الدفع عند الاستلام شهراً.') : __('الزبون رفض استلام طردك؟ سيُلغى الطرد وتعود كمياته للمخزون، وتُضاف أجرة التوصيل لمحفظتك ديناً على الزبون.') }}">
                        @csrf
                        <button class="btn btn-outline-danger btn-sm w-100">
                            <i class="bi bi-x-octagon" aria-hidden="true"></i>
                            {{ $parcel->delivery_mode === 'pickup' ? __('الزبون لم يحضر للاستلام') : __('الزبون رفض الاستلام') }}
                        </button>
                    </form>
                @endif
                @if (! $parcel->isSellerDelivered() && in_array($parcel->status, ['shipped', 'in_transit'], true))
                    <p class="small text-muted mt-2 mb-0"><i class="bi bi-info-circle" aria-hidden="true"></i> {{ __(App\Services\SellerOrderService::PLATFORM_DELIVERS) }}</p>
                @endif
                @if ($parcel->tracking_number)
                    <p class="small mt-2 mb-0">{{ __('رقم التتبع:') }} <span dir="ltr">{{ $parcel->tracking_number }}</span></p>
                @endif
            </div>
        </div>
    </div>

    <!-- معلومات العميل والشحن -->
    <div class="row mb-4">
        <div class="col-lg-8">
            <div class="ts-shipping-card">
                <h6 class="mb-3"><i class="bi bi-person me-1"></i> معلومات العميل</h6>
                <div class="row g-3">
                    <div class="col-md-6">
                        <p class="mb-1"><strong>الاسم:</strong> {{ $order->user->name }}</p>
                        <p class="mb-1"><strong>الهاتف:</strong> {{ $order->shipping_phone }}</p>
                    </div>
                    <div class="col-md-6">
                        <p class="mb-1"><strong>البريد الإلكتروني:</strong> {{ $order->user->email ?? 'غير محدد' }}</p>
                    </div>
                </div>
                <hr class="my-3">
                <h6 class="mb-3"><i class="bi bi-geo-alt me-1"></i> عنوان التوصيل</h6>
                <p class="mb-2"><span class="badge bg-light text-dark border"><i class="bi {{ $order->delivery_method === 'center' ? 'bi-shop' : 'bi-house-door' }}" aria-hidden="true"></i>
                    {{ $order->delivery_method === 'center' ? __('الزبون يستلم من مركز شحن') : __('توصيل للبيت') }}</span></p>
                <p class="mb-0">{{ $order->shipping_address }}</p>
                @php $sellerProfile = auth()->user()->sellerProfile; @endphp
                @if ($sellerProfile?->courier_pickup)
                    <p class="small text-muted mt-2 mb-0"><i class="bi bi-truck" aria-hidden="true"></i> {{ __('سيأتي مندوب كرم لاستلام الطرد من متجرك.') }}</p>
                @elseif ($sellerProfile?->dropoffCenter)
                    <p class="small text-muted mt-2 mb-0"><i class="bi bi-truck" aria-hidden="true"></i> {{ __('سلّم الطرد في مركز كرم:') }} <span translate="no">{{ $sellerProfile->dropoffCenter->name }} - {{ $sellerProfile->dropoffCenter->address }} ({{ $sellerProfile->dropoffCenter->phone }})</span></p>
                @else
                    <p class="small text-warning mt-2 mb-0"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> {{ __('لم تختر مركز تسليم بعد.') }} <a href="{{ route('seller.store.edit') }}">{{ __('اختره من إعدادات المتجر') }}</a></p>
                @endif
            </div>
        </div>
        <div class="col-lg-4">
            <div class="ts-order-header-card">
                <h6 class="text-muted small mb-2">ملخص المنتجات</h6>
                <ul class="list-unstyled mb-0">
                    @php $totalItems = 0; @endphp
                    @foreach ($order->items->where('vendor_id', $vendor->id) as $item)
                        <li class="mb-2 d-flex justify-content-between align-items-start">
                            <div>
                                <div class="fw-bold small translate-no">{{ $item->product_name }} @if ($item->is_gift) <span class="badge text-bg-warning">هدية</span>@endif</div>
                                <div class="text-muted small">× {{ $item->quantity }}</div>
                            </div>
                            <div class="fw-bold">{{ $item->formatted_subtotal }}</div>
                        </li>
                        @php $totalItems += $item->quantity; @endphp
                    @endforeach
                    <li class="mt-3 pt-3 border-top">
                        <div class="fw-bold d-flex justify-content-between">
                            <span>إجمالي منتجاتك:</span>
                            <span>{{ number_format($order->items->where('vendor_id', $vendor->id)->sum('subtotal') / 100) }} ل.س</span>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </div>

    <!-- تفاصيل المنتجات -->
    <div class="row mb-4">
        <div class="col-12">
            <h6 class="mb-3">تفاصيل طلباتك</h6>
            <div class="card">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width: 10%;">الصورة</th>
                                <th style="width: 40%;">المنتج</th>
                                <th style="width: 15%;">الكمية</th>
                                <th style="width: 15%;">السعر الفردي</th>
                                <th style="width: 20%;">المجموع</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($order->items->where('vendor_id', $vendor->id) as $item)
                                <tr>
                                    <td>
                                        <div style="width: 50px; height: 50px; border-radius: 8px; background: linear-gradient(160deg, #F3EEE1, #E9E1CC); display: flex; align-items: center; justify-content: center; overflow: hidden;">
                                            @if ($item->product && $item->product->primaryImage)
                                                <img src="{{ $item->product->primaryImage->thumb_url }}" alt="{{ $item->product_name }}" style="width: 100%; height: 100%; object-fit: cover; display: block;">
                                            @else
                                                <i class="bi bi-box-seam" style="color: var(--ts-emerald); font-size: 1.5rem;"></i>
                                            @endif
                                        </div>
                                    </td>
                                    <td translate="no">{{ $item->product_name }} @if ($item->is_gift) <span class="badge text-bg-warning">هدية</span>@endif</td>
                                    <td>{{ $item->quantity }} وحدة</td>
                                    <td>{{ number_format($item->unit_price / 100) }} ل.س</td>
                                    <td class="fw-bold">{{ $item->formatted_subtotal }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>
@endsection
