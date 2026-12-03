<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OidcClient;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Throwable;

class OidcController extends Controller
{
    public function redirect(Request $request)
    {
        abort_unless(config('oidc.enabled'), 404);
        $request->session()->forget(['oidc', 'login.id', 'login.remember', 'passkey.two_factor']);

        try {
            app(OidcClient::class)->run([]);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (Throwable) {
            abort(503, 'OIDC authentication is unavailable.');
        }

        abort(503);
    }

    public function callback(Request $request)
    {
        abort_unless(config('oidc.enabled'), 404);
        $state = $request->session()->get('oidc.openid_connect_state');
        $received = $request->query('state');
        if (! is_string($state) || ! is_string($received) || ! hash_equals($state, $received) || ! is_string($request->query('code'))) {
            $request->session()->forget('oidc');
            abort(403);
        }

        try {
            $client = app(OidcClient::class);
            if (! $client->run(['code' => $request->query('code'), 'state' => $received])) {
                abort(403);
            }
            $email = $client->getVerifiedClaims('email');
            $verified = $client->getVerifiedClaims('email_verified');
        } catch (Throwable) {
            $request->session()->forget('oidc');
            abort(403, 'OIDC authentication failed.');
        }
        $request->session()->forget('oidc');

        abort_unless(is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) && $verified === true, 403);
        $user = User::where('email', $email)->first();
        abort_unless($user !== null, 403);

        $request->session()->regenerate();
        if (config('fortify.two_factor_enabled') && ((Features::canManagePasskeys() && $user->passkeys()->exists()) ||
            (Features::canManageTwoFactorAuthentication() && $user->two_factor_secret && (! Fortify::confirmsTwoFactorAuthentication() || $user->two_factor_confirmed_at)))) {
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => false]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return redirect()->route('two-factor.login');
        }

        Auth::guard(config('fortify.guard'))->login($user);

        return redirect()->intended(Fortify::redirects('login'));
    }
}
