<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('insights:refresh', function () {
    \Illuminate\Support\Facades\Cache::put('forum-report.v2.all', \App\Services\ForumReport::build('all'), now()->addDays(3));
})->purpose('Refresh the forum report including archived discussions')->dailyAt('03:15')->withoutOverlapping();
