@extends('layouts.app')

@section('title', 'الطلبات - تريندشام')

@section('styles')
<style>
    .ts-stat-card {
        background: #fff;
        border: 1px solid #ECE4D3;
        border-radius: 14px;
        padding: 1rem 1.25rem;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .ts-stat-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: grid;
        place-items: center;
        font-size: 1.35rem;
    }
    .ts-stat-icon.bg-primary { background: #0B5F4A15; color: #0B5F4A; }
    .ts-stat-icon.bg-warning { background: #C9962C15; color: #C9962C; }
    .ts-stat-icon.bg-info { background: #0B5F4A15; color: #0B5F4A; }
    .ts-stat-icon.bg-success { background: #C9962C15; color: #C9962C; }
    .ts-stat-info h5 { margin: 0; font-size: 1.5rem; font-weight: 800; color: #1F2A24; font-family: 'Reem Kufi', sans-serif; }
    .ts-stat-info p { margin: .1rem 0 0; font-size: .85rem; color: #6B7A72; font-family: 'Tajawal', sans-serif; }
    .ts-view-pill {
        display: inline-flex;
        align-items: center;
        gap: .4rem;
        padding: .45rem .9rem;
        border: 1px solid #ECE4D3;
        border-radius: 20px;
        background: #fff;
        color: #1F2A24;
        text-decoration: none;
        font-weight: 600;
        font-size: .9rem;
    }
    .ts-view-pill:hover { border-color: #0B5F4A; color: #0B5F4A; }
    .ts-view-pill.active { background: #0B5F4A; border-color: #0B5F4A; color: #fff; }
    .ts-view-pill.late:not(.active) { border-color: #C0392B; color: #C0392B; }
    .ts-view-count { background: rgba(0,0,0,.08); border-radius: 10px; padding: 0 .45rem; font-size: .8rem; }
    .ts-view-pill.active .ts-view-count { background: rgba(255,255,255,.25); }
    .ts-status-badge {
        display: inline-block;
        padding: .35rem .8rem;
        border-radius: 20px;
        font-size: .75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .03em;
    }
    .ts-status-pending { background: #FFF3CD; color: #856404; }
    .ts-status-paid { background: #CCE5FF; color: #004085; }
    .ts-status-processing { background: #E2E3E5; color: #383d41; }
    .ts-status-shipped { background: #D1ECF1; color: #0c5460; }
    .ts-status-delivered { background: #D4EDDA; color: #155724; }
    .ts-status-cancelled { background: #F8D7DA; color: #721C24; }
    .ts-order-row {
        background: #fff;
        border: 1px solid #ECE4D3;
        border-radius: 12px;
        padding: 1rem;
        margin-bottom: .75rem;
        transition: transform .15s ease, box-shadow .15s ease;
    }
    .ts-order-row:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 16px rgba(11,95,74,.08);
    }
    .ts-empty {
        text-align: center;
        padding: 3rem 1rem;
        color: #6B7A72;
    }
    .ts-empty i { font-size: 3rem; margin-bottom: 1rem; opacity: .5; display: block; }
    .section-title {
        display: flex;
        align-items: center;
        gap: .6rem;
        font-family: 'Reem Kufi', sans-serif;
        margin-bottom: 1.25rem;
    }
    .section-title h2 { margin: 0; font-size: 1.35rem; font-weight: 800; color: #1F2A24; }
    .section-title .line { flex: 1; height: 1px; background: #ECE4D3; }
</style>
@endsection

@section('content')
<div class="container-fluid px-4">

    <nav class="navbar ts-header mb-4">
        <div class="container">
            <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - الطلبات</span>
            <a href="{{ route('seller.dashboard') }}" class="btn btn-outline-secondary btn-sm">لوحة المتجر</a>
        </div>
    </nav>

    <!-- بحث وأقسام: كل صف طرد متجرك بحالته هو -->
    <form method="GET" action="{{ route('seller.orders.index') }}" class="d-flex gap-2 mb-3" role="search">
        <input type="hidden" name="view" value="{{ $view }}">
        <input type="search" name="q" value="{{ $search }}" class="form-control" maxlength="100"
               placeholder="{{ __('رقم الطلب، اسم الزبون أو هاتفه') }}" aria-label="{{ __('بحث في الطلبات') }}">
        <button type="submit" class="btn btn-success px-4"><i class="bi bi-search" aria-hidden="true"></i> {{ __('بحث') }}</button>
        @if ($search !== '')
            <a href="{{ route('seller.orders.index', ['view' => $view]) }}" class="btn btn-outline-secondary">{{ __('مسح') }}</a>
        @endif
    </form>

    <div class="d-flex flex-wrap gap-2 mb-4">
        @foreach ($views as $key => $label)
            <a href="{{ route('seller.orders.index', array_filter(['view' => $key, 'q' => $search])) }}"
               class="ts-view-pill {{ $view === $key ? 'active' : '' }} {{ $key === 'late' && $counts['late'] > 0 ? 'late' : '' }}"
               @if ($view === $key) aria-current="page" @endif>
                {{ __($label) }} <span class="ts-view-count">{{ $counts[$key] }}</span>
            </a>
        @endforeach
    </div>

    <div class="row">
        <div class="col-12">
            @if ($parcels->isEmpty())
                <div class="ts-empty">
                    <i class="bi bi-inbox"></i>
                    @if ($search !== '' || $view !== 'all')
                        <h4>{{ __('لا توجد طلبات تطابق البحث') }}</h4>
                    @else
                        <h4>لا يوجد طلبات على منتجاتك بعد</h4>
                        <p class="mb-0">عندما يطلب عميل منتجاً من متجرك، سيظهر هنا.</p>
                    @endif
                </div>
            @else
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th>رقم الطلب</th>
                                <th>{{ __('المنتجات') }}</th>
                                <th>{{ __('الزبون') }}</th>
                                <th>{{ __('قيمة طردك') }}</th>
                                <th>التاريخ</th>
                                <th>{{ __('حالة طردك') }}</th>
                                <th>الإجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($parcels as $parcel)
                                @php
                                    $items = $parcel->order->items;
                                    $isLate = in_array($parcel->status, ['pending', 'processing'], true)
                                        && $parcel->order->created_at->lte(now()->subDays(\App\Models\Shipment::lateAfterDays($vendor->shippingSetting?->prep_days)));
                                @endphp
                                <tr class="ts-order-row">
                                    <td class="fw-bold">#{{ $parcel->order->order_number }}</td>
                                    <td translate="no">
                                        @foreach ($items->take(2) as $item)
                                            <div>{{ $item->product_name }} <span class="text-muted">&times; {{ $item->quantity }}</span></div>
                                        @endforeach
                                        @if ($items->count() > 2)
                                            <div class="small text-muted" translate="yes">{{ __('و:n غيرها', ['n' => $items->count() - 2]) }}</div>
                                        @endif
                                    </td>
                                    <td translate="no">{{ $parcel->order->shipping_name }}</td>
                                    <td>{{ number_format((int) $items->sum(fn ($i) => (int) $i->subtotal - (int) $i->discount_amount) / 100 + (int) $parcel->shipping_fee / 100) }} ل.س</td>
                                    <td>{{ $parcel->order->created_at->format('d M Y') }}</td>
                                    <td>
                                        <span class="ts-status-badge ts-status-{{ in_array($parcel->status, ['in_transit'], true) ? 'shipped' : (in_array($parcel->status, ['returned'], true) ? 'cancelled' : $parcel->status) }}">
                                            {{ __($parcel->statusLabel()) }}
                                        </span>
                                        @if ($isLate)
                                            <div class="small text-danger fw-bold mt-1"><i class="bi bi-alarm" aria-hidden="true"></i> {{ __('متأخر') }}</div>
                                        @endif
                                    </td>
                                    <td>
                                        <a href="{{ route('seller.orders.show', $parcel->order_id) }}" class="btn btn-outline-secondary btn-sm px-3">عرض التفاصيل</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="text-end mt-3">
                    {{ $parcels->links() }}
                </div>
            @endif
        </div>
    </div>

</div>
@endsection
