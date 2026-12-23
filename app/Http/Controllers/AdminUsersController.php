<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminUsersController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $params = $request->validate(['id' => 'integer|min:1', 'q' => 'nullable|string|max:100', 'page' => 'integer|min:1|max:10000']);
        $term = trim($params['q'] ?? '');
        $users = User::query()->leftJoin('imported_teacher_profiles as profile', 'profile.user_id', '=', 'users.id')
            ->leftJoin('admin_profiles as staff', 'staff.user_id', '=', 'users.id')
            ->with('roles:id,name')
            ->select('users.id', 'users.name', 'users.email', 'users.email_verified_at',
                'profile.slug', 'profile.guid', 'profile.wordpress_user_id', 'staff.handle as admin_handle')
            ->when(isset($params['id']), fn ($query) => $query->where('users.id', $params['id']))
            ->when($term !== '', function ($query) use ($term) {
                $prefix = addcslashes($term, '%_\\').'%';
                $query->where(fn ($q) => $q->where('users.name', 'like', $prefix)
                    ->orWhere('users.email', 'like', $prefix)
                    ->orWhere('staff.handle', 'like', ltrim($prefix, '@'))
                    ->orWhere('profile.slug', 'like', ltrim($prefix, '@')));
            })->orderByDesc('users.id')
            ->simplePaginate(15);

        $identities = DB::table('cognito_identities')->whereIn('user_id', $users->getCollection()->pluck('id'))
            ->get(['user_id', 'subject', 'last_roles'])->groupBy('user_id');

        return response()->json([
            'more' => $users->hasMorePages(),
            'users' => $users->getCollection()->map(function (User $user) use ($identities) {
                $admin = $user->hasAnyRole(User::ADMIN_ROLES);
                return [
                    'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                    'roles' => $user->roles->pluck('name'), 'admin' => $admin,
                    'handle' => $admin ? $user->admin_handle : $user->slug,
                    'profileGuid' => $user->guid,
                    'directoryId' => $user->wordpress_user_id,
                    'identities' => $identities->get($user->id, collect())->map(fn ($row) => [
                        'subject' => $row->subject, 'roles' => json_decode($row->last_roles ?? 'null', true),
                    ]),
                    'canViewAs' => ! $admin && $user->hasVerifiedEmail() && ($user->slug || $user->hasRole('teacher')),
                ];
            }),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function saveRoles(Request $request): JsonResponse
    {
        $editable = ['teacher', 'commission'];
        $data = $request->validate([
            'user' => 'required|integer|min:1',
            'roles' => 'present|array|list|max:2',
            'roles.*' => 'string|distinct|in:'.implode(',', $editable),
        ]);

        return DB::transaction(function () use ($data, $editable, $request) {
            $user = User::lockForUpdate()->findOrFail($data['user']);
            abort_if($user->is($request->user()) || $user->hasAnyRole(User::ADMIN_ROLES), 403);
            foreach ($editable as $name) {
                if (in_array($name, $data['roles'], true)) {
                    $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate($name, 'web'));
                } elseif ($user->hasRole($name, 'web')) {
                    $user->removeRole($name);
                }
            }
            logger()->info('Internal roles saved', ['admin' => $request->user()->id, 'user' => $user->id, 'roles' => $data['roles']]);

            return response()->json(['roles' => $user->roles()->pluck('name'),
                'canViewAs' => $user->hasVerifiedEmail() && ($user->hasRole('teacher') ||
                    DB::table('imported_teacher_profiles')->where('user_id', $user->id)->exists())]);
        });
    }
}
