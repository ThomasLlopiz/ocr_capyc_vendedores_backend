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
            $conversion = $item['c6_xconv'] ?? null;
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
                    'c6_valor' => round($units * $price, 2),
                ];
            };
            $old = $part($boxesOld);
            $new = $part($boxesNew);
            $result[] = [
                'item' => trim($item['c6_item']),
                'product' => trim($item['c6_produto']),
                'original' => $old,
                'new' => $new,
                'additional_units' => round($old['c6_qtdven'] + $new['c6_qtdven'] - $quantity, 8),
            ];
        }

        return $result;
    }
}
