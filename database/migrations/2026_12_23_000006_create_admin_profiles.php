<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('handle', 30)->unique();
            $table->string('photo')->nullable();
            $table->string('cover')->nullable();
        });
        Schema::table('feedback_comments', function (Blueprint $table) {
            $table->boolean('status_event')->default(false);
            $table->index(['item_id', 'staff', 'status_event', 'id']);
        });
        DB::table('feedback_comments')->where('staff', true)->where('body', 'like', 'Status changed to %')->update(['status_event' => true]);
    }

    public function down(): void
    {
        Schema::table('feedback_comments', function (Blueprint $table) {
            $table->dropIndex(['item_id', 'staff', 'status_event', 'id']);
            $table->dropColumn('status_event');
        });
        Schema::dropIfExists('admin_profiles');
    }
};
