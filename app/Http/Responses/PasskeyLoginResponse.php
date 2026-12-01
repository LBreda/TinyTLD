<?php

namespace App\Http\Responses;

use Laravel\Passkeys\Http\Responses\PasskeyLoginResponse as BaseResponse;

class PasskeyLoginResponse extends BaseResponse
{
    public function toResponse($request)
    {
        $request->session()->put('auth.passkey_user_id', $request->user()->getAuthIdentifier());

        return parent::toResponse($request);
    }
}
