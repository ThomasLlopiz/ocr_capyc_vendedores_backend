<?php

namespace App\Services;

use App\Models\DocumentoOcr;
use Illuminate\Support\Facades\DB;

class DocumentWorkflow
{
    public static function issues(DocumentoOcr $document): array
    {
        if (empty($document->extracted['articulos'])) {
            return [['state' => 'unverified', 'reason' => 'No se encontraron artículos para validar.']];
        }

        return array_values(array_filter(array_map(fn ($article) => ArticleVerification::issue($article), $document->extracted['articulos'] ?? [])));
    }

    public static function stage(DocumentoOcr $document): string
    {
        if (! in_array($document->status, ['review', 'accepted'], true)) {
            return 'ocr';
        }
        $saved = $document->extracted['_workflow_stage'] ?? null;
        if ($saved === 'ocr') {
            return 'ocr';
        }
        if ($saved === 'codes') {
            return 'codes';
        }
        if (self::issues($document)) {
            return 'codes';
        }

        return $document->status === 'accepted' || $document->seller_portfolio ? 'verification' : 'ocr';
    }

    public static function activeDocuments(): array
    {
        $headers = DB::connection('ocr_capyc_vendedores')->table('sc5010')->where('r_e_c_d_e_l_', 0)
            ->whereRaw("TRIM(COALESCE(d_e_l_e_t_, '')) <> ?", ['*'])->get();
        [, $owners] = OrderDocumentRelations::associate(DocumentoOcr::all(), $headers);

        return array_flip(array_values($owners));
    }
}
