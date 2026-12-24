<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('account_type', 20)->nullable());
        // New listings have no legacy WordPress identity.
        Schema::table('imported_teacher_profiles', fn (Blueprint $table) => $table->unsignedBigInteger('wordpress_user_id')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('imported_teacher_profiles', fn (Blueprint $table) => $table->unsignedBigInteger('wordpress_user_id')->change());
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('account_type'));
    }
};
