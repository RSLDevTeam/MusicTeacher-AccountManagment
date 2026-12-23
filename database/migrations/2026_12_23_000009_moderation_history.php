<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_reviews', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('forum_posts')->cascadeOnDelete();
            $table->primary('post_id');
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20);
            $table->boolean('revision');
            $table->boolean('edited');
            $table->text('feedback')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at');
            $table->index(['reviewed_at', 'post_id']);
        });
        Schema::table('teacher_profile_reviews', fn (Blueprint $table) => $table->index(['reviewed_at', 'id']));
    }

    public function down(): void
    {
        Schema::table('teacher_profile_reviews', fn (Blueprint $table) => $table->dropIndex(['reviewed_at', 'id']));
        Schema::dropIfExists('forum_reviews');
    }
};
