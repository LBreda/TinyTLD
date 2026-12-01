<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Response;

class AllowPasskeyOnboarding
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless(Features::canManagePasskeys() && ! $user->hasEnabledTwoFactorAuthentication() && ! $user->passkeys()->exists(), 403);

        return $next($request);
    }
}
