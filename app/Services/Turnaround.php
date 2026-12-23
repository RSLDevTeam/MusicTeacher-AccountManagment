<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class Turnaround
{
    // Called inside the decision transaction. No post, ticket or user data in the report.
    public static function record(string $queue, ?string $start, ?string $end = null): void
    {
        if (! $start) {
            return;
        }
        $finished = CarbonImmutable::parse($end, 'UTC');
        $seconds = $finished->timestamp - CarbonImmutable::parse($start, 'UTC')->timestamp;
        if ($seconds < 0) {
            return;
        }
        $key = ['day' => $finished->toDateString(), 'queue' => $queue];
        DB::table('turnaround_daily')->insertOrIgnore($key);
        DB::table('turnaround_daily')->where($key)->incrementEach(['completed' => 1, 'seconds' => $seconds]);
    }

    public static function report(string $period): array
    {
        return DB::table('turnaround_daily')
            ->when($period !== 'all', fn ($q) => $q->where('day', '>=', now('UTC')->subDays((int) $period - 1)->toDateString()))
            ->groupBy('queue')->selectRaw('queue, SUM(completed) as total, SUM(seconds) as elapsed')->get()
            ->mapWithKeys(fn ($row) => [$row->queue => [
                'count' => (int) $row->total, 'average' => (int) round($row->elapsed / $row->total),
            ]])->all();
    }
}
