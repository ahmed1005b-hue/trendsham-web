@extends('layouts.app')

@section('title', __('بحث سريع'))

@section('content')
@include('staff._nav', ['title' => __('بحث سريع')])
<div class="container mb-5">
    @php
        $typeLabels = [
            'order' => __('طلب'), 'return' => __('إرجاع'), 'chat' => __('محادثة زبون'),
            'support' => __('دعم بائع'), 'product' => __('منتج'), 'store' => __('متجر'),
        ];
    @endphp
    @if (mb_strlen($query) < \App\Services\StaffSearch::MIN_LENGTH)
        <p class="text-muted">{{ __('اكتب رقم طلب أو رقم تلفون أو اسم زبون أو متجر أو منتج.') }}</p>
    @elseif ($results === [])
        <div class="alert alert-secondary">{{ __('ما لقينا شي.') }}</div>
    @else
        <div class="list-group" data-search-results>
            @foreach ($results as $result)
                <a href="{{ $result['url'] }}" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-2" data-search-result="{{ $result['type'] }}-{{ $result['id'] }}">
                    <span>
                        <span class="fw-bold" translate="no">{{ $result['title'] }}</span>
                        <span class="d-block small text-muted" translate="no">{{ $result['subtitle'] }}</span>
                    </span>
                    <span class="badge bg-secondary-subtle text-secondary">{{ $typeLabels[$result['type']] ?? '' }}</span>
                </a>
            @endforeach
        </div>
    @endif
</div>
@endsection
