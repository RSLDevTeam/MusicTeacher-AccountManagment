<?php

use App\Services\Turnaround;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('turnaround_daily', function (Blueprint $table) {
            $table->date('day');
            $table->string('queue', 16);
            $table->unsignedInteger('completed')->default(0);
            $table->unsignedBigInteger('seconds')->default(0);
            $table->primary(['day', 'queue']);
        });
        Schema::table('forum_posts', fn (Blueprint $table) => $table->timestamp('queued_at')->nullable());
        Schema::table('support_tickets', fn (Blueprint $table) => $table->timestamp('first_resolved_at')->nullable());

        // Only profile reviews have reliable historical decision timestamps.
        DB::table('teacher_profile_reviews')->whereIn('status', ['approved', 'changes_requested'])
            ->whereNotNull('reviewed_at')->select('id', 'created_at', 'reviewed_at')->lazyById()
            ->each(fn ($row) => Turnaround::record('profiles', $row->created_at, $row->reviewed_at));
    }

    public function down(): void
    {
        Schema::table('support_tickets', fn (Blueprint $table) => $table->dropColumn('first_resolved_at'));
        Schema::table('forum_posts', fn (Blueprint $table) => $table->dropColumn('queued_at'));
        Schema::dropIfExists('turnaround_daily');
    }
};
