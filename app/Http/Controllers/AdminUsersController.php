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
                'users.account_type', 'profile.slug', 'profile.guid', 'profile.search_hold', 'profile.wordpress_user_id', 'staff.handle as admin_handle')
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
            ->get(['user_id', 'subject', 'last_roles', 'last_login_at'])->groupBy('user_id');

        return response()->json([
            'more' => $users->hasMorePages(),
            'users' => $users->getCollection()->map(function (User $user) use ($identities) {
                $admin = $user->hasAnyRole(User::ADMIN_ROLES);
                $type = $user->platformType((bool) $user->guid);
                return [
                    'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
                    'roles' => $user->roles->pluck('name'), 'admin' => $admin,
                    'handle' => $admin || $type === 'community' ? $user->admin_handle : ($user->slug ?? $user->admin_handle),
                    'accountType' => $admin ? 'administrator' : $type,
                    'profileGuid' => $user->guid,
                    'searchHold' => $user->search_hold,
                    'directoryId' => $user->wordpress_user_id,
                    'identities' => $identities->get($user->id, collect())->map(fn ($row) => [
                        'subject' => $row->subject, 'lastLogin' => $row->last_login_at, 'roles' => json_decode($row->last_roles ?? 'null', true),
                    ]),
                    'canViewAs' => ! $admin && $type !== 'community' && $user->hasVerifiedEmail() && ($user->slug || $user->hasRole('teacher')),
                ];
            }),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function credentials(Request $request): JsonResponse
    {
        $data = $request->validate(['user' => 'required|integer|min:1'] + ($request->isMethod('post') ? [
            'username' => 'present|nullable|string|max:255',
            'password' => 'present|nullable|string|max:512',
        ] : []));

        return DB::transaction(function () use ($request, $data) {
            $user = User::lockForUpdate()->findOrFail($data['user']);
            abort_unless($user->hasRole('commission') && ! $user->hasAnyRole(User::ADMIN_ROLES), 403);
            $records = DB::table('community_credentials')->where('user_id', $user->id);
            if ($request->isMethod('post')) {
                $fields = ['credentials' => encrypt(collect($data)->only(['username', 'password'])->all()), 'updated_at' => now()];
                if ($records->exists()) {
                    $records->update($fields);
                } else {
                    $records->insert($fields + ['user_id' => $user->id, 'created_at' => now()]);
                }
                $result = ['saved' => true];
            } else {
                $value = $records->value('credentials');
                $result = ['fields' => $value ? decrypt($value) : null];
            }

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        });
    }

    public function saveRoles(Request $request): JsonResponse
    {
        $editable = ['commission'];
        $data = $request->validate([
            'user' => 'required|integer|min:1',
            'accountType' => 'sometimes|required|string|in:teacher,school,community',
            'roles' => 'present|array|list|max:1',
            'roles.*' => 'string|distinct|in:'.implode(',', $editable),
        ]);

        return DB::transaction(function () use ($data, $editable, $request) {
            $user = User::lockForUpdate()->findOrFail($data['user']);
            abort_if($user->is($request->user()) || $user->hasAnyRole(User::ADMIN_ROLES), 403);
            $listing = DB::table('imported_teacher_profiles')->where('user_id', $user->id)->lockForUpdate()->first();
            if (isset($data['accountType']) && $user->platformType((bool) $listing) !== $data['accountType']) {
                $user->account_type = $data['accountType'];
                $user->save();
                if ($listing && $user->account_type === 'community') {
                    DB::table('teacher_profile_reviews')->where('profile_id', $listing->id)->where('status', 'pending')
                        ->update(['status' => 'superseded', 'updated_at' => now()]);
                    $draft = json_decode($listing->draft ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $draft['visibility'] = 'hide';
                    DB::table('imported_teacher_profiles')->where('id', $listing->id)
                        ->update(['draft' => json_encode($draft, JSON_THROW_ON_ERROR)]);
                }
            }
            $type = $user->platformType((bool) $listing);
            foreach ($editable as $name) {
                if (in_array($name, $data['roles'], true)) {
                    $user->assignRole(\Spatie\Permission\Models\Role::findOrCreate($name, 'web'));
                } elseif ($user->hasRole($name, 'web')) {
                    $user->removeRole($name);
                }
            }
            logger()->info('Platform access saved', ['type' => $type, 'admin' => $request->user()->id, 'user' => $user->id, 'roles' => $data['roles']]);

            return response()->json(['roles' => $user->roles()->pluck('name'),
                'accountType' => $type,
                'handle' => $type === 'community' ? AdminProfileController::summary($user->id)['handle'] : $listing?->slug,
                'canViewAs' => $type !== 'community' && $user->hasVerifiedEmail() && ($user->hasRole('teacher') || $listing)]);
        });
    }
}
