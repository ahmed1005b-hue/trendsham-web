@extends('layouts.app')

@section('title', __('دفعات تحتاج استرجاعاً').' - '.__('لوحة المدير'))

@section('content')
<nav class="navbar ts-header mb-4">
    <div class="container">
        <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - {{ __('دفعات تحتاج استرجاعاً') }}</span>
        <a href="{{ route('admin.dashboard') }}" class="btn btn-outline-secondary btn-sm">لوحة المدير</a>
    </div>
</nav>

<div class="container mb-5">
    @if (session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <p class="text-muted small">{{ __('مبالغ قبضها البنك من الزبائن ولا تخص طلباً مدفوعاً: دفع الطلب مرتين، أو تأكيد البنك بعد إلغاء الطلب، أو مبلغ غير ثمن الطلب. ردّ المبلغ للزبون ثم سجّل ذلك هنا.') }}</p>

    @if ($payments->isEmpty())
        <div class="card"><div class="card-body text-center text-muted py-5">
            <i class="bi bi-check2-circle fs-1 d-block mb-2" aria-hidden="true"></i>
            {{ __('لا توجد دفعات تحتاج استرجاعاً.') }}
        </div></div>
    @else
        @foreach ($payments as $payment)
            <div class="card mb-3" id="refund-{{ $payment->id }}">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <div>
                            <div class="fw-bold fs-5">{{ number_format((float) $payment->amount / 100) }} ل.س</div>
                            <div class="small text-danger">{{ \App\Services\PaymentRefunds::reason($payment) }}</div>
                        </div>
                        <div class="small text-muted text-end">
                            @if ($payment->order)
                                <a href="{{ route('admin.orders.show', $payment->order_id) }}">{{ __('الطلب') }} #{{ $payment->order->order_number }}</a><br>
                                <span translate="no">{{ $payment->order->user?->name }}</span>
                                @if ($payment->order->user?->phone) — <span dir="ltr">{{ $payment->order->user->phone }}</span>@endif<br>
                            @endif
                            @if ($payment->gateway_txn_id)
                                {{ __('رقم العملية:') }} <span dir="ltr">{{ $payment->gateway_txn_id }}</span><br>
                            @endif
                            {{ $payment->paid_at?->format('Y-m-d H:i') }}
                        </div>
                    </div>
                    <form action="{{ route('admin.payments.refunded', $payment) }}" method="POST" class="row g-2 align-items-end"
                          data-confirm="{{ __('تأكيد أنك رددت المبلغ للزبون؟ سيصله إشعار بذلك.') }}">
                        @csrf
                        <div class="col-md-3">
                            <label class="form-label small" for="method-{{ $payment->id }}">{{ __('كيف رُدّ المال') }}</label>
                            <select id="method-{{ $payment->id }}" name="method" class="form-select form-select-sm" required>
                                @foreach ($methods as $key => $label)
                                    <option value="{{ $key }}">{{ __($label) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small" for="note-{{ $payment->id }}">{{ __('ملاحظة (اختياري)') }}</label>
                            <input id="note-{{ $payment->id }}" type="text" name="note" maxlength="500" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-success btn-sm w-100">{{ __('سجّل الاسترجاع') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        @endforeach
        {{ $payments->links() }}
    @endif
</div>
@endsection
