@extends('layouts.app')

@section('title', 'إضافة منتجات من Excel - تريندشام')

@section('content')
<nav class="navbar ts-header mb-4">
    <div class="container">
        <span class="navbar-brand mb-0 h1 ts-logo">تريند<span>شام</span> - إضافة منتجات من Excel</span>
        <a href="{{ route('seller.products.index') }}" class="btn btn-outline-secondary btn-sm">رجوع للمنتجات</a>
    </div>
</nav>

<div class="container" style="max-inline-size: 760px;">
    @if (session('error'))
        <div class="alert alert-danger" data-import-error>
            <div class="fw-semibold">{{ session('error') }}</div>
            @if (session('import_errors'))
                <ul class="mb-0 mt-2 small" data-import-row-errors>
                    @foreach (session('import_errors') as $rowError)
                        <li>{{ $rowError }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h5 mb-3"><i class="bi bi-1-circle" aria-hidden="true"></i> نزّل القالب</h2>
            <p class="text-muted mb-3">
                ملف Excel جاهز فيه الأعمدة الصحيحة، وورقة فيها كل الأقسام، وورقة فيها مثال.
                عبّي منتجاتك بورقة «المنتجات»، كل منتج بسطر.
            </p>
            <a href="{{ route('products.import-template') }}" class="btn btn-outline-primary" data-import-template>
                <i class="bi bi-download" aria-hidden="true"></i> تنزيل القالب
            </a>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <h2 class="h5 mb-3"><i class="bi bi-2-circle" aria-hidden="true"></i> ارفع الملف</h2>
            <form action="{{ route('seller.products.import.store') }}" method="POST" enctype="multipart/form-data" data-import-form>
                @csrf
                <div class="mb-3">
                    <label for="import-file" class="form-label">ملف المنتجات (xlsx أو CSV)</label>
                    <input id="import-file" type="file" name="file" class="form-control" accept=".xlsx,.csv" required>
                    @error('file') <div class="text-danger small">{{ $message }}</div> @enderror
                </div>

                <fieldset class="mb-3">
                    <legend class="form-label fs-6">بعد الإضافة</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="status" id="import-draft" value="draft" @checked(old('status', 'draft') === 'draft')>
                        <label class="form-check-label" for="import-draft">خلّيها مسودة لحتى ضيف الصور (أنصح فيها)</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="status" id="import-active" value="active" @checked(old('status') === 'active')>
                        <label class="form-check-label" for="import-active">ابعتها لموافقة الإدارة فوراً</label>
                    </div>
                </fieldset>

                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-upload" aria-hidden="true"></i> أضف المنتجات
                </button>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body small text-muted">
            <h2 class="h6 text-body">ملاحظات</h2>
            <ul class="mb-0">
                <li>الأعمدة اللي عليها نجمة (*) لازم تتعبّى: اسم المنتج، القسم، السعر، الكمية.</li>
                <li>اكتب القسم متل ما هو بورقة «الأقسام». إذا في قسمين بنفس الاسم، اكتب «القسم الرئيسي / الفرعي».</li>
                <li>السعر بالليرة السورية. السعر قبل الخصم اختياري، وما بيزيد على ضعف السعر.</li>
                <li>إذا تركت رمز المنتج فاضي، منعطيه رمز تلقائي.</li>
                <li>{{ __('أكتر شي :max منتج بالملف الواحد.', ['max' => $maxRows]) }}</li>
                <li>إذا في غلط بأي سطر، ما منضيف ولا منتج، ومنقلّك رقم السطر لتصلّحه.</li>
                <li>الصور بتنضاف بعدين لكل منتج من «تعديل».</li>
            </ul>
        </div>
    </div>
</div>
@endsection
