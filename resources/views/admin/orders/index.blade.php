@extends('layouts.app')

@section('title', 'الطلبات - لوحة المدير')

@section('content')
<nav class="navbar ts-header mb-4">
    <div class="container">
        <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - {{ $employeeMode ? 'إدارة الطلبات' : 'كل الطلبات' }}</span>
        <a href="{{ route($employeeMode ? 'employee.dashboard' : 'admin.dashboard') }}" class="btn btn-outline-secondary btn-sm">لوحة التحكم</a>
    </div>
</nav>

<div class="container mb-5">
    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @php
        $indexRoute = $employeeMode ? 'employee.orders.index' : 'admin.orders.index';
        $views = \Illuminate\Support\Arr::except(\App\Services\StaffOrderSearch::VIEWS, $employeeMode ? ['archived'] : []);
    @endphp

    {{-- العرض: الحالية / الجديدة / المتأخرة / المؤرشفة (للمدير) --}}
    <ul class="nav nav-pills mb-3 gap-1" data-orders-views>
        @foreach ($views as $key => $label)
            <li class="nav-item">
                <a href="{{ route($indexRoute, array_filter(['view' => $key === 'active' ? null : $key] + \Illuminate\Support\Arr::except($filters, ['view', 'page']))) }}"
                   class="nav-link py-1 px-3 {{ $view === $key ? 'active' : 'border' }}">{{ __($label) }}</a>
            </li>
        @endforeach
    </ul>

    <form method="GET" action="{{ route($indexRoute) }}" class="card card-body mb-3" data-orders-filters>
        @if ($view !== 'active')
            <input type="hidden" name="view" value="{{ $view }}">
        @endif
        <div class="row g-2 align-items-end">
            <div class="col-md-4">
                <label for="f-q" class="form-label small mb-1">{{ __('بحث') }}</label>
                <input type="search" name="q" id="f-q" value="{{ $filters['q'] ?? '' }}" maxlength="100" class="form-control form-control-sm"
                       placeholder="{{ __('رقم الطلب، اسم الزبون، الهاتف أو البريد') }}">
            </div>
            <div class="col-6 col-md-2">
                <label for="f-status" class="form-label small mb-1">{{ __('الحالة') }}</label>
                <select name="status" id="f-status" class="form-select form-select-sm">
                    <option value="">{{ __('الكل') }}</option>
                    @foreach (\App\Models\Order::STATUS_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ __($label) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label for="f-payment" class="form-label small mb-1">{{ __('الدفع') }}</label>
                <select name="payment" id="f-payment" class="form-select form-select-sm">
                    <option value="">{{ __('الكل') }}</option>
                    @foreach (\App\Services\StaffOrderSearch::PAYMENTS as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['payment'] ?? '') === $value)>{{ __($label) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label for="f-store" class="form-label small mb-1">{{ __('المتجر') }}</label>
                <select name="store" id="f-store" class="form-select form-select-sm">
                    <option value="">{{ __('كل المتاجر') }}</option>
                    @foreach ($stores as $id => $name)
                        <option value="{{ $id }}" translate="no" @selected((string) ($filters['store'] ?? '') === (string) $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label for="f-from" class="form-label small mb-1">{{ __('من تاريخ') }}</label>
                <input type="date" name="from" id="f-from" value="{{ $filters['from'] ?? '' }}" class="form-control form-control-sm">
            </div>
            <div class="col-6 col-md-3">
                <label for="f-to" class="form-label small mb-1">{{ __('إلى تاريخ') }}</label>
                <input type="date" name="to" id="f-to" value="{{ $filters['to'] ?? '' }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-6 d-flex gap-2">
                <button class="btn btn-primary btn-sm"><i class="bi bi-search" aria-hidden="true"></i> {{ __('بحث') }}</button>
                @if (array_filter(\Illuminate\Support\Arr::except($filters, ['view'])))
                    <a href="{{ route($indexRoute, $view === 'active' ? [] : ['view' => $view]) }}" class="btn btn-outline-secondary btn-sm">{{ __('مسح التصفية') }}</a>
                @endif
            </div>
        </div>
        @if ($view === 'late')
            <p class="small text-muted mt-2 mb-0">{{ __('طلبات وصلت للبائعين ولم تُشحن بعد أكثر من :days أيام.', ['days' => \App\Services\EmployeeWorkload::LATE_AFTER_DAYS]) }}</p>
        @endif
    </form>

    <div class="card">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr><th>رقم الطلب</th><th>العميل</th><th>{{ __('المتاجر') }}</th><th>الإجمالي</th><th>{{ __('الدفع') }}</th><th>التاريخ</th><th>الحالة</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        @php $paymentKey = in_array($order->payment_status, ['paid', 'refunded'], true) ? $order->payment_status : 'unpaid'; @endphp
                        <tr>
                            <td class="fw-bold">{{ $order->order_number }}
                                @if ($order->archived_at) <span class="badge bg-light text-muted border">{{ __('مؤرشف') }}</span> @endif
                            </td>
                            <td>{{ $order->user?->name }}</td>
                            <td class="small">{{ $order->shipments->count() > 1 ? __(':n متاجر', ['n' => $order->shipments->count()]) : __('متجر واحد') }}</td>
                            <td>{{ $order->formatted_total }}</td>
                            <td><span class="badge {{ $paymentKey === 'paid' ? 'bg-success' : ($paymentKey === 'refunded' ? 'bg-warning text-dark' : 'bg-light text-dark border') }}">{{ __(\App\Services\StaffOrderSearch::PAYMENTS[$paymentKey]) }}</span></td>
                            <td>{{ $order->created_at->format('Y-m-d') }}</td>
                            <td><span class="badge bg-secondary">{{ __(\App\Models\Order::STATUS_LABELS[$order->status] ?? $order->status) }}</span></td>
                            <td class="text-end">
                                <a href="{{ route($employeeMode ? 'employee.orders.show' : 'admin.orders.show', $order) }}" class="btn btn-sm btn-outline-secondary">التفاصيل</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4">{{ array_filter($filters) ? __('لا توجد طلبات تطابق البحث.') : __('لا يوجد طلبات بعد.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $orders->links() }}</div>
</div>
@endsection
