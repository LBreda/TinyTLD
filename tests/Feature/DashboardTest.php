<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use App\Services\DomainDashboardStatistics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard(): void
    {
        $user = User::factory()->admin()->withTwoFactor()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk()->assertSee('Registered domains')->assertDontSee('Domains over time');
    }

    public function test_statistics_count_current_month_domain_events(): void
    {
        $this->travelTo(now()->setDate(2026, 1, 15)->startOfDay());
        Domain::factory()->create();
        $removed = Domain::factory()->create();

        $this->travelTo(now()->setDate(2026, 3, 10));
        $removed->delete();
        $new = Domain::factory()->create();
        $new->delete();
        Domain::factory()->create();

        $statistics = app(DomainDashboardStatistics::class)->get();

        $this->assertSame(2, $statistics['total']);
        $this->assertSame(2, $statistics['created']);
        $this->assertSame(2, $statistics['deleted']);
    }

    public function test_operators_cannot_see_registry_wide_statistics(): void
    {
        $this->actingAs(User::factory()->operatorOf()->withTwoFactor()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Registry-wide statistics are available to administrators only.')
            ->assertDontSee('Registered domains');
    }
}
