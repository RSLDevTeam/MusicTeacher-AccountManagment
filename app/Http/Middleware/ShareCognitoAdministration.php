<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use RSL\LaravelCognito\Services\RoleSetup;
use RSL\LaravelCognito\Services\WebsiteSettings;
use Symfony\Component\HttpFoundation\Response;

class ShareCognitoAdministration
{
    public function __construct(private WebsiteSettings $websiteSettings, private RoleSetup $roleSetup) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $routePrefix = config('cognito.routes.name_prefix');
        $settingsRoute = $routePrefix.'settings';
        $roleSetupRoute = $routePrefix.'role-setup';
        $canManageSettings = Route::has($settingsRoute) && WebsiteSettings::canManage($request);
        $canManageRoleSetup = Route::has($roleSetupRoute) && $this->roleSetup->supportsBrowserRoles()
            && $this->roleSetup->canManage($request->user(config('cognito.guard')), allowGuest: false);
        $canManageCognito = $canManageSettings || $canManageRoleSetup;

        abort_if($request->routeIs('settings.cognito') && ! $canManageCognito, 403);

        Inertia::share('cognitoAdministration', $canManageCognito ? [
            'settings' => $canManageSettings ? [
                'url' => route($settingsRoute, absolute: false),
                'pending' => $this->websiteSettings->pending(),
            ] : null,
            'roleSetup' => $canManageRoleSetup ? [
                'url' => route($roleSetupRoute, absolute: false),
                'pending' => $this->roleSetup->pending(),
            ] : null,
        ] : null);

        return $next($request);
    }
}
