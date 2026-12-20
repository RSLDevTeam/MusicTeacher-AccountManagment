<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imported_teacher_profiles', function (Blueprint $table): void {
            $table->json('draft')->nullable();
        });

        Schema::create('teacher_profile_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('profile_id')->constrained('imported_teacher_profiles')->cascadeOnDelete();
            $table->json('snapshot');
            $table->string('status')->index();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('feedback')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_profile_reviews');
        Schema::table('imported_teacher_profiles', fn (Blueprint $table) => $table->dropColumn('draft'));
    }
};
