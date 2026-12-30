@extends('master.layout')
@section('title', 'دخول الإدارة المركزية')
@section('content')
    <section class="master-panel" style="max-width: 28rem; margin: 3rem auto;">
        <h1 class="text-2xl font-bold">دخول الإدارة المركزية</h1>
        <p class="master-muted mt-2">استخدم الحساب المصرّح له بإدارة التقارير المركزية.</p>
        <form method="post" action="{{ url('/login') }}" class="mt-6 grid gap-4">
            @csrf
            <label class="grid gap-2">البريد الإلكتروني<input class="master-input" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label>
            <label class="grid gap-2">كلمة المرور<input class="master-input" type="password" name="password" autocomplete="current-password" required></label>
            @if($errors->any()) <p role="alert" style="color: #b42318">{{ $errors->first() }}</p> @endif
            <button type="submit" class="master-action">تسجيل الدخول</button>
        </form>
    </section>
@endsection
