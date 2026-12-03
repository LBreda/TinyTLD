<?php

namespace App\Actions\Fortify;

use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;

class RedirectIfPasskeyOrTwoFactorAuthenticatable extends RedirectIfTwoFactorAuthenticatable
{
    public function handle($request, $next)
    {
        if (! config('fortify.two_factor_enabled')) {
            return $next($request);
        }

        $user = $this->validateCredentials($request);
        $request->session()->forget('passkey.two_factor');

        if (($user instanceof PasskeyUser && Features::canManagePasskeys() && $user->passkeys()->exists()) ||
            ($user->two_factor_secret && in_array(TwoFactorAuthenticatable::class, class_uses_recursive($user)) &&
                (! Fortify::confirmsTwoFactorAuthentication() || $user->two_factor_confirmed_at !== null))) {
            return $this->twoFactorChallengeResponse($request, $user);
        }

        return $next($request);
    }
}
