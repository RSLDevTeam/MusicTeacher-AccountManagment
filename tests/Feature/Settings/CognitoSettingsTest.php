<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use RSL\LaravelCognito\Services\RoleSetup;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CognitoSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_administrators_without_cognito_permissions_do_not_see_the_menu_item(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('administrator'));

        $this->actingAsCognito($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/profile')
                ->where('cognitoAdministration', null));
    }

    public function test_dashboard_administrators_without_cognito_permissions_cannot_open_the_page(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('administrator'));

        $this->actingAsCognito($user)->get(route('settings.cognito'))->assertForbidden();
    }

    #[TestWith(['profile.edit'])]
    #[TestWith(['security.edit'])]
    #[TestWith(['appearance.edit'])]
    public function test_authorized_users_can_reach_the_menu_while_connection_review_is_pending(string $routeName): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('cognito-manage-settings'));

        $this->actingAsCognito($user)->get(route($routeName))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cognitoAdministration.settings.pending', true));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_cognito_permissions_expose_settings_links_with_their_review_status(bool $pending): void
    {
        if (! $pending) {
            $this->withConfirmedCognitoSetup();
            app(RoleSetup::class)->save([]);
        }

        $user = User::factory()->create();
        $user->givePermissionTo(
            Permission::findOrCreate('cognito-manage-settings'),
            Permission::findOrCreate('cognito-manage-role-setup'),
        );

        $this->actingAsCognito($user)->get(route('settings.cognito'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/cognito')
                ->where('cognitoAdministration.settings.url', '/cognito/settings')
                ->where('cognitoAdministration.settings.pending', $pending)
                ->where('cognitoAdministration.roleSetup.url', '/cognito/role-setup')
                ->where('cognitoAdministration.roleSetup.pending', $pending));
    }

    public function test_connection_permission_alone_does_not_expose_role_mapping(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('cognito-manage-settings'));

        $this->actingAsCognito($user)->get(route('settings.cognito'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cognitoAdministration.settings.url', '/cognito/settings')
                ->where('cognitoAdministration.roleSetup', null));
    }

    public function test_cognito_settings_require_a_cognito_session(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('cognito-manage-settings'));

        $this->actingAs($user)->get(route('settings.cognito'))
            ->assertRedirectToRoute('cognito.login');
    }
}
