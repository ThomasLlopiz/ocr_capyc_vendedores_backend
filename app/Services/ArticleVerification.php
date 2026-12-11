<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class ArticleVerification
{
    public static function issue(array $article): ?array
    {
        $state = $article['_found'] ?? 'unverified';
        $reasons = [
            'unverified' => 'Código todavía no verificado',
            'missing' => 'Código no encontrado en SB1010',
            'blocked' => 'Producto bloqueado',
            'ambiguous' => 'Código con múltiples coincidencias, pendiente de selección',
        ];
        if ($state !== 'ok') {
            return ['state' => isset($reasons[$state]) ? $state : 'unverified', 'reason' => $reasons[$state] ?? $reasons['unverified']];
        }
        try {
            ProductPackaging::calculate($article['cant.'] ?? null, $article);
        } catch (ValidationException $e) {
            return ['state' => 'packaging', 'reason' => 'Producto con datos de embalaje incompletos: '.$e->getMessage()];
        }

        return null;
    }

    public static function headerIssues(array $data, bool $ocrAdvance = false): array
    {
        $issues = [];
        $fields = ['empresa' => 'empresa', 'codigo' => 'código de cliente', 'tienda' => 'tienda', 'filial' => 'filial', 'vendedor' => 'vendedor comercial', 'oc_cliente' => 'OC del cliente'];
        if ($ocrAdvance) {
            unset($fields['oc_cliente']);
        }
        $limits = ['empresa' => 255, 'codigo' => 30, 'tienda' => 9, 'vendedor' => 6, 'oc_cliente' => 90];
        foreach ($fields as $field => $label) {
            $raw = $data[$field] ?? null;
            $value = (is_string($raw) || is_int($raw) || is_float($raw)) ? trim((string) $raw) : '';
            if ($value === '' || preg_match('/^0+$/', $value)) {
                $issues[] = 'Falta '.$label;
            } elseif ($field === 'filial' && ! in_array($value, ['010103', '010104'], true)) {
                $issues[] = 'Filial inválida: seleccioná 010103 Envases o 010104 Flexo';
            } elseif (isset($limits[$field]) && mb_strlen($value) > $limits[$field]) {
                $issues[] = 'El campo '.$label.' excede '.$limits[$field].' caracteres';
            }
        }
        if (! $ocrAdvance && empty($data['articulos'])) {
            $issues[] = 'Faltan artículos';
        }

        return $issues;
    }
}
