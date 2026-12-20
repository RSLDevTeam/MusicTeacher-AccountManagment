<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imported_teacher_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('wordpress_user_id')->unique();
            $table->uuid('guid')->unique();
            $table->string('email')->unique();
            $table->string('slug')->unique();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imported_teacher_profiles');
    }
};
