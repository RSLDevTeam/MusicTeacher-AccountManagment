<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_preview_the_dashboard_locally(): void
    {
        $this->withConfirmedCognitoSetup();
        $this->app['env'] = 'local';

        $this->get(route('dashboard.preview'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard')
                ->where('auth.user', null));
    }

    public function test_dashboard_preview_is_unavailable_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->get(route('dashboard.preview'))->assertNotFound();
    }

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_admins_can_visit_the_dashboard(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAsCognito($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_authenticated_teachers_cannot_open_the_dashboard_directly(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('teacher', 'web'));

        $this->actingAsCognito($user)->get(route('dashboard'))->assertForbidden();
    }
}
