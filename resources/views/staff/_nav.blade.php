{{-- رأس صفحات أدوات الفريق: العنوان، الرجوع للوحة، التنقل بين الأدوات، البحث السريع، والرسائل --}}
<nav class="navbar ts-header mb-4">
    <div class="container">
        <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - {{ $title }}</span>
        <a href="{{ route($area.'.dashboard') }}" class="btn btn-outline-secondary btn-sm">{{ $area === 'employee' ? __('لوحة الموظف') : __('لوحة المدير') }}</a>
    </div>
</nav>
<div class="container">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <ul class="nav nav-pills gap-1" data-staff-tools-nav>
            @foreach ([
                'staff.work' => ['bi-list-check', __('شغلي اليوم')],
                'staff.search' => ['bi-search', __('بحث سريع')],
                'staff.replies.index' => ['bi-chat-quote', __('ردود جاهزة')],
                'staff.guide' => ['bi-journal-bookmark', __('دليل الموظف')],
            ] as $navRoute => [$navIcon, $navLabel])
                <li class="nav-item">
                    <a href="{{ route($navRoute) }}" class="nav-link py-1 {{ request()->routeIs($navRoute) ? 'active' : '' }}"><i class="bi {{ $navIcon }} me-1" aria-hidden="true"></i>{{ $navLabel }}</a>
                </li>
            @endforeach
        </ul>
        <form method="GET" action="{{ route('staff.search') }}" class="d-flex gap-1" role="search">
            <input type="search" name="q" value="{{ $query ?? '' }}" class="form-control form-control-sm" placeholder="{{ __('رقم طلب، تلفون، اسم...') }}" aria-label="{{ __('بحث سريع') }}" minlength="2" maxlength="100">
            <button class="btn btn-primary btn-sm"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">{{ __('بحث') }}</span></button>
        </form>
    </div>
    @if (session('success'))
        <div class="alert alert-success py-2" role="status">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="alert alert-warning py-2" role="alert">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger py-2" role="alert">{{ $errors->first() }}</div>
    @endif
</div>
