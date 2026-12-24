<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TITLE = 'Music school profile management';

    public function up(): void
    {
        if (! DB::table('feedback_items')->where('staff', true)->where('title', self::TITLE)->exists()) {
            DB::table('feedback_items')->insert([
                'title' => self::TITLE,
                'body' => 'We want music schools to manage one profile for their whole teaching team. School administrators will be able to add teachers, show which instruments and levels each teacher teaches, and update the lessons they offer. Families will be able to see who teaches what at a glance.',
                'kind' => 'feature', 'staff' => true, 'status' => 'accepted', 'moderation' => 'approved',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Keep the request and any member votes and comments on rollback.
    }
};
