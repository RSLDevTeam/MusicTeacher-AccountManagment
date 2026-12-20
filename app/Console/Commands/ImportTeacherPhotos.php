<?php

namespace App\Console\Commands;

use App\Services\TeacherProfileMedia;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ImportTeacherPhotos extends Command
{
    protected $signature = 'musicteacher:import-teacher-photos {directory : Private BuddyBoss photo bundle directory} {--dry-run : Validate and report without writing}';

    protected $description = 'Attach a reviewed BuddyBoss photo bundle to local teacher drafts';

    public function handle(TeacherProfileMedia $media): int
    {
        if (! app()->environment('local')) {
            $this->error('The photo importer is only available in local development.');

            return self::FAILURE;
        }

        $directory = realpath($this->argument('directory'));
        $manifest = $directory ? $directory.'/manifest.json' : '';
        if (! is_file($manifest) || ! is_readable($manifest)) {
            $this->error('The export manifest is missing.');

            return self::FAILURE;
        }

        $rows = json_decode(file_get_contents($manifest), true);
        if (Validator::make(['rows' => $rows], [
            'rows' => ['required', 'array', 'list'],
            'rows.*' => ['required', 'array:wordpress_user_id,status'],
            'rows.*.wordpress_user_id' => ['required', 'integer', 'min:1', 'distinct'],
            'rows.*.status' => ['required', 'in:exported,no_owned_avatar,source_unavailable'],
        ])->fails()) {
            $this->error('The export manifest is invalid.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($rows as $row) {
            $id = (int) $row['wordpress_user_id'];
            if ($row['status'] !== 'exported') {
                $this->line("{$id}: {$row['status']}");
                $failed = $failed || $row['status'] === 'source_unavailable';

                continue;
            }

            $path = realpath($directory.'/'.$id.'.image');
            if (! $path || dirname($path) !== $directory || ! is_file($path) || ! is_readable($path)) {
                $this->error("{$id}: exported photo is missing.");
                $failed = true;

                continue;
            }
            $file = new UploadedFile($path, $id.'.image', test: true);
            if (Validator::make(['photo' => $file], [
                'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            ])->fails()) {
                $this->error("{$id}: photo format or size needs review.");
                $failed = true;

                continue;
            }

            try {
                $result = DB::transaction(function () use ($id, $file, $media): string {
                    $query = DB::table('imported_teacher_profiles')->where('wordpress_user_id', $id);
                    $profile = $query->lockForUpdate()->first();
                    if (! $profile) {
                        return 'profile_missing';
                    }

                    $draft = json_decode($profile->draft ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    if (isset($draft['photo'])) {
                        return 'draft_photo_already_present';
                    }
                    if ($this->option('dry-run')) {
                        return 'ready';
                    }

                    $draft['photo'] = $media->put($profile->guid, $file);
                    $query->update(['draft' => json_encode($draft, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                    return 'imported';
                });
                $failed = $failed || $result === 'profile_missing';
                $this->line("{$id}: {$result}");
            } catch (Throwable $exception) {
                $this->error("{$id}: unable to import photo (".$exception::class.').');
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
