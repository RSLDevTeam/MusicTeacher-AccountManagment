<?php

use App\Services\ForumTags;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('forum_posts')->cascadeOnDelete();
            $table->string('tag', 60)->index();
            $table->unique(['post_id', 'tag']);
        });
        DB::table('forum_posts')->whereNull('topic_id')->eachById(function ($post) {
            ForumTags::attach($post->id, $post->wp_id ? ForumTags::imported($post->title, $post->category) : [$post->category]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_tags');
    }
};
