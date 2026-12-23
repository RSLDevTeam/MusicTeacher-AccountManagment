<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_posts', function (Blueprint $table) {
            $table->boolean('private')->default(false);
            $table->text('formatted')->nullable();
            $table->json('images')->nullable();
        });
        Schema::table('forum_actions', fn (Blueprint $table) => $table->string('reaction', 16)->nullable());
    }

    public function down(): void
    {
        Schema::table('forum_actions', fn (Blueprint $table) => $table->dropColumn('reaction'));
        Schema::table('forum_posts', fn (Blueprint $table) => $table->dropColumn(['private', 'formatted', 'images']));
    }
};
