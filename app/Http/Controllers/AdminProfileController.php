<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AdminProfileController extends Controller
{
    public static function summary(int $id): array
    {
        $profile = DB::table('admin_profiles')->where('user_id', $id)->first();

        return [
            'handle' => $profile?->handle,
            'hasPhoto' => (bool) $profile?->photo,
            'hasCover' => (bool) $profile?->cover,
            'title' => User::teamTitle($id),
        ];
    }

    public static function identityRules(int $id): array
    {
        return [
            'handle' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-z]+(-[a-z]+)*$/D',
                'not_regex:/(^|-)(admin|administrator|staff|support|official|moderator|founder|security|musicteacher|rslawards|root|system|helpdesk|sex|xxx)(-|$)|fuck|porn|sexual/',
                Rule::unique('admin_profiles')->ignore($id, 'user_id'),
                Rule::unique('imported_teacher_profiles', 'slug')->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $id)))],
            'photo' => ['image', 'mimes:jpeg,png,webp', 'max:3072', 'dimensions:max_width=6000,max_height=6000'],
        ];
    }

    public function save(Request $request)
    {
        return $this->saveIdentity($request, true);
    }

    public function saveIdentity(Request $request, bool $admin = false)
    {
        $id = $request->user()->id;
        $data = $request->validate(self::identityRules($id) + [
            'cover' => ! $admin ? ['prohibited'] : ['sometimes', 'image', 'mimes:jpeg,png,webp', 'max:3072', 'dimensions:max_width=6000,max_height=6000'],
        ]);
        $paths = [];
        $previous = DB::table('admin_profiles')->where('user_id', $id)->first();
        try {
            foreach ($admin ? ['photo', 'cover'] : ['photo'] as $field) {
                if ($request->hasFile($field)) {
                    $path = $request->file($field)->store("admin-profiles/$id", 'local');
                    abort_unless($path, 503);
                    $paths[$field] = $path;
                }
            }
            DB::table('admin_profiles')->updateOrInsert(['user_id' => $id], ['handle' => $data['handle']] + $paths);
        } catch (\Throwable $error) {
            Storage::disk('local')->delete(array_values($paths));
            throw $error;
        }
        foreach (array_keys($paths) as $field) {
            if ($previous?->{$field}) {
                Storage::disk('local')->delete($previous->{$field});
            }
        }

        $summary = self::summary($id);
        if (! $admin) {
            unset($summary['title'], $summary['hasCover']);
        }

        return response()->json($summary)->header('Cache-Control', 'private, no-store');
    }

    public function image(Request $request, string $field)
    {
        $path = DB::table('admin_profiles')->where('user_id', $request->user()->id)->value($field);
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }
}
