<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class WorkflowListing
{
    public static function filter(Collection $rows, Request $request, bool $ignoreState = false): Collection
    {
        $request->validate([
            'company' => 'nullable|string|max:255', 'product' => 'nullable|string|max:100',
            'customer_order' => 'nullable|string|max:100', 'pdf' => 'nullable|string|max:255',
            'client' => 'nullable|string|max:30', 'seller' => 'nullable|string|max:30',
            'filial' => 'nullable|string|max:9', 'order_number' => 'nullable|string|max:30',
            'state' => 'nullable|string|max:40', 'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d',
        ]);
        foreach (['company', 'product', 'customer_order', 'pdf', 'client', 'seller', 'filial', 'order_number'] as $field) {
            if ($request->filled($field)) {
                $needle = mb_strtolower(trim((string) $request->input($field)));
                $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower((string) ($row[$field] ?? '')), $needle));
            }
        }
        if (! $ignoreState && $request->filled('state')) {
            $rows = $rows->where('state', $request->input('state'));
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $field => $operator) {
            if (! $request->filled($field)) {
                continue;
            }
            $date = $request->input($field);
            $rows = $rows->filter(function ($row) use ($operator, $date) {
                $timestamp = $row['processed_at'] ?? $row['updated_at'] ?? null;

                return $timestamp && ($operator === '>=' ? substr($timestamp, 0, 10) >= $date : substr($timestamp, 0, 10) <= $date);
            });
        }

        return $rows;
    }

    public static function paginate(Collection $rows, Request $request): LengthAwarePaginator
    {
        $request->validate(['page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100', 'date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d']);
        $limit = (int) $request->input('per_page', 20);
        $page = (int) $request->input('page', 1);

        return new LengthAwarePaginator($rows->values()->forPage($page, $limit)->values(), $rows->count(), $limit, $page, ['path' => $request->url()]);
    }
}
