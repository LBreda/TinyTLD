<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Response;

class RequireTwoFactorAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('fortify.two_factor_enabled')) {
            return $next($request);
        }

        $user = $request->user();

        if ($request->routeIs('two-factor.login.store')) {
            $id = $request->session()->get('login.id');
            $challengedUser = is_int($id) || is_string($id) ? User::find($id) : null;
            abort_unless($challengedUser?->hasEnabledTwoFactorAuthentication(), 403);
        }

        if ($user && $request->routeIs('two-factor.disable')) {
            abort(403);
        }

        if ($user && $request->routeIs('two-factor.enable') && $user->hasEnabledTwoFactorAuthentication()) {
            abort(403);
        }

        if (! $user || ! Features::canManageTwoFactorAuthentication()
            || $user->hasEnabledTwoFactorAuthentication()
            || (Features::canManagePasskeys() && $user->passkeys()->exists())
            || $request->session()->get('auth.passkey_user_id') === $user->getAuthIdentifier()
            || $request->routeIs('*livewire.update', 'two-factor.setup', 'two-factor.passkey.*', 'password.confirm', 'password.confirm.store', 'password.confirmation', 'logout', 'verification.*', 'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key')) {
            return $next($request);
        }

        return redirect()->route('two-factor.setup');
    }
}
