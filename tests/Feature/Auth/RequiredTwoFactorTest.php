<?php

namespace Tests\Feature\Auth;

use App\Http\Responses\PasskeyLoginResponse;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class RequiredTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabling_two_factor_allows_password_login_even_with_existing_factors(): void
    {
        config()->set('fortify.two_factor_enabled', false);

        $user = User::factory()->withTwoFactor()->create();
        $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'key', 'credential' => []]);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_disabling_two_factor_does_not_require_onboarding(): void
    {
        config()->set('fortify.two_factor_enabled', false);

        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk();
    }

    public function test_passkey_onboarding_is_available_only_without_an_existing_factor(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('two-factor.setup'))->assertOk()->assertSee('register a passkey');
        $this->getJson(route('two-factor.passkey.options'))->assertOk()->assertJsonStructure(['options']);

        $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'key', 'credential' => []]);
        $this->get(route('dashboard'))->assertOk();
        $this->getJson(route('two-factor.passkey.options'))->assertForbidden();
        $this->postJson(route('two-factor.passkey.store'), [])->assertForbidden();
    }

    public function test_passkey_onboarding_is_not_available_with_confirmed_totp(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->getJson(route('two-factor.passkey.options'))->assertForbidden();
    }

    public function test_unconfirmed_totp_cannot_be_used_to_complete_a_passkey_challenge(): void
    {
        $user = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null]);

        $this->withSession(['login.id' => $user->id])
            ->post(route('two-factor.login.store'), ['code' => '123456'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_invalid_challenge_user_id_is_rejected(): void
    {
        $user = User::factory()->withTwoFactor()->create();

        $this->withSession(['login.id' => [$user->id]])
            ->post(route('two-factor.login.store'), ['code' => '123456'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_livewire_update_is_not_redirected_during_two_factor_onboarding(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('default-livewire.update'), [], ['X-Livewire' => 'true'])
            ->assertNotFound();
    }

    public function test_starting_two_factor_setup_keeps_modal_open_with_setup_data(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test('pages::settings.two-factor-setup-modal', ['requiresConfirmation' => true])
            ->dispatch('start-two-factor-setup')
            ->assertDispatched('modal-show', name: 'two-factor-setup-modal')
            ->assertNotSet('qrCodeSvg', '')
            ->assertNotSet('manualSetupKey', '')
            ->call('showVerificationIfNecessary')
            ->assertSet('showVerificationStep', true)
            ->call('closeModal')
            ->assertSet('showVerificationStep', false);
    }

    public function test_login_leads_to_onboarding_without_confirming_password_again(): void
    {
        $user = User::factory()->create();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'password']);
        $this->get(route('dashboard'))->assertRedirect(route('two-factor.setup'));
        $this->get(route('two-factor.setup'))->assertOk()->assertSee('Enable 2FA');
    }

    public function test_onboarding_cannot_be_completed_without_confirmed_two_factor(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test('pages::auth.two-factor-setup')
            ->dispatch('two-factor-enabled')
            ->assertNoRedirect();
    }

    public function test_onboarding_redirects_after_two_factor_is_confirmed(): void
    {
        $this->actingAs(User::factory()->withTwoFactor()->create());

        Livewire::test('pages::auth.two-factor-setup')
            ->dispatch('two-factor-enabled')
            ->assertRedirect(route('dashboard'));
    }

    public function test_password_session_without_two_factor_is_redirected_to_setup(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('two-factor.setup'));
        $this->get(route('domains.index'))->assertRedirect(route('two-factor.setup'));
        $this->get(route('security.edit'))->assertRedirect(route('two-factor.setup'));
        $this->get(route('two-factor.setup'))
            ->assertOk()->assertSee('Two-factor authentication is required')->assertSee('Enable 2FA');
    }

    public function test_confirmed_two_factor_allows_access(): void
    {
        $user = User::factory()->withTwoFactor()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_unconfirmed_two_factor_does_not_allow_access(): void
    {
        $user = User::factory()->withTwoFactor()->create(['two_factor_confirmed_at' => null]);

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('two-factor.setup'));
    }

    public function test_passkey_session_bypasses_setup_but_not_for_another_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)->withSession(['auth.passkey_user_id' => $user->id])
            ->get(route('dashboard'))->assertOk();
        $this->actingAs($other)->get(route('dashboard'))->assertRedirect(route('two-factor.setup'));
    }

    public function test_passkey_login_response_marks_the_authenticated_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $request = Request::create('/passkeys/login', 'POST');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $user);

        $response = app(\Laravel\Passkeys\Contracts\PasskeyLoginResponse::class);
        $this->assertInstanceOf(PasskeyLoginResponse::class, $response);
        $response->toResponse($request);

        $this->assertSame($user->id, $request->session()->get('auth.passkey_user_id'));
    }

    public function test_a_new_login_clears_the_passkey_exemption(): void
    {
        $user = User::factory()->create();
        session()->put('auth.passkey_user_id', $user->id);

        Event::dispatch(new Login('web', $user, false));

        $this->assertNull(session()->get('auth.passkey_user_id'));
    }

    public function test_two_factor_cannot_be_disabled_or_replaced(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->delete(route('two-factor.disable'))->assertForbidden();
        $this->post(route('two-factor.enable'), ['force' => true])->assertForbidden();
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }
}
