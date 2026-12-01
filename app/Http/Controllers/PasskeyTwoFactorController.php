<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

class PasskeyTwoFactorController extends Controller
{
    public function __construct(private StatefulGuard $guard) {}

    private function challengedUser(Request $request): PasskeyUser
    {
        $id = $request->session()->get('login.id');
        $user = $id === null ? null : $this->guard->getProvider()->retrieveById($id);

        if (! $user instanceof PasskeyUser || ! $user->passkeys()->exists()) {
            throw ValidationException::withMessages(['credential' => __('Passkey verification session expired. Please try again.')]);
        }

        return $user;
    }

    public function options(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        $user = $this->challengedUser($request);
        $options = $generate($user);
        $request->session()->put('passkey.two_factor', [
            'user_id' => $user->getAuthIdentifier(),
            'options' => WebAuthn::toJson($options),
            'expires_at' => now()->valueOf() + Passkeys::timeout(),
        ]);

        return response()->json(['options' => WebAuthn::toBrowserArray($options)]);
    }

    public function verify(Request $request, VerifyPasskey $verify): JsonResponse
    {
        $stored = $request->session()->pull('passkey.two_factor');
        $user = $this->challengedUser($request);

        if (! is_array($stored) || (string) ($stored['user_id'] ?? '') !== (string) $user->getAuthIdentifier() ||
            ! isset($stored['expires_at'], $stored['options']) || now()->valueOf() >= $stored['expires_at']) {
            throw ValidationException::withMessages(['credential' => __('Passkey verification session expired. Please try again.')]);
        }

        $request->validate([
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string'],
            'credential.rawId' => ['required', 'string'],
            'credential.type' => ['required', 'in:public-key'],
            'credential.response' => ['required', 'array'],
        ]);

        try {
            $credential = WebAuthn::fromJson(json_encode($request->input('credential'), JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            $options = WebAuthn::fromJson($stored['options'], PublicKeyCredentialRequestOptions::class);
        } catch (Throwable) {
            throw ValidationException::withMessages(['credential' => __('Invalid credential format.')]);
        }

        $verify($credential, $options, $user);
        $remember = $request->session()->pull('login.remember', false);
        $request->session()->forget('login.id');
        $this->guard->login($user, $remember);
        $request->session()->regenerate();

        return response()->json(['redirect' => redirect()->intended(Fortify::redirects('login'))->getTargetUrl()]);
    }
}
