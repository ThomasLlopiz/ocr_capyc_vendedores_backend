<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EnteredOrdersReport;
use App\Services\OrdersReportWorkbook;
use Illuminate\Http\Request;

class EnteredOrdersReportController extends Controller
{
    private function filters(Request $request): array
    {
        return $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', ...($request->filled('desde') ? ['after_or_equal:desde'] : [])],
            'modalidad' => ['nullable', 'in:todas,envases,flexo,comex'],
            'c5_lojacli' => ['nullable', 'in:21'],
            'cliente' => ['nullable', 'string', 'max:100'],
            'vendedor' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
    }

    public function index(Request $request, EnteredOrdersReport $report)
    {
        $filters = $this->filters($request);
        $rows = $report->rows($filters);
        $size = (int) ($filters['per_page'] ?? 20);
        $page = (int) ($filters['page'] ?? 1);

        return response()->json(['data' => $rows->slice(($page - 1) * $size, $size)->values(), 'total' => $rows->count(),
            'page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / $size)), 'totals' => $report->totals($rows),
            'inconsistent_orders' => $rows->filter(fn ($row) => count($row['warnings']) > 0)->count()]);
    }

    public function export(Request $request, EnteredOrdersReport $report, OrdersReportWorkbook $workbook)
    {
        $rows = $report->rows($this->filters($request));
        $path = $workbook->create($rows, $report->totals($rows));

        return response()->download($path, 'informe-pedidos-ingresados.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }
}
