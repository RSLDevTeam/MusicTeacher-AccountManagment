<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_interests', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('board_id')->constrained('forum_boards')->cascadeOnDelete();
            $table->string('category', 60);
            $table->primary(['user_id', 'board_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_interests');
    }
};
