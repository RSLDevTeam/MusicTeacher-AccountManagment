<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ForumTags
{
    public const DEFAULTS = ['Teaching ideas', 'Teaching business', 'Exams & grades', 'Singing', 'Guitar', 'Piano', 'Beginners', 'Resources', 'Technology'];

    // Match the subject of the question, excluding old audience suffixes.
    private const THEMES = [
        'Fees & payments' => 'pric|payments?|paying|paid|fees?\b|charge|invoic|rates?\b|costs?\b',
        'Cancellations' => 'cancel|no.show|missed lesson',
        'Teaching children' => 'child|kids?\b|young learner|young student|year.old',
        'Online lessons' => 'online|skype|zoom|remote teaching',
        'Finding students' => 'advertis|marketing|finding students|getting students|recruit|new students',
        'Vocal technique' => 'vocal|voice|breathing|pitch|vibrato|falsetto|singing technique|head notes',
        'Lesson planning' => 'lesson plan|first lesson|lesson structure|trial lesson',
        'Practice & motivation' => 'practi[cs]|motivat|confidence|retention',
        'Teaching spaces' => 'room hire|studio|teaching room|teach from|teaching space',
        'Scheduling' => 'booking|schedul|timetable',
        'Teaching in schools' => 'schools?\b',
    ];

    public static function defaults(): array
    {
        return [...self::DEFAULTS, ...array_keys(self::THEMES)];
    }

    public static function imported(string $title, string $primary): array
    {
        $tags = [$primary];
        foreach (self::THEMES as $tag => $pattern) {
            if (preg_match('/\b(?:'.$pattern.')/iu', $title)) {
                $tags[] = $tag;
            }
        }

        return array_slice($tags, 0, 3);
    }

    public static function normalise(array $values, array $available): array
    {
        $known = [];
        foreach ($available as $name) {
            $known[Str::lower($name)] = $name;
        }
        $tags = [];
        foreach ($values as $value) {
            $value = Str::squish($value);
            $key = Str::lower($value);
            if (! preg_match("/^\p{L}[\p{L}\p{M}\p{N} &'+#’\-]{1,31}$/u", $value) || in_array($key, ['other', 'constructor', 'prototype', 'all topics'])) {
                throw ValidationException::withMessages(['tags' => 'Choose a descriptive tag of 2–32 characters starting with a letter.']);
            }
            $tags[$key] = $known[$key] ?? Str::ucfirst($key);
        }

        return array_values($tags);
    }

    public static function attach(int $id, array $tags): void
    {
        DB::table('forum_tags')->insert(array_map(fn ($tag) => ['post_id' => $id, 'tag' => $tag], $tags));
    }
}
