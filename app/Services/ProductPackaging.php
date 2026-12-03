<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class ProductPackaging
{
    public static function calculate($quantity, array $product): array
    {
        $unit = strtoupper(trim((string) ($product['b1_um'] ?? $product['c6_um'] ?? '')));
        $field = $unit === 'KG' ? 'b1_xesp' : 'b1_conv';
        if (!in_array($unit, ['UN', 'KG'], true)) {
            self::invalid('Unidad de medida no soportada para embalaje: '.$unit);
        }
        $capacity = $product[$field] ?? null;
        if (!is_numeric($capacity) || !is_finite((float) $capacity) || $capacity <= 0) {
            self::invalid("Falta {$field} > 0 (".($unit === 'KG' ? 'kg' : 'unidades').' por caja).');
        }
        if (!is_numeric($quantity) || !is_finite((float) $quantity) || $quantity <= 0) {
            self::invalid('Cantidad inválida para calcular embalaje.');
        }
        $perPallet = $product['b1_cxxpl'] ?? 0;
        $perPallet = is_numeric($perPallet) && is_finite((float) $perPallet) && $perPallet > 0 ? (float) $perPallet : null;
        $boxes = (float) $quantity / (float) $capacity;
        $palletCapacity = $perPallet ? (float) $capacity * $perPallet : null;
        $pallets = $perPallet ? $boxes / $perPallet : null;
        if (!is_finite($boxes) || $boxes > 9007199254740991 || ($palletCapacity !== null && !is_finite($palletCapacity)) || ($pallets !== null && !is_finite($pallets))) {
            self::invalid('Los valores de embalaje exceden el rango permitido.');
        }

        return [
            'unit' => $unit, 'capacity' => (float) $capacity,
            'boxes_exact' => $boxes, 'boxes_complete' => max(1, (int) ceil(round($boxes, 10))),
            'boxes_per_pallet' => $perPallet, 'quantity_per_pallet' => $palletCapacity,
            'pallets' => $pallets, 'warning' => $perPallet ? null : 'Falta configuración de pallets (b1_cxxpl).',
        ];
    }

    public static function amount(float $quantity, $price): float
    {
        if (!is_finite($quantity) || $quantity <= 0 || !is_numeric($price) || !is_finite((float) $price) || $price < 0 || !is_finite($quantity * $price)) {
            self::invalid('Cantidad o precio inválidos para calcular el importe.');
        }

        return round($quantity * $price, 2);
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['packaging' => $message]);
    }
}
