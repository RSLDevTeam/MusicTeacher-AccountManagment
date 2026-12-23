<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_exit_counts', function (Blueprint $table) {
            $table->string('reason', 32)->primary();
            $table->unsignedBigInteger('total')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_exit_counts');
    }
};
