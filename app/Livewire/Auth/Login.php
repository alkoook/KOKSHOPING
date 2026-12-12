<?php

namespace App\Livewire\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Login extends Component
{
    public string $email = '';

    public string $password = '';

    public bool $remember = false;

    public function login(): void
    {
        $validated = $this->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ]);

        $key = Str::transliterate(Str::lower($validated['email']).'|'.request()->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'محاولات كثيرة. حاول مجددًا بعد '.RateLimiter::availableIn($key).' ثانية.',
            ]);
        }

        if (! Auth::attempt(['email' => $validated['email'], 'password' => $validated['password']], $validated['remember'])) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['email' => 'بيانات الدخول غير صحيحة.']);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! $user->is_active) {
            Auth::logout();
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages(['email' => 'تم تعطيل هذا الحساب.']);
        }

        RateLimiter::clear($key);
        session()->regenerate();
        $user->update(['last_login_at' => now()]);

        $this->redirectRoute(! $user->can('dashboard.view') && $user->can('delivery.view') ? 'courier.index' : 'admin.dashboard', navigate: true);
    }

    public function render()
    {
        return view('livewire.auth.login')->layout('layouts.guest', ['title' => 'تسجيل الدخول']);
    }
}
