<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImportTeacherProfiles extends Command
{
    protected $signature = 'musicteacher:import-teacher-profiles {file : Path to a reviewed JSON list in the Laravel container}';

    protected $description = 'Import eligible legacy teacher profile references without changing existing ownership';

    public function handle(): int
    {
        try {
            $path = $this->argument('file');
            if (! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException('Import file must be readable.');
            }

            $rows = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $validator = Validator::make(['profiles' => $rows], [
                'profiles' => ['required', 'array', 'list'],
                'profiles.*' => ['required', 'array:wordpress_user_id,email,slug'],
                'profiles.*.wordpress_user_id' => ['required', 'integer', 'min:1'],
                'profiles.*.email' => ['required', 'email:filter', 'max:255'],
                'profiles.*.slug' => ['required', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            ]);

            if ($validator->fails()) {
                $this->error('Invalid import fields: '.implode(', ', $validator->errors()->keys()));

                return self::FAILURE;
            }

            $created = DB::transaction(function () use ($rows): int {
                $created = 0;
                foreach ($rows as $index => $row) {
                    $profile = [
                        'wordpress_user_id' => (int) $row['wordpress_user_id'],
                        'email' => Str::lower($row['email']),
                        'slug' => $row['slug'],
                    ];
                    $profiles = DB::table('imported_teacher_profiles');
                    $existing = $profiles->where('wordpress_user_id', $profile['wordpress_user_id'])->first();

                    if ($existing !== null) {
                        foreach ($profile as $field => $value) {
                            if ((string) $existing->{$field} !== (string) $value) {
                                throw new RuntimeException('Conflicting existing profile at row '.($index + 1).'.');
                            }
                        }

                        continue;
                    }

                    DB::table('imported_teacher_profiles')->insert($profile + [
                        'guid' => (string) Str::uuid(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $created++;
                }

                return $created;
            });
        } catch (Throwable $exception) {
            $this->error(get_class($exception) === RuntimeException::class
                ? $exception->getMessage()
                : 'Import failed. Check the JSON format and unique profile references.');

            return self::FAILURE;
        }

        $this->info("Imported {$created} new profile(s).");

        return self::SUCCESS;
    }
}
