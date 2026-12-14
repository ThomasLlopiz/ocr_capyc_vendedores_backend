<?php

namespace App\Services;

use App\Helpers\Totvs;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EnteredOrdersReport
{
    public const COLUMNS = ['OC INTERNA', 'tienda', 'Vendedor', 'Fecha ingreso', 'Cliente', 'OC Cliente', 'FECHA ESTIMADA ENTREGA', 'Cantidad Solicitada'];

    private function active(Builder $query, string $alias): Builder
    {
        return $query->where($alias.'.r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE({$alias}.d_e_l_e_t_, '')) <> ?", ['*']);
    }

    public static function date(?string $value): ?string
    {
        $value = trim($value ?? '');
        if (! preg_match('/^\d{8}$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Ymd', $value);

        return $date && $date->format('Ymd') === $value ? $date->format('Y-m-d') : null;
    }

    public function rows(array $filters): Collection
    {
        $db = DB::connection('totvs');
        // One header per branch/order, even if an old import repeated a header.
        $ids = $this->active($db->table('sc5010 as h'), 'h')->selectRaw('MAX(h.r_e_c_n_o_)')->groupByRaw('TRIM(h.c5_filial), TRIM(h.c5_num)');
        $headers = $this->active($db->table('sc5010 as h'), 'h')->whereIn('h.r_e_c_n_o_', $ids)
            ->where(fn ($q) => $q->whereIn(DB::raw('TRIM(h.c5_filial)'), ['010103', '010104'])->orWhereRaw('TRIM(h.c5_lojacli) = ?', ['21']));
        $modality = $filters['modalidad'] ?? 'todas';
        if ($modality === 'comex' || ($filters['c5_lojacli'] ?? '') === '21') {
            $headers->whereRaw('TRIM(h.c5_lojacli) = ?', ['21']);
        }
        if ($modality === 'envases') {
            $headers->where(fn ($q) => $q->whereRaw('TRIM(h.c5_filial) = ?', ['010103'])->orWhereRaw('TRIM(h.c5_lojacli) = ?', ['21']));
        } elseif ($modality === 'flexo') {
            $headers->whereRaw('TRIM(h.c5_filial) = ?', ['010104'])->whereRaw("TRIM(COALESCE(h.c5_lojacli, '')) <> ?", ['21']);
        }
        foreach (['desde' => '>=', 'hasta' => '<='] as $field => $operator) {
            if (! empty($filters[$field])) {
                $headers->whereRaw("TRIM(h.c5_emissao) {$operator} ?", [str_replace('-', '', $filters[$field])]);
            }
        }
        if ($client = trim($filters['cliente'] ?? '')) {
            $like = Totvs::binding('%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtoupper($client)).'%');
            $headers->where(fn ($q) => $q->whereRaw("UPPER(COALESCE(h.c5_xnomcli, '')) LIKE ? ESCAPE '!'", [$like])->orWhereRaw("TRIM(h.c5_cliente) LIKE ? ESCAPE '!'", [$like]));
        }
        $items = $this->active($db->table('sc6010 as i'), 'i');
        $envases = "(TRIM(i.c6_filial) = '010103' OR TRIM(COALESCE(item_order.c5_lojacli, '')) = '21')";
        $valid = "(({$envases} AND UPPER(TRIM(i.c6_um)) = 'UN') OR (NOT {$envases} AND TRIM(i.c6_filial) = '010104' AND UPPER(TRIM(i.c6_um)) = 'KG'))";
        $amounts = (clone $items)->joinSub((clone $headers)->select('h.c5_filial', 'h.c5_num', 'h.c5_lojacli'), 'item_order', fn ($join) => $join->on(DB::raw('TRIM(i.c6_filial)'), '=', DB::raw('TRIM(item_order.c5_filial)'))->on(DB::raw('TRIM(i.c6_num)'), '=', DB::raw('TRIM(item_order.c5_num)')))
            ->selectRaw("TRIM(i.c6_filial) as filial, TRIM(i.c6_num) as number, CAST(SUM(CASE WHEN {$valid} THEN COALESCE(i.c6_qtdven, 0) ELSE 0 END) AS TEXT) as quantity, SUM(CASE WHEN {$valid} THEN 0 ELSE 1 END) as invalid_items")
            ->groupByRaw('TRIM(i.c6_filial), TRIM(i.c6_num)');
        $rows = (clone $headers)->leftJoinSub($amounts, 'a', fn ($join) => $join->on('a.filial', '=', DB::raw('TRIM(h.c5_filial)'))->on('a.number', '=', DB::raw('TRIM(h.c5_num)')))
            ->select('h.c5_filial', 'h.c5_num', 'h.c5_lojacli', 'h.c5_vend1', 'h.c5_emissao', 'h.c5_cliente', 'h.c5_xnomcli', 'h.c5_xoccli', 'a.quantity', 'a.invalid_items')
            ->orderByDesc('h.c5_emissao')->orderBy('h.c5_filial')->orderBy('h.c5_num')->get()->map(fn ($row) => Totvs::obj($row));
        // Group distinct saved dates; validate calendar dates before choosing the latest.
        $dates = (clone $items)->joinSub((clone $headers)->select('h.c5_filial', 'h.c5_num'), 'orders', fn ($join) => $join->on(DB::raw('TRIM(i.c6_filial)'), '=', DB::raw('TRIM(orders.c5_filial)'))->on(DB::raw('TRIM(i.c6_num)'), '=', DB::raw('TRIM(orders.c5_num)')))
            ->selectRaw('TRIM(i.c6_filial) as filial, TRIM(i.c6_num) as number, TRIM(i.c6_entreg) as delivery')->distinct()->get()->groupBy(fn ($r) => $r->filial.'|'.$r->number);
        $sellers = $this->sellers($rows->pluck('c5_vend1')->map(fn ($code) => trim($code ?? ''))->filter()->unique()->values()->all());

        return $rows->map(function ($row) use ($dates, $sellers) {
            $branch = trim($row->c5_filial);
            $number = trim($row->c5_num);
            $savedDates = $dates->get($branch.'|'.$number, collect());
            $validDates = $savedDates->map(fn ($d) => self::date($d->delivery))->filter()->unique()->sort()->values();
            $warnings = [];
            if ($row->invalid_items) {
                $warnings[] = $row->invalid_items.' artículo(s) con UM incorrecta o vacía: cantidad excluida.';
            }
            if ($validDates->count() > 1) {
                $warnings[] = 'Distintas fechas de entrega: se muestra la mayor.';
            }
            if ($savedDates->contains(fn ($d) => trim($d->delivery ?? '') !== '' && ! self::date($d->delivery))) {
                $warnings[] = 'Hay fechas de entrega inválidas, excluidas.';
            }
            $entered = self::date($row->c5_emissao);
            if (! $entered) {
                $warnings[] = 'Fecha de ingreso inválida o ausente.';
            }
            $seller = trim($row->c5_vend1 ?? '');

            return ['filial' => $branch, 'number' => $number, 'modality' => $branch === '010103' || trim($row->c5_lojacli ?? '') === '21' ? 'ENVASES' : 'FLEXO',
                'seller' => $sellers[$seller] ?? $seller, 'seller_code' => $seller, 'entered_at' => $entered, 'client_code' => trim($row->c5_cliente ?? ''),
                'client' => trim($row->c5_xnomcli ?? ''), 'customer_order' => trim($row->c5_xoccli ?? ''),
                'estimated_delivery' => $validDates->last(), 'requested_delivery' => null, 'days_difference' => null,
                'quantity' => self::decimal((string) ($row->quantity ?? '0')), 'technical_at' => null, 'warnings' => $warnings];
        })->filter(fn ($row) => (empty($filters['desde']) && empty($filters['hasta'])) || $row['entered_at'] !== null)
            ->filter(function ($row) use ($filters) {
                $term = mb_strtoupper(trim($filters['vendedor'] ?? ''), 'UTF-8');

                return $term === '' || str_contains(mb_strtoupper($row['seller'], 'UTF-8'), $term)
                    || str_contains(mb_strtoupper($row['seller_code'], 'UTF-8'), $term);
            })->values();
    }

    private function sellers(array $codes): array
    {
        if (! $codes) {
            return [];
        }
        try {
            return DB::connection('totvs')->table('sa3010')->whereIn(DB::raw('TRIM(a3_cod)'), $codes)
                ->where('r_e_c_d_e_l_', 0)->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
                ->selectRaw('TRIM(a3_cod) as code, MAX(TRIM(a3_nome)) as name')->groupByRaw('TRIM(a3_cod)')->get()->map(fn ($seller) => Totvs::obj($seller))
                ->filter(fn ($seller) => $seller->name !== '')->pluck('name', 'code')->all();
        } catch (\Throwable $e) {
            Log::warning('Informe de pedidos: nombres de vendedores no disponibles; se usan códigos.', ['error' => $e->getMessage()]);

            return [];
        }
    }

    public function totals(Collection $rows): array
    {
        // Sum decimal strings without rounding or binary floating point accumulation.
        $totals = ['envases' => '0', 'flexo' => '0'];
        foreach ($rows as $row) {
            $key = $row['modality'] === 'ENVASES' ? 'envases' : 'flexo';
            $totals[$key] = self::add($totals[$key], $row['quantity']);
        }

        return $totals;
    }

    private static function decimal(string $number): string
    {
        if (! preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]*))?[eE]([+-]?[0-9]+)$/D', $number, $parts)) {
            return $number;
        }
        $digits = $parts[2].($parts[3] ?? '');
        $point = strlen($parts[2]) + (int) $parts[4];
        if ($point <= 0) {
            return $parts[1].'0.'.str_repeat('0', -$point).$digits;
        }
        if ($point >= strlen($digits)) {
            return $parts[1].$digits.str_repeat('0', $point - strlen($digits));
        }

        return $parts[1].substr($digits, 0, $point).'.'.substr($digits, $point);
    }

    private static function add(string $left, string $right): string
    {
        // Quantities in TOTVS SC6 are numeric; let the database preserve its native precision.
        // Decimal addition is supplied by BCMath, required for report totals.
        $scale = max(strlen(explode('.', $left)[1] ?? ''), strlen(explode('.', $right)[1] ?? ''));

        return bcadd($left, $right, $scale);
    }
}
