<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGrandMaster
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->user()?->getAuthIdentifier();
        $allowed = $userId !== null && User::query()->whereKey($userId)->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', 'Grand Master')->where('guard_name', 'web'))
            ->exists();
        abort_unless($allowed, 403);

        return $next($request);
    }
}
