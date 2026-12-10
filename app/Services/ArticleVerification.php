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

    public static function headerIssues(array $data): array
    {
        $issues = [];
        foreach (['empresa' => 'empresa', 'codigo' => 'código de cliente', 'tienda' => 'tienda', 'filial' => 'filial', 'vendedor' => 'vendedor comercial', 'oc_cliente' => 'OC del cliente'] as $field => $label) {
            if (! filled($data[$field] ?? null) || preg_match('/^0+$/', (string) $data[$field])) {
                $issues[] = 'Falta '.$label;
            }
        }
        if (empty($data['articulos'])) {
            $issues[] = 'Faltan artículos';
        }

        return $issues;
    }
}
