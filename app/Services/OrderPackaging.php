<?php

namespace App\Services;

use App\Helpers\Totvs;
use Illuminate\Support\Facades\DB;

class OrderPackaging
{
    public const FIELDS = ['b1_um', 'b1_segum', 'b1_conv', 'b1_xesp', 'b1_cxxpl'];

    public static function save(string $filial, string $number, string $item, array $product): void
    {
        $data = array_intersect_key($product, array_flip(self::FIELDS));
        DB::connection('ocr_capyc_vendedores')->table('order_item_packaging')->updateOrInsert(
            ['filial' => trim($filial), 'order_number' => trim($number), 'item' => trim($item)],
            $data,
        );
    }

    public static function enrich(array $items): array
    {
        if (!$items) return [];
        $snapshots = DB::connection('ocr_capyc_vendedores')->table('order_item_packaging')
            ->where('filial', trim($items[0]['c6_filial']))
            ->where('order_number', trim($items[0]['c6_num']))->get()->keyBy('item');
        $missing = array_filter($items, fn ($item) => !$snapshots->has(trim($item['c6_item'])));
        $products = collect();
        if ($missing) {
            $codes = array_values(array_unique(array_map(fn ($item) => trim($item['c6_produto']), $missing)));
            $products = Totvs::collection(DB::connection('totvs')->table('sb1010')
                ->select(array_merge(['b1_cod'], self::FIELDS))
                ->whereIn(DB::raw('TRIM(b1_cod)'), array_map([Totvs::class, 'binding'], $codes))
                ->where('r_e_c_d_e_l_', 0)
                ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])
                ->whereRaw("TRIM(COALESCE(b1_msblql, '')) <> ?", ['1'])->get())
                ->keyBy(fn ($product) => trim($product->b1_cod));
        }

        return array_map(function ($item) use ($snapshots, $products) {
            $source = $snapshots->get(trim($item['c6_item'])) ?? $products->get(trim($item['c6_produto']));
            $data = array_intersect_key((array) $source, array_flip(self::FIELDS));

            return array_replace($item, $data);
        }, $items);
    }
}
