<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cognito_identities', fn (Blueprint $table) => $table->json('last_roles')->nullable());
        Schema::table('forum_posts', function (Blueprint $table) {
            $table->boolean('has_pending_edit')->virtualAs('pending_edit IS NOT NULL');
            $table->index(['board_id', 'has_pending_edit']);
        });
    }

    public function down(): void
    {
        Schema::table('forum_posts', function (Blueprint $table) {
            $table->dropIndex(['board_id', 'has_pending_edit']);
            $table->dropColumn('has_pending_edit');
        });
        Schema::table('cognito_identities', fn (Blueprint $table) => $table->dropColumn('last_roles'));
    }
};
