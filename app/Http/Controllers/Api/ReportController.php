<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SalesReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ReportController extends Controller
{
    public function topProducts(Request $request, SalesReport $report): JsonResponse
    {
        Gate::authorize('view-reports');

        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'between:1,50'],
            'days' => ['sometimes', 'integer', 'between:1,365'],
        ]);

        $limit = (int) ($validated['limit'] ?? 10);
        $days = (int) ($validated['days'] ?? 30);

        return response()->json([
            'data' => $report->topProducts($limit, $days),
            'meta' => ['limit' => $limit, 'days' => $days, 'cached_for_seconds' => 300],
        ]);
    }
}
