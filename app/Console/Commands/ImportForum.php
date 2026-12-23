<?php

namespace App\Console\Commands;

use App\Services\ForumTags;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ImportForum extends Command
{
    protected $signature = 'forum:import {--local-preview}';

    protected $description = 'Stage WordPress topics and replies for review without publishing them';

    public function handle(): int
    {
        $preview = $this->option('local-preview');
        if ($preview && ! app()->environment('local')) {
            $this->error('Preview is restricted to local development.');

            return self::FAILURE;
        }
        $rows = json_decode(Storage::disk('local')->get('forum-import.json'), true, flags: JSON_THROW_ON_ERROR);
        $board = DB::table('forum_boards')->where('slug', 'music-teacher')->firstOrFail();
        $count = DB::transaction(function () use ($rows, $preview, $board) {
            $ids = DB::table('forum_posts')->whereNotNull('wp_id')->pluck('id', 'wp_id')->all();
            $initial = count($ids);
            $parents = [];
            foreach ($rows as $row) {
                $key = $row['wp_id'];
                if (isset($ids[$key])) {
                    continue;
                }
                $topic = $row['topic'];
                $parent = $row['parent'];
                unset($row['topic'], $row['parent']);
                if ($topic && ! isset($ids[$topic])) {
                    throw new \RuntimeException("Missing topic for $key");
                }
                $ids[$key] = DB::table('forum_posts')->insertGetId($row + [
                    'board_id' => $board->id, 'topic_id' => $topic ? $ids[$topic] : null,
                    'status' => $preview ? 'preview' : 'staged',
                ]);
                if (! $topic) {
                    ForumTags::attach($ids[$key], ForumTags::imported($row['title'], $row['category']));
                }
                if ($topic && $parent) {
                    $parents[$key] = [$parent, $topic];
                }
            }
            foreach ($parents as $key => [$parent, $topic]) {
                if (isset($ids[$parent]) && DB::table('forum_posts')->where('id', $ids[$parent])->where('topic_id', $ids[$topic])->exists()) {
                    DB::table('forum_posts')->where('id', $ids[$key])->update(['parent_id' => $ids[$parent]]);
                }
            }

            return count($ids) - $initial;
        });
        $this->info("$count posts imported.");

        return self::SUCCESS;
    }
}
