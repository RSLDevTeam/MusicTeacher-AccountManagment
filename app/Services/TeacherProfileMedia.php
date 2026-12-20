<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TeacherProfileMedia
{
    public function put(string $guid, UploadedFile $photo): string
    {
        abort_unless(app()->environment('local'), 503, 'Profile photo storage is only available in local development.');

        $directory = 'teacher-profiles/'.$guid;
        $name = Str::uuid().'.'.$photo->extension();
        $path = Storage::disk('local')->putFileAs($directory, $photo, $name);
        abort_if($path === false, 503, 'The profile photo could not be saved.');

        return $path;
    }

    public function response(string $key): StreamedResponse
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless(preg_match('#\Ateacher-profiles/[a-f0-9-]{36}/[a-f0-9-]{36}\.(jpe?g|png|webp)\z#', $key), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($key), 404);

        return $disk->response($key, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
