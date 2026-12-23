<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_posts', function (Blueprint $table) {
            // Existing private discussions retain their original teacher-only audience.
            $table->boolean('members_only')->default(false);
            $table->json('pending_edit')->nullable();
        });
        Schema::table('forum_actions', fn (Blueprint $table) => $table->unsignedBigInteger('follow_from')->nullable());
    }

    public function down(): void
    {
        Schema::table('forum_actions', fn (Blueprint $table) => $table->dropColumn('follow_from'));
        Schema::table('forum_posts', fn (Blueprint $table) => $table->dropColumn(['members_only', 'pending_edit']));
    }
};
