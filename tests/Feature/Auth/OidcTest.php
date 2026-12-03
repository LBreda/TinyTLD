<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\OidcClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class OidcTest extends TestCase
{
    use RefreshDatabase;

    public function test_oidc_is_optional(): void
    {
        config(['oidc.enabled' => false]);
        $this->get(route('login'))->assertOk();
        $this->get(route('oidc.redirect'))->assertNotFound();
        $this->get(route('oidc.callback'))->assertNotFound();
    }

    public function test_login_redirects_to_oidc_when_enabled(): void
    {
        config(['oidc.enabled' => true]);
        $this->get(route('login'))->assertRedirect(route('oidc.redirect'));
    }

    public function test_invalid_state_is_rejected_before_token_exchange(): void
    {
        config(['oidc.enabled' => true]);
        $this->withSession(['oidc.openid_connect_state' => 'expected'])
            ->get(route('oidc.callback', ['state' => 'wrong', 'code' => 'code']))->assertForbidden();
        $this->assertGuest();
    }

    public function test_authorization_request_uses_session_state_nonce_and_pkce(): void
    {
        config(['oidc.enabled' => true, 'oidc.issuer' => 'https://identity.example',
            'oidc.client_id' => 'client', 'oidc.client_secret' => 'secret',
            'oidc.redirect_uri' => 'https://app.example/oidc/callback']);
        $this->app->bind(OidcClient::class, fn ($app) => new class($app['request']) extends OidcClient
        {
            protected function fetchURL(string $url, ?string $post_body = null, array $headers = [])
            {
                return json_encode(['authorization_endpoint' => 'https://identity.example/authorize', 'code_challenge_methods_supported' => ['S256']]);
            }
        });

        $response = $this->get(route('oidc.redirect'))->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('S256', $parameters['code_challenge_method']);
        $this->assertNotEmpty($parameters['code_challenge']);
        $this->assertNotEmpty($parameters['nonce']);
        $response->assertSessionHas('oidc.openid_connect_state', $parameters['state']);
        $response->assertSessionHas('oidc.openid_connect_nonce', $parameters['nonce']);
    }

    public function test_existing_user_with_verified_email_can_sign_in(): void
    {
        $user = User::factory()->create();
        $this->mockClaims($user->email, true);
        $this->oidcCallback()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_unknown_or_unverified_email_is_rejected(): void
    {
        $this->mockClaims('unknown@example.org', true);
        $this->oidcCallback()->assertForbidden();
        $this->assertGuest();

        $user = User::factory()->create();
        $this->mockClaims($user->email, false);
        $this->oidcCallback()->assertForbidden();
        $this->assertGuest();
    }

    public function test_existing_user_with_two_factor_must_complete_challenge(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $this->mockClaims($user->email, true);
        $this->oidcCallback()->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id', $user->id);
        $this->assertGuest();
    }

    public function test_disabled_two_factor_does_not_challenge(): void
    {
        config(['fortify.two_factor_enabled' => false]);
        $user = User::factory()->withTwoFactor()->create();
        $this->mockClaims($user->email, true);
        $this->oidcCallback()->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    private function mockClaims(string $email, bool $verified): void
    {
        config(['oidc.enabled' => true]);
        $client = Mockery::mock(OidcClient::class);
        $client->shouldReceive('run')->once()->andReturn(true);
        $client->shouldReceive('getVerifiedClaims')->with('email')->andReturn($email);
        $client->shouldReceive('getVerifiedClaims')->with('email_verified')->andReturn($verified);
        $this->app->instance(OidcClient::class, $client);
    }

    private function oidcCallback()
    {
        return $this->withSession(['oidc.openid_connect_state' => 'expected'])
            ->get(route('oidc.callback', ['state' => 'expected', 'code' => 'code']));
    }
}
