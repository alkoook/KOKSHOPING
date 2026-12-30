@extends('master.layout')
@section('title', 'الإدارة المركزية')
@section('content')
    <div class="mb-6">
        <h1 class="text-3xl font-bold">الإدارة المركزية</h1>
        <p class="master-muted mt-2">ملخص الفروع من بياناتها المحاسبية المعتمدة.</p>
    </div>
    <div class="master-panel mb-5" role="status">
        <strong>البيانات المركزية غير متاحة بعد</strong>
        <p class="master-muted mt-2">لم تكتمل مزامنة الفروع. لن تظهر الأرقام حتى يمكن التحقق من مصدرها وعملتها.</p>
    </div>
    <section aria-labelledby="branches-title">
        <h2 id="branches-title" class="text-xl font-bold mb-3">الفروع</h2>
        <div class="master-grid">
            @foreach(['الفرع الأول', 'الفرع الثاني'] as $branch)
                <article class="master-panel">
                    <h3 class="text-lg font-bold">{{ $branch }}</h3>
                    <dl class="mt-4 grid gap-3">
                        <div><dt class="master-muted">المبيعات والربحية</dt><dd class="master-unavailable">غير متاح</dd></div>
                        <div><dt class="master-muted">حالة الاتصال وآخر مزامنة</dt><dd class="master-unavailable">غير متاح</dd></div>
                    </dl>
                </article>
            @endforeach
        </div>
    </section>
@endsection
