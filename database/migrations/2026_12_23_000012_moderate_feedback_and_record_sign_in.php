<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imported_teacher_profiles', fn (Blueprint $table) => $table->unsignedBigInteger('search_hold')->nullable());
        Schema::table('cognito_identities', fn (Blueprint $table) => $table->timestamp('last_login_at')->nullable());
        foreach (['feedback_items', 'feedback_comments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('moderation', 12)->default('approved')->index();
                $table->text('feedback')->nullable();
                $table->unsignedInteger('revision')->default(1);
                $table->unsignedBigInteger('reviewer_id')->nullable();
                $table->timestamp('reviewed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('imported_teacher_profiles', fn (Blueprint $table) => $table->dropColumn('search_hold'));
        Schema::table('cognito_identities', fn (Blueprint $table) => $table->dropColumn('last_login_at'));
        foreach (['feedback_items', 'feedback_comments'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['moderation']);
                $table->dropColumn(['moderation', 'feedback', 'revision', 'reviewer_id', 'reviewed_at']);
            });
        }
    }
};
