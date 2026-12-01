<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasskeyTwoFactorChallengeTest extends TestCase
{
    use RefreshDatabase;

    private function addPasskey(User $user): void
    {
        $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'dGVzdA', 'credential' => []]);
    }

    public function test_password_login_with_passkey_requires_challenge(): void
    {
        $user = User::factory()->create();
        $this->addPasskey($user);

        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'password', 'remember' => true])
            ->assertOk()->assertJson(['two_factor' => true]);
        $this->assertGuest();
        $this->assertEquals($user->id, session('login.id'));
        $this->assertTrue(session('login.remember'));
        $this->get(route('two-factor.login'))->assertOk()->assertSee('Verify with a passkey')->assertDontSee('OTP Code');
    }

    public function test_options_require_a_challenged_user(): void
    {
        $this->getJson(route('passkey.two-factor.options'))->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_options_are_scoped_to_the_challenged_user(): void
    {
        $user = User::factory()->create();
        $this->addPasskey($user);
        $this->withSession(['login.id' => $user->id])->getJson(route('passkey.two-factor.options'))
            ->assertOk()->assertJsonPath('options.allowCredentials.0.id', 'dGVzdA');
    }

    public function test_wrong_password_does_not_start_a_challenge(): void
    {
        $user = User::factory()->create();
        $this->addPasskey($user);

        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnprocessable();
        $this->assertGuest();
        $this->assertNull(session('login.id'));
    }

    public function test_totp_still_requires_a_challenge(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $this->postJson(route('login'), ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJson(['two_factor' => true]);
        $this->assertGuest();
    }

    public function test_options_are_consumed_after_invalid_submission_and_cannot_be_replayed(): void
    {
        $user = User::factory()->create();
        $this->addPasskey($user);
        $this->withSession(['login.id' => $user->id])->getJson(route('passkey.two-factor.options'))->assertOk();
        $this->postJson(route('passkey.two-factor.verify'), [])->assertUnprocessable();
        $this->assertNull(session('passkey.two_factor'));
        $this->postJson(route('passkey.two-factor.verify'), [])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_expired_options_and_options_for_another_user_are_rejected(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->addPasskey($user);
        $other->passkeys()->create(['name' => 'Other', 'credential_id' => 'b3RoZXI', 'credential' => []]);

        $this->withSession(['login.id' => $user->id])->getJson(route('passkey.two-factor.options'))->assertOk();
        $this->withSession(['login.id' => $other->id])->postJson(route('passkey.two-factor.verify'))->assertUnprocessable();
        $this->assertNull(session('passkey.two_factor'));

        $this->withSession(['login.id' => $user->id])->getJson(route('passkey.two-factor.options'))->assertOk();
        $this->travel(61)->seconds();
        $this->postJson(route('passkey.two-factor.verify'))->assertUnprocessable();
        $this->assertNull(session('passkey.two_factor'));
        $this->assertGuest();
    }

    public function test_requests_are_throttled(): void
    {
        $user = User::factory()->create();
        $this->addPasskey($user);
        $this->withSession(['login.id' => $user->id]);
        for ($i = 0; $i < 5; $i++) {
            $this->getJson(route('passkey.two-factor.options'))->assertOk();
        }
        $this->postJson(route('passkey.two-factor.verify'))->assertTooManyRequests();
    }
}
