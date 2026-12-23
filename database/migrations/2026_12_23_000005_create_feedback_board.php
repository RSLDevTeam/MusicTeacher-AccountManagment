<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('staff');
            $table->string('kind', 16);
            $table->string('title', 120);
            $table->text('body');
            $table->string('status', 16)->default('open');
            $table->unsignedSmallInteger('planned_year')->nullable();
            $table->string('version', 30)->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
        Schema::create('feedback_votes', function (Blueprint $table) {
            $table->foreignId('item_id')->constrained('feedback_items')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['item_id', 'user_id']);
        });
        Schema::create('feedback_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained('feedback_items')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('staff');
            $table->text('body');
            $table->timestamp('created_at');
            $table->index(['item_id', 'id']);
        });

        foreach ([
            'Lesson plans' => 'Save a lesson outline and reuse it with another student. What would you include in your first plan?',
            'Sheet music' => 'Find sheet music for your instrument and your students’ level. Which pieces would you like to see first?',
            'My benefits' => 'See the benefits available to you as a MusicTeacher.com teacher and how to use them in one place.',
            'My certificate' => 'Access your certificate after completing your profile basics. It confirms you’re an active teacher and renews each year while you stay active.',
            'Courses' => 'Restore access to your existing courses as we move them to the new platform, so you can pick up where you left off.',
        ] as $title => $body) {
            DB::table('feedback_items')->insert([
                'title' => $title, 'body' => $body, 'kind' => 'feature', 'staff' => true,
                'planned_year' => 2027, 'status' => 'accepted', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_comments');
        Schema::dropIfExists('feedback_votes');
        Schema::dropIfExists('feedback_items');
    }
};
