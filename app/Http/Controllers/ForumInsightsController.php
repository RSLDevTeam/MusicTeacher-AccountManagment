<?php

namespace App\Http\Controllers;

use App\Services\Turnaround;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Services\ForumReport;
use Illuminate\Support\Facades\Cache;

class ForumInsightsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['period' => 'sometimes|in:7,30,90,all']);
        $period = $request->input('period', '30');
        // The archive is aggregated offline only, never on an HTTP cache miss.
        $stats = $period === 'all'
            ? Cache::get('forum-report.v2.all')
            : Cache::remember('forum-report.v2.'.$period.'.'.now('UTC')->toDateString(), 900, fn () => ForumReport::build($period));

        return response()->json(($stats ?? ['pending' => true]) + ['turnaround' => Turnaround::report($period)])->header('Cache-Control', 'private, no-store');
    }
}
