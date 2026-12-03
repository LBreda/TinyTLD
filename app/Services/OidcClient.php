<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Jumbojett\OpenIDConnectClient;
use Jumbojett\OpenIDConnectClientException;

class OidcClient extends OpenIDConnectClient
{
    public function __construct(private Request $request)
    {
        foreach (['issuer', 'client_id', 'client_secret', 'redirect_uri'] as $key) {
            if (! is_string(config('oidc.'.$key)) || config('oidc.'.$key) === '') {
                throw new OpenIDConnectClientException('OIDC configuration is incomplete.');
            }
        }

        if (parse_url(config('oidc.issuer'), PHP_URL_SCHEME) !== 'https' || parse_url(config('oidc.redirect_uri'), PHP_URL_SCHEME) !== 'https') {
            throw new OpenIDConnectClientException('OIDC requires HTTPS.');
        }

        parent::__construct(config('oidc.issuer'), config('oidc.client_id'), config('oidc.client_secret'));
        $this->setIssuer(config('oidc.issuer'));
        $this->setRedirectURL(config('oidc.redirect_uri'));
        $this->addScope(['email']);
        $this->setCodeChallengeMethod('S256');
    }

    public function run(array $parameters): bool
    {
        $original = $_REQUEST;
        $_REQUEST = $parameters;
        try {
            return $this->authenticate();
        } finally {
            $_REQUEST = $original;
        }
    }

    public function redirect(string $url)
    {
        throw new HttpResponseException(redirect()->away($url));
    }

    protected function commitSession() {}

    protected function getSessionKey(string $key)
    {
        return $this->request->session()->get('oidc.'.$key, false);
    }

    protected function setSessionKey(string $key, $value)
    {
        $this->request->session()->put('oidc.'.$key, $value);
    }

    protected function unsetSessionKey(string $key)
    {
        $this->request->session()->forget('oidc.'.$key);
    }
}
