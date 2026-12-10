<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WorkflowDashboard;
use App\Services\WorkflowListing;
use Illuminate\Http\Request;

class WorkflowDashboardController extends Controller
{
    public function index(Request $request, WorkflowDashboard $dashboard)
    {
        abort_unless(in_array($request->user()->role, ['admin', 'control', 'vendedor'], true), 403);
        $rows = WorkflowListing::filter($dashboard->rows($request->user()), $request, true);
        $counts = array_fill_keys(array_keys(WorkflowDashboard::STAGES), 0);
        foreach ($rows as $row) {
            $counts[$row['state']]++;
        }
        $rows = $rows->whereNotIn('state', ['incorporated', 'deleted']);
        $page = WorkflowListing::paginate($request->filled('state') ? $rows->where('state', $request->input('state')) : $rows, $request);

        return response()->json(array_merge($page->toArray(), ['counts' => $counts, 'stages' => WorkflowDashboard::STAGES]));
    }
}
