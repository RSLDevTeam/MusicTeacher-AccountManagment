<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_boards', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
        });
        DB::table('forum_boards')->insert(['slug' => 'music-teacher', 'name' => 'Music Teacher Forum']);

        Schema::create('forum_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained('forum_boards');
            $table->foreignId('topic_id')->nullable()->constrained('forum_posts');
            $table->foreignId('parent_id')->nullable()->constrained('forum_posts');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('wp_id')->nullable()->unique();
            $table->unsignedBigInteger('wp_author')->nullable();
            $table->unsignedBigInteger('wp_forum')->nullable();
            $table->string('author');
            $table->string('title')->nullable();
            $table->string('category', 60);
            $table->longText('body');
            $table->boolean('closed')->default(false);
            $table->string('status', 20)->default('pending');
            $table->dateTime('created_at');
            $table->index(['board_id', 'status', 'topic_id', 'created_at']);
        });
        Schema::create('forum_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('post_id')->constrained('forum_posts')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unique(['user_id', 'post_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_actions');
        Schema::dropIfExists('forum_posts');
        Schema::dropIfExists('forum_boards');
    }
};
