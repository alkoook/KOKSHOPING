<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class MasterAuthController extends Controller
{
    public function show(): View
    {
        return view('master.login');
    }

    public function login(Request $request, AuditService $audit): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ], [], ['email' => 'البريد الإلكتروني', 'password' => 'كلمة المرور']);
        $key = 'master-login:'.Str::transliterate(Str::lower($validated['email']).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => 'محاولات كثيرة. حاول مجدداً بعد '.RateLimiter::availableIn($key).' ثانية.']);
        }

        if (! Auth::attempt(['email' => $validated['email'], 'password' => $validated['password'], 'is_active' => true])) {
            RateLimiter::hit($key, 60);
            $audit->record('master.login_failed', null, null, request: $request);
            throw ValidationException::withMessages(['email' => 'بيانات الدخول غير صحيحة أو الحساب غير مصرح له.']);
        }

        /** @var User $user */
        $user = Auth::user();
        if (! $user->hasRole('Grand Master')) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            RateLimiter::hit($key, 60);
            $audit->record('master.login_denied', $user, $user, request: $request);
            throw ValidationException::withMessages(['email' => 'بيانات الدخول غير صحيحة أو الحساب غير مصرح له.']);
        }

        $request->session()->regenerate();
        try {
            $audit->record('master.login', $user, $user, request: $request);
        } catch (Throwable $exception) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw $exception;
        }
        RateLimiter::clear($key);

        return redirect()->intended(route('master.dashboard'));
    }

    public function logout(Request $request, AuditService $audit): RedirectResponse
    {
        $user = $request->user();
        $audit->record('master.logout', $user, $user, request: $request);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
