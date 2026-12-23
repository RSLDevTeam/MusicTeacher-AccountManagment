<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_posts', function (Blueprint $table) {
            $table->json('flag_reasons')->nullable();
            $table->longText('flagged_edit')->nullable();
        });
        Schema::table('teacher_profile_reviews', function (Blueprint $table) {
            $table->longText('moderated_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('teacher_profile_reviews', fn (Blueprint $table) => $table->dropColumn('moderated_snapshot'));
        Schema::table('forum_posts', fn (Blueprint $table) => $table->dropColumn(['flag_reasons', 'flagged_edit']));
    }
};
