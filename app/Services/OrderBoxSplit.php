<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class OrderBoxSplit
{
    public static function calculate(array $items, float $percent): array
    {
        if (!is_finite($percent) || $percent <= 0 || $percent >= 100) {
            throw ValidationException::withMessages(['percent' => 'El porcentaje debe ser mayor que 0 y menor que 100.']);
        }

        $result = [];
        foreach ($items as $item) {
            $quantity = $item['c6_qtdven'] ?? null;
            try {
                $packing = ProductPackaging::calculate($quantity, $item);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['items' => "Ítem {$item['c6_item']} ({$item['c6_produto']}): ".$e->getMessage()]);
            }
            $conversion = $packing['capacity'];
            $price = $item['c6_prcven'] ?? $item['c6_prunit'] ?? null;
            foreach (['cantidad' => $quantity, 'conversión' => $conversion, 'precio' => $price] as $field => $value) {
                if (!is_numeric($value) || !is_finite((float) $value) || (float) $value <= 0) {
                    throw ValidationException::withMessages(['items' => "Ítem {$item['c6_item']}: {$field} inválida."]);
                }
            }
            // Remove only floating point noise at exact box boundaries.
            $boxesNew = max(1, (int) ceil(round($quantity * $percent / (100 * $conversion), 10)));
            $boxesOld = max(1, (int) ceil(round($quantity * (100 - $percent) / (100 * $conversion), 10)));
            $part = static function (int $boxes) use ($conversion, $price): array {
                $units = round($boxes * $conversion, 8);

                return [
                    'c6_qtdven' => $units,
                    'c6_qtdlib' => $units,
                    'c6_qtdemp' => $units,
                    'c6_qtdemp2' => $boxes,
                    'c6_unsven' => $boxes,
                    'c6_valor' => ProductPackaging::amount($units, $price),
                ];
            };
            $old = $part($boxesOld);
            $new = $part($boxesNew);
            if (!is_finite($old['c6_qtdven'] + $new['c6_qtdven'])) {
                throw ValidationException::withMessages(['items' => 'La cantidad final excede el rango permitido.']);
            }
            $result[] = [
                'item' => trim($item['c6_item']),
                'product' => trim($item['c6_produto']),
                'unit' => $packing['unit'],
                'original_pallets' => $packing['boxes_per_pallet'] ? $boxesOld / $packing['boxes_per_pallet'] : null,
                'new_pallets' => $packing['boxes_per_pallet'] ? $boxesNew / $packing['boxes_per_pallet'] : null,
                'warning' => $packing['warning'],
                'original' => $old,
                'new' => $new,
                'additional_units' => round($old['c6_qtdven'] + $new['c6_qtdven'] - $quantity, 8),
            ];
        }

        return $result;
    }
}
